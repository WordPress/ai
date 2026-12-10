<?php
/**
 * Unit tests for the C2PA Monitor Format_Detector.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\C2pa_Monitor
 */

declare( strict_types=1 );

namespace WordPress\AI\Tests\Integration\Includes\Experiments\C2pa_Monitor;

use WP_UnitTestCase;
use WordPress\AI\Experiments\C2pa_Monitor\Format_Detector;

require_once __DIR__ . '/Fixtures.php';

/**
 * Exercises Format_Detector across each supported container, plus negatives.
 *
 * @since 1.5.0
 */
class Format_DetectorTest extends WP_UnitTestCase {
	/**
	 * Temporary directory created per test.
	 *
	 * @var string
	 */
	private string $tmp_dir = '';

	/**
	 * {@inheritDoc}
	 */
	public function setUp(): void {
		parent::setUp();
		$this->tmp_dir = sys_get_temp_dir() . '/wpai-c2pa-detector-' . uniqid( '', true );
		mkdir( $this->tmp_dir, 0700, true );
	}

	/**
	 * {@inheritDoc}
	 */
	public function tearDown(): void {
		if ( '' !== $this->tmp_dir && is_dir( $this->tmp_dir ) ) {
			foreach ( glob( $this->tmp_dir . '/*' ) ?: array() as $f ) {
				@unlink( $f );
			}
			@rmdir( $this->tmp_dir );
		}
		parent::tearDown();
	}

	/**
	 * Format detection returns the expected magic-bytes label.
	 */
	public function test_detect_format_recognizes_supported_containers(): void {
		$jpeg = $this->tmp_dir . '/sample.jpg';
		$png  = $this->tmp_dir . '/sample.png';
		$webp = $this->tmp_dir . '/sample.webp';
		$text = $this->tmp_dir . '/sample-text.jpg';

		Fixtures::write_jpeg_without_c2pa( $jpeg );
		Fixtures::write_png_without_c2pa( $png );
		Fixtures::write_webp_without_c2pa( $webp );
		Fixtures::write_text_as_jpeg( $text );

		$detector = new Format_Detector();

		$this->assertSame( 'jpeg', $detector->detect_format( $jpeg ) );
		$this->assertSame( 'png', $detector->detect_format( $png ) );
		$this->assertSame( 'webp', $detector->detect_format( $webp ) );
		$this->assertNull( $detector->detect_format( $text ) );
		$this->assertNull( $detector->detect_format( $this->tmp_dir . '/missing.jpg' ) );
	}

