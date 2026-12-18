<?php
/**
 * Settings registration for the AI plugin.
 *
 * @package WordPress\AI
 *
 * @since 0.1.0
 */

declare(strict_types=1);

namespace WordPress\AI\Settings;

use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Access_Control\Feature_Access;
use WordPress\AI\Features\Registry;
use WordPress\AI\REST\Embeddings_Controller;
use WordPress\AI\REST\Models_Controller;
use WordPress\AI\REST\Settings_IO_Controller;

/**
 * Handles registration of settings for the AI plugin.
 *
 * @since 0.1.0
 */
class Settings_Registration {

	/**
	 * The experiment registry instance.
	 *
	 * @since 0.1.0
	 *
	 * @var \WordPress\AI\Features\Registry
	 */
	private Registry $registry;

	/**
	 * The option group name for settings registration.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const OPTION_GROUP = 'ai_experiments';

	/**
	 * The option group for per-feature access control settings.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const ACCESS_CONTROL_OPTION_GROUP = 'ai_experiments_access';

	/**
	 * The option name for the former global experiments toggle.
	 *
	 * The setting is no longer registered; features are controlled solely by
	 * their individual toggles. Kept only so third-party references don't fatal.
	 *
	 * @since 0.1.0
	 * @deprecated 1.4.0 Features are enabled individually; there is no global toggle.
	 *
	 * @var string
	 */
	public const GLOBAL_OPTION = 'wpai_features_enabled';

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 *
	 * @param \WordPress\AI\Features\Registry $registry The feature registry.
	 */
	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Initializes the settings registration hooks.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function init(): void {
		$this->register_settings();

		// Initialize the provider/model discovery REST endpoint.
		( new Models_Controller() )->init();

		// Initialize the embedding sync status/backfill REST endpoints.
		( new Embeddings_Controller() )->init();

		// Initialize the settings import/export REST endpoints.
		( new Settings_IO_Controller() )->init();

		// Extend the HTTP timeout while core revalidates provider keys on save,
		// then restore the default so it does not leak into later requests.
		add_filter( 'rest_post_dispatch', array( $this, 'maybe_extend_revalidation_timeout' ), 9, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'restore_default_timeout' ), 11 );
	}

	/**
	 * Registers a longer HTTP timeout during a `/wp/v2/settings` write.
	 *
	 * Core revalidates every stored provider key on each settings write using
	 * WordPress's 5-second HTTP default, which can time out on a slow provider
	 * and overwrite the stored key with ''.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $response The REST response (passed through).
	 * @param mixed $server   The REST server instance.
	 * @param mixed $request  The REST request.
	 * @return mixed The unchanged response.
	 */
	public function maybe_extend_revalidation_timeout( $response, $server, $request ) {
		// Match the route the way WP_REST_Server::match_request_to_handler() does, ignoring case.
		if ( $request instanceof \WP_REST_Request
			&& 1 === preg_match( '@^/wp/v2/settings$@i', $request->get_route() )
			&& in_array( $request->get_method(), array( 'POST', 'PUT' ), true )
		) {
			add_filter( 'http_request_timeout', array( $this, 'extend_revalidation_timeout' ) ); // phpcs:ignore WordPressVIPMinimum.Hooks.RestrictedHooks.http_request_timeout
		}

		return $response;
	}

	/**
	 * Returns a longer HTTP timeout, never lowering an existing one.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $timeout The current timeout in seconds.
	 * @return float The timeout to use, in seconds.
	 */
	public function extend_revalidation_timeout( $timeout ): float {
		return (float) max( (float) $timeout, 30 );
	}

	/**
	 * Removes the extended HTTP timeout after the settings dispatch has run.
	 *
	 * Runs at a later priority than core's key revalidation so the timeout only
	 * applies to that dispatch and does not leak into other outbound requests in
	 * the same PHP process.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $response The REST response (passed through).
	 * @return mixed The unchanged response.
	 */
	public function restore_default_timeout( $response ) {
		remove_filter( 'http_request_timeout', array( $this, 'extend_revalidation_timeout' ) );

		return $response;
	}

	/**
	 * Registers all settings.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function register_settings(): void {
		// Register settings for each experiment.
		foreach ( $this->registry->get_all_features() as $feature ) {
			$feature_id = $feature::get_id();

			register_setting(
				self::OPTION_GROUP,
				"wpai_feature_{$feature_id}_enabled",
				array(
					'type'              => 'boolean',
					'default'           => false,
					'sanitize_callback' => 'rest_sanitize_boolean',
					'show_in_rest'      => true,
				)
			);

			$this->register_developer_model_setting( "wpai_feature_{$feature_id}_field_developer" );

			if ( $feature instanceof Abstract_Feature && $feature->has_text_model_setting() ) {
				$this->register_developer_model_setting( "wpai_feature_{$feature_id}_field_developer_text" );
			}

			if ( $feature instanceof Abstract_Feature && $feature->supports_access_control() ) {
				$this->register_access_control_settings( $feature_id );
			}

			// Allow experiments to register their own custom settings.
			if ( ! method_exists( $feature, 'register_settings' ) ) {
				continue;
			}

			$feature->register_settings();
		}
	}

	/**
	 * Registers a developer-mode provider/model setting.
	 *
	 * @since x.x.x
	 *
	 * @param string $option_name The option name.
	 */
	private function register_developer_model_setting( string $option_name ): void {
		register_setting(
			self::OPTION_GROUP,
			$option_name,
			array(
				'type'         => 'object',
				'default'      => array(),
				'show_in_rest' => array(
					'schema' => array(
						'type'       => 'object',
						'properties' => array(
							'provider' => array(
								'type'    => 'string',
								'default' => '',
							),
							'model'    => array(
								'type'    => 'string',
								'default' => '',
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Registers the access control settings for one feature.
	 *
	 * @since 1.6.0
	 *
	 * @param string $feature_id The feature ID.
	 */
	private function register_access_control_settings( string $feature_id ): void {
		register_setting(
			self::ACCESS_CONTROL_OPTION_GROUP,
			Feature_Access::enabled_option( $feature_id ),
			array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'show_in_rest'      => true,
			)
		);

		register_setting(
			self::ACCESS_CONTROL_OPTION_GROUP,
			Feature_Access::roles_option( $feature_id ),
			array(
				'type'              => 'array',
				'default'           => null,
				'sanitize_callback' => static function ( $roles ): ?array {
					if ( null === $roles ) {
						return null;
					}

					if ( ! is_array( $roles ) ) {
						return array();
					}

					$valid_roles = array_keys( wp_roles()->roles );

					return array_values(
						array_unique(
							array_filter(
								$roles,
								static function ( $role ) use ( $valid_roles ): bool {
									return is_string( $role ) && in_array( $role, $valid_roles, true );
								}
							)
						)
					);
				},
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_setting(
			self::ACCESS_CONTROL_OPTION_GROUP,
			Feature_Access::users_option( $feature_id ),
			array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => static function ( $users ): array {
					if ( ! is_array( $users ) ) {
						return array();
					}

					return array_values(
						array_unique(
							array_filter(
								array_map( 'absint', $users ),
								static function ( int $user_id ): bool {
									return $user_id > 0 && false !== get_userdata( $user_id );
								}
							)
						)
					);
				},
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
				),
			)
		);
	}
}
