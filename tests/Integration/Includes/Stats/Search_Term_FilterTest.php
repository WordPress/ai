<?php
/**
 * Integration tests for the Search_Term_Filter class.
 *
 * @package WordPress\AI\Tests\Integration\Stats
 */

namespace WordPress\AI\Tests\Integration\Stats;

use WP_UnitTestCase;
use WordPress\AI\Stats\Search_Term_Filter;

/**
 * Search_Term_Filter test case.
 *
 * @since 1.6.0
 */
class Search_Term_FilterTest extends WP_UnitTestCase {

	/**
	 * Tests that filter() drops terms below the minimum count and terms that look
	 * like personal data, merges case and whitespace variants before the
	 * min-count check, normalizes kept terms, skips malformed entries, and sorts
	 * by count descending within the limit.
	 *
	 * @dataProvider data_filter
	 *
	 * @since 1.6.0
	 *
	 * @param array<int, mixed>                          $terms    Raw search terms.
	 * @param array<string, mixed>                       $args     Filter arguments.
	 * @param list<array{pattern: string, count: int}> $expected Expected patterns.
	 */
	public function test_filter( array $terms, array $args, array $expected ): void {
		$this->assertSame( $expected, Search_Term_Filter::filter( $terms, $args ) );
	}

	/**
	 * Data provider for test_filter.
	 *
	 * @return array<string, array{0: array<int, mixed>, 1: array<string, mixed>, 2: list<array{pattern: string, count: int}>}>
	 */
	public function data_filter(): array {
		$term = static function ( string $term, int $count ): array {
			return array(
				'term'  => $term,
				'count' => $count,
			);
		};

		$pattern = static function ( string $pattern, int $count ): array {
			return array(
				'pattern' => $pattern,
				'count'   => $count,
			);
		};

		return array(
			'below min count dropped'                => array( array( $term( 'wordpress hosting', 1 ) ), array(), array() ),
			'at min count kept and normalized'       => array( array( $term( '  WordPress Hosting  ', 3 ) ), array(), array( $pattern( 'wordpress hosting', 3 ) ) ),
			'case and whitespace variants merged'    => array(
				array( $term( 'best coffee grinder', 1 ), $term( 'Best Coffee Grinder', 1 ), $term( '  best   coffee grinder ', 1 ) ),
				array(),
				array( $pattern( 'best coffee grinder', 3 ) ),
			),
			'email address dropped'                  => array( array( $term( 'contact jane.doe@example.com about refund', 10 ) ), array(), array() ),
			'long digit run dropped'                 => array( array( $term( 'order status 483920123', 10 ) ), array(), array() ),
			'formatted phone number dropped'         => array( array( $term( 'call 123-123-1234', 10 ) ), array(), array() ),
			'ssn dropped'                            => array( array( $term( 'ssn 123-45-6789', 10 ) ), array(), array() ),
			'dashed card number dropped'             => array( array( $term( 'card 4111-1111-1111-1111', 10 ) ), array(), array() ),
			'spaced card number dropped'             => array( array( $term( 'card 4111 1111 1111 1111', 10 ) ), array(), array() ),
			'parenthesized phone number dropped'     => array( array( $term( '(123) 123.1234', 10 ) ), array(), array() ),
			'short numbers kept'                     => array( array( $term( 'top 10 houseplants 2026', 10 ) ), array(), array( $pattern( 'top 10 houseplants 2026', 10 ) ) ),
			'sorted by count descending and limited' => array(
				array( $term( 'low', 2 ), $term( 'high', 9 ), $term( 'mid', 5 ) ),
				array( 'limit' => 2 ),
				array( $pattern( 'high', 9 ), $pattern( 'mid', 5 ) ),
			),
			'malformed entries skipped'              => array(
				array( array( 'count' => 5 ), 'not-an-array', $term( 'valid term', 5 ) ),
				array(),
				array( $pattern( 'valid term', 5 ) ),
			),
		);
	}
}
