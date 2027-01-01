<?php
/**
 * Integration tests for the Audio_Combiner class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\Text_To_Speech
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\Text_To_Speech;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Text_To_Speech\Audio_Combiner;

/**
 * Audio_Combiner test case.
 *
 * @since 1.5.0
 */
class Audio_CombinerTest extends WP_UnitTestCase {

	/**
	 * Builds a fake ID3v2 header followed by the given payload.
	 *
	 * The ID3v2 header is 10 bytes: "ID3", version (2), flags (1), and a
	 * 4-byte syncsafe size describing the tag body length that follows.
	 *
	 * @since 1.5.0
	 *
	 * @param string $payload  The audio payload that follows the tag.
	 * @param int    $tag_size The tag body size in bytes.
	 * @return string The full byte string.
	 */
	private function with_id3v2( string $payload, int $tag_size = 20 ): string {
		$header = 'ID3' . "\x04\x00" . "\x00" . self::syncsafe( $tag_size );

		return $header . str_repeat( "\x00", $tag_size ) . $payload;
	}

	/**
	 * Encodes an integer as a 4-byte syncsafe integer.
	 *
	 * @since 1.5.0
	 *
	 * @param int $value The value to encode.
	 * @return string The 4 syncsafe bytes.
	 */
	private static function syncsafe( int $value ): string {
		return chr( ( $value >> 21 ) & 0x7F ) . chr( ( $value >> 14 ) & 0x7F ) . chr( ( $value >> 7 ) & 0x7F ) . chr( $value & 0x7F );
	}

	/**
	 * Test that strip_id3v2 removes a leading ID3v2 tag.
	 *
	 * @since 1.5.0
	 */
	public function test_strip_id3v2_removes_leading_tag(): void {
		$payload = "\xFF\xFBAUDIOFRAMES";

		$this->assertSame( $payload, Audio_Combiner::strip_id3v2( $this->with_id3v2( $payload ) ) );
	}

	/**
	 * Test that strip_id3v2 leaves untagged bytes alone.
	 *
	 * @since 1.5.0
	 */
	public function test_strip_id3v2_ignores_untagged_bytes(): void {
		$payload = "\xFF\xFBAUDIOFRAMES";

		$this->assertSame( $payload, Audio_Combiner::strip_id3v2( $payload ) );
	}

	/**
	 * Test that strip_id3v1 removes a trailing 128-byte TAG block.
	 *
	 * @since 1.5.0
	 */
	public function test_strip_id3v1_removes_trailing_tag(): void {
		$payload = str_repeat( "\xFF\xFB", 100 );
		$tagged  = $payload . 'TAG' . str_repeat( "\x00", 125 );

		$this->assertSame( $payload, Audio_Combiner::strip_id3v1( $tagged ) );
		$this->assertSame( $payload, Audio_Combiner::strip_id3v1( $payload ) );
	}

	/**
	 * Test that prepare_chunk applies the position-dependent strip rules.
	 *
	 * @since 1.5.0
	 */
	public function test_prepare_chunk_strips_by_position(): void {
		$tagged = $this->with_id3v2( 'BODY' ) . 'TAG' . str_repeat( "\x00", 125 );

		// First chunk: keeps its ID3v2 header, loses its ID3v1 trailer.
		$this->assertSame( $this->with_id3v2( 'BODY' ), Audio_Combiner::prepare_chunk( $tagged, true, false ) );

		// Middle chunk: loses both.
		$this->assertSame( 'BODY', Audio_Combiner::prepare_chunk( $tagged, false, false ) );

		// Last chunk: loses only the leading ID3v2 header.
		$this->assertSame( 'BODY' . 'TAG' . str_repeat( "\x00", 125 ), Audio_Combiner::prepare_chunk( $tagged, false, true ) );
	}

