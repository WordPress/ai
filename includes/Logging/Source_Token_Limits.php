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
		$limits = $this->sanitize_limits( get_option( self::OPTION, array() ) );

		/**
		 * Filters the monthly token limit for each plugin, theme, or core source.
		 *
		 * Keys are source keys such as `plugin:my-plugin`, `theme:twentytwentyfive`
		 * or `core:wordpress`. AI requests from a source are blocked once it has used
		 * its whole limit this month. Remove a key, or set it to 0, for no limit.
		 *
		 * @since x.x.x
		 *
		 * @param array<string, int> $limits Monthly token limits keyed by source key.
		 */
		return $this->sanitize_limits( apply_filters( 'wpai_source_token_limits', $limits ) );
	}

	/**
	 * Gets one source's monthly token limit.
	 *
	 * @since x.x.x
	 *
	 * @param string $source Source key.
	 * @return int Monthly token limit, or 0 when the source has none.
	 */
	public function get_limit( string $source ): int {
		return $this->get_limits()[ $source ] ?? 0;
	}

	/**
	 * Whether any source has a limit.
	 *
	 * @since x.x.x
	 *
	 * @return bool
	 */
	public function has_limits(): bool {
		return array() !== $this->get_limits();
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

		$limits = $this->sanitize_limits( get_option( self::OPTION, array() ) );

		if ( $limit > 0 ) {
			$limits[ $source ] = $limit;
		} else {
			unset( $limits[ $source ] );
		}

		ksort( $limits );
		update_option( self::OPTION, $limits, false );

		return true;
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
