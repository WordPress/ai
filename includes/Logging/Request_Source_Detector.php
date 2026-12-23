<?php
/**
 * Detects the plugin, theme, or core code behind an AI request.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

use ReflectionClass;
use Throwable;
use WordPress\AiClient\AiClient;

defined( 'ABSPATH' ) || exit;

/**
 * Attributes AI requests to the plugin, mu-plugin, theme, or core file that made them.
 *
 * @since x.x.x
 */
class Request_Source_Detector {

	/**
	 * Detects which plugin, theme, or core file initiated the current call.
	 *
	 * A provider plugin only carries the request for its caller, so it is credited
	 * when no other plugin or theme is on the stack.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $skip_hook_dispatch Whether to skip the WordPress hook dispatch files, for callers running inside an action.
	 * @return array<string, string>|null Source metadata.
	 */
	public function detect( bool $skip_hook_dispatch = false ): ?array {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Required to attribute the originating plugin/theme/core source for a request.

		$files = array();

		foreach ( $frames as $frame ) {
			if ( empty( $frame['file'] ) || ! is_string( $frame['file'] ) ) {
				continue;
			}

			$files[] = $this->resolve_symlinked_path( wp_normalize_path( $frame['file'] ) );
		}

		return $this->attribute_files( $files, $this->get_provider_dirs(), $skip_hook_dispatch );
	}

	/**
	 * Picks the request source from the files on the call stack.
	 *
	 * @since x.x.x
	 *
	 * @param list<string> $files              Normalized file paths, innermost call first.
	 * @param list<string> $provider_dirs      Path prefixes of the AI provider plugins.
	 * @param bool         $skip_hook_dispatch Whether to skip the WordPress hook dispatch files.
	 * @return array<string, string>|null Source metadata.
	 */
	private function attribute_files( array $files, array $provider_dirs, bool $skip_hook_dispatch ): ?array {
		$provider_source = null;

		foreach ( $files as $file ) {
			if ( $this->is_infrastructure_file( $file ) ) {
				continue;
			}

			if ( $skip_hook_dispatch && $this->is_hook_dispatch_file( $file ) ) {
				continue;
			}

			$source = $this->match_request_source( $file );

			if ( null === $source ) {
				continue;
			}

			// Keep looking for the caller. The outermost provider wins if there is none.
			if ( $this->is_in_dirs( $file, $provider_dirs ) ) {
				$provider_source = $source;
				continue;
			}

			if ( 'core' !== $source['type'] ) {
				return $source;
			}

			// Core only dispatches to a provider plugin, so it does not take over its credit.
			if ( null === $provider_source ) {
				return $source;
			}
		}

		return $provider_source;
	}

