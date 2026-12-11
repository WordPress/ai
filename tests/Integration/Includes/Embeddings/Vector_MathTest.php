<?php
/**
 * Tests for the embedding vector arithmetic.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings;

use InvalidArgumentException;
use WP_UnitTestCase;
use WordPress\AI\Embeddings\Vector_Math;

/**
 * Vector_Math test case.
 *
 * @since 1.4.0
 *
 * @covers \WordPress\AI\Embeddings\Vector_Math
 */
class Vector_MathTest extends WP_UnitTestCase {

	/**
	 * Tests the dot product and norm against hand-computed values, including the zero vector.
	 *
	 * @since 1.4.0
	 */
	public function test_dot_product_and_norm(): void {
		// 1*4 + 2*5 + 3*6 = 32.
		$this->assertEqualsWithDelta( 32.0, Vector_Math::dot_product( array( 1, 2, 3 ), array( 4, 5, 6 ) ), 1.0e-9, 'Dot product of (1,2,3) and (4,5,6).' );
		$this->assertEqualsWithDelta( 0.0, Vector_Math::dot_product( array( 1.0, 0.0 ), array( 0.0, 1.0 ) ), 1.0e-9, 'Dot product of orthogonal vectors.' );

		$this->assertEqualsWithDelta( 5.0, Vector_Math::norm( array( 3, 4 ) ), 1.0e-9, 'Norm of a 3-4-5 vector.' );
		$this->assertEqualsWithDelta( 0.0, Vector_Math::norm( array( 0.0, 0.0 ) ), 1.0e-9, 'Norm of the zero vector.' );
	}

	/**
	 * Tests cosine similarity at its landmarks, at a hand-computed value, and against the normalized dot product.
	 *
	 * @since 1.4.0
	 */
	public function test_cosine_similarity(): void {
		$this->assertEqualsWithDelta( 0.0, Vector_Math::cosine_similarity( array( 1.0, 0.0 ), array( 0.0, 1.0 ) ), 1.0e-9, 'Orthogonal vectors.' );
		$this->assertEqualsWithDelta( 1.0, Vector_Math::cosine_similarity( array( 1.0, 2.0 ), array( 2.0, 4.0 ) ), 1.0e-9, 'Parallel vectors of different magnitudes: cosine ignores scale.' );
		$this->assertEqualsWithDelta( -1.0, Vector_Math::cosine_similarity( array( 1.0, 2.0 ), array( -1.0, -2.0 ) ), 1.0e-9, 'Antiparallel vectors.' );

		// The dot product of (1, 2, 3) and (4, 5, 6) is 32 and the norms are the roots of 14 and 77, so the cosine is 32 over the root of 1078.
		$this->assertEqualsWithDelta( 32.0 / sqrt( 1078.0 ), Vector_Math::cosine_similarity( array( 1, 2, 3 ), array( 4, 5, 6 ) ), 1.0e-9, 'Hand-computed non-landmark cosine.' );

		// The identity the ranking fast path relies on: normalize once, then dot.
		$a = array( 1.0, -2.0, 3.5, 0.25 );
		$b = array( -0.5, 4.0, 1.0, 2.0 );

		$this->assertEqualsWithDelta(
			Vector_Math::cosine_similarity( $a, $b ),
			Vector_Math::dot_product( Vector_Math::normalize( $a ), Vector_Math::normalize( $b ) ),
			1.0e-9,
			'Cosine of raw vectors equals the dot product of their unit forms.'
		);
	}

	/**
	 * Tests that a vector's similarity with itself is 1, and that rounding never reports more than 1.
	 *
	 * Comparing a vector against a scaled copy of itself makes the three sums round differently, and
	 * the raw quotient lands a few ulps above 1.0 (about 1.0000000000000013 for this fixture). The
	 * clamp is what brings it back; without it the upper-bound assertion fails.
	 *
	 * @since 1.4.0
	 */
	public function test_cosine_similarity_of_self_and_scaled_copy_is_one(): void {
		mt_srand( 20260902 );
		$vector = array();
		for ( $i = 0; $i < 1536; $i++ ) {
			$vector[] = mt_rand() / mt_getrandmax() * 2.0 - 1.0;
		}

		$this->assertEqualsWithDelta( 1.0, Vector_Math::cosine_similarity( $vector, $vector ), 1.0e-9, 'Similarity with itself.' );

		$scaled = array();
		foreach ( $vector as $value ) {
			$scaled[] = $value * 1.7;
		}

		$similarity = Vector_Math::cosine_similarity( $vector, $scaled );

		$this->assertLessThanOrEqual( 1.0, $similarity, 'Similarity is clamped to 1.' );
		$this->assertEqualsWithDelta( 1.0, $similarity, 1.0e-9, 'Similarity with a scaled copy.' );
	}

