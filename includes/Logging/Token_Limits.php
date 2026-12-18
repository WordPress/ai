<?php
/**
 * Base class for stored monthly token limits.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Stores monthly token limits in an option, keyed by whatever the limit applies to.
 *
 * Subclasses name the option, decide which keys are valid, and run their own
 * filter over the stored limits.
 *
 * @since x.x.x
 */
abstract class Token_Limits {

	/**
	 * Gets the option that stores the limits.
	 *
	 * @since x.x.x
	 *
	 * @return string Option name.
	 */
	abstract protected function get_option_name(): string;

	/**
	 * Checks whether a key can have a limit.
	 *
	 * @since x.x.x
	 *
	 * @param string $key Limit key.
	 * @return bool
	 */
	abstract public function is_valid_key( string $key ): bool;

	/**
	 * Runs the subclass's filter over the stored limits.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, int> $limits Stored limits.
	 * @return mixed Filtered limits, sanitized afterwards.
	 */
	abstract protected function filter_limits( array $limits );

	/**
	 * Gets every monthly token limit.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, int> Limits keyed by limit key. Keys without a limit are left out.
	 */
	public function get_limits(): array {
		return $this->sanitize_limits( $this->filter_limits( $this->get_stored_limits() ) );
	}

	/**
	 * Gets one monthly token limit.
	 *
	 * @since x.x.x
	 *
	 * @param string $key Limit key.
	 * @return int Monthly token limit, or 0 when there is none.
	 */
	public function get_limit( string $key ): int {
		return $this->get_limits()[ $key ] ?? 0;
	}

	/**
	 * Whether any limit is set.
	 *
	 * @since x.x.x
	 *
	 * @return bool
	 */
	public function has_limits(): bool {
		return array() !== $this->get_limits();
	}

	/**
	 * Sets or clears one monthly token limit.
	 *
	 * @since x.x.x
	 *
	 * @param string $key   Limit key.
	 * @param int    $limit Monthly token limit, or 0 to remove the limit.
	 * @return bool Whether the key is valid.
	 */
	public function set_limit( string $key, int $limit ): bool {
		if ( ! $this->is_valid_key( $key ) ) {
			return false;
		}

		$limits = $this->get_stored_limits();

		if ( $limit > 0 ) {
			$limits[ $key ] = $limit;
		} else {
			unset( $limits[ $key ] );
		}

		ksort( $limits );
		update_option( $this->get_option_name(), $limits, false );

		return true;
	}

	/**
	 * Keeps only valid keys with a positive integer limit.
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

		foreach ( $limits as $key => $limit ) {
			if ( ! is_string( $key ) || ! $this->is_valid_key( $key ) || ! is_numeric( $limit ) || (int) $limit <= 0 ) {
				continue;
			}

			$sanitized[ $key ] = (int) $limit;
		}

		return $sanitized;
	}

	/**
	 * Gets the limits saved in the option, before filtering.
	 *
	 * @return array<string, int> Stored limits.
	 */
	private function get_stored_limits(): array {
		return $this->sanitize_limits( get_option( $this->get_option_name(), array() ) );
	}
}
