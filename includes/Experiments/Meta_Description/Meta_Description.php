<?php
/**
 * Meta description experiment implementation.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\Meta_Description;

use WP_Error;
use WP_Post;
use WordPress\AI\Abilities\Meta_Description\Meta_Description as Meta_Description_Ability;
use WordPress\AI\Abilities\Meta_Description\SEO_Integration;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Asset_Loader;
use WordPress\AI\Experiments\Experiment_Category;

use function WordPress\AI\get_min_content_length;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meta description experiment.
 *
 * Provides AI-generated meta description suggestions in the post editor with
 * automatic SEO plugin integration for storing descriptions in the correct meta field.
 *
 * @since 0.7.0
 */
class Meta_Description extends Abstract_Feature {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'meta-description';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'          => __( 'Meta Description Generation', 'ai' ),
			'description'    => __( 'Generates meta description suggestions and integrates those with various SEO plugins. Requires an AI connector that includes support for text generation models.', 'ai' ),
			'category'       => Experiment_Category::EDITOR,
			'access_control' => true,
			'usage'          => array(
				'trigger'  => 'on_demand',
				'runs'     => __( 'When you click Generate Meta Description', 'ai' ),
				'sends'    => __( 'Post content, title, slug, author name, excerpt, content type, and assigned categories and tags', 'ai' ),
				'requests' => __( 'One request per click', 'ai' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 0.7.0
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );

		$this->maybe_output_meta_description();
		$this->register_post_meta();

		// To register top level rest field when custom-fields support is not added on post type.
		add_action( 'rest_api_init', array( $this, 'register_description_field' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function register_ui(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Registers the meta description ability.
	 *
	 * @since 0.7.0
	 */
	public function register_abilities(): void {
		$this->register_feature_ability(
			'ai/' . $this->get_id(),
			array(
				'label'         => $this->get_label(),
				'description'   => $this->get_description(),
				'category'      => WPAI_DEFAULT_ABILITY_CATEGORY,
				'ability_class' => Meta_Description_Ability::class,
			),
		);
	}

	/**
	 * Registers the fallback post meta key for REST API access.
	 *
	 * This ensures the meta key is accessible through the WordPress data layer
	 * when no SEO plugin is active to manage it.
	 *
	 * @since 0.7.0
	 */
	public function register_post_meta(): void {
		$meta_key   = SEO_Integration::get_meta_key();
		$seo_plugin = SEO_Integration::detect_active_plugin();

		// Only register the fallback meta key. SEO plugins register their own.
		if ( null !== $seo_plugin ) {
			return;
		}

		$post_types = get_post_types( array( 'show_in_rest' => true ), 'names' );

		foreach ( $post_types as $post_type ) {
			if ( 'attachment' === $post_type ) {
				continue;
			}

			register_post_meta(
				$post_type,
				$meta_key,
				array(
					'show_in_rest'  => array(
						'schema' => array(
							'context' => array( 'edit' ),
						),
					),
					'single'        => true,
					'type'          => 'string',
					'auth_callback' => static function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', $post_id );
					},
				)
			);
		}
	}

	/**
	 * Registers the fallback meta key as a REST field on post types without `custom-fields` support.
	 *
	 * Core only reads and saves `meta` over REST for post types that support it.
	 *
	 * @since x.x.x
	 */
	public function register_description_field(): void {
		// SEO plugins store the description in their own fields.
		if ( null !== SEO_Integration::detect_active_plugin() ) {
			return;
		}

		$meta_key = SEO_Integration::get_meta_key();

		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $post_type ) {
			if ( 'attachment' === $post_type || post_type_supports( $post_type, 'custom-fields' ) ) {
				continue;
			}

			register_rest_field(
				$post_type,
				$meta_key,
				array(
					'get_callback'    => static function ( array $post ) use ( $meta_key ): string {
						return (string) get_post_meta( $post['id'], $meta_key, true );
					},
					'update_callback' => static function ( string $value, WP_Post $post ) use ( $meta_key ) {
						// Core checks this for `meta` too, so the meta's auth callback still applies.
						if ( ! current_user_can( 'edit_post_meta', $post->ID, $meta_key ) ) {
							return new WP_Error(
								'rest_cannot_update',
								__( 'Sorry, you are not allowed to edit this setting.', 'ai' ),
								array( 'status' => rest_authorization_required_code() )
							);
						}

						// update_post_meta() unslashes the value, so slash it first, as core does for `meta`.
						return update_post_meta( $post->ID, $meta_key, wp_slash( $value ) );
					},
					'schema'          => array(
						'type'    => 'string',
						'context' => array( 'edit' ),
					),
				)
			);
		}
	}

	/**
	 * Enqueues and localizes the admin script.
	 *
	 * @since 0.7.0
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'post.php' !== $hook_suffix && 'post-new.php' !== $hook_suffix ) {
			return;
		}

		$screen = get_current_screen();

		if (
			! $screen ||
			! in_array( $screen->post_type, get_post_types( array( 'show_in_rest' => true ), 'names' ), true ) ||
			'attachment' === $screen->post_type
		) {
			return;
		}

		$seo_plugin = SEO_Integration::detect_active_plugin();

		Asset_Loader::enqueue_script( 'meta_description', 'experiments/meta-description', array( 'include_core_abilities' => true ) );
		Asset_Loader::enqueue_style( 'meta_description', 'experiments/meta-description' );
		Asset_Loader::localize_script(
			'meta_description',
			'MetaDescriptionData',
			array(
				'enabled'          => $this->is_enabled(),
				'metaKey'          => SEO_Integration::get_meta_key( $seo_plugin ),
				'seoPlugin'        => $seo_plugin,
				'minContentLength' => get_min_content_length( 'meta-description', 250 ),
			)
		);
	}

	/**
	 * Determines if the meta description should be rendered by the experiment.
	 *
	 * @since 0.7.0
	 */
	protected function maybe_output_meta_description(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		$seo_plugin = SEO_Integration::detect_active_plugin();

		// Let the SEO plugin handle the output if found.
		if ( ! empty( $seo_plugin ) ) {
			return;
		}

		add_action( 'wp_head', array( $this, 'output_meta_description' ), 1 );
	}

	/**
	 * Injects the meta description into the head if it exists.
	 *
	 * @since 0.7.0
	 */
	public function output_meta_description(): void {
		if ( ! is_singular() || post_password_required() ) {
			return;
		}

		$meta_description = get_post_meta( (int) get_the_ID(), SEO_Integration::get_meta_key(), true );

		/**
		 * Filter the meta description output.
		 * An empty string will prevent output.
		 *
		 * @since 0.7.0
		 *
		 * @param string $meta_description The meta description.
		 * @return string The filtered meta description.
		 */
		$meta_description = apply_filters( 'wpai_meta_description', $meta_description );

		if ( empty( $meta_description ) ) {
			return;
		}

		echo '<meta name="description" content="' . esc_attr( $meta_description ) . '" />';
	}
}
