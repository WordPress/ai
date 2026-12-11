<?php
/**
 * Integration tests for the Content_Chunker class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\Text_To_Speech
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\Text_To_Speech;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Text_To_Speech\Content_Chunker;

/**
 * Content_Chunker test case.
 *
 * @since 1.5.0
 */
class Content_ChunkerTest extends WP_UnitTestCase {

	/**
	 * Test that short content returns a single chunk and empty content
	 * returns no chunks.
	 *
	 * @since 1.5.0
	 */
	public function test_short_and_empty_content(): void {
		// Test that short content returns a single chunk.
		$content = 'This is a short sentence.';

		$this->assertSame( array( $content ), Content_Chunker::chunk( $content, 100 ) );

		// Test that empty content returns no chunks.
		$this->assertSame( array(), Content_Chunker::chunk( '', 100 ) );
		$this->assertSame( array(), Content_Chunker::chunk( '   ', 100 ) );
	}

	/**
	 * Test that long content splits on sentence boundaries under the limit,
	 * an over-long sentence without spaces is hard-split at the limit, and an
	 * over-long sentence with spaces is split between words, not inside one.
	 *
	 * @since 1.5.0
	 */
	public function test_long_content_is_split_under_the_limit(): void {
		// Test that long content splits on sentence boundaries under the limit.
		$sentence = 'The quick brown fox jumps over the lazy dog.';
		$content  = trim( str_repeat( $sentence . ' ', 10 ) );

		$chunks = Content_Chunker::chunk( $content, 100 );

		$this->assertGreaterThan( 1, count( $chunks ) );

		foreach ( $chunks as $chunk ) {
			$this->assertLessThanOrEqual( 100, mb_strlen( $chunk ) );
			// Each chunk should end at a sentence boundary.
			$this->assertMatchesRegularExpression( '/[.!?]$/', $chunk );
		}

		// No content lost: rejoining chunks reproduces the original words.
		$this->assertSame(
			preg_replace( '/\s+/', ' ', $content ),
			preg_replace( '/\s+/', ' ', implode( ' ', $chunks ) )
		);

		// Test that a single over-long sentence is hard-split at the limit.
		$content = str_repeat( 'a', 250 );

		$chunks = Content_Chunker::chunk( $content, 100 );

		$this->assertSame( array( str_repeat( 'a', 100 ), str_repeat( 'a', 100 ), str_repeat( 'a', 50 ) ), $chunks );

		// Test that an over-long sentence is split between words, not inside one.
		$content = trim( str_repeat( 'alpha beta gamma delta epsilon ', 10 ) ); // 309 chars, no sentence end.
		$words   = explode( ' ', $content );

		$chunks = Content_Chunker::chunk( $content, 100 );

		$this->assertGreaterThan( 1, count( $chunks ) );

		foreach ( $chunks as $chunk ) {
			$this->assertLessThanOrEqual( 100, mb_strlen( $chunk ) );

			foreach ( explode( ' ', $chunk ) as $word ) {
				$this->assertContains( $word, $words, 'A word was cut in two.' );
			}
		}

		$this->assertSame( $content, implode( ' ', $chunks ) );
	}

	/**
	 * Test that sentence ends of other scripts are chunk boundaries.
	 *
	 * The chunker is a pure function, so the scripts run in one test, each
	 * with its own assertion messages.
	 *
	 * @since 1.6.0
	 */
	public function test_non_latin_sentence_ends_are_chunk_boundaries(): void {
		foreach ( $this->non_latin_sentences() as $name => [ $sentence, $separator ] ) {
			$content = implode( $separator, array_fill( 0, 12, $sentence ) );
			$mark    = mb_substr( $sentence, -1 );

			$chunks = Content_Chunker::chunk( $content, 100 );

			$this->assertGreaterThan( 1, count( $chunks ), "{$name}: content should be split." );

			foreach ( $chunks as $chunk ) {
				$this->assertLessThanOrEqual( 100, mb_strlen( $chunk ), "{$name}: a chunk is over the limit." );
				$this->assertSame( $mark, mb_substr( $chunk, -1 ), "{$name}: each chunk should end at a sentence mark." );
			}

			// No content lost, and no space added between sentences.
			$this->assertSame( $content, implode( $separator, $chunks ), "{$name}: content was lost or changed." );
		}
	}

