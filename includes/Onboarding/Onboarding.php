<?php
/**
 * Get started guide for new installs.
 *
 * @package WordPress\AI\Onboarding
 *
 * @since 1.6.0
 */

declare( strict_types=1 );

namespace WordPress\AI\Onboarding;

use WordPress\AI\Experiments\AI_Workspace\AI_Workspace;
use WordPress\AI\Experiments\AI_Workspace\Admin_Page as Workspace_Page;
use WordPress\AI\Experiments\AI_Workspace\Function_Calling_Support;
use WordPress\AI\Features\Registry;
use WordPress\AI\Settings\Settings_Registration;

use function WordPress\AI\get_ai_connectors;
use function WordPress\AI\has_ai_credentials;
use function WordPress\AI\has_connector_authentication;
use function WordPress\AI\has_image_generation_support;
use function WordPress\AI\has_text_to_speech_support;
use function WordPress\AI\has_valid_ai_credentials;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Holds the state of the Get started guide and passes it to Settings > AI.
 *
 * @since 1.6.0
 */
final class Onboarding {

	/**
	 * Option holding the IDs of the chosen use cases and add-ons.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const OPTION_USE_CASES = 'wpai_onboarding_use_cases';

	/**
	 * Option holding the IDs of the tools the guide turned on itself.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const OPTION_GUIDE_FEATURES = 'wpai_onboarding_enabled_features';

	/**
	 * Option recording that the guide's last step was finished or skipped.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const OPTION_COMPLETED = 'wpai_onboarding_completed';

	/**
	 * Option set on activation so the welcome notice shows on the Plugins screen.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const OPTION_WELCOME = 'wpai_onboarding_welcome';

	/**
	 * REST name of the user meta recording that this user hid the guide.
	 *
	 * The value is stored for each site of a network under
	 * {@see Onboarding::get_hidden_meta_key()}.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const META_HIDDEN = 'wpai_onboarding_guide_hidden';

	/**
	 * Slug of the Settings > AI page.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const SETTINGS_PAGE_SLUG = 'ai-wp-admin';

	/**
	 * Wapuu sprites the guide uses, by pose.
	 *
	 * @since 1.6.0
	 *
	 * @var list<string>
	 */
	private const SPRITES = array( // phpcs:ignore SlevomatCodingStandard.Classes.DisallowMultiConstantDefinition -- This is used as an array const.
		'celebrating',
		'experimenting',
		'juggling',
		'napping',
		'navigating',
		'oops',
		'painting',
		'reading',
		'thinking',
		'working',
		'writing',
	);

	/**
	 * The feature registry.
	 *
	 * @since 1.6.0
	 *
	 * @var \WordPress\AI\Features\Registry
	 */
	private Registry $registry;

	/**
	 * The use case definitions.
	 *
	 * @since 1.6.0
	 *
	 * @var \WordPress\AI\Onboarding\Use_Cases
	 */
	private Use_Cases $use_cases;

	/**
	 * Constructor.
	 *
	 * @since 1.6.0
	 *
	 * @param \WordPress\AI\Features\Registry $registry The feature registry.
	 */
	public function __construct( Registry $registry ) {
		$this->registry  = $registry;
		$this->use_cases = new Use_Cases( $registry );
	}

	/**
	 * Registers the guide's settings and admin hooks.
	 *
	 * @since 1.6.0
	 */
	public function init(): void {
		$this->register_settings();

		if ( ! is_admin() ) {
			return;
		}

		// After the settings page adds its own data, so the guide can reuse its provider check.
		add_filter( 'script_module_data_' . self::SETTINGS_PAGE_SLUG, array( $this, 'add_page_data' ), 20 );
		add_action( 'load-settings_page_' . self::SETTINGS_PAGE_SLUG, array( $this, 'clear_welcome_flag' ) );

		( new Guide_Notices( $this ) )->register();
	}

	/**
	 * Flags a newly activated site so the welcome notice shows once.
	 *
	 * @since 1.6.0
	 */
	public static function flag_welcome(): void {
		if ( get_option( self::OPTION_COMPLETED, false ) ) {
			return;
		}

		update_option( self::OPTION_WELCOME, '1', false );
	}