	/**
	 * Test that append_chunk builds a combined file, stripping inner tags.
	 *
	 * @since 1.5.0
	 */
	public function test_append_chunk_combines_stripped_chunks(): void {
		$file = wp_tempnam( 'wpai-tts-test' );

		$first  = $this->with_id3v2( 'FIRST' );
		$middle = $this->with_id3v2( 'MIDDLE' ) . 'TAG' . str_repeat( "\x00", 125 );
		$last   = $this->with_id3v2( 'LAST' );

		$this->assertTrue( Audio_Combiner::append_chunk( $file, $first, true, false ) );
		$this->assertTrue( Audio_Combiner::append_chunk( $file, $middle, false, false ) );
		$this->assertTrue( Audio_Combiner::append_chunk( $file, $last, false, true ) );

		// First chunk keeps its ID3v2 header (players read it); middle loses
		// both blocks; last keeps only its tail.
		$expected = $this->with_id3v2( 'FIRST' ) . 'MIDDLE' . 'LAST';

		$this->assertSame( $expected, file_get_contents( $file ) );

		wp_delete_file( $file );
	}

	/**
	 * Test that the first append truncates leftover file contents.
	 *
	 * @since 1.5.0
	 */
	public function test_first_append_truncates_existing_file(): void {
		$file = wp_tempnam( 'wpai-tts-test' );
		file_put_contents( $file, 'LEFTOVER' ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents

		$this->assertTrue( Audio_Combiner::append_chunk( $file, 'FRESH', true, true ) );
		$this->assertSame( 'FRESH', file_get_contents( $file ) );

		wp_delete_file( $file );
	}

	/**
	 * Join three standalone PCM files without carrying over old data or headers.
	 *
	 * @since x.x.x
	 */
	public function test_append_wav_chunk_rewrites_lengths(): void {
		$file = wp_tempnam( 'wpai-wav' );
		$fmt  = 'WAVEfmt ' . pack( 'VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16 ) . 'data';
		$wav  = 'RIFF' . pack( 'V', 38 ) . $fmt . pack( 'V', 2 ) . "\x01\x02";

		try {
			$this->assertTrue( Audio_Combiner::append_wav_chunk( $file, $wav, true ) );
			$this->assertWPError( Audio_Combiner::append_wav_chunk( $file, substr( $wav, 0, -1 ), false ) );
			$this->assertStringEqualsFile( $file, $wav );
			$this->assertTrue( Audio_Combiner::append_wav_chunk( $file, $wav, false ) );
			$this->assertTrue( Audio_Combiner::append_wav_chunk( $file, $wav, false ) );
			$this->assertStringEqualsFile(
				$file,
				'RIFF' . pack( 'V', 42 ) . $fmt . pack( 'V', 6 ) . str_repeat( "\x01\x02", 3 )
			);
			$this->assertTrue( Audio_Combiner::append_wav_chunk( $file, $wav, true ) );
			$this->assertStringEqualsFile( $file, $wav );
		} finally {
			wp_delete_file( $file );
		}
	}

	/**
	 * Reject malformed headers, unsupported formats and incomplete samples.
	 *
	 * @since x.x.x
	 */
	public function test_rejects_invalid_wav(): void {
		$wav = Audio_Combiner::wav_header( 2 ) . "\x00\x00";
		$this->assertWPError( Audio_Combiner::wav_payload( substr( $wav, 0, -1 ) ) );
		$this->assertWPError( Audio_Combiner::wav_payload( substr_replace( $wav, pack( 'V', 48000 ), 24, 4 ) ) );
		$this->assertWPError( Audio_Combiner::wav_payload( substr_replace( $wav, pack( 'V', 4 ), 40, 4 ) ) );
		$this->assertWPError( Audio_Combiner::wav_header( 0 ) );
		$this->assertWPError( Audio_Combiner::wav_header( 3 ) );
	}

	/**
	 * Refuse to append to a partial file left without a valid header.
	 *
	 * @since x.x.x
	 */
	public function test_append_wav_chunk_rejects_empty_previous_file(): void {
		$file = wp_tempnam( 'wpai-wav' );
		$wav  = Audio_Combiner::wav_header( 2 ) . "A\x00";
		try {
			$this->assertWPError( Audio_Combiner::append_wav_chunk( $file, $wav, false ) );
			$this->assertStringEqualsFile( $file, '' );
		} finally {
			wp_delete_file( $file );
		}
	}
}
