<?php
/**
 * Abstract Feature base class.
 *
 * @package WordPress\AI\Abstracts
 */

declare( strict_types=1 );

namespace WordPress\AI\Abstracts;

use InvalidArgumentException;
use WP_Ability;
use WordPress\AI\Access_Control\Feature_Access;
use WordPress\AI\Contracts\Feature;
use WordPress\AI\Features\Feature_Category;

/**
 * Base implementation for features.
 *
 * Provides common functionality for all features including enable/disable state.
 *
 * @since 0.6.0
 */
abstract class Abstract_Feature implements Feature {
	/**
	 * Feature identifier.
	 *
	 * @since 0.6.0
	 * @var non-empty-string
	 */
	protected string $id;

	/**
	 * Feature label.
	 *
	 * @since 0.6.0
	 * @var non-empty-string
	 */
	protected string $label;

	/**
	 * Feature description.
	 *
	 * @since 0.6.0
	 * @var non-empty-string
	 */
	protected string $description;

	/**
	 * Feature category.
	 *
	 * @since 0.6.0
	 * @var non-empty-string
	 */
	protected string $category;

	/**
	 * Cache for this feature's enabled status.
	 *
	 * @since 0.6.0
	 * @var bool|null
	 */
	private ?bool $enabled_cache = null;

	/**
	 * The feature stability level.
	 * @var 'deprecated'|'experimental'|'stable'
	 */
	private string $stability;

	/**
	 * The image URL for feature showcase display.
	 *
	 * @since 0.8.0
	 * @var string
	 */
	protected string $image;

	/**
	 * The AI capability type required by this feature.
	 *
	 * @since 0.9.0
	 * @var string
	 */
	protected string $capability;

	/**
	 * Summary of when the feature runs, what it sends, and how many requests it makes.
	 *
	 * @since 1.5.0
	 * @var array{trigger: 'automatic'|'on_demand'|'none', runs: string, sends: string, requests: string, details: string}|array{}
	 */
	private array $usage;

	/**
	 * Whether per-feature access control applies to this feature.
	 *
	 * @since 1.6.0
	 * @var bool
	 */
	private bool $access_control;

	/**
	 * Whether the feature also makes text generation requests that need their own model setting.
	 *
	 * @since x.x.x
	 * @var bool
	 */
	private bool $text_model_setting;

	/**
	 * Constructor.
	 *
	 * Loads feature metadata and initializes properties.
	 *
	 * @since 0.6.0
	 *
	 * @throws \InvalidArgumentException If feature metadata is invalid.
	 */
	final public function __construct() {
		$this->id = static::get_id();
		if ( empty( $this->id ) ) {
			throw new InvalidArgumentException(
				esc_html__( 'Invalid Feature id returned by ::get_id().', 'ai' )
			);
		}

		$metadata = $this->load_metadata();
		if ( empty( $metadata['label'] ) ) {
			throw new InvalidArgumentException(
				esc_html__( 'Feature label is required in load_metadata().', 'ai' )
			);
		}

		if ( empty( $metadata['description'] ) ) {
			throw new InvalidArgumentException(
				esc_html__( 'Feature description is required in load_metadata().', 'ai' )
			);
		}

		if ( empty( $metadata['category'] ) ) {
			$metadata['category'] = Feature_Category::OTHER;
		}

		$this->label       = $metadata['label'];
		$this->description = $metadata['description'];
		$this->category    = $metadata['category'];
		$this->stability   = $metadata['stability'] ?? 'experimental';
		$this->image       = $metadata['image'] ?? '';
		$this->capability  = $metadata['capability'] ?? 'text_generation';
		$this->usage       = self::normalize_usage( $metadata['usage'] ?? array() );

		$this->access_control     = (bool) ( $metadata['access_control'] ?? false );
		$this->text_model_setting = (bool) ( $metadata['text_model_setting'] ?? false );
	}

