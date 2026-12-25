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
class Source_Token_Limits extends Token_Limits {

	/**
	 * Option that stores the limits.
	 */
	public const OPTION = 'wpai_source_token_limits';

	/**
	 * {@inheritDoc}
	 */
	protected function get_option_name(): string {
		return self::OPTION;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_valid_key( string $key ): bool {
		return self::is_valid_source_key( $key );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function filter_limits( array $limits ) {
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
		return apply_filters( 'wpai_source_token_limits', $limits );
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
		$saved    = $this->get_stored_limits();
		$filtered = $this->get_filtered_limits( $saved );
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
}