	/**
	 * Synthetic manifests are located in every supported container:
	 * single- and multi-segment JPEG/APP11 (also when surrounded by other
	 * APP segments, or many APP segments under the JPEG_MAX_SEGMENTS cap),
	 * PNG/caBX, simple and extended WebP, and odd-length WebP payloads that
	 * need a pad byte. A continuation segment too short to hold the 16-byte
	 * prefix is skipped.
	 */
	public function test_find_manifest_locates_synthetic_manifests(): void {
		$detector = new Format_Detector();

		$path    = $this->tmp_dir . '/with-c2pa.jpg';
		$payload = Fixtures::synthetic_manifest_payload( 256 );
		Fixtures::write_jpeg_with_c2pa( $path, $payload );
		$location = $detector->find_manifest_location( $path, 'jpeg' );
		$this->assertIsArray( $location, 'JPEG/APP11 manifest should be located.' );
		$this->assertSame( 'jpeg', $location['format'] );
		$this->assertSame( 'APP11/JUMBF', $location['container'] );
		$this->assertSame( strlen( Fixtures::build_c2pa_jumbf_store( $payload ) ), $location['total_length'] );
		$this->assertCount( 1, $location['segments'] );

		$path          = $this->tmp_dir . '/multi.jpg';
		$payload       = Fixtures::synthetic_manifest_payload( 600 );
		$segment_count = 3;
		Fixtures::write_jpeg_with_c2pa_multi_segment( $path, $payload, $segment_count );
		$location = $detector->find_manifest_location( $path, 'jpeg' );
		$this->assertIsArray( $location, 'Multi-segment JPEG manifest should be located.' );
		$this->assertSame( 'APP11/JUMBF', $location['container'] );
		$this->assertCount( $segment_count, $location['segments'], 'All APP11 segments sharing a box instance should be collected.' );
		$this->assertSame( strlen( Fixtures::build_c2pa_jumbf_store( $payload ) ), $location['total_length'], 'Multi-segment total should equal the sum of slices.' );

		$path    = $this->tmp_dir . '/interleaved.jpg';
		$payload = Fixtures::synthetic_manifest_payload( 256 );
		Fixtures::write_jpeg_with_app_segments_around_c2pa( $path, $payload );
		$location = $detector->find_manifest_location( $path, 'jpeg' );
		$this->assertIsArray( $location, 'C2PA should be located among APP0/APP1/APP2 segments.' );
		$this->assertSame( strlen( Fixtures::build_c2pa_jumbf_store( $payload ) ), $location['total_length'] );

		$path    = $this->tmp_dir . '/many-ok.jpg';
		$payload = Fixtures::synthetic_manifest_payload( 128 );
		Fixtures::write_jpeg_with_many_app_segments( $path, 100, $payload );
		$location = $detector->find_manifest_location( $path, 'jpeg' );
		$this->assertIsArray( $location, 'C2PA should be located after many APP segments under the cap.' );
		$this->assertSame( strlen( Fixtures::build_c2pa_jumbf_store( $payload ) ), $location['total_length'] );

		$path    = $this->tmp_dir . '/with-c2pa.png';
		$payload = Fixtures::synthetic_manifest_payload( 512 );
		Fixtures::write_png_with_c2pa( $path, $payload );
		$location = $detector->find_manifest_location( $path, 'png' );
		$this->assertIsArray( $location, 'PNG/caBX manifest should be located.' );
		$this->assertSame( 'PNG/caBX', $location['container'] );
		$this->assertSame( strlen( $payload ), $location['total_length'] );

		$path    = $this->tmp_dir . '/with-c2pa.webp';
		$payload = Fixtures::synthetic_manifest_payload( 384 );
		Fixtures::write_webp_with_c2pa( $path, $payload );
		$location = $detector->find_manifest_location( $path, 'webp' );
		$this->assertIsArray( $location, 'WebP/C2PA manifest should be located.' );
		$this->assertSame( 'WebP/C2PA', $location['container'] );
		$this->assertSame( strlen( $payload ), $location['total_length'] );

		$path    = $this->tmp_dir . '/ext.webp';
		$payload = Fixtures::synthetic_manifest_payload( 384 );
		Fixtures::write_webp_extended_with_c2pa( $path, $payload );
		$location = $detector->find_manifest_location( $path, 'webp' );
		$this->assertIsArray( $location, 'Extended WebP (VP8X + EXIF + C2PA + VP8L) manifest should be located.' );
		$this->assertSame( 'WebP/C2PA', $location['container'] );
		$this->assertSame( strlen( $payload ), $location['total_length'] );

		$path = $this->tmp_dir . '/odd.webp';
		Fixtures::write_webp_with_c2pa_odd_length( $path, str_repeat( 'X', 257 ), 'EXIFTRAILING' );
		$location = $detector->find_manifest_location( $path, 'webp' );
		$this->assertIsArray( $location, 'Odd-length WebP payload should be located.' );
		$this->assertSame( 257, $location['total_length'], 'Odd-length WebP should report the unpadded length.' );

		// A valid first segment followed by a continuation segment that is
		// too short to hold the 16-byte prefix (CI+En+Z+LBox+TBox).
		$jumbf      = Fixtures::build_c2pa_jumbf_store( str_repeat( 'A', 64 ) );
		$seg1_inner = 'JP' . pack( 'n', 1 ) . pack( 'N', 1 ) . $jumbf;
		$seg2_inner = 'JP' . pack( 'n', 1 ) . pack( 'N', 2 ) . substr( $jumbf, 0, 4 );
		$bytes      = "\xFF\xD8";
		$bytes     .= "\xFF\xEB" . pack( 'n', strlen( $seg1_inner ) + 2 ) . $seg1_inner;
		$bytes     .= "\xFF\xEB" . pack( 'n', strlen( $seg2_inner ) + 2 ) . $seg2_inner;
		$bytes     .= "\xFF\xDA\x00\x02";
		$bytes     .= "\xFF\xD9";
		$path       = $this->tmp_dir . '/short-cont.jpg';
		file_put_contents( $path, $bytes );
		$location = $detector->find_manifest_location( $path, 'jpeg' );
		$this->assertIsArray( $location, 'The first segment should be found despite a short continuation.' );
		$this->assertCount( 1, $location['segments'], 'A too-short continuation segment should be skipped.' );
	}