	/**
	 * Tests Euclidean distance with a 3-4-5 triangle, identical vectors, and symmetry.
	 *
	 * @since 1.4.0
	 */
	public function test_euclidean_distance(): void {
		$this->assertEqualsWithDelta( 5.0, Vector_Math::euclidean_distance( array( 0.0, 0.0 ), array( 3.0, 4.0 ) ), 1.0e-9, '3-4-5 triangle.' );
		$this->assertEqualsWithDelta( 0.0, Vector_Math::euclidean_distance( array( 1.5, -2.5 ), array( 1.5, -2.5 ) ), 1.0e-9, 'Identical vectors.' );
		$this->assertEqualsWithDelta(
			Vector_Math::euclidean_distance( array( 1, 2 ), array( 4, 6 ) ),
			Vector_Math::euclidean_distance( array( 4, 6 ), array( 1, 2 ) ),
			1.0e-9,
			'Distance is symmetric.'
		);
	}

	/**
	 * Tests that normalize() returns a float unit vector pointing the same way as the input.
	 *
	 * @since 1.4.0
	 */
	public function test_normalize(): void {
		$vector = array( 3.0, 4.0 );
		$unit   = Vector_Math::normalize( $vector );

		$this->assertSame( array( 0.6, 0.8 ), $unit, 'Unit vector of (3, 4).' );
		$this->assertEqualsWithDelta( 1.0, Vector_Math::norm( $unit ), 1.0e-9, 'Unit vector has norm 1.' );
		$this->assertEqualsWithDelta( 1.0, Vector_Math::cosine_similarity( $vector, $unit ), 1.0e-9, 'Unit vector points the same way.' );

		$this->assertSame( array( 1.0, 0.0, 0.0 ), Vector_Math::normalize( array( 2, 0, 0 ) ), 'Integer input yields a float list of the same length.' );
	}

	/**
	 * Tests the centroid: component-wise mean, a single vector, and string-keyed input.
	 *
	 * @since 1.4.0
	 */
	public function test_centroid(): void {
		$this->assertSame(
			array( 2.0, 2.0 ),
			Vector_Math::centroid(
				array(
					array( 0.0, 0.0 ),
					array( 2.0, 4.0 ),
					array( 4.0, 2.0 ),
				)
			),
			'Centroid is the component-wise mean.'
		);

		$this->assertSame( array( 1.0, 2.0, 3.0 ), Vector_Math::centroid( array( array( 1, 2, 3 ) ) ), 'Centroid of one vector is that vector, as floats.' );

		$this->assertSame(
			array( 2.0, 2.0 ),
			Vector_Math::centroid(
				array(
					'first'  => array( 1.0, 1.0 ),
					'second' => array( 3.0, 3.0 ),
				)
			),
			'Centroid ignores outer keys.'
		);
	}

	/**
	 * Tests that invalid operands are rejected.
	 *
	 * The arithmetic is pure, so the cases run in one test with a per-case message.
	 *
	 * @since 1.4.0
	 */
	public function test_rejects_invalid_operands(): void {
		foreach ( $this->data_invalid_operations() as $name => $case ) {
			$operation       = $case[0];
			$message_pattern = $case[1] ?? null;

			try {
				$operation();
				$this->fail( "{$name}: expected InvalidArgumentException." );
			} catch ( InvalidArgumentException $e ) {
				if ( null === $message_pattern ) {
					$this->addToAssertionCount( 1 );
				} else {
					$this->assertMatchesRegularExpression( $message_pattern, $e->getMessage(), $name );
				}
			}
		}
	}

	/**
	 * Provides operations on invalid operands.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, array{0: callable, 1?: string}> Test cases.
	 */
	public function data_invalid_operations(): array {
		return array(
			'dot product mismatch names both lengths' => array(
				static function (): void {
					Vector_Math::dot_product( array( 1, 2, 3 ), array( 1, 2 ) );
				},
				'/3.*2/',
			),
			'dot product non-numeric component'       => array(
				static function (): void {
					Vector_Math::dot_product( array( 1, 'two' ), array( 1, 2 ) );
				},
			),
			'norm of empty vector'                    => array(
				static function (): void {
					Vector_Math::norm( array() );
				},
			),
			'cosine of zero vector'                   => array(
				static function (): void {
					Vector_Math::cosine_similarity( array( 0.0, 0.0 ), array( 1.0, 1.0 ) );
				},
			),
			'cosine mismatched dimensions'            => array(
				static function (): void {
					Vector_Math::cosine_similarity( array( 1.0 ), array( 1.0, 1.0 ) );
				},
			),
			'euclidean mismatched dimensions'         => array(
				static function (): void {
					Vector_Math::euclidean_distance( array( 1.0, 2.0, 3.0 ), array( 1.0, 2.0 ) );
				},
			),
			'normalize zero vector'                   => array(
				static function (): void {
					Vector_Math::normalize( array( 0, 0, 0 ) );
				},
			),
			'centroid of empty set'                   => array(
				static function (): void {
					Vector_Math::centroid( array() );
				},
			),
			'centroid mismatched dimensions'          => array(
				static function (): void {
					Vector_Math::centroid( array( array( 1.0, 2.0 ), array( 1.0, 2.0, 3.0 ) ) );
				},
			),
			'centroid non-array member'               => array(
				static function (): void {
					Vector_Math::centroid( array( array( 1.0, 2.0 ), 'not a vector' ) );
				},
			),
		);
	}
}
