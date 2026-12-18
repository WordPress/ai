<?php
/**
 * Content Translation experiment class.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\Content_Translation;

use WordPress\AI\Abilities\Content_Translation\Content_Translation as Content_Translation_Ability;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Asset_Loader;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Settings\Settings_Registration;

use function WordPress\AI\get_min_content_length;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content Translation experiment.
 *
 * @since 1.3.0
 */
class Content_Translation extends Abstract_Feature {

	/**
	 * Maximum number of custom languages that can be stored.
	 *
	 * @since x.x.x
	 * @var int
	 */
	private const MAX_CUSTOM_LANGUAGES = 50;

	/**
	 * {@inheritDoc}
	 *
	 * @since x.x.x
	 */
	public function register_settings(): void {
		parent::register_settings();

		register_setting(
			Settings_Registration::OPTION_GROUP,
			static::get_field_option_name( 'custom_languages' ),
			array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => array( $this, 'sanitize_custom_languages' ),
				'show_in_rest'      => array(
					'schema' => array(
						'type'     => 'array',
						'maxItems' => self::MAX_CUSTOM_LANGUAGES,
						'items'    => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'code' => array(
									'type'     => 'string',
									'required' => true,
								),
								'name' => array(
									'type'     => 'string',
									'required' => true,
								),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since x.x.x
	 */
	public function get_preloaded_options(): array {
		return array( static::get_field_option_name( 'custom_languages' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since x.x.x
	 */
	public function get_settings_fields(): array {
		return array(
			array(
				'id'      => 'custom_languages',
				'label'   => __( 'Custom languages', 'ai' ),
				'edit'    => 'custom-languages',
				'default' => array(),
				'props'   => array(
					'defaultLanguages' => array_map(
						static fn( $code, $name ) => array(
							'code' => (string) $code,
							'name' => $name,
						),
						array_keys( Languages::get_default_languages() ),
						Languages::get_default_languages()
					),
					'maxLanguages'     => self::MAX_CUSTOM_LANGUAGES,
				),
			),
		);
	}

	/**
	 * Sanitizes custom languages into a de-duplicated list of `{code, name}` entries.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $value The raw option value.
	 * @return list<array{code: string, name: string}> Sanitized custom languages.
	 */
	public function sanitize_custom_languages( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$languages = array();

		foreach ( $value as $language ) {
			if ( ! is_string( $language['code'] ?? null ) || ! is_string( $language['name'] ?? null ) ) {
				continue;
			}

			$code = sanitize_key( $language['code'] );
			$name = sanitize_text_field( $language['name'] );

			if ( '' === $code || '' === $name ) {
				continue;
			}

			$languages[ $code ] = array(
				'code' => $code,
				'name' => $name,
			);

			if ( count( $languages ) >= self::MAX_CUSTOM_LANGUAGES ) {
				break;
			}
		}

		return array_values( $languages );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.3.0
	 */
	public static function get_id(): string {
		return 'content-translation';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.3.0
	 */
	protected function load_metadata(): array {
		return array(
			'label'          => __( 'Content Translation', 'ai' ),
			'description'    => __( 'Translate the text of your blocks into a different language. Requires an AI connector that includes support for text generation models.', 'ai' ),
			'category'       => Experiment_Category::EDITOR,
			'access_control' => true,
			'usage'          => array(
				'trigger'  => 'on_demand',
				'runs'     => __( 'When you click Translate', 'ai' ),
				'sends'    => __( 'Each paragraph and heading block, and optionally the title', 'ai' ),
				'requests' => __( 'One request per block', 'ai' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.3.0
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
		add_action( 'enqueue_block_assets', array( $this, 'enqueue_block_assets' ) );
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
	 * Registers required abilities.
	 *
	 * @since 1.3.0
	 */
	public function register_abilities(): void {
		$this->register_feature_ability(
			sprintf( 'ai/%s', $this->get_id() ),
			array(
				'label'         => $this->get_label(),
				'description'   => $this->get_description(),
				'category'      => WPAI_DEFAULT_ABILITY_CATEGORY,
				'ability_class' => Content_Translation_Ability::class,
			)
		);
	}

	/**
	 * Enqueues and localizes the admin script.
	 *
	 * @since 1.3.0
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		// Enqueue assets only on the post editor screen.
		if ( 'post.php' !== $hook_suffix && 'post-new.php' !== $hook_suffix ) {
			return;
		}

		Asset_Loader::enqueue_script(
			'content_translation',
			'experiments/content-translation',
			array(
				'include_core_abilities' => true,
			)
		);

		Asset_Loader::enqueue_style(
			'content_translation',
			'experiments/content-translation'
		);

		Asset_Loader::localize_script(
			'content_translation',
			'ContentTranslationData',
			array(
				'enabled'          => $this->is_enabled(),
				'languages'        => Languages::get_supported_languages_for_js(),
				'minContentLength' => get_min_content_length(
					'content-translation',
					Content_Translation_Ability::DEFAULT_MIN_CONTENT_LENGTH
				),
			)
		);
	}

	/**
	 * Enqueues the block stylesheet for the editor canvas.
	 *
	 * @since 1.3.0
	 */
	public function enqueue_block_assets(): void {
		Asset_Loader::enqueue_style(
			'content_translation',
			'experiments/content-translation'
		);
	}
}
