<?php
/**
 * Monthly token limits for individual plugins, themes, and core.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

use WordPress\AI\Connector_Approval\Caller_Identifier;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the monthly token limit set for each request source.
 *
 * Limits are keyed by the same `type:slug` source keys the request logs record,
 * for example `plugin:my-plugin`, `theme:twentytwentyfive` or `core:wordpress`.
 *
 * @since x.x.x
 */
class Source_Token_Limits {

	/**
	 * Option that stores the limits.
	 */
	public const OPTION = 'wpai_source_token_limits';

	/**
	 * Gets every source's monthly token limit.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, int> Limits keyed by source key. Sources without a limit are left out.
	 */
	public function get_limits(): array {
		return $this->filter_limits( $this->get_saved_limits() );
	}

	/**
	 * Whether the `wpai_source_token_limits` filter would replace a limit saved for a source.
	 *
	 * @since x.x.x
	 *
	 * @param string $source Source key.
	 * @param int    $limit  Limit about to be saved, or 0 to remove it.
	 * @return bool True when the limit in effect would differ from the saved one.
	 */
	public function is_set_in_code( string $source, int $limit ): bool {
		$saved = $this->with_limit( $this->get_saved_limits(), $source, $limit );

		return ( $saved[ $source ] ?? 0 ) !== ( $this->filter_limits( $saved )[ $source ] ?? 0 );
	}

	/**
	 * Gets the source keys whose limit is decided by code.
	 *
	 * A saved limit can match the one set in code, so this also checks whether a change would
	 * take effect. A filter that only caps a limit or adds a default still allows some changes.
	 *
	 * @since x.x.x
	 *
	 * @return list<string> Source keys.
	 */
	public function get_sources_set_in_code(): array {
		$saved    = $this->get_saved_limits();
		$filtered = $this->filter_limits( $saved );
		$sources  = array();

		foreach ( array_keys( $saved + $filtered ) as $source ) {
			$limit = $saved[ $source ] ?? 0;

			if (
				( $filtered[ $source ] ?? 0 ) === $limit
				&& ! ( $this->is_set_in_code( $source, $limit + 1 ) && $this->is_set_in_code( $source, 0 ) )
			) {
				continue;
			}

			$sources[] = $source;
		}

		return $sources;
	}

	/**
	 * Sets or clears one source's monthly token limit.
	 *
	 * @since x.x.x
	 *
	 * @param string $source Source key.
	 * @param int    $limit  Monthly token limit, or 0 to remove the limit.
	 * @return bool Whether the source key is valid.
	 */
	public function set_limit( string $source, int $limit ): bool {
		if ( ! self::is_valid_source_key( $source ) ) {
			return false;
		}

		$limits = $this->with_limit( $this->get_saved_limits(), $source, $limit );

		ksort( $limits );
		update_option( self::OPTION, $limits, false );

		return true;
	}

	/**
	 * Gets the limits saved in the option, before the filter runs.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, int> Limits keyed by source key.
	 */
	private function get_saved_limits(): array {
		return $this->sanitize_limits( get_option( self::OPTION, array() ) );
	}

	/**
	 * Runs limits through the `wpai_source_token_limits` filter.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, int> $limits Saved limits.
	 * @return array<string, int> Limits in effect.
	 */
	private function filter_limits( array $limits ): array {
		/**
		 * Filters the monthly token limit for each plugin, theme, or core source.
		 *
		 * Keys are source keys such as `plugin:my-plugin`, `theme:twentytwentyfive`
		 * or `core:wordpress`. AI requests from a source are blocked once it has used
		 * its whole limit this month. Remove a key, or set it to 0, for no limit.
		 * A limit set here can't be changed on the AI Usage Limits screen.
		 *
		 * @since x.x.x
		 *
		 * @param array<string, int> $limits Monthly token limits keyed by source key.
		 */
		return $this->sanitize_limits( apply_filters( 'wpai_source_token_limits', $limits ) );
	}

	/**
	 * Sets or removes one source's limit in a list of limits.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, int> $limits Limits keyed by source key.
	 * @param string             $source Source key.
	 * @param int                $limit  Monthly token limit, or 0 to remove the limit.
	 * @return array<string, int> Updated limits.
	 */
	private function with_limit( array $limits, string $source, int $limit ): array {
		if ( $limit > 0 ) {
			$limits[ $source ] = $limit;
		} else {
			unset( $limits[ $source ] );
		}

		return $limits;
	}

	/**
	 * Checks whether a string is a source key that can have a limit.
	 *
	 * @since x.x.x
	 *
	 * @param string $source Source key.
	 * @return bool
	 */
	public static function is_valid_source_key( string $source ): bool {
		if ( '' === $source || strlen( $source ) > AI_Request_Log_Repository::SOURCE_KEY_MAX_BYTES || false === strpos( $source, ':' ) ) {
			return false;
		}

		[ $type, $slug ] = explode( ':', $source, 2 );

		return in_array( $type, array( Caller_Identifier::TYPE_PLUGIN, Caller_Identifier::TYPE_MU_PLUGIN, Caller_Identifier::TYPE_THEME, Caller_Identifier::TYPE_CORE ), true ) && '' !== trim( $slug );
	}

	/**
	 * Keeps only valid source keys with a positive integer limit.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $limits Raw limits.
	 * @return array<string, int> Sanitized limits.
	 */
	public function sanitize_limits( $limits ): array {
		if ( ! is_array( $limits ) ) {
			return array();
		}

		$sanitized = array();

		foreach ( $limits as $source => $limit ) {
			if ( ! is_string( $source ) || ! self::is_valid_source_key( $source ) || ! is_numeric( $limit ) || (int) $limit <= 0 ) {
				continue;
			}

			$sanitized[ $source ] = (int) $limit;
		}

		return $sanitized;
	}
}
