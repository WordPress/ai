<?php
/**
 * Unit tests for the C2PA Monitor Cbor_Decoder.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\C2pa_Monitor
 */

declare( strict_types=1 );

namespace WordPress\AI\Tests\Integration\Includes\Experiments\C2pa_Monitor;

use WP_UnitTestCase;
use WordPress\AI\Experiments\C2pa_Monitor\Cbor_Decoder;

require_once __DIR__ . '/Fixtures.php';

/**
 * Verifies Cbor_Decoder decodes the CBOR subset used by C2PA and rejects
 * malformed or hostile input with an \UnexpectedValueException.
 *
 * @since 1.6.0
 */
class Cbor_DecoderTest extends WP_UnitTestCase {
	/**
	 * Decodes $hex with a fresh decoder.
	 *
	 * @param string $hex CBOR bytes as hex.
	 * @return mixed
	 */
	private function decode_hex( string $hex ) {
		return ( new Cbor_Decoder() )->decode( (string) hex2bin( $hex ) );
	}

	/**
	 * RFC 8949 Appendix A examples for the supported types.
	 *
	 * @return array<string, array{0: string, 1: mixed}>
	 */
	private function rfc_examples(): array {
		return array(
			'zero'            => array( '00', 0 ),
			'small uint'      => array( '17', 23 ),
			'uint8'           => array( '1818', 24 ),
			'uint16'          => array( '1903e8', 1000 ),
			'uint32'          => array( '1a000f4240', 1000000 ),
			'uint64'          => array( '1b000000e8d4a51000', 1000000000000 ),
			'negative'        => array( '20', -1 ),
			'negative uint16' => array( '3903e7', -1000 ),
			'false'           => array( 'f4', false ),
			'true'            => array( 'f5', true ),
			'null'            => array( 'f6', null ),
			'undefined'       => array( 'f7', null ),
			'half float'      => array( 'f93e00', 1.5 ),
			'half subnormal'  => array( 'f90001', 5.960464477539063e-8 ),
			'half negative'   => array( 'f9c400', -4.0 ),
			'half infinity'   => array( 'f97c00', INF ),
			'simple value'    => array( 'f0', null ),
			'one-byte simple' => array( 'f820', null ),
			'single float'    => array( 'fa47c35000', 100000.0 ),
			'double float'    => array( 'fb3ff199999999999a', 1.1 ),
			'empty text'      => array( '60', '' ),
			'text'            => array( '6449455446', 'IETF' ),
			'utf8 text'       => array( '62c3bc', "\u{00fc}" ),
			'bytes'           => array( '4401020304', "\x01\x02\x03\x04" ),
			'array'           => array( '83010203', array( 1, 2, 3 ) ),
			'nested array'    => array( '8301820203820405', array( 1, array( 2, 3 ), array( 4, 5 ) ) ),
			'map'             => array(
				'a26161016162820203',
				array(
					'a' => 1,
					'b' => array( 2, 3 ),
				),
			),
			'int keyed map'   => array(
				'a201020304',
				array(
					1 => 2,
					3 => 4,
				),
			),
			'date tag'        => array( 'c074323031332d30332d32315432303a30343a30305a', '2013-03-21T20:04:00Z' ),
			'nested tags'     => array( 'd818d8184101', "\x01" ),
			'uint64 > max'    => array( '1bffffffffffffffff', 18446744073709551615.0 ),
			'negint64 < min'  => array( '3bffffffffffffffff', -18446744073709551616.0 ),
		);
	}

	/**
	 * Supported items decode to their PHP equivalents.
	 *
	 * The decoder is a pure function, so the examples run in one test, each
	 * with its own assertion message.
	 */
	public function test_decodes_rfc_examples(): void {
		foreach ( $this->rfc_examples() as $name => [ $hex, $expected ] ) {
			$this->assertSame( $expected, $this->decode_hex( $hex ), "RFC example '{$name}' decoded incorrectly." );
		}
	}

	/**
	 * A half-precision NaN decodes to NAN, and only the bytes in
	 * [offset, offset + length) are read.
	 */
	public function test_decodes_nan_and_offset_window(): void {
		$this->assertNan( $this->decode_hex( 'f97e00' ), 'Half-precision NaN should decode to NAN.' );

		$bytes = 'junk' . Fixtures::cbor( array( 'action' => 'c2pa.created' ) ) . 'trailer';
		$value = ( new Cbor_Decoder() )->decode( $bytes, 4, strlen( $bytes ) - 4 - strlen( 'trailer' ) );

		$this->assertSame( array( 'action' => 'c2pa.created' ), $value, 'Only the offset/length window should be decoded.' );
	}

	/**
	 * Malformed, hostile and out-of-range inputs.
	 *
	 * @return array<string, array{0: string, 1?: int, 2?: int|null}>
	 */
	private function malformed_inputs(): array {
		return array(
			'truncated uint16'          => array( '19 03' ),
			'huge declared text length' => array( '7a ffffffff 41' ),
			'huge declared array count' => array( '9a ffffffff 01' ),
			'map count past data'       => array( 'a2 0101' ),
			'invalid utf8 text'         => array( '62 c328' ),
			'reserved argument'         => array( '1c' ),
			'reserved simple value'     => array( 'fc' ),
			'indefinite text'           => array( '7f 6161 ff' ),
			'indefinite array'          => array( '9f 01 ff' ),
			'break outside container'   => array( 'ff' ),
			'truncated double'          => array( 'fb 3ff1' ),
			'byte string past data'     => array( '5a 00010000 00' ),
			'array map key'             => array( 'a1 8101 01' ),
			'missing array item'        => array( '82 01' ),
			'excessive nesting'         => array( str_repeat( '81', 200 ) . '01' ),
			'too many items'            => array( '9a00002711' . str_repeat( '00', 10001 ) ),
			'empty input'               => array( '' ),
			'length past end'           => array( '01', 0, 2 ),
			'offset at end'             => array( '01', 1, null ),
		);
	}

	/**
	 * Malformed input, excessive nesting or item counts, and empty or
	 * out-of-range windows raise \UnexpectedValueException rather than a PHP error.
	 *
	 * The decoder is a pure function, so the cases run in one test, each
	 * with its own assertion message.
	 */
	public function test_rejects_malformed_input(): void {
		foreach ( $this->malformed_inputs() as $name => $case ) {
			$hex    = $case[0];
			$offset = $case[1] ?? 0;
			$length = $case[2] ?? null;

			try {
				( new Cbor_Decoder() )->decode( (string) hex2bin( str_replace( ' ', '', $hex ) ), $offset, $length );
				$this->fail( "Malformed input '{$name}' should raise \\UnexpectedValueException." );
			} catch ( \UnexpectedValueException $e ) {
				$this->assertMatchesRegularExpression( '/\S/', $e->getMessage(), "Malformed input '{$name}' should explain the failure." );
			}
		}
	}
}