	/**
	 * Normalizes usage metadata.
	 *
	 * @since 1.5.0
	 *
	 * @param mixed $usage Raw usage metadata.
	 * @return array{trigger: 'automatic'|'on_demand'|'none', runs: string, sends: string, requests: string, details: string}|array{} Normalized usage metadata, or an empty array if none was provided.
	 */
	private static function normalize_usage( $usage ): array {
		if ( ! is_array( $usage ) || empty( $usage ) ) {
			return array();
		}

		$trigger = $usage['trigger'] ?? 'on_demand';
		if ( ! in_array( $trigger, array( 'automatic', 'on_demand', 'none' ), true ) ) {
			$trigger = 'on_demand';
		}

		return array(
			'trigger'  => $trigger,
			'runs'     => is_string( $usage['runs'] ?? null ) ? $usage['runs'] : '',
			'sends'    => is_string( $usage['sends'] ?? null ) ? $usage['sends'] : '',
			'requests' => is_string( $usage['requests'] ?? null ) ? $usage['requests'] : '',
			'details'  => is_string( $usage['details'] ?? null ) ? $usage['details'] : '',
		);
	}

	/**
	 * Loads feature metadata.
	 *
	 * Must return an array with keys: label, description.
	 * Optionally includes: category, stability, image, capability, usage, access_control,
	 * text_model_setting.
	 *
	 * The `usage` key summarizes, in short user-facing phrases, when the
	 * feature runs, what it sends to the AI provider, and how many requests
	 * it makes. Set `trigger` to `automatic` when the feature can run
	 * without a user action once enabled, `on_demand` when it only runs
	 * when a user asks, or `none` when it never calls an AI provider.
	 * Features that make no AI requests can set `details` instead of
	 * `requests` to describe what they store or change.
	 *
	 * The `access_control` key opts the feature in to per-feature role/user
	 * access control. It is opt-in and defaults to false. A feature should
	 * opt in only once it registers its abilities with
	 * register_feature_ability() and its UI hooks in register_ui().
	 *
	 * The `text_model_setting` key is for features whose `capability` isn't
	 * text generation but that also make text generation requests (for
	 * example, writing an image prompt before generating the image). It adds
	 * a separate developer-mode provider/model setting for those text
	 * requests, stored in `wpai_feature_{id}_field_developer_text`.
	 *
	 * @since 0.6.0
	 * @since 1.5.0 Added the `usage` key.
	 * @since 1.6.0 Added the `access_control` key.
	 * @since x.x.x Added the `text_model_setting` key.
	 *
	 * @return array{
	 *  label: string,
	 *  description: string,
	 *  category?: string,
	 *  stability?: 'deprecated'|'experimental'|'stable',
	 *  image?: string,
	 *  capability?: string,
	 *  access_control?: bool,
	 *  text_model_setting?: bool,
	 *  usage?: array{
	 *    trigger?: 'automatic'|'on_demand'|'none',
	 *    runs?: string,
	 *    sends?: string,
	 *    requests?: string,
	 *    details?: string,
	 *  },
	 * } Feature metadata.
	 */
	abstract protected function load_metadata(): array;

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return $this->label;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description(): string {
		return $this->description;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return $this->category;
	}

