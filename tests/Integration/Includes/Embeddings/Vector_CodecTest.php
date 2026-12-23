<?php
/**
 * Tests for the embedding vector codec.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings;

use InvalidArgumentException;
use WP_UnitTestCase;
use WordPress\AI\Embeddings\Vector_Codec;
use WordPress\AI\Embeddings\Vector_Math;

/**
 * Vector_Codec test case.
 *
 * @since 1.4.0
 *
 * @covers \WordPress\AI\Embeddings\Vector_Codec
 */
class Vector_CodecTest extends WP_UnitTestCase {

	/**
	 * Tests the float32 layout and that vectors, including the float32 boundary, survive a round trip.
	 *
	 * @since 1.4.0
	 */
	public function test_pack_layout_and_round_trip(): void {
		$this->assertSame( 3 * Vector_Codec::BYTES_PER_COMPONENT, strlen( Vector_Codec::pack( array( 0.1, -0.2, 0.3 ) ) ), 'Four bytes per component.' );

		// Little-endian float32, the layout MariaDB's VECTOR type uses.
		$this->assertSame( "\x00\x00\x80\x3f", Vector_Codec::pack( array( 1.0 ) ), 'Packs 1.0 as little-endian float32.' );
		$this->assertSame( "\x00\x00\x00\xc0", Vector_Codec::pack( array( -2 ) ), 'Packs an integer component as little-endian float32.' );

		Vector_Codec::validate( array( 1, 2.5, -3 ) );

		$vector  = array( 0.123456789, -0.987654321, 42.0, 1.0e-5, 0 );
		$decoded = Vector_Codec::unpack( Vector_Codec::pack( $vector ), count( $vector ) );

		$this->assertCount( count( $vector ), $decoded, 'Round trip keeps the length.' );
		foreach ( $vector as $index => $value ) {
			$this->assertIsFloat( $decoded[ $index ], "Component {$index} decodes as a float." );
			$this->assertEqualsWithDelta( (float) $value, $decoded[ $index ], 1.0e-6, "Component {$index} survives within float32 precision." );
		}

		$boundary = Vector_Codec::unpack( Vector_Codec::pack( array( Vector_Codec::MAX_MAGNITUDE, -Vector_Codec::MAX_MAGNITUDE ) ), 2 );

		$this->assertTrue( is_finite( $boundary[0] ), 'The positive float32 boundary must not pack to INF.' );
		$this->assertTrue( is_finite( $boundary[1] ), 'The negative float32 boundary must not pack to INF.' );
	}

	/**
	 * Tests that invalid input is rejected.
	 *
	 * Values beyond float32 range are finite as PHP float64 values, so an `is_finite()` check passes
	 * them, but they round to `INF` on the way into four bytes. The write used to report success and
	 * the row was then unreadable on every subsequent read.
	 *
	 * The codec is pure, so the cases run in one test with a per-case message.
	 *
	 * @since 1.4.0
	 */
	public function test_rejects_invalid_input(): void {
		foreach ( $this->data_invalid_input() as $name => $case ) {
			$operation = $case[0];
			$message   = $case[1] ?? null;

			try {
				$operation();
				$this->fail( "{$name}: expected InvalidArgumentException." );
			} catch ( InvalidArgumentException $e ) {
				if ( null === $message ) {
					$this->addToAssertionCount( 1 );
				} else {
					$this->assertStringContainsString( $message, $e->getMessage(), $name );
				}
			}
		}
	}

	/**
	 * Provides operations on invalid input.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, array{0: callable, 1?: string}> Test cases.
	 */
	public function data_invalid_input(): array {
		$validate = static function ( $vector ): callable {
			return static function () use ( $vector ): void {
				Vector_Codec::validate( $vector );
			};
		};

		return array(
			'validate: not an array'           => array( $validate( 'abc' ) ),
			'validate: empty'                  => array( $validate( array() ) ),
			'validate: associative'            => array( $validate( array( 'x' => 1.0 ) ) ),
			'validate: non-sequential'         => array(
				$validate(
					array(
						1 => 1.0,
						2 => 2.0,
					)
				),
			),
			'validate: string value'           => array( $validate( array( 1.0, '2' ) ) ),
			'validate: null value'             => array( $validate( array( 1.0, null ) ) ),
			'validate: NAN'                    => array( $validate( array( 1.0, NAN ) ) ),
			'validate: INF'                    => array( $validate( array( INF ) ) ),
			'validate: just above float32 max' => array( $validate( array( 0.1, 3.5e38 ) ), 'outside the range representable as float32' ),
			'validate: just below float32 min' => array( $validate( array( 0.1, -3.5e38 ) ), 'outside the range representable as float32' ),
			'pack: far outside float32 range'  => array(
				static function (): void {
					Vector_Codec::pack( array( 1.0e300 ) );
				},
			),
			'unpack: wrong byte length'        => array(
				static function (): void {
					Vector_Codec::unpack( Vector_Codec::pack( array( 1.0, 2.0 ) ), 3 );
				},
			),
			'unpack: zero dimensions'          => array(
				static function (): void {
					Vector_Codec::unpack( '', 0 );
				},
			),
			'hamming: mismatched code lengths' => array(
				// `^` on two strings truncates to the shorter operand, so an unchecked mismatch would understate the distance.
				static function (): void {
					Vector_Codec::hamming(
						Vector_Codec::pack_coarse( array_fill( 0, 16, 1.0 ) ),
						Vector_Codec::pack_coarse( array_fill( 0, 8, 1.0 ) )
					);
				},
			),
		);
	}

