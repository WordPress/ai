<?php
/**
 * Tests for the embedding record value object.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings;

use InvalidArgumentException;
use WP_UnitTestCase;
use WordPress\AI\Embeddings\Embedding_Record;

/**
 * Embedding_Record test case.
 *
 * @since 1.4.0
 *
 * @covers \WordPress\AI\Embeddings\Embedding_Record
 */
class Embedding_RecordTest extends WP_UnitTestCase {

	/**
	 * Tests the getters, the optional-field defaults, the model identity check and with_id().
	 *
	 * @since 1.4.0
	 */
	public function test_fields_identity_and_with_id(): void {
		$record = new Embedding_Record( ' post ', 7, ' ollama ', ' nomic-embed-text:latest ', array( 1, 0.5 ), 2, 'abc123', 9 );

		$this->assertSame( 9, $record->get_id(), 'ID.' );
		$this->assertSame( 'post', $record->get_object_type(), 'Object type is trimmed.' );
		$this->assertSame( 7, $record->get_object_id(), 'Object ID.' );
		$this->assertSame( 2, $record->get_chunk_index(), 'Chunk index.' );
		$this->assertSame( 'ollama', $record->get_provider(), 'Provider is trimmed.' );
		$this->assertSame( 'nomic-embed-text:latest', $record->get_model(), 'Model is trimmed.' );
		$this->assertSame( array( 1.0, 0.5 ), $record->get_vector(), 'Vector values are floats.' );
		$this->assertSame( 2, $record->get_dimensions(), 'Dimensions.' );
		$this->assertSame( 'abc123', $record->get_content_hash(), 'Content hash.' );

		$record = new Embedding_Record( 'post', 1, 'ollama', 'nomic-embed-text:latest', array( 0.1 ) );

		$this->assertSame( 0, $record->get_id(), 'ID defaults to 0.' );
		$this->assertSame( 0, $record->get_chunk_index(), 'Chunk index defaults to 0.' );
		$this->assertSame( '', $record->get_content_hash(), 'Content hash defaults to empty.' );

		$this->assertTrue( $record->is_from_model( 'ollama', 'nomic-embed-text:latest' ), 'Same provider and model.' );
		$this->assertFalse( $record->is_from_model( 'ollama', 'mxbai-embed-large' ), 'Different model.' );
		$this->assertFalse( $record->is_from_model( 'google', 'nomic-embed-text:latest' ), 'Different provider.' );

		$copy = $record->with_id( 42 );

		$this->assertNotSame( $record, $copy, 'with_id() returns a copy.' );
		$this->assertSame( 0, $record->get_id(), 'The original is untouched.' );
		$this->assertSame( 42, $copy->get_id(), 'The copy carries the new ID.' );
		$this->assertSame( $record->get_vector(), $copy->get_vector(), 'The copy keeps the vector.' );
	}

	/**
	 * Tests that invalid identity fields and vectors are rejected.
	 *
	 * The constructor is pure, so the cases run in one test with a per-case message.
	 *
	 * @since 1.4.0
	 */
	public function test_rejects_invalid_input(): void {
		foreach ( $this->data_invalid_records() as $name => [ $args ] ) {
			try {
				new Embedding_Record( ...$args );
				$this->fail( "{$name}: expected InvalidArgumentException." );
			} catch ( InvalidArgumentException $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	/**
	 * Provides invalid constructor arguments.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, array{0: array<int, mixed>}> Test cases.
	 */
	public function data_invalid_records(): array {
		$vector = array( 0.1, 0.2 );

		return array(
			'empty object type'    => array( array( '', 1, 'ollama', 'model', $vector ) ),
			'long object type'     => array( array( str_repeat( 'a', 33 ), 1, 'ollama', 'model', $vector ) ),
			'zero object id'       => array( array( 'post', 0, 'ollama', 'model', $vector ) ),
			'negative object id'   => array( array( 'post', -5, 'ollama', 'model', $vector ) ),
			'empty provider'       => array( array( 'post', 1, ' ', 'model', $vector ) ),
			'long provider'        => array( array( 'post', 1, str_repeat( 'p', 65 ), 'model', $vector ) ),
			'empty model'          => array( array( 'post', 1, 'ollama', '', $vector ) ),
			'long model'           => array( array( 'post', 1, 'ollama', str_repeat( 'm', 129 ), $vector ) ),
			'negative chunk index' => array( array( 'post', 1, 'ollama', 'model', $vector, -1 ) ),
			'long content hash'    => array( array( 'post', 1, 'ollama', 'model', $vector, 0, str_repeat( 'h', 65 ) ) ),
			'empty vector'         => array( array( 'post', 1, 'ollama', 'model', array() ) ),
			'non-numeric vector'   => array( array( 'post', 1, 'ollama', 'model', array( 'a' ) ) ),
		);
	}
}