	/**
	 * Checks if features are globally enabled.
	 *
	 * The global toggle has been removed; features are controlled solely by
	 * their individual toggles, so this always returns true.
	 *
	 * @since 1.0.1
	 * @deprecated 1.4.0 Use is_enabled() or is_individually_enabled() instead.
	 *
	 * @return bool Always true.
	 */
	final public function is_globally_enabled(): bool {
		_deprecated_function( __METHOD__, '1.4.0', self::class . '::is_enabled()' );

		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	final public function is_individually_enabled(): bool {
		$feature_enabled = (bool) get_option( "wpai_feature_{$this->id}_enabled", false );

		/**
		 * Filters the enabled status for a specific feature.
		 *
		 * The dynamic portion of the hook name, `$this->id`, refers to the feature ID.
		 *
		 * @since 0.6.0
		 *
		 * @param bool $feature_enabled Whether the feature is enabled.
		 */
		return (bool) apply_filters( "wpai_feature_{$this->id}_enabled", $feature_enabled );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Features are enabled by their individual toggle. Results are
	 * cached per instance to avoid redundant option lookups and
	 * filter calls.
	 */
	final public function is_enabled(): bool {
		// Return cached result if available.
		if ( null !== $this->enabled_cache ) {
			return $this->enabled_cache;
		}

		// Cache the result.
		$this->enabled_cache = $this->is_individually_enabled();

		return $this->enabled_cache;
	}

	/**
	 * {@inheritDoc}
	 */
	final public function get_stability(): string {
		return $this->stability;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_image(): string {
		return $this->image;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_capability(): string {
		return $this->capability;
	}

	/**
	 * Gets the condition under which the developer-mode model picker is disabled.
	 *
	 * @since 1.6.0
	 *
	 * @return array{field: string, equals: string, note: string}|null The lock, or null when the picker is never disabled.
	 */
	public function get_developer_settings_lock(): ?array {
		return null;
	}

	/**
	 * Gets a summary of when the feature runs, what it sends, and how many requests it makes.
	 *
	 * @since 1.5.0
	 *
	 * @return array{trigger: 'automatic'|'on_demand'|'none', runs: string, sends: string, requests: string, details: string}|array{} Usage metadata, or an empty array if the feature doesn't provide any.
	 */
	public function get_usage(): array {
		return $this->usage;
	}

	/**
	 * Registers feature-specific settings.
	 *
	 * Override this method in child classes to register custom settings options
	 * using WordPress Settings API (register_setting).
	 *
	 * @since 0.6.0
	 *
	 * @return void
	 */
	public function register_settings(): void {
		// Default implementation does nothing.
		// Child classes can override to register custom settings.
	}

	/**
	 * Gets the names of options the feature reads on every request.
	 *
	 * Override this method in child classes so these options are loaded
	 * together with the feature toggles, in one query.
	 *
	 * @since 1.5.0
	 *
	 * @return list<string> Option names.
	 */
	public function get_preloaded_options(): array {
		return array();
	}

	/**
	 * Gets the field definitions for feature-specific settings.
	 *
	 * Override this method in child classes to declare custom settings fields
	 * that will be rendered as a DataForm on the settings page. Each field
	 * should use the short option name (e.g. 'strategy'), not the full
	 * namespaced option name.
	 *
	 * @since 0.7.0
	 * @since 1.6.0 Added the `edit`, `visibleWhen`, `disabledWhen` and `props` keys; `type` is optional with `edit`.
	 *
	 * @return array<int, array{
	 *   id: string,
	 *   label: string,
	 *   type?: string,
	 *   description?: string,
	 *   default?: mixed,
	 *   elements?: list<array{value: string, label: string}>,
	 *   isValid?: array{min?: int, max?: int},
	 *   edit?: string,
	 *   visibleWhen?: array{field: string, equals: string},
	 *   disabledWhen?: array{field: string, equals: string, note?: string},
	 *   props?: array<string, mixed>,
	 * }> Array of field definitions matching the DataForm Field shape.
	 */
	public function get_settings_fields(): array {
		return array();
	}

	/**
	 * Gets field definitions with fully resolved option names.
	 *
	 * Transforms the short field IDs from get_settings_fields() into
	 * full WordPress option names suitable for the REST API and frontend,
	 * including the fields named by `visibleWhen` and `disabledWhen`.
	 *
	 * @since 0.7.0
	 * @since 1.6.0 Resolves the `visibleWhen` and `disabledWhen` field IDs.
	 *
	 * @return array<int, array{
	 *   id: string,
	 *   label: string,
	 *   type?: string,
	 *   description?: string,
	 *   default?: mixed,
	 *   elements?: list<array{value: string, label: string}>,
	 *   isValid?: array{min?: int, max?: int},
	 *   edit?: string,
	 *   visibleWhen?: array{field: string, equals: string},
	 *   disabledWhen?: array{field: string, equals: string, note?: string},
	 *   props?: array<string, mixed>,
	 * }> Array of field definitions with full option names.
	 */
	public function get_settings_fields_metadata(): array {
		$fields = $this->get_settings_fields();
		foreach ( $fields as &$field ) {
			$field['id'] = static::get_field_option_name( $field['id'] );

			if ( isset( $field['visibleWhen']['field'] ) ) {
				$field['visibleWhen']['field'] = static::get_field_option_name( $field['visibleWhen']['field'] );
			}

			if ( ! isset( $field['disabledWhen']['field'] ) ) {
				continue;
			}

			$field['disabledWhen']['field'] = static::get_field_option_name( $field['disabledWhen']['field'] );
		}
		unset( $field );
		return $fields;
	}

	/**
	 * Gets the option name for a custom feature setting field.
	 *
	 * Generates a properly namespaced option name for feature-specific settings.
	 * Use this when registering and storing custom settings fields to ensure
	 * consistent naming across the plugin.
	 *
	 * @since 0.6.0
	 *
	 * @param string $option_name The base option name (e.g., 'api_key', 'temperature').
	 * @return string The fully namespaced option name.
	 */
	final public static function get_field_option_name( string $option_name ): string {
		return 'wpai_feature_' . static::get_id() . '_field_' . $option_name;
	}

	/**
	 * Checks whether per-feature access control applies to this feature.
	 *
	 * @since 1.6.0
	 *
	 * @return bool True if admins can restrict this feature to roles and users.
	 */
	public function supports_access_control(): bool {
		return $this->access_control;
	}

	/**
	 * Checks whether the feature has a separate developer-mode setting for its text model.
	 *
	 * @since x.x.x
	 *
	 * @return bool True if the feature's text generation requests can use their own provider/model.
	 */
	public function has_text_model_setting(): bool {
		return $this->text_model_setting;
	}

	/**
	 * Registers user-facing hooks: asset enqueues, list table columns, row and
	 * bulk actions, admin menu items.
	 *
	 * @since 1.6.0
	 */
	public function register_ui(): void {
		// No-op by default.
	}

	/**
	 * Registers an ability owned by this feature.
	 *
	 * @since 1.6.0
	 *
	 * @param lowercase-string&non-falsy-string $name The ability name, with namespace.
	 * @param array<string, mixed>              $args The ability registration args.
	 * @return \WP_Ability|null The registered ability, or null on failure.
	 */
	protected function register_feature_ability( string $name, array $args ): ?WP_Ability {
		if ( $this->supports_access_control() ) {
			$meta = isset( $args['meta'] ) && is_array( $args['meta'] ) ? $args['meta'] : array();

			$meta[ Feature_Access::ABILITY_META_KEY ] = static::get_id();
			$args['meta']                             = $meta;
			$args                                     = self::with_permission_result_filter( $name, $args );
		}

		return wp_register_ability( $name, $args );
	}

	/**
	 * Back-fills the core `wp_ability_permission_result` filter for an ability registered from args.
	 *
	 * Abstract_Ability does this for its own subclasses; an ability registered from a plain
	 * permission callback would otherwise skip feature access on WordPress before 7.1.
	 *
	 * @since 1.6.0
	 *
	 * @param string               $name The ability name.
	 * @param array<string, mixed> $args The ability registration args.
	 * @return array<string, mixed> The args, with the callback wrapped when needed.
	 */
	private static function with_permission_result_filter( string $name, array $args ): array {
		if ( version_compare( get_bloginfo( 'version' ), '7.1-alpha', '>=' ) ) {
			return $args;
		}

		$class = $args['ability_class'] ?? null;

		if ( is_string( $class ) && is_a( $class, Abstract_Ability::class, true ) ) {
			return $args;
		}

		$callback = $args['permission_callback'] ?? null;

		if ( ! is_callable( $callback ) ) {
			return $args;
		}

		$args['permission_callback'] = static function ( ...$params ) use ( $name, $callback ) {
			$result = call_user_func_array( $callback, array_values( $params ) );

			/** This filter is documented in wp-includes/abilities-api/class-wp-ability.php */
			$filtered = apply_filters( 'wp_ability_permission_result', $result, $name, $params[0] ?? null, wp_get_ability( $name ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Back-fills the core hook on WordPress < 7.1.

			return is_bool( $filtered ) || is_wp_error( $filtered ) ? $filtered : false;
		};

		return $args;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Must be implemented by child classes to set up hooks and functionality.
	 */
	abstract public function register(): void;
}
