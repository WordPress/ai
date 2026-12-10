<?php
/**
 * Unit tests for the C2PA Monitor Record.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\C2pa_Monitor
 */

declare( strict_types=1 );

namespace WordPress\AI\Tests\Integration\Includes\Experiments\C2pa_Monitor;

use WP_UnitTestCase;
use WordPress\AI\Experiments\C2pa_Monitor\C2pa_Monitor;
use WordPress\AI\Experiments\C2pa_Monitor\Record;

/**
 * Verifies the Record contract: roundtrip integrity, default-fill behavior on
 * missing keys, JSON storage format, and graceful handling of corrupt or
 * absent postmeta.
 *
 * @since 1.5.0
 */
class RecordTest extends WP_UnitTestCase {
	/**
	 * Creates a fresh attachment post and returns its ID.
	 *
	 * Using a real post (rather than an arbitrary integer) keeps the
	 * postmeta operations behaving the way they do in production.
	 *
	 * @return int
	 */
	private function make_attachment_id(): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post_title'  => 'c2pa-monitor-record-fixture',
			)
		);
		return (int) $post_id;
	}

	/**
	 * store() persists records that load back with the same shape (an empty
	 * array is default-filled), as a JSON string rather than a serialize()
	 * blob, and writes the lightweight sort meta key alongside.
	 */
	public function test_store_persists_records(): void {
		// Storing a fully populated record and loading it returns the same shape.
		$id     = $this->make_attachment_id();
		$record = array(
			'schema_version' => C2pa_Monitor::SCHEMA_VERSION,
			'captured_at'    => '2026-04-22T10:00:00Z',
			'duration_ms'    => 42,
			'source'         => array(
				'attachment_id'          => $id,
				'original_path_relative' => '2026/04/sample.jpg',
				'size_bytes'             => 12345,
				'mime'                   => 'image/jpeg',
			),
			'traditional'    => array(
				'exif' => array( 'Make' => 'Canon' ),
				'iptc' => array(),
				'xmp'  => array(),
			),
			'c2pa'           => array(
				'present'      => true,
				'format'       => 'jpeg',
				'container'    => 'APP11/JUMBF',
				'sha256'       => str_repeat( 'a', 64 ),
				'bytes_length' => 1024,
				'sidecar_path' => 'ai-c2pa/' . $id . '.jpeg.c2pa',
			),
			'errors'         => array(),
		);

		$this->assertTrue( Record::store( $id, $record ) );

		$loaded = Record::load( $id );
		$this->assertIsArray( $loaded );
		$this->assertSame( $record['schema_version'], $loaded['schema_version'] );
		$this->assertSame( $record['captured_at'], $loaded['captured_at'] );
		$this->assertSame( $record['duration_ms'], $loaded['duration_ms'] );
		$this->assertSame( $record['source'], $loaded['source'] );
		$this->assertSame( $record['traditional'], $loaded['traditional'] );
		$this->assertSame( $record['c2pa'], $loaded['c2pa'] );
		$this->assertSame( $record['errors'], $loaded['errors'] );

		$this->assertArrayHasKey( '@context', $loaded, 'Record must embed @context for JSON-LD linkability.' );
		$this->assertIsArray( $loaded['@context'] );
		$this->assertContains( 'https://schema.org/', $loaded['@context'] );
		$this->assertContains( C2pa_Monitor::CONTEXT_URL, $loaded['@context'] );

		// Storing an empty array fills every required key with its documented
		// default.
		$id = $this->make_attachment_id();

		$this->assertTrue( Record::store( $id, array() ) );

		$loaded = Record::load( $id );
		$this->assertIsArray( $loaded );

		$this->assertSame( C2pa_Monitor::SCHEMA_VERSION, $loaded['schema_version'] );
		$this->assertIsString( $loaded['captured_at'] );
		$this->assertNotEmpty( $loaded['captured_at'] );
		$this->assertSame( 0, $loaded['duration_ms'] );

		$this->assertIsArray( $loaded['source'] );
		$this->assertSame( 0, $loaded['source']['attachment_id'] );
		$this->assertSame( '', $loaded['source']['original_path_relative'] );
		$this->assertSame( 0, $loaded['source']['size_bytes'] );
		$this->assertSame( '', $loaded['source']['mime'] );

		$this->assertIsArray( $loaded['traditional'] );
		$this->assertSame( array(), $loaded['traditional']['exif'] );
		$this->assertSame( array(), $loaded['traditional']['iptc'] );
		$this->assertSame( array(), $loaded['traditional']['xmp'] );

		$this->assertIsArray( $loaded['c2pa'] );
		$this->assertFalse( $loaded['c2pa']['present'] );
		$this->assertNull( $loaded['c2pa']['format'] );

		$this->assertSame( array(), $loaded['errors'] );

		$this->assertArrayHasKey( '@context', $loaded, 'Default-filled record must embed @context.' );
		$this->assertIsArray( $loaded['@context'] );
		$this->assertContains( C2pa_Monitor::CONTEXT_URL, $loaded['@context'] );

		// The persisted postmeta value is a JSON string, not a serialize() blob.
		// REST APIs and downstream tooling rely on JSON shape.
		$id = $this->make_attachment_id();

		Record::store(
			$id,
			array(
				'duration_ms' => 7,
				'source'      => array(
					'attachment_id' => $id,
					'mime'          => 'image/png',
				),
			)
		);

		$raw = get_post_meta( $id, C2pa_Monitor::POSTMETA_KEY, true );
		$this->assertIsString( $raw );
		$this->assertNotEmpty( $raw );

		$unslashed = wp_unslash( $raw );
		$this->assertSame( '{', substr( $unslashed, 0, 1 ) );
		$decoded = json_decode( $unslashed, true );
		$this->assertIsArray( $decoded );
		$this->assertSame( 7, $decoded['duration_ms'] );
		$this->assertSame( 'image/png', $decoded['source']['mime'] );

		// store() writes the lightweight sort meta key alongside the full record.
		$id = $this->make_attachment_id();

		// present = true -> sort key 1.
		$record_present = array(
			'c2pa' => array(
				'present' => true,
				'format'  => 'jpeg',
			),
		);
		Record::store( $id, $record_present );
		$this->assertSame( '1', get_post_meta( $id, C2pa_Monitor::SORT_META_KEY, true ) );

		// present = false -> sort key 0.
		$record_absent = array(
			'c2pa' => array(
				'present' => false,
				'format'  => 'jpeg',
			),
		);
		Record::store( $id, $record_absent );
		$this->assertSame( '0', get_post_meta( $id, C2pa_Monitor::SORT_META_KEY, true ) );
	}

	/**
	 * Loading a corrupt postmeta value or an attachment without a record
	 * returns null instead of throwing or returning a partial array.
	 */
	public function test_load_returns_null_for_missing_or_corrupt_record(): void {
		// Loading a corrupt postmeta value (not a JSON object) returns null
		// instead of throwing or returning a partial array.
		$id = $this->make_attachment_id();

		update_post_meta( $id, C2pa_Monitor::POSTMETA_KEY, wp_slash( 'not json at all' ) );

		$this->assertNull( Record::load( $id ) );

		// Loading from an attachment with no record returns null.
		$id = $this->make_attachment_id();

		$this->assertNull( Record::load( $id ) );
	}
}