	/**
	 * Tests the coarse code: one bit per component, zero padding, realistic sizes, and derivability.
	 *
	 * The 32x reduction against the float32 form is the entire reason the column exists, and the
	 * result has to fit the column that keeps it inline in the clustered index. The code is a
	 * disposable index rather than a second copy of the data, so it has to be derivable from the blob.
	 *
	 * @since 1.4.0
	 */
	public function test_pack_coarse(): void {
		// Signs positive, negative, positive, negative, zero, negative, negative, positive give
		// the bit pattern 10100001, which is 0xA1.
		$code = Vector_Codec::pack_coarse( array( 0.5, -0.5, 2.0, -2.0, 0.0, -0.1, -9.0, 0.001 ) );

		$this->assertSame( 1, strlen( $code ), 'Eight components pack into one byte.' );
		$this->assertSame( 'a1', bin2hex( $code ), 'One bit per component, most significant bit first.' );

		// Three positive components fill the top three bits and pad the rest, giving 0xE0.
		$this->assertSame( 'e0', bin2hex( Vector_Codec::pack_coarse( array( 1.0, 1.0, 1.0 ) ) ), 'The final byte is zero-padded.' );

		// Nine components spill into a second byte whose single bit is the high one.
		$code = Vector_Codec::pack_coarse( array_fill( 0, 9, 1.0 ) );
		$this->assertSame( 2, strlen( $code ), 'Nine components spill into a second byte.' );
		$this->assertSame( 'ff80', bin2hex( $code ), 'The spilled bit is the high one.' );

		foreach ( array(
			1536 => 192,
			4096 => 512,
		) as $dimensions => $coarse_bytes ) {
			$vector = array_fill( 0, $dimensions, 0.1 );

			$this->assertSame( $coarse_bytes, strlen( Vector_Codec::pack_coarse( $vector ) ), "Coarse size at {$dimensions} dims." );
			$this->assertSame( $dimensions * 4, strlen( Vector_Codec::pack( $vector ) ), "Float32 size at {$dimensions} dims." );
			$this->assertLessThanOrEqual( Vector_Codec::MAX_COARSE_BYTES, $coarse_bytes, "Coarse code at {$dimensions} dims fits the column." );
		}

		$vector = array( 0.25, -0.75, 1.5, -0.001, 0.0, 3.0, -2.5, 0.125 );

		$this->assertSame(
			bin2hex( Vector_Codec::pack_coarse( $vector ) ),
			bin2hex( Vector_Codec::pack_coarse( Vector_Codec::unpack( Vector_Codec::pack( $vector ), 8 ) ) ),
			'The coarse code can be recomputed from the stored float32 bytes.'
		);
	}

	/**
	 * Tests the Hamming distance, and that it orders candidates the way exact cosine does.
	 *
	 * This is the property the two-phase search depends on: the shortlist has to actually contain
	 * the nearest vectors.
	 *
	 * @since 1.4.0
	 */
	public function test_hamming_distance_tracks_cosine_ranking(): void {
		$a = Vector_Codec::pack_coarse( array( 1.0, 1.0, 1.0, 1.0 ) );

		$this->assertSame( 0, Vector_Codec::hamming( $a, Vector_Codec::pack_coarse( array( 1.0, 1.0, 1.0, 1.0 ) ) ), 'Identical codes.' );
		$this->assertSame( 4, Vector_Codec::hamming( $a, Vector_Codec::pack_coarse( array( -1.0, -1.0, -1.0, -1.0 ) ) ), 'Opposite codes.' );
		$this->assertSame( 1, Vector_Codec::hamming( $a, Vector_Codec::pack_coarse( array( 1.0, -1.0, 1.0, 1.0 ) ) ), 'One differing bit.' );

		$dimensions = 256;

		// Deterministic rather than seeded-random: cos() over an irrational step gives a well-spread
		// mix of signs and magnitudes with no component at zero, which matters because flipping the
		// sign of a zero would not change the code.
		$query = array();
		for ( $i = 0; $i < $dimensions; $i++ ) {
			$query[] = cos( $i * 1.7 );
		}

		$this->assertNotContains( 0.0, $query, 'No component may be zero for a sign flip to be observable.' );

		// Candidates progressively less like the query, by flipping the sign of more components.
		$candidates = array();
		foreach ( array( 0, 16, 64, 128 ) as $flips ) {
			$candidate = $query;
			for ( $i = 0; $i < $flips; $i++ ) {
				$candidate[ $i ] = -$candidate[ $i ];
			}
			$candidates[ $flips ] = $candidate;
		}

		$query_code = Vector_Codec::pack_coarse( $query );
		$distances  = array();
		$cosines    = array();

		foreach ( $candidates as $flips => $candidate ) {
			$distances[ $flips ] = Vector_Codec::hamming( $query_code, Vector_Codec::pack_coarse( $candidate ) );
			$cosines[ $flips ]   = Vector_Math::cosine_similarity( $query, $candidate );
		}

		foreach ( array( 0, 16, 64, 128 ) as $flips ) {
			$this->assertSame( $flips, $distances[ $flips ], "Distance equals the {$flips} flipped components." );
		}

		arsort( $cosines );
		asort( $distances );

		$this->assertSame( array_keys( $cosines ), array_keys( $distances ), 'Hamming order matches exact cosine order.' );
	}
}