	/**
	 * Checks whether a file matches one of the path prefixes.
	 *
	 * @since x.x.x
	 *
	 * @param string       $file Normalized absolute file path.
	 * @param list<string> $dirs Path prefixes.
	 * @return bool
	 */
	private function is_in_dirs( string $file, array $dirs ): bool {
		foreach ( $dirs as $dir ) {
			if ( 0 === strpos( $file, $dir ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Maps a symlinked plugin's real path back to its path in the plugins directory.
	 *
	 * @since x.x.x
	 *
	 * @param string $file Normalized absolute file path.
	 * @return string The path inside the plugins or mu-plugins directory, or the path unchanged.
	 */
	private function resolve_symlinked_path( string $file ): string {
		global $wp_plugin_paths;

		$paths = (array) $wp_plugin_paths;
		arsort( $paths );

		foreach ( $paths as $dir => $realdir ) {
			if ( 0 === strpos( $file, trailingslashit( $realdir ) ) ) {
				return $dir . substr( $file, strlen( $realdir ) );
			}
		}

		return $file;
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
		$logging_dir = $this->resolve_symlinked_path( wp_normalize_path( __DIR__ ) . '/' );
		// The public helpers, such as log_ai_request(), call on behalf of their caller.
		$helpers_file = $this->resolve_symlinked_path( wp_normalize_path( dirname( __DIR__ ) . '/helpers.php' ) );

		if ( 0 === strpos( $file, $logging_dir ) || $helpers_file === $file || false !== strpos( $file, '/vendor/' ) ) {
			return true;
		}

		// Core AI client wrapper and bundled SDK.
		return $this->is_in_dirs(
			$file,
			array(
				wp_normalize_path( ABSPATH . 'wp-includes/php-ai-client' ) . '/',
				wp_normalize_path( ABSPATH . 'wp-includes/ai-client' ) . '/',
			)
		);
	}

	/**
	 * Path prefixes of the AI provider plugins.
	 *
	 * @since x.x.x
	 *
	 * @return list<string>
	 */
	private function get_provider_dirs(): array {
		$dirs        = array();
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

		return array_merge( $dirs, $this->get_registered_provider_dirs( $plugins_dir ) );
	}

	/**
	 * Plugin and mu-plugin paths of the providers registered with the AI Client.
	 *
	 * @since x.x.x
	 *
	 * @param string $plugins_dir Normalized plugins directory with a trailing slash.
	 * @return list<string>
	 */
	private function get_registered_provider_dirs( string $plugins_dir ): array {
		$dirs           = array();
		$mu_plugins_dir = trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );

		try {
			$registry = AiClient::defaultRegistry();

			foreach ( $registry->getRegisteredProviderIds() as $provider_id ) {
				$file = ( new ReflectionClass( $registry->getProviderClassName( $provider_id ) ) )->getFileName();

				if ( ! is_string( $file ) ) {
					continue;
				}

				$file = $this->resolve_symlinked_path( wp_normalize_path( $file ) );

				// A provider bundled in vendor/ belongs to a plugin that makes its own requests.
				if ( false !== strpos( $file, '/vendor/' ) ) {
					continue;
				}

				foreach ( array( $plugins_dir, $mu_plugins_dir ) as $base_dir ) {
					if ( 0 !== strpos( $file, $base_dir ) ) {
						continue;
					}

					$segments = explode( '/', substr( $file, strlen( $base_dir ) ) );

					// A single-file plugin has no directory of its own.
					$dirs[] = count( $segments ) > 1 ? $base_dir . $segments[0] . '/' : $file;
				}
			}
		} catch ( Throwable $e ) {
			return $dirs;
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
	 * @since 1.0.0
	 *
	 * @param string $file Normalized absolute file path.
	 * @return array<string, string>|null Source metadata.
	 */
	private function match_request_source( string $file ): ?array {
		$plugin_source = $this->match_plugin_source( $file );

		if ( null !== $plugin_source ) {
			return $plugin_source;
		}

		$mu_plugin_source = $this->match_mu_plugin_source( $file );

		if ( null !== $mu_plugin_source ) {
			return $mu_plugin_source;
		}

		$theme_source = $this->match_theme_source( $file );

		if ( null !== $theme_source ) {
			return $theme_source;
		}

		return $this->match_core_source( $file );
	}

	/**
	 * Matches plugin file paths.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file Normalized absolute file path.
	 * @return array<string, string>|null Source metadata.
	 */
	private function match_plugin_source( string $file ): ?array {
		$plugins_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );

		if ( 0 !== strpos( $file, $plugins_dir ) ) {
			return null;
		}

		$relative = substr( $file, strlen( $plugins_dir ) );
		$segments = explode( '/', $relative );
		$slug     = $segments[0] ?? '';

		if ( '' === $slug ) {
			return null;
		}

		return array(
			'type' => 'plugin',
			'slug' => $slug,
			'name' => 'ai' === $slug ? __( 'AI', 'ai' ) : $slug,
			'file' => $relative,
		);
	}

	/**
	 * Matches mu-plugin file paths.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file Normalized absolute file path.
	 * @return array<string, string>|null Source metadata.
	 */
	private function match_mu_plugin_source( string $file ): ?array {
		$mu_plugins_dir = trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );

		if ( 0 !== strpos( $file, $mu_plugins_dir ) ) {
			return null;
		}

		$relative = substr( $file, strlen( $mu_plugins_dir ) );
		$segments = explode( '/', $relative );
		$slug     = $segments[0] ?? '';

		if ( '' === $slug ) {
			return null;
		}

		$name = preg_replace( '/\.php$/', '', $slug );

		if ( ! is_string( $name ) || '' === $name ) {
			$name = $slug;
		}

		return array(
			'type' => 'mu-plugin',
			'slug' => $name,
			'name' => $name,
			'file' => $relative,
		);
	}

	/**
	 * Matches theme file paths.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file Normalized absolute file path.
	 * @return array<string, string>|null Source metadata.
	 */
	private function match_theme_source( string $file ): ?array {
		$themes_dir = trailingslashit( wp_normalize_path( get_theme_root() ) );

		if ( 0 !== strpos( $file, $themes_dir ) ) {
			return null;
		}

		$relative = substr( $file, strlen( $themes_dir ) );
		$segments = explode( '/', $relative );
		$slug     = $segments[0] ?? '';

		if ( '' === $slug ) {
			return null;
		}

		$theme = wp_get_theme( $slug );
		$name  = $theme->exists() ? $theme->get( 'Name' ) : false;

		return array(
			'type' => 'theme',
			'slug' => $slug,
			'name' => is_string( $name ) && '' !== $name ? $name : $slug,
			'file' => $relative,
		);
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
				'type' => 'core',
				'slug' => 'wordpress',
				'name' => __( 'WordPress Core', 'ai' ),
				'file' => substr( $file, strlen( trailingslashit( wp_normalize_path( ABSPATH ) ) ) ),
			);
		}

		return null;
	}
}
