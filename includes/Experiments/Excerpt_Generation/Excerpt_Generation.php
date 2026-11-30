<?php
/**
 * Excerpt generation experiment implementation.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\Excerpt_Generation;

use WordPress\AI\Abilities\Excerpt_Generation\Excerpt_Generation as Excerpt_Generation_Ability;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Asset_Loader;
use WordPress\AI\Experiments\Experiment_Category;

use function WordPress\AI\get_min_content_length;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Excerpt generation experiment.
 *
 * @since 0.2.0
 */
class Excerpt_Generation extends Abstract_Feature {

	/**
	 * The id of the script module used in WordPress 7.2+.
	 *
	 * @since x.x.x
	 */
	private const EXCERPT_FIELD_MODULE = '@ai/excerpt-field';

	/**
	 * The post types whose view configuration the experiment filters.
	 *
	 * @since x.x.x
	 *
	 * @var array<string, true>
	 */
	private array $filtered_view_configs = array();

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'excerpt-generation';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'          => __( 'Excerpt Generation', 'ai' ),
			'description'    => __( 'Generates excerpt suggestions from content. Requires an AI connector that includes support for text generation models.', 'ai' ),
			'category'       => Experiment_Category::EDITOR,
			'access_control' => true,
			'usage'          => array(
				'trigger'  => 'on_demand',
				'runs'     => __( 'When you click Generate excerpt', 'ai' ),
				'sends'    => __( 'Post content, title, slug, author name, excerpt, content type, and assigned categories and tags', 'ai' ),
				'requests' => __( 'One request per click', 'ai' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since x.x.x
	 */
	public function register_ui(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_entity_fields_api_init', array( $this, 'update_excerpt_field' ) );

		if ( ! $this->uses_entity_fields_api() ) {
			return;
		}

		// The view configuration can be read without the entity fields, so
		// its filters cannot wait for `wp_entity_fields_api_init`.
		foreach ( get_post_types( array(), 'names' ) as $post_type ) {
			if ( ! $this->supports_excerpt_generation( $post_type ) ) {
				continue;
			}

			$this->filter_view_config( $post_type );
		}
	}

	/**
	 * Registers any needed abilities.
	 *
	 * @since 0.2.0
	 */
	public function register_abilities(): void {
		$this->register_feature_ability(
			'ai/' . $this->get_id(),
			array(
				'label'         => $this->get_label(),
				'description'   => $this->get_description(),
				'category'      => WPAI_DEFAULT_ABILITY_CATEGORY,
				'ability_class' => Excerpt_Generation_Ability::class,
			),
		);
	}

	/**
	 * Whether the editor renders the excerpt with the Entity Fields API.
	 *
	 * @since x.x.x
	 */
	private function uses_entity_fields_api(): bool {
		return function_exists( 'wp_update_entity_fields' );
	}

	/**
	 * Whether the experiment generates excerpts for a post type.
	 *
	 * @since x.x.x
	 *
	 * @param string $post_type The post type.
	 */
	private function supports_excerpt_generation( string $post_type ): bool {
		return post_type_supports( $post_type, 'excerpt' ) && 'attachment' !== $post_type;
	}

	/**
	 * Hands the JavaScript parts of the excerpt field to the script module.
	 *
	 * @since x.x.x
	 */
	public function update_excerpt_field(): void {
		foreach ( get_post_types( array(), 'names' ) as $post_type ) {
			if ( ! $this->supports_excerpt_generation( $post_type ) ) {
				continue;
			}

			// Core registers no excerpt field for some post types supporting
			// excerpts (templates), and only registered fields can be updated.
			$fields = wp_get_registered_entity_fields( 'postType', $post_type );
			if ( ! in_array( 'excerpt', array_column( $fields, 'id' ), true ) ) {
				continue;
			}

			wp_update_entity_fields(
				'ai',
				'postType',
				$post_type,
				array( array( 'id' => 'excerpt' ) ),
				self::EXCERPT_FIELD_MODULE
			);
			// Covers the post types registered after register_ui() ran.
			$this->filter_view_config( $post_type );
		}
	}

	/**
	 * Filters the view configuration of a post type, once.
	 *
	 * @since x.x.x
	 *
	 * @param string $post_type The post type.
	 */
	private function filter_view_config( string $post_type ): void {
		if ( isset( $this->filtered_view_configs[ $post_type ] ) ) {
			return;
		}

		$this->filtered_view_configs[ $post_type ] = true;

		add_filter(
			"get_entity_view_config_posttype_{$post_type}",
			function ( $data ) use ( $post_type ) {
				return $this->keep_excerpt_summary_when_empty( $data, $post_type );
			}
		);
	}

	/**
	 * Keeps the excerpt field's own summary in charge of empty excerpts.
	 *
	 * The panel layout shows the field's placeholder instead of its summary
	 * when the value is empty, which would hide the generate button, see
	 * https://github.com/WordPress/gutenberg/pull/85842.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_View_Config_Data $data      The view configuration of the post type.
	 * @param string               $post_type The post type.
	 * @return \WP_View_Config_Data The view configuration.
	 */
	public function keep_excerpt_summary_when_empty( $data, string $post_type ) {
		// Only where update_excerpt_field() hands the field to the script module.
		$fields = wp_get_registered_entity_fields( 'postType', $post_type );
		if ( ! in_array( 'excerpt', array_column( $fields, 'id' ), true ) ) {
			return $data;
		}

		$data->merge(
			array(
				'form' => array(
					'fields' => array(
						array(
							'id'     => 'excerpt',
							'layout' => array( 'showPlaceholderIfEmpty' => false ),
						),
					),
				),
			),
			1
		);

		return $data;
	}

	/**
	 * Enqueues and localizes the admin script.
	 *
	 * @since 0.2.0
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		// Load asset in new post and edit post screens only.
		if ( 'post.php' !== $hook_suffix && 'post-new.php' !== $hook_suffix ) {
			return;
		}

		$screen = get_current_screen();

		// Load the assets only if the post type supports excerpts and is not an attachment.
		if ( ! $screen || ! $this->supports_excerpt_generation( $screen->post_type ) ) {
			return;
		}

		$entity_fields_api = $this->uses_entity_fields_api();

		Asset_Loader::enqueue_script( 'excerpt_generation', 'experiments/excerpt-generation', array( 'include_core_abilities' => true ) );
		if ( $entity_fields_api ) {
			// Styles the excerpt field's summary rendered by the script module.
			Asset_Loader::enqueue_style( 'excerpt_generation', 'experiments/excerpt-generation' );

			// Ensure the module's strings can be translated.
			wp_enqueue_script_module( self::EXCERPT_FIELD_MODULE );
			wp_set_script_module_translations( self::EXCERPT_FIELD_MODULE, 'ai' );
		}
		Asset_Loader::localize_script(
			'excerpt_generation',
			'ExcerptGenerationData',
			array(
				'enabled'          => $this->is_enabled(),
				'minContentLength' => get_min_content_length( 'excerpt-generation', 250 ),
				'entityFieldsApi'  => $entity_fields_api,
			)
		);
	}
}
