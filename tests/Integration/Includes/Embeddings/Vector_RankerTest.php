<?php
/**
 * Tests for the embedding vector ranker.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings;

use InvalidArgumentException;
use WP_UnitTestCase;
use WordPress\AI\Embeddings\Vector_Math;
use WordPress\AI\Embeddings\Vector_Ranker;

/**
 * Vector_Ranker test case.
 *
 * @since 1.4.0
 *
 * @covers \WordPress\AI\Embeddings\Vector_Ranker
 */
class Vector_RankerTest extends WP_UnitTestCase {

	/**
	 * Candidates whose similarity to the query (1, 0) is unambiguous.
	 *
	 * @since 1.4.0
	 *
	 * @return array<int|string, list<float>> Keyed candidate vectors.
	 */
	private function candidates(): array {
		return array(
			'opposite'   => array( -1.0, 0.0 ),
			'same'       => array( 2.0, 0.0 ),
			'orthogonal' => array( 0.0, 1.0 ),
			'close'      => array( 1.0, 0.5 ),
		);
	}

	/**
	 * Tests ordering and scores under each metric, the cosine default, and an empty candidate set.
	 *
	 * @since 1.4.0
	 */
	public function test_rank_orders_by_metric(): void {
		$query  = array( 1.0, 0.0 );
		$ranked = Vector_Ranker::rank( $query, $this->candidates() );

		$this->assertSame( array( 'same', 'close', 'orthogonal', 'opposite' ), array_keys( $ranked ), 'Cosine ranks most similar first, keys preserved.' );
		$this->assertEqualsWithDelta( 1.0, $ranked['same'], 1.0e-9, 'Cosine score of the parallel candidate.' );
		$this->assertEqualsWithDelta( 0.0, $ranked['orthogonal'], 1.0e-9, 'Cosine score of the orthogonal candidate.' );
		$this->assertEqualsWithDelta( -1.0, $ranked['opposite'], 1.0e-9, 'Cosine score of the opposite candidate.' );
		$this->assertSame( Vector_Ranker::rank( $query, $this->candidates(), Vector_Math::METRIC_COSINE ), $ranked, 'Cosine is the default metric.' );

		// 'same' is (2, 0) so its dot product (2.0) beats 'close' (1.0).
		$ranked = Vector_Ranker::rank( $query, $this->candidates(), Vector_Math::METRIC_DOT_PRODUCT );

		$this->assertSame( array( 'same', 'close', 'orthogonal', 'opposite' ), array_keys( $ranked ), 'Dot product sorts descending.' );
		$this->assertEqualsWithDelta( 2.0, $ranked['same'], 1.0e-9, 'Dot product is magnitude-sensitive.' );

		// Distances from (1, 0): close 0.5, same 1.0, orthogonal sqrt(2), opposite 2.0.
		$ranked = Vector_Ranker::rank( $query, $this->candidates(), Vector_Math::METRIC_EUCLIDEAN );

		$this->assertSame( array( 'close', 'same', 'orthogonal', 'opposite' ), array_keys( $ranked ), 'Euclidean sorts ascending, nearest first.' );
		$this->assertEqualsWithDelta( 0.5, $ranked['close'], 1.0e-9, 'Euclidean distance of the nearest candidate.' );
		$this->assertEqualsWithDelta( 2.0, $ranked['opposite'], 1.0e-9, 'Euclidean distance of the farthest candidate.' );

		$this->assertSame( array(), Vector_Ranker::rank( $query, array() ), 'An empty candidate set ranks to an empty array.' );
	}

	/**
	 * Tests that a limit truncates after sorting and that integer keys (row or post IDs) survive.
	 *
	 * @since 1.4.0
	 */
	public function test_rank_applies_limit_and_preserves_keys(): void {
		$query = array( 1.0, 0.0 );

		$this->assertSame( array( 'same', 'close' ), array_keys( Vector_Ranker::rank( $query, $this->candidates(), Vector_Math::METRIC_COSINE, 2 ) ), 'The limit applies after sorting.' );
		$this->assertCount( 4, Vector_Ranker::rank( $query, $this->candidates(), Vector_Math::METRIC_COSINE, 100 ), 'A limit larger than the set returns everything.' );

		$this->assertSame(
			array( 7, 42 ),
			array_keys(
				Vector_Ranker::rank(
					$query,
					array(
						42 => array( 0.0, 1.0 ),
						7  => array( 1.0, 0.0 ),
					)
				)
			),
			'Integer keys survive ranking.'
		);

		$this->assertSame(
			array( 7, 42 ),
			array_keys(
				Vector_Ranker::rank(
					$query,
					array(
						42 => array( 0.0, 1.0 ),
						7  => array( 1.0, 0.0 ),
						5  => array( -1.0, 0.0 ),
					),
					Vector_Math::METRIC_COSINE,
					2
				)
			),
			'The slice must not reindex integer keys.'
		);

		// Nearest-centroid classification: rank label centroids against a new vector.
		$centroids = array(
			'sports'  => Vector_Math::centroid( array( array( 1.0, 0.1 ), array( 0.9, 0.0 ) ) ),
			'cooking' => Vector_Math::centroid( array( array( 0.0, 1.0 ), array( 0.1, 0.9 ) ) ),
		);

		$this->assertSame( array( 'sports' ), array_keys( Vector_Ranker::rank( array( 0.8, 0.2 ), $centroids, Vector_Math::METRIC_COSINE, 1 ) ), 'Nearest centroid wins.' );
	}

	/**
	 * Tests that invalid ranking input is rejected.
	 *
	 * @since 1.4.0
	 *
	 * @dataProvider data_invalid_rankings
	 *
	 * @param list<float>                     $query           Query vector.
	 * @param array<int|string, mixed>|null   $candidates      Candidates, or null for the standard set.
	 * @param string                          $metric          Metric.
	 * @param int|null                        $limit           Limit.
	 * @param string|null                     $message_pattern Pattern the exception message must match, or null.
	 */
	public function test_rank_rejects_invalid_input( array $query, ?array $candidates, string $metric, ?int $limit, ?string $message_pattern ): void {
		$this->expectException( InvalidArgumentException::class );

		if ( null !== $message_pattern ) {
			$this->expectExceptionMessageMatches( $message_pattern );
		}

		Vector_Ranker::rank( $query, $candidates ?? $this->candidates(), $metric, $limit );
	}

	/**
	 * Provides invalid ranking input.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, array{0: list<float>, 1: array<int|string, mixed>|null, 2: string, 3: int|null, 4: string|null}> Test cases.
	 */
	public function data_invalid_rankings(): array {
		return array(
			'unknown metric is named'         => array( array( 1.0, 0.0 ), null, 'manhattan', null, '/manhattan/' ),
			'non-positive limit'              => array( array( 1.0, 0.0 ), null, Vector_Math::METRIC_COSINE, 0, null ),
			'non-array candidate is named'    => array( array( 1.0, 0.0 ), array( 'broken' => 'not a vector' ), Vector_Math::METRIC_COSINE, null, '/broken/' ),
			'mismatched candidate dimensions' => array(
				array( 1.0, 0.0 ),
				array(
					'ok'  => array( 1.0, 0.0 ),
					'bad' => array( 1.0, 0.0, 0.0 ),
				),
				Vector_Math::METRIC_COSINE,
				null,
				null,
			),
			'invalid query'                   => array( array(), null, Vector_Math::METRIC_COSINE, null, null ),
		);
	}
}
