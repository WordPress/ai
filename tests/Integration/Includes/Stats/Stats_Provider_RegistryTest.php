<?php
/**
 * Integration tests for the Stats_Provider_Registry class.
 *
 * @package WordPress\AI\Tests\Integration\Stats
 */

namespace WordPress\AI\Tests\Integration\Stats;

use WP_UnitTestCase;
use WordPress\AI\Stats\Providers\Jetpack_Stats_Provider;
use WordPress\AI\Stats\Stats_Provider_Interface;
use WordPress\AI\Stats\Stats_Provider_Registry;

/**
 * Always-available stats provider.
 *
 * @since x.x.x
 */
class Test_Custom_Stats_Provider implements Stats_Provider_Interface {

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'custom-provider';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_search_queries( array $args = array() ) {
		return array();
	}
}

/**
 * Stats_Provider_Registry test case.
 *
 * @since x.x.x
 */
class Stats_Provider_RegistryTest extends WP_UnitTestCase {

	/**
	 * Tear down test case.
	 *
	 * @since x.x.x
	 */
	public function tearDown(): void {
		remove_all_filters( 'wpai_stats_providers' );
		remove_all_filters( 'wpai_jetpack_stats_provider_available' );
		parent::tearDown();
	}

	/**
	 * Registers the default Jetpack Stats provider.
	 *
	 * @since x.x.x
	 */
	public function test_registers_default_jetpack_provider(): void {
		$registry = new Stats_Provider_Registry();

		$this->assertArrayHasKey( 'jetpack-stats', $registry->get_providers() );
	}

	/**
	 * Returns null when no registered provider is available.
	 *
	 * @since x.x.x
	 */
	public function test_returns_null_when_no_provider_available(): void {
		add_filter( 'wpai_jetpack_stats_provider_available', '__return_false' );

		$registry = new Stats_Provider_Registry();

		$this->assertNull( $registry->get_active_provider() );
	}

	/**
	 * Additional providers can be registered via the filter.
	 *
	 * @since x.x.x
	 */
	public function test_additional_providers_can_be_registered_via_filter(): void {
		add_filter( 'wpai_jetpack_stats_provider_available', '__return_false' );
		add_filter(
			'wpai_stats_providers',
			static function ( array $providers ): array {
				$providers[] = Test_Custom_Stats_Provider::class;

				return $providers;
			}
		);

		$registry = new Stats_Provider_Registry();
		$provider = $registry->get_active_provider();

		$this->assertInstanceOf( Stats_Provider_Interface::class, $provider );
		$this->assertSame( 'custom-provider', $provider->get_id() );
	}

	/**
	 * Non-array filter results fall back to the default providers.
	 *
	 * @since x.x.x
	 */
	public function test_non_array_filter_result_falls_back_to_defaults(): void {
		$this->setExpectedIncorrectUsage( 'WordPress\AI\Stats\Stats_Provider_Registry::__construct' );

		add_filter( 'wpai_stats_providers', '__return_null' );

		$registry = new Stats_Provider_Registry();

		$this->assertArrayHasKey( 'jetpack-stats', $registry->get_providers() );
	}

	/**
	 * Invalid provider entries are skipped.
	 *
	 * @since x.x.x
	 */
	public function test_invalid_provider_entries_are_skipped(): void {
		$this->setExpectedIncorrectUsage( 'WordPress\AI\Stats\Stats_Provider_Registry::__construct' );

		add_filter(
			'wpai_stats_providers',
			static function ( array $providers ): array {
				$providers[] = 'not-a-provider';
				return $providers;
			}
		);

		$registry = new Stats_Provider_Registry();

		$this->assertCount( 1, $registry->get_providers() );
	}

	/**
	 * Duplicate provider IDs keep the first provider.
	 *
	 * @since x.x.x
	 */
	public function test_duplicate_provider_ids_keep_first(): void {
		$this->setExpectedIncorrectUsage( 'WordPress\AI\Stats\Stats_Provider_Registry::__construct' );

		add_filter(
			'wpai_stats_providers',
			static function ( array $providers ): array {
				$providers[] = Jetpack_Stats_Provider::class;
				return $providers;
			}
		);

		$registry = new Stats_Provider_Registry();

		$this->assertCount( 1, $registry->get_providers() );
	}
}
