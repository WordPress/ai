<?php
/**
 * Internal Links experiment implementation.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\Internal_Links;

use WordPress\AI\Abilities\Internal_Links\Internal_Links as Internal_Links_Ability;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Asset_Loader;
use WordPress\AI\Embeddings\Sync\Embedding_Sync;
use WordPress\AI\Embeddings\Sync\Embedding_Target;
use WordPress\AI\Experiments\Content_Classification\Content_Classification;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Settings\Settings_Registration;

use function WordPress\AI\get_min_content_length;
use function WordPress\AI\register_embedding_consumer;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Internal Links experiment.
 *
 * @since x.x.x
 */
class Internal_Links extends Abstract_Feature {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'internal-links';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'          => __( 'Internal Link Suggestions', 'ai' ),
			'description'    => __( 'Suggests relevant internal links within post content, using existing text as anchor text. All suggestions require editor review before being applied. Requires an AI connector that includes support for text generation and embedding models.', 'ai' ),
			'category'       => Experiment_Category::EDITOR,
			'access_control' => true,
			'usage'          => array(
				'trigger'  => 'on_demand',
				'runs'     => __( 'When you request suggestions or generate embeddings, and when indexed content changes', 'ai' ),
				'sends'    => __( 'Post titles and content for embeddings; current content, candidate titles and URLs, suggestion count, and linked anchors for text generation', 'ai' ),
				'requests' => __( 'Up to two requests per suggestion click, plus background embedding requests', 'ai' ),
				'details'  => __( 'Suggestions require a click; embeddings sync in the background. Save the post to keep accepted links.', 'ai' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );

		$config = self::get_embedding_config();

		// Register on cron and REST requests as well as editor requests.
		if ( '' === $config['provider'] || '' === $config['model'] ) {
			return;
		}

		register_embedding_consumer(
			static::get_id(),
			array(
				'provider' => $config['provider'],
				'model'    => $config['model'],
				'objects'  => array( 'post' => array( 'post', 'page' ) ),
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since x.x.x
	 */
	public function register_ui(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_assets' ), 5 );
	}

	/**
	 * Registers the embedding selection separately from the text-generation override.
	 *
	 * @since x.x.x
	 */
	public function register_settings(): void {
		$model_change_hook = 'update_option_' . static::get_field_option_name( 'embedding' );

		if ( false === has_action( $model_change_hook, array( $this, 'handle_embedding_model_change' ) ) ) {
			add_action( $model_change_hook, array( $this, 'handle_embedding_model_change' ), 10, 2 );
		}

		register_setting(
			Settings_Registration::OPTION_GROUP,
			static::get_field_option_name( 'embedding' ),
			array(
				'type'              => 'object',
				'default'           => array(),
				'sanitize_callback' => array( $this, 'sanitize_embedding_config' ),
				'show_in_rest'      => array(
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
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
	 * Declares embedding controls shown directly below the feature toggle.
	 *
	 * @since x.x.x
	 *
	 * @return array<int, array<string, mixed>> Settings field definitions.
	 */
	public function get_settings_fields(): array {
		return array(
			array(
				'id'       => 'embedding',
				'label'    => __( 'Embedding model', 'ai' ),
				'edit'     => 'embedding-model',
				'advanced' => false,
			),
			array(
				'id'       => 'embedding_sync',
				'label'    => __( 'Embeddings', 'ai' ),
				'edit'     => 'embedding-sync',
				'advanced' => false,
				'props'    => array(
					'consumer'     => static::get_id(),
					'enabledField' => 'wpai_feature_' . static::get_id() . '_enabled',
					'contentType'  => 'posts',
				),
			),
		);
	}

	/**
	 * Sanitizes the provider and model stored by the settings screen.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $value The submitted embedding configuration.
	 * @return array{provider: string, model: string} Sanitized configuration.
	 */
	public function sanitize_embedding_config( $value ): array {
		return self::normalize_embedding_config( $value );
	}

	/**
	 * Normalizes the saved provider and model selection.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $value Embedding configuration.
	 * @return array{provider: string, model: string} Normalized configuration.
	 */
	private static function normalize_embedding_config( $value ): array {
		$value = is_array( $value ) ? $value : array();

		return array(
			'provider' => isset( $value['provider'] ) && is_string( $value['provider'] ) ? trim( sanitize_text_field( $value['provider'] ) ) : '',
			'model'    => isset( $value['model'] ) && is_string( $value['model'] ) ? trim( sanitize_text_field( $value['model'] ) ) : '',
		);
	}

	/**
	 * Returns the saved embedding selection.
	 *
	 * @since x.x.x
	 *
	 * @return array{provider: string, model: string} Embedding configuration.
	 */
	public static function get_embedding_config(): array {
		return self::normalize_embedding_config( get_option( static::get_field_option_name( 'embedding' ), array() ) );
	}

	/**
	 * Checks whether the selected model has any indexed link targets.
	 *
	 * @since x.x.x
	 *
	 * @return array{ready: bool, notice: string} Readiness and an editor notice.
	 */
	public static function get_embedding_readiness(): array {
		$config = self::get_embedding_config();
		$notice = current_user_can( 'manage_options' )
			? __( 'Choose an embedding model in Settings → AI to start suggesting internal links.', 'ai' )
			: __( 'Ask an administrator to set up Internal Link Suggestions in Settings → AI.', 'ai' );

		if ( '' !== $config['provider'] && '' !== $config['model'] ) {
			$coverage = Embedding_Sync::get_coverage( $config['provider'], $config['model'], array( 'post' => array( 'post', 'page' ) ) );

			foreach ( $coverage['post'] ?? array() as $counts ) {
				if ( $counts['indexed'] > 0 ) {
					return array(
						'ready'  => true,
						'notice' => '',
					);
				}
			}

			$notice = Embedding_Sync::is_backfill_running( $config['provider'], $config['model'] )
				? __( 'Suggestions will be available once post embeddings start becoming available.', 'ai' )
				: ( current_user_can( 'manage_options' )
					? __( 'Generate embeddings in Settings → AI to start suggesting internal links.', 'ai' )
					: __( 'Ask an administrator to generate embeddings for Internal Link Suggestions.', 'ai' ) );
		}

		return array(
			'ready'  => false,
			'notice' => $notice,
		);
	}

	/**
	 * Deletes the previous model's vectors unless another experiment still uses it.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $old_value The previous option value.
	 * @param mixed $value     The new option value.
	 */
	public function handle_embedding_model_change( $old_value, $value ): void {
		$old = self::normalize_embedding_config( $old_value );
		$new = self::normalize_embedding_config( $value );

		if ( '' === $old['provider'] || '' === $old['model'] || $old === $new ) {
			return;
		}

		// Disabled experiments keep their saved model but have no active consumer.
		if ( ( new Content_Classification() )->get_embedding_model() === $old ) {
			return;
		}

		$old_key  = Embedding_Target::key_for( $old['provider'], $old['model'] );
		$registry = Embedding_Sync::instance()->get_registry();

		foreach ( $registry->get_consumer_ids() as $consumer_id ) {
			if ( static::get_id() === $consumer_id ) {
				continue;
			}

			$consumer = $registry->get_consumer( $consumer_id );

			if ( null !== $consumer && Embedding_Target::key_for( $consumer['provider'], $consumer['model'] ) === $old_key ) {
				return;
			}
		}

		Embedding_Sync::prune_target( $old['provider'], $old['model'] );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_preloaded_options(): array {
		return array( static::get_field_option_name( 'embedding' ) );
	}

	/**
	 * Registers the internal links ability.
	 *
	 * @since x.x.x
	 */
	public function register_abilities(): void {
		$this->register_feature_ability(
			'ai/' . $this->get_id(),
			array(
				'label'         => $this->get_label(),
				'description'   => $this->get_description(),
				'category'      => WPAI_DEFAULT_ABILITY_CATEGORY,
				'ability_class' => Internal_Links_Ability::class,
			)
		);
	}

	/**
	 * Enqueues and localises the block editor script.
	 *
	 * @since x.x.x
	 */
	public function enqueue_assets(): void {
		$readiness = self::get_embedding_readiness();

		Asset_Loader::enqueue_script( 'internal_links', 'experiments/internal-links', array( 'include_core_abilities' => true ) );
		Asset_Loader::enqueue_style( 'internal_links', 'experiments/internal-links' );
		Asset_Loader::localize_script(
			'internal_links',
			'InternalLinksData',
			array(
				'enabled'          => $this->is_enabled(),
				'embeddingsReady'  => $readiness['ready'],
				'embeddingsNotice' => $readiness['notice'],
				'minContentLength' => get_min_content_length( 'internal-links', 75 ),
				'maxSuggestions'   => $this->get_max_suggestions(),
			)
		);
	}

	/**
	 * Returns the configured maximum number of link suggestions.
	 *
	 * Defaults to 5 and can be overridden via the `wpai_internal_links_max_suggestions` filter.
	 *
	 * @since x.x.x
	 *
	 * @return int Maximum number of suggestions (clamped to 1–10).
	 */
	private function get_max_suggestions(): int {
		/**
		 * Filters the maximum number of internal link suggestions returned per request.
		 *
		 * @since x.x.x
		 *
		 * @param int $max Maximum suggestions (default 5, clamped to 1–10).
		 */
		$max = (int) apply_filters( 'wpai_internal_links_max_suggestions', 5 );

		return max( 1, min( 10, $max ) );
	}
}