	/**
	 * Cases for test_non_latin_sentence_ends_are_chunk_boundaries().
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{string, string}>
	 */
	private function non_latin_sentences(): array {
		return array(
			'Hindi danda'           => array( 'यह परीक्षण के लिए एक छोटा वाक्य है।', ' ' ),
			'Hindi double danda'    => array( 'यह एक दोहा है॥', ' ' ),
			'Urdu full stop'        => array( 'یہ جانچ کے لیے ایک جملہ ہے۔', ' ' ),
			'Arabic question mark'  => array( 'هل هذه جملة للاختبار؟', ' ' ),
			'Japanese full stop'    => array( 'これはテスト用の短い文です。', '' ),
			'Japanese with spaces'  => array( 'これはテスト用の短い文です。', ' ' ),
			'Japanese with newline' => array( 'これはテスト用の短い文です。', "\n" ),
			'Chinese question mark' => array( '这是一个用于测试的短句吗？', '' ),
			'Chinese exclamation'   => array( '这是一个用于测试的短句！', '' ),
		);
	}

	/**
	 * Test that a closing quote or bracket stays with the full-width mark before it.
	 *
	 * The chunker is a pure function, so the quote styles run in one test,
	 * each with its own assertion messages.
	 *
	 * @since 1.6.0
	 */
	public function test_closing_quote_stays_with_full_width_mark(): void {
		foreach ( $this->full_width_quotes() as $name => [ $sentence, $max_length ] ) {
			$content = str_repeat( $sentence, 6 );

			$chunks = Content_Chunker::chunk( $content, $max_length );

			$this->assertGreaterThan( 1, count( $chunks ), "{$name}: content should be split." );

			foreach ( $chunks as $chunk ) {
				$this->assertLessThanOrEqual( $max_length, mb_strlen( $chunk ), "{$name}: a chunk is over the limit." );
				$this->assertDoesNotMatchRegularExpression( '/^[\p{Pe}\p{Pf}"\']/u', $chunk, "{$name}: a chunk starts with a closing quote." );
			}

			$this->assertSame( $content, implode( '', $chunks ), "{$name}: content was lost or changed." );
		}
	}

	/**
	 * Cases for test_closing_quote_stays_with_full_width_mark().
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{string, int}>
	 */
	private function full_width_quotes(): array {
		return array(
			'corner brackets'            => array( 'これは「短い文。」次です。', 21 ),
			'quote followed by particle' => array( '彼は「これは。次です。」と言った。', 11 ),
			'white corner brackets'      => array( '題は『本です。』と書いた。', 21 ),
			'curly quotes'               => array( '“これは短い文です。”と書いた。', 26 ),
			'ASCII single quotes'        => array( "これは'短い文。'次です。", 21 ),
			'ASCII double quotes'        => array( 'これは"短い文。"次です。', 21 ),
		);
	}

	/**
	 * Test that multibyte content is split without corrupting characters,
	 * whitespace after a full-width mark is kept in mixed text, and chunk
	 * edges are trimmed of Unicode whitespace such as the ideographic space.
	 *
	 * @since 1.5.0
	 */
	public function test_multibyte_content_is_split_cleanly(): void {
		// Test that multibyte content is split without corrupting characters.
		$content = str_repeat( 'こんにちは世界', 30 ); // 210 chars, no sentence punctuation.

		$chunks = Content_Chunker::chunk( $content, 100 );

		$this->assertSame( $content, implode( '', $chunks ) );

		foreach ( $chunks as $chunk ) {
			$this->assertLessThanOrEqual( 100, mb_strlen( $chunk ) );
			// Valid UTF-8 (no split mid-character).
			$this->assertTrue( (bool) preg_match( '//u', $chunk ) );
		}

		// Test that whitespace after a full-width mark is kept in mixed text.
		$content = trim( str_repeat( 'これは「日本語の文。」です。 This is an English sentence. ', 8 ) );

		$chunks = Content_Chunker::chunk( $content, 100 );

		$this->assertGreaterThan( 1, count( $chunks ) );

		foreach ( $chunks as $chunk ) {
			$this->assertLessThanOrEqual( 100, mb_strlen( $chunk ) );
			$this->assertStringNotContainsString( '。This', $chunk );
			$this->assertDoesNotMatchRegularExpression( '/^[\p{Pe}\p{Pf}"\']/u', $chunk, 'A chunk starts with a closing quote.' );
		}

		$this->assertSame( $content, implode( ' ', $chunks ) );

		// Test that chunk edges are trimmed of Unicode whitespace, such as the ideographic space.
		$space    = "\u{3000}";
		$contents = array(
			str_repeat( 'これは長い説明文' . $space, 20 ), // No sentence marks, split at the spaces.
			str_repeat( 'これは文です。' . $space, 12 ),   // A space after each full stop.
		);

		foreach ( $contents as $content ) {
			$chunks = Content_Chunker::chunk( $content, 40 );

			$this->assertGreaterThan( 1, count( $chunks ) );

			foreach ( $chunks as $chunk ) {
				$this->assertLessThanOrEqual( 40, mb_strlen( $chunk ) );
				$this->assertDoesNotMatchRegularExpression( '/^\s|\s$/u', $chunk );
			}
		}
	}
}
