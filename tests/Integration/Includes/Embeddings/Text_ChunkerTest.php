<?php
/**
 * Tests for the text chunker.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings;

use InvalidArgumentException;
use WP_UnitTestCase;
use WordPress\AI\Embeddings\Text_Chunker;

/**
 * Text_Chunker test case.
 *
 * @since 1.5.0
 *
 * @covers \WordPress\AI\Embeddings\Text_Chunker
 */
class Text_ChunkerTest extends WP_UnitTestCase {

	/**
	 * Tests chunking: empty text, a single trimmed window, and multibyte text split on character boundaries.
	 *
	 * @since 1.5.0
	 */
	public function test_chunk(): void {
		$chunker = new Text_Chunker();

		$this->assertSame( array(), $chunker->chunk( '' ), 'Empty text yields no chunks.' );
		$this->assertSame( array(), $chunker->chunk( "  \n\t " ), 'Whitespace-only text yields no chunks.' );
		$this->assertSame( array( 'Hello world.' ), $chunker->chunk( '  Hello world.  ' ), 'Text within one window is a single trimmed chunk.' );

		$text   = str_repeat( '日本語のテキスト🙂。', 300 );
		$chunks = $chunker->chunk( $text );

		$this->assertGreaterThan( 1, count( $chunks ), 'Long multibyte text is split.' );

		foreach ( $chunks as $chunk ) {
			$this->assertTrue( mb_check_encoding( $chunk, 'UTF-8' ), 'Every chunk must be valid UTF-8.' );
			$this->assertLessThanOrEqual( Text_Chunker::DEFAULT_SIZE, mb_strlen( $chunk ), 'Chunks fit the window in characters.' );
		}

		$this->assertSame( $chunks, ( new Text_Chunker() )->chunk( $text ), 'Chunking is deterministic, which the content hash relies on.' );
	}

	/**
	 * Tests that an invalid size or overlap is rejected.
	 *
	 * The constructor is pure, so the cases run in one test with a per-case message.
	 *
	 * @since 1.5.0
	 */
	public function test_rejects_invalid_sizes(): void {
		foreach ( $this->data_invalid_sizes() as $name => [ $size, $overlap ] ) {
			try {
				new Text_Chunker( $size, $overlap );
				$this->fail( "{$name}: expected InvalidArgumentException." );
			} catch ( InvalidArgumentException $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	/**
	 * Returns invalid size and overlap pairs.
	 *
	 * @since 1.5.0
	 *
	 * @return array<string, array{0: int, 1: int}> Test cases.
	 */
	public function data_invalid_sizes(): array {
		return array(
			'non-positive size'             => array( 0, 0 ),
			'overlap not smaller than size' => array( 10, 10 ),
		);
	}
}