	/**
	 * Detection returns null without throwing for containers without C2PA,
	 * truncated JPEGs, generic (non-C2PA) JUMBF, and JPEGs over the segment
	 * cap even when a legitimate C2PA segment lives past the cap.
	 */
	public function test_find_manifest_returns_null_without_usable_manifest(): void {
		$detector = new Format_Detector();

		$jpeg = $this->tmp_dir . '/clean.jpg';
		$png  = $this->tmp_dir . '/clean.png';
		$webp = $this->tmp_dir . '/clean.webp';
		Fixtures::write_jpeg_without_c2pa( $jpeg );
		Fixtures::write_png_without_c2pa( $png );
		Fixtures::write_webp_without_c2pa( $webp );
		$this->assertNull( $detector->find_manifest_location( $jpeg, 'jpeg' ), 'Clean JPEG should return null.' );
		$this->assertNull( $detector->find_manifest_location( $png, 'png' ), 'Clean PNG should return null.' );
		$this->assertNull( $detector->find_manifest_location( $webp, 'webp' ), 'Clean WebP should return null.' );

		$path = $this->tmp_dir . '/trunc.jpg';
		Fixtures::write_jpeg_truncated( $path );
		$this->assertNull( $detector->find_manifest_location( $path, 'jpeg' ), 'Truncated JPEG should return null.' );

		$path = $this->tmp_dir . '/jumbf-other.jpg';
		Fixtures::write_jpeg_with_jumbf_non_c2pa( $path );
		$this->assertNull( $detector->find_manifest_location( $path, 'jpeg' ), 'Non-C2PA JUMBF should be ignored.' );

		$path = $this->tmp_dir . '/many.jpg';
		Fixtures::write_jpeg_with_many_app_segments( $path, 5050, Fixtures::synthetic_manifest_payload( 128 ) );
		$this->assertNull( $detector->find_manifest_location( $path, 'jpeg' ), 'Detection should bail past the JPEG segment cap.' );
	}

	/**
	 * Real signed JPEG (XCA.jpg, two APP11 segments): the reassembled total
	 * matches the LBox declared in the file's own JUMBF superbox header,
	 * which proves the slicer preserves the LBox/TBox prefix. A real JPEG
	 * with no APP11 segments (A.jpg) returns null.
	 */
	public function test_find_manifest_in_real_jpegs(): void {
		$path  = dirname( __DIR__, 4 ) . '/fixtures/c2pa/XCA.jpg';
		$plain = dirname( __DIR__, 4 ) . '/fixtures/c2pa/A.jpg';
		if ( ! is_file( $path ) || ! is_file( $plain ) ) {
			$this->markTestSkipped( 'XCA.jpg or A.jpg fixture not found.' );
		}

		$detector = new Format_Detector();
		$location = $detector->find_manifest_location( $path, 'jpeg' );

		$this->assertIsArray( $location );
		$this->assertSame( 'APP11/JUMBF', $location['container'] );

		// Read LBox from the file's first JUMBF superbox (segment 1, payload+8, 4 bytes uint32 BE).
		$fh = fopen( $path, 'rb' );
		$this->assertNotFalse( $fh );
		fseek( $fh, $location['segments'][0][0], SEEK_SET );
		$lbox_raw = fread( $fh, 4 );
		fclose( $fh );
		$this->assertIsString( $lbox_raw );
		$this->assertSame( 4, strlen( $lbox_raw ) );
		$unpacked = unpack( 'N', $lbox_raw );

		$this->assertSame( (int) $unpacked[1], $location['total_length'], 'Total should match the declared LBox.' );
		$this->assertSame( 126523, $location['total_length'] );

		$this->assertNull( $detector->find_manifest_location( $plain, 'jpeg' ), 'A.jpg has no manifest.' );
	}
}
