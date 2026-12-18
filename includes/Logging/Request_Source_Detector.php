<?php
/**
 * Detects the plugin, theme, or core code behind an AI request.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

use WordPress\AI\Connector_Approval\Caller_Identifier;

defined( 'ABSPATH' ) || exit;

/**
 * Attributes AI requests to the plugin, mu-plugin, theme, or core file that made them.
 *
 * @since x.x.x
 */
class Request_Source_Detector {

	/**
	 * Classifies files as plugins, mu-plugins or themes.
	 *
	 * @var \WordPress\AI\Connector_Approval\Caller_Identifier
	 */
	private Caller_Identifier $identifier;

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Connector_Approval\Caller_Identifier|null $identifier Optional file classifier.
	 */
	public function __construct( ?Caller_Identifier $identifier = null ) {
		$this->identifier = $identifier ?? new Caller_Identifier();
	}

	/**
	 * Detects which plugin, theme, or core file initiated the current call.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $skip_hook_dispatch Whether to skip the WordPress hook dispatch files, for callers running inside an action.
	 * @return array<string, string>|null Source metadata.
	 */
	public function detect( bool $skip_hook_dispatch = false ): ?array {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Required to attribute the originating plugin/theme/core source for a request.

		foreach ( $frames as $frame ) {
			if ( empty( $frame['file'] ) || ! is_string( $frame['file'] ) ) {
				continue;
			}

			$file = wp_normalize_path( $frame['file'] );

			if ( $this->is_infrastructure_file( $file ) ) {
				continue;
			}

			if ( $skip_hook_dispatch && $this->is_hook_dispatch_file( $file ) ) {
				continue;
			}

			$source = $this->match_request_source( $file );

			if ( null !== $source ) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * Checks whether a file is part of the WordPress hook dispatch.
	 *
	 * @since x.x.x
	 *
	 * @param string $file Normalized absolute file path.
	 * @return bool True for the files that run action and filter callbacks.
	 */
	private function is_hook_dispatch_file( string $file ): bool {
		$includes_dir = trailingslashit( wp_normalize_path( ABSPATH . 'wp-includes' ) );

		return in_array( $file, array( $includes_dir . 'class-wp-hook.php', $includes_dir . 'plugin.php' ), true );
	}

	/**
	 * Determine if a file is part of the infrastructure or the actual request originator.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file Normalized absolute file path.
	 * @return bool
	 */
	private function is_infrastructure_file( string $file ): bool {
		$logging_dir = wp_normalize_path( __DIR__ ) . '/';

		if ( 0 === strpos( $file, $logging_dir ) || false !== strpos( $file, '/vendor/' ) ) {
			return true;
		}

		foreach ( $this->get_infrastructure_dirs() as $dir ) {
			if ( 0 === strpos( $file, $dir ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Directory prefixes treated as infrastructure for source attribution.
	 *
	 * @since 1.0.0
	 *
	 * @return list<string>
	 */
	private function get_infrastructure_dirs(): array {
		// Core AI client wrapper and bundled SDK.
		$dirs = array(
			wp_normalize_path( ABSPATH . 'wp-includes/php-ai-client' ) . '/',
			wp_normalize_path( ABSPATH . 'wp-includes/ai-client' ) . '/',
		);

		$plugins_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );

		foreach ( wp_get_connectors() as $connector_data ) {
			if ( 'ai_provider' !== ( $connector_data['type'] ?? '' ) ) {
				continue;
			}

			$slug = $this->resolve_connector_plugin_slug( $connector_data );
			if ( '' === $slug ) {
				continue;
			}

			$dirs[] = $plugins_dir . $slug . '/';
		}

		return $dirs;
	}

	/**
	 * Pulls the plugin directory slug out of a connector's `plugin.file` value.
	 *
	 * The connector registry canonicalizes plugin metadata to `['file' => 'slug/main.php']`
	 * (see WP_Connector_Registry::register()), so we just take the first path segment.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $connector_data Connector definition.
	 * @return string Plugin slug, or empty string when none can be derived.
	 */
	private function resolve_connector_plugin_slug( array $connector_data ): string {
		$file = $connector_data['plugin']['file'] ?? '';

		if ( ! is_string( $file ) || '' === $file ) {
			return '';
		}

		return (string) ( explode( '/', $file )[0] ?? '' );
	}

	/**
	 * Matches a file path to a WordPress source type.
	 *
	 * Plugins, mu-plugins and themes are classified by Connector Approval's
	 * Caller_Identifier, so both features describe the same code the same way.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file Normalized absolute file path.
	 * @return array<string, string>|null Source metadata.
	 */
	private function match_request_source( string $file ): ?array {
		$extension = $this->identifier->classify_file( $file );

		if ( null === $extension ) {
			return $this->match_core_source( $file );
		}

		[ , $slug ] = explode( ':', Caller_Identifier::extension_key( $extension ), 2 );

		if ( '' === $slug ) {
			return null;
		}

		return array(
			'type' => $extension['type'],
			'slug' => $slug,
			'name' => $extension['name'],
			'file' => $this->get_relative_path( $file, $extension['type'], $slug ),
		);
	}

	/**
	 * Gets a file's path relative to the directory its plugin, mu-plugin or theme lives in.
	 *
	 * @since x.x.x
	 *
	 * @param string $file Normalized absolute file path.
	 * @param string $type Source type.
	 * @param string $slug Source slug.
	 * @return string Relative path, or the absolute path when it is outside that directory.
	 */
	private function get_relative_path( string $file, string $type, string $slug ): string {
		switch ( $type ) {
			case Caller_Identifier::TYPE_MU_PLUGIN:
				$bases = array( WPMU_PLUGIN_DIR );
				break;
			case Caller_Identifier::TYPE_THEME:
				// Match every registered theme root, as Caller_Identifier does.
				$bases = array_map(
					static function ( $root ): string {
						return WP_CONTENT_DIR . $root;
					},
					array_filter( (array) get_theme_roots(), 'is_string' )
				);
				break;
			default:
				$bases = array( WP_PLUGIN_DIR );
		}

		foreach ( $bases as $base ) {
			$base = trailingslashit( wp_normalize_path( $base ) );

			if ( 0 === strpos( $file, $base . $slug ) ) {
				return substr( $file, strlen( $base ) );
			}
		}

		return $file;
	}

	/**
	 * Matches core WordPress file paths.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file Normalized absolute file path.
	 * @return array<string, string>|null Source metadata.
	 */
	private function match_core_source( string $file ): ?array {
		$core_directories = array(
			trailingslashit( wp_normalize_path( ABSPATH . 'wp-admin' ) ),
			trailingslashit( wp_normalize_path( ABSPATH . 'wp-includes' ) ),
		);

		foreach ( $core_directories as $core_directory ) {
			if ( 0 !== strpos( $file, $core_directory ) ) {
				continue;
			}

			return array(
				'type' => Caller_Identifier::TYPE_CORE,
				'slug' => 'wordpress',
				'name' => $this->identifier->get_name( Caller_Identifier::TYPE_CORE, 'wordpress' ),
				'file' => substr( $file, strlen( trailingslashit( wp_normalize_path( ABSPATH ) ) ) ),
			);
		}

		return null;
	}
}