	/**
	 * Clears the welcome flag once an administrator has opened Settings > AI
	 * or dismissed the welcome notice.
	 *
	 * @since 1.6.0
	 */
	public function clear_welcome_flag(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		delete_option( self::OPTION_WELCOME );
	}

	/**
	 * Registers the guide's site settings and user meta.
	 *
	 * @since 1.6.0
	 */
	public function register_settings(): void {
		register_setting(
			Settings_Registration::OPTION_GROUP,
			self::OPTION_USE_CASES,
			array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => array( $this, 'sanitize_use_case_ids' ),
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
						),
					),
				),
			)
		);

		register_setting(
			Settings_Registration::OPTION_GROUP,
			self::OPTION_GUIDE_FEATURES,
			array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => array( $this, 'sanitize_guide_feature_ids' ),
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
						),
					),
				),
			)
		);

		register_setting(
			Settings_Registration::OPTION_GROUP,
			self::OPTION_COMPLETED,
			array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'show_in_rest'      => true,
			)
		);

		register_meta(
			'user',
			self::get_hidden_meta_key(),
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				// Only edit requests carry this preference. User meta shown in
				// the `view` context is listed with every public author.
				'show_in_rest'      => array(
					'name'   => self::META_HIDDEN,
					'schema' => array(
						'type'    => 'boolean',
						'context' => array( 'edit' ),
					),
				),
				'auth_callback'     => static function (): bool {
					return current_user_can( 'manage_options' );
				},
			)
		);
	}

	/**
	 * Keeps only known use case and add-on IDs.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $value The submitted value.
	 * @return list<string> The sanitized IDs.
	 */
	public function sanitize_use_case_ids( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$allowed = $this->use_cases->get_selectable_ids();
		$ids     = array();

		foreach ( $value as $id ) {
			if ( ! is_string( $id ) || ! in_array( $id, $allowed, true ) || in_array( $id, $ids, true ) ) {
				continue;
			}

			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * Keeps only the IDs of tools that a use case or add-on can turn on.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $value The submitted value.
	 * @return list<string> The sanitized tool IDs.
	 */
	public function sanitize_guide_feature_ids( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$allowed = array();

		foreach ( $this->use_cases->get_all() as $use_case ) {
			$allowed = array_merge( $allowed, $use_case['features'], $use_case['addon']['features'] ?? array() );
		}

		$ids = array();

		foreach ( $value as $id ) {
			if ( ! is_string( $id ) || ! in_array( $id, $allowed, true ) || in_array( $id, $ids, true ) ) {
				continue;
			}

			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * Returns the chosen use case and add-on IDs.
	 *
	 * @since 1.6.0
	 *
	 * @return list<string> The chosen IDs.
	 */
	public function get_selected_ids(): array {
		return $this->sanitize_use_case_ids( get_option( self::OPTION_USE_CASES, array() ) );
	}

	/**
	 * Returns the IDs of the tools the guide turned on itself.
	 *
	 * @since 1.6.0
	 *
	 * @return list<string> The tool IDs.
	 */
	public function get_guide_feature_ids(): array {
		return $this->sanitize_guide_feature_ids( get_option( self::OPTION_GUIDE_FEATURES, array() ) );
	}

	/**
	 * Whether the guide's last step was finished or skipped.
	 *
	 * @since 1.6.0
	 *
	 * @return bool True when the guide is complete.
	 */
	public function is_completed(): bool {
		return (bool) get_option( self::OPTION_COMPLETED, false );
	}

	/**
	 * Returns the user meta key that holds the hidden preference for this site.
	 *
	 * @since 1.6.0
	 *
	 * @return string The meta key for the current site.
	 */
	public static function get_hidden_meta_key(): string {
		global $wpdb;

		return $wpdb->get_blog_prefix() . self::META_HIDDEN;
	}

	/**
	 * Whether the current user hid the guide on this site.
	 *
	 * @since 1.6.0
	 *
	 * @return bool True when the guide is hidden for the current user.
	 */
	public function is_hidden_for_current_user(): bool {
		return (bool) get_user_meta( get_current_user_id(), self::get_hidden_meta_key(), true );
	}

	/**
	 * Returns the IDs of the Features and Experiments that are turned on.
	 *
	 * @since 1.6.0
	 *
	 * @return list<string> The IDs of the enabled features.
	 */
	public function get_enabled_feature_ids(): array {
		$ids = array();

		foreach ( $this->registry->get_all_features() as $feature ) {
			if ( ! get_option( 'wpai_feature_' . $feature::get_id() . '_enabled', false ) ) {
				continue;
			}

			$ids[] = $feature::get_id();
		}

		return $ids;
	}

	/**
	 * Counts the Features and Experiments that are turned on.
	 *
	 * @since 1.6.0
	 *
	 * @return int The number of enabled features.
	 */
	public function count_enabled_features(): int {
		return count( $this->get_enabled_feature_ids() );
	}

	/**
	 * Whether the guide is still leading the current user through setup.
	 *
	 * @since 1.6.0
	 *
	 * @return bool True when setup guidance should be shown outside Settings > AI.
	 */
	public function is_setup_pending_for_current_user(): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		if ( $this->is_completed() || $this->is_hidden_for_current_user() ) {
			return false;
		}

		if ( ! empty( $this->get_selected_ids() ) ) {
			return false;
		}

		return 0 === $this->count_enabled_features();
	}

	/**
	 * Returns the name of the connected AI provider, when there is exactly one.
	 *
	 * @since 1.6.0
	 *
	 * @return string The provider name, or an empty string.
	 */
	public function get_connected_provider_name(): string {
		$names = array();

		foreach ( get_ai_connectors() as $connector_id => $connector ) {
			if ( ! has_connector_authentication( (string) $connector_id ) ) {
				continue;
			}

			if ( empty( $connector['name'] ) || ! is_string( $connector['name'] ) ) {
				continue;
			}

			$names[] = $connector['name'];
		}

		return 1 === count( $names ) ? $names[0] : '';
	}

	/**
	 * Returns the URL of a Wapuu sprite.
	 *
	 * @since 1.6.0
	 *
	 * @param string $pose The sprite's pose, such as `navigating`.
	 * @return string The sprite URL, or an empty string for an unknown pose.
	 */
	public static function get_sprite_url( string $pose ): string {
		if ( ! in_array( $pose, self::SPRITES, true ) ) {
			return '';
		}

		return WPAI_PLUGIN_URL . 'assets/images/wapuu/wapuu-' . $pose . '.svg';
	}

	/**
	 * Returns the URL of the Settings > AI page.
	 *
	 * @since 1.6.0
	 *
	 * @return string The settings page URL.
	 */
	public static function get_settings_url(): string {
		return admin_url( 'options-general.php?page=' . self::SETTINGS_PAGE_SLUG );
	}

	/**
	 * Adds the guide's state to the Settings > AI script module data.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $data The script module data.
	 * @return array<string, mixed> The data with an `onboarding` entry.
	 */
	public function add_page_data( $data ): array {
		$data = is_array( $data ) ? $data : array();

		$has_valid_credentials = isset( $data['hasValidCredentials'] ) && is_bool( $data['hasValidCredentials'] )
			? $data['hasValidCredentials']
			: has_valid_ai_credentials();
		$sprites               = array();

		foreach ( self::SPRITES as $pose ) {
			$sprites[ $pose ] = self::get_sprite_url( $pose );
		}

		$use_cases = array();

		foreach ( $this->use_cases->get_all() as $use_case ) {
			$use_case['unsupported'] = $has_valid_credentials
				? $this->get_unsupported_feature_labels( $use_case['features'] )
				: array();
			$use_case['available']   = ! $has_valid_credentials || $this->is_use_case_available( $use_case['features'] );

			// The Workspace has its own access rules, so its link is only for people who can open it.
			if ( null !== $use_case['try'] && Workspace_Page::url() === $use_case['try']['url'] && ! AI_Workspace::user_can_use() ) {
				$use_case['try'] = null;
			}

			$use_cases[] = $use_case;
		}

		$enabled_feature_ids = $this->get_enabled_feature_ids();

		$data['onboarding'] = array(
			'useCases'        => $use_cases,
			'suggested'       => $has_valid_credentials ? $this->get_suggested_use_case_id( $use_cases ) : '',
			'selected'        => $this->get_selected_ids(),
			'guideFeatures'   => $this->get_guide_feature_ids(),
			'completed'       => $this->is_completed(),
			'hidden'          => $this->is_hidden_for_current_user(),
			'enabledCount'    => count( $enabled_feature_ids ),
			'enabledFeatures' => $enabled_feature_ids,
			'providerName'    => has_ai_credentials() ? $this->get_connected_provider_name() : '',
			'sprites'         => $sprites,
		);

		return $data;
	}

	/**
	 * Returns the use case Wapuu suggests as the place to start.
	 *
	 * @since 1.6.0
	 *
	 * @param list<array{id: string, features: list<string>, unsupported: list<string>}> $use_cases The use cases, with their unsupported features.
	 * @return string The use case ID, or an empty string when there is nothing to suggest.
	 */
	private function get_suggested_use_case_id( array $use_cases ): string {
		foreach ( $use_cases as $use_case ) {
			foreach ( $use_case['features'] as $feature_id ) {
				$feature = $this->registry->get_feature( $feature_id );
				if ( null === $feature || 'stable' !== $feature->get_stability() ) {
					continue;
				}

				if ( ! $this->is_feature_supported( $feature_id, $feature->get_capability() ) ) {
					continue;
				}

				return $use_case['id'];
			}
		}

		foreach ( $use_cases as $use_case ) {
			if ( ! empty( $use_case['unsupported'] ) ) {
				continue;
			}

			return $use_case['id'];
		}

		return '';
	}

	/**
	 * Returns the labels of the features the connected providers cannot serve.
	 *
	 * @since 1.6.0
	 *
	 * @param list<string> $feature_ids The feature IDs to check.
	 * @return list<string> Labels of unsupported features.
	 */
	private function get_unsupported_feature_labels( array $feature_ids ): array {
		$labels = array();

		foreach ( $feature_ids as $feature_id ) {
			$feature = $this->registry->get_feature( $feature_id );
			if ( null === $feature || $this->is_feature_supported( $feature_id, $feature->get_capability() ) ) {
				continue;
			}

			$labels[] = $feature->get_label();
		}

		return $labels;
	}

	/**
	 * Checks whether the connected providers can run at least one model-backed feature in a use case.
	 *
	 * Features with `capability === 'none'` (such as MCP Access) do not require an AI model,
	 * so they should not keep a starter pack selectable when none of its AI features can run.
	 *
	 * @since x.x.x
	 *
	 * @param list<string> $feature_ids The feature IDs in the use case.
	 * @return bool True when the use case can be enabled with the connected providers.
	 */
	private function is_use_case_available( array $feature_ids ): bool {
		$has_model_feature = false;

		foreach ( $feature_ids as $feature_id ) {
			$feature = $this->registry->get_feature( $feature_id );
			if ( null === $feature || 'none' === $feature->get_capability() ) {
				continue;
			}

			$has_model_feature = true;

			if ( $this->is_feature_supported( $feature_id, $feature->get_capability() ) ) {
				return true;
			}
		}

		return ! $has_model_feature;
	}

	/**
	 * Whether the connected providers can run a feature.
	 *
	 * @since 1.6.0
	 *
	 * @param string $feature_id The feature ID.
	 * @param string $capability The capability the feature needs, such as `image_generation`.
	 * @return bool True when the feature can run.
	 */
	private function is_feature_supported( string $feature_id, string $capability ): bool {
		if ( ! $this->is_capability_supported( $capability ) ) {
			return false;
		}

		// Workspace requires a model that can call functions.
		if ( AI_Workspace::get_id() === $feature_id ) {
			return Function_Calling_Support::is_available();
		}

		return true;
	}

	/**
	 * Whether the connected providers can serve a capability.
	 *
	 * @since 1.6.0
	 *
	 * @param string $capability The capability a feature needs, such as `image_generation`.
	 * @return bool True when the capability is supported.
	 */
	private function is_capability_supported( string $capability ): bool {
		if ( 'image_generation' === $capability ) {
			return has_image_generation_support();
		}

		if ( 'text_to_speech_conversion' === $capability ) {
			return has_text_to_speech_support();
		}

		return true;
	}
}
