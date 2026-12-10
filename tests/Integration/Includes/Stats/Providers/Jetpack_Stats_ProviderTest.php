<?php
/**
 * Integration tests for the Jetpack_Stats_Provider class.
 *
 * @package WordPress\AI\Tests\Integration\Stats\Providers
 */

namespace WordPress\AI\Tests\Integration\Stats\Providers;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Stats\Providers\Jetpack_Stats_Provider;

/**
 * Jetpack provider with the Jetpack-dependent check and request replaced.
 *
 * Jetpack isn't installed in the test environment, and loading fake Jetpack
 * classes would leave them defined for every later test, so the provider's
 * protected seams are overridden instead.
 *
 * @since 1.6.0
 */
class Test_Jetpack_Stats_Provider extends Jetpack_Stats_Provider {

	/**
	 * Whether Jetpack Stats is ready.
	 *
	 * @var bool
	 */
	public bool $ready = true;

	/**
	 * Response returned by the fake request.
	 *
	 * @var mixed
	 */
	public $response = array();

	/**
	 * Args of the last request.
	 *
	 * @var array<string, mixed>
	 */
	public array $request = array();

	/**
	 * {@inheritDoc}
	 */
	protected function is_jetpack_stats_ready(): bool {
		return $this->ready;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function request_search_terms( array $args ) {
		$this->request = $args;

		return $this->response;
	}
}

/**
 * Jetpack_Stats_Provider test case.
 *
 * @since 1.6.0
 */
class Jetpack_Stats_ProviderTest extends WP_UnitTestCase {

	/**
	 * Provider instance under test.
	 *
	 * @var \WordPress\AI\Tests\Integration\Stats\Providers\Test_Jetpack_Stats_Provider
	 */
	private Test_Jetpack_Stats_Provider $provider;

	/**
	 * Set up test case.
	 *
	 * @since 1.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->provider = new Test_Jetpack_Stats_Provider();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		remove_all_filters( 'wpai_jetpack_stats_provider_available' );
		parent::tearDown();
	}

	/**
	 * Tests the provider ID and availability: the real provider is unavailable
	 * without Jetpack, the provider is available when Jetpack is connected with
	 * Stats on, and unavailable when Stats isn't ready or the filter disables it.
	 * Also tests that get_search_queries() errors when unavailable.
	 *
	 * @since 1.6.0
	 */
	public function test_id_and_availability(): void {
		$this->assertSame( 'jetpack-stats', $this->provider->get_id() );
		$this->assertFalse( ( new Jetpack_Stats_Provider() )->is_available(), 'Real provider is unavailable without Jetpack.' );
		$this->assertTrue( $this->provider->is_available(), 'Available when ready.' );

		add_filter( 'wpai_jetpack_stats_provider_available', '__return_false' );
		$this->assertFalse( $this->provider->is_available(), 'Availability filter can disable the provider.' );
		remove_all_filters( 'wpai_jetpack_stats_provider_available' );

		$this->provider->ready = false;
		$this->assertFalse( $this->provider->is_available(), 'Unavailable when Stats is not ready.' );

		$result = $this->provider->get_search_queries();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'stats_provider_unavailable', $result->get_error_code() );
	}

	/**
	 * Tests that get_search_queries() sends the summary request args and
	 * passes through upstream errors and returns an empty list for malformed
	 * responses.
	 *
	 * @since 1.6.0
	 */
	public function test_get_search_queries_request_args_errors_and_malformed_responses(): void {
		$this->provider->response = array();

		$this->provider->get_search_queries(
			array(
				'limit' => 5,
				'days'  => 7,
			)
		);

		$this->assertSame( 7, $this->provider->request['num'] );
		$this->assertSame( 5, $this->provider->request['max'] );
		$this->assertSame( 1, $this->provider->request['summarize'] );

		foreach ( array( 'not-an-array', array(), array( 'summary' => array( 'search_terms' => 'nope' ) ) ) as $response ) {
			$this->provider->response = $response;
			$this->assertSame( array(), $this->provider->get_search_queries(), 'Malformed responses yield no terms.' );
		}

		$this->provider->response = new WP_Error( 'upstream', 'Nope' );

		$result = $this->provider->get_search_queries();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'upstream', $result->get_error_code() );
	}

	/**
	 * Tests that get_search_queries() parses each response shape into terms.
	 *
	 * @dataProvider data_search_term_responses
	 *
	 * @since 1.6.0
	 *
	 * @param mixed                                    $response Fake upstream response.
	 * @param list<array{term: string, count: int}> $expected Expected parsed terms.
	 */
	public function test_get_search_queries_parses_response( $response, array $expected ): void {
		$this->provider->response = $response;

		$this->assertSame( $expected, $this->provider->get_search_queries() );
	}

	/**
	 * Data provider for test_get_search_queries_parses_response.
	 *
	 * @return array<string, array{0: mixed, 1: list<array{term: string, count: int}>}>
	 */
	public function data_search_term_responses(): array {
		$garden = static function ( int $views ): array {
			return array(
				'term'  => 'garden',
				'views' => $views,
			);
		};

		return array(
			// Using both the summary and per-day terms would double-count the same searches.
			'summary preferred over days'    => array(
				array(
					'summary'                => array(
						'search_terms' => array( $garden( 5 ) ),
					),
					'encrypted_search_terms' => 12,
					'days'                   => array(
						'2026-08-01' => array( 'search_terms' => array( $garden( 5 ) ) ),
					),
				),
				array(
					array(
						'term'  => 'garden',
						'count' => 5,
					),
				),
			),
			'per-day terms merged'           => array(
				array(
					'days' => array(
						'2026-08-01' => array( 'search_terms' => array( $garden( 2 ) ) ),
						'2026-08-02' => array( 'search_terms' => array( $garden( 3 ) ) ),
					),
				),
				array(
					array(
						'term'  => 'garden',
						'count' => 5,
					),
				),
			),
			'object response'                => array(
				json_decode( (string) wp_json_encode( array( 'summary' => array( 'search_terms' => array( $garden( 1 ) ) ) ) ) ),
				array(
					array(
						'term'  => 'garden',
						'count' => 1,
					),
				),
			),
			'entries without a term skipped' => array(
				array(
					'summary' => array(
						'search_terms' => array(
							array( 'views' => 5 ),
							'not-an-array',
							array( 'term' => 'no views field' ),
						),
					),
				),
				array(
					array(
						'term'  => 'no views field',
						'count' => 1,
					),
				),
			),
		);
	}
}
