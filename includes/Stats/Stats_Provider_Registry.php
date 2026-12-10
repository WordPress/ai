<?php
/**
 * Stats Provider Registry.
 *
 * @package WordPress\AI\Stats
 */

declare( strict_types=1 );

namespace WordPress\AI\Stats;

use Throwable;
use WordPress\AI\Stats\Providers\Jetpack_Stats_Provider;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Resolves which registered Stats_Provider_Interface (if any) is available to query.
 *
 * Providers are tried in registration order; the first one that reports
 * itself as available wins. Additional providers (Site Kit, MonsterInsights,
 * Matomo, etc.) can be added via the `wpai_stats_providers` filter without
 * modifying this class.
 *
 * @since 1.6.0
 */
final class Stats_Provider_Registry {

	/**
	 * Registered provider instances, keyed by provider ID.
	 *
	 * @since 1.6.0
	 * @var array<string, \WordPress\AI\Stats\Stats_Provider_Interface>
	 */
	private array $providers = array();

	/**
	 * Constructor.
	 *
	 * Registers the default set of providers, then allows extension via filter.
	 *
	 * @since 1.6.0
	 */
	public function __construct() {
		$default_provider_classes = array(
			Jetpack_Stats_Provider::class,
		);

		/**
		 * Filters the list of registered Stats_Provider_Interface classes.
		 *
		 * Classes are instantiated without arguments.
		 *
		 * @since 1.6.0
		 *
		 * @param array<int, class-string<\WordPress\AI\Stats\Stats_Provider_Interface>> $provider_classes Provider class names, tried in order.
		 */
		$provider_classes = apply_filters( 'wpai_stats_providers', $default_provider_classes );

		if ( ! is_array( $provider_classes ) ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html__( 'The wpai_stats_providers filter must return an array of provider class names.', 'ai' ),
				'1.6.0'
			);

			$provider_classes = $default_provider_classes;
		}

		foreach ( $provider_classes as $provider_class ) {
			if ( ! is_string( $provider_class ) || ! is_subclass_of( $provider_class, Stats_Provider_Interface::class ) ) {
				_doing_it_wrong(
					__METHOD__,
					esc_html__( 'Stats providers must be names of classes that implement Stats_Provider_Interface.', 'ai' ),
					'1.6.0'
				);
				continue;
			}

			try {
				$provider = new $provider_class();
			} catch ( Throwable $e ) {
				_doing_it_wrong(
					__METHOD__,
					sprintf(
						/* translators: 1: Stats provider class name, 2: Error message. */
						esc_html__( 'Failed to instantiate stats provider "%1$s": %2$s', 'ai' ),
						esc_html( $provider_class ),
						esc_html( $e->getMessage() ),
					),
					'1.6.0'
				);
				continue;
			}

			$id = $provider->get_id();

			if ( isset( $this->providers[ $id ] ) ) {
				_doing_it_wrong(
					__METHOD__,
					/* translators: %s: Stats provider ID. */
					esc_html( sprintf( __( 'A stats provider with the ID "%s" is already registered.', 'ai' ), $id ) ),
					'1.6.0'
				);
				continue;
			}

			$this->providers[ $id ] = $provider;
		}
	}

	/**
	 * Returns the first available provider, or null if none are available.
	 *
	 * @since 1.6.0
	 *
	 * @return \WordPress\AI\Stats\Stats_Provider_Interface|null The first available provider, or null.
	 */
	public function get_active_provider(): ?Stats_Provider_Interface {
		foreach ( $this->providers as $provider ) {
			if ( $provider->is_available() ) {
				return $provider;
			}
		}

		return null;
	}

	/**
	 * Returns all registered providers, regardless of availability.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, \WordPress\AI\Stats\Stats_Provider_Interface> Registered providers keyed by ID.
	 */
	public function get_providers(): array {
		return $this->providers;
	}
}
