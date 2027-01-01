<?php
/**
 * Audio chunk combiner for text to speech generation.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\Text_To_Speech;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Combines MP3 frames or canonical PCM WAV payloads without transcoding.
 *
 * For `audio/mpeg`, chunks use the same encoding parameters and MP3 frames can
 * be concatenated directly. ID3v2 headers are stripped from every chunk after
 * the first and ID3v1 trailers from every chunk before the last, so metadata
 * blocks never land mid-stream. Joins are not guaranteed gapless; this is a
 * deliberate trade-off to avoid requiring server-side transcoding tools.
 *
 * @since 1.5.0
 */
final class Audio_Combiner {

	/**
	 * Preferred MIME type for multi-part jobs.
	 *
	 * @since 1.5.0
	 * @var string
	 */
	public const MIME_TYPE = 'audio/mpeg';

	/**
	 * Fallback for providers that only return WAV.
	 *
	 * @since x.x.x
	 * @var string
	 */
	public const WAV_TYPE = 'audio/wav';

	/**
	 * Build a canonical PCM header. RIFF size excludes the first eight bytes.
	 *
	 * @since x.x.x
	 *
	 * @param int $size PCM bytes.
	 * @return string|\WP_Error Header or a size error.
	 */
	public static function wav_header( int $size ) {
		if ( $size <= 0 || 0 !== $size % 2 || $size > 0xFFFFFFFF - 36 ) {
			return new WP_Error( 'invalid_wav_size', esc_html__( 'Invalid WAV audio length.', 'ai' ) );
		}

		return 'RIFF' . pack( 'V', $size + 36 ) . 'WAVEfmt '
			. pack( 'VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16 )
			. 'data' . pack( 'V', $size );
	}

	/**
	 * Reject other sample rates, layouts, extra chunks and truncated frames.
	 *
	 * @since x.x.x
	 *
	 * @param string $bytes Complete WAV file.
	 * @return string|\WP_Error Raw PCM samples or a format error.
	 */
	public static function wav_payload( string $bytes ) {
		$header = self::wav_header( strlen( $bytes ) - 44 );
		if ( is_wp_error( $header ) || substr( $bytes, 0, 44 ) !== $header ) {
			return new WP_Error( 'invalid_wav', esc_html__( 'Joining WAV files requires 24 kHz mono 16-bit PCM audio with a standard 44-byte header.', 'ai' ) );
		}

		return substr( $bytes, 44 );
	}

	/**
	 * Append only samples and update the one header without loading prior audio.
	 *
	 * @since x.x.x
	 *
	 * @param string $path     Job's temporary file.
	 * @param string $bytes    Complete WAV chunk.
	 * @param bool   $is_first Whether this is the first chunk.
	 * @return true|\WP_Error True on success, error otherwise.
	 */
	public static function append_wav_chunk( string $path, string $bytes, bool $is_first ) {
		$pcm = self::wav_payload( $bytes );
		if ( is_wp_error( $pcm ) ) {
			return $pcm;
		}

		$error = new WP_Error( 'write_failed', esc_html__( 'Failed to write audio data to the temporary file.', 'ai' ) );
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPressVIPMinimum.Functions.RestrictedFunctions -- Seek within the job's temporary file to update the WAV header.
		$file = fopen( $path, $is_first ? 'w+b' : 'r+b' );
		if ( false === $file ) {
			return $error;
		}

		try {
			$size = 0;
			if ( ! $is_first ) {
				$stat = fstat( $file );
				if ( false === $stat ) {
					return $error;
				}
				$size = $stat['size'] - 44;
				if ( self::wav_header( $size ) !== fread( $file, 44 ) ) {
					return $error;
				}
			}

			$header = self::wav_header( $size + strlen( $pcm ) );
			if ( is_wp_error( $header ) ) {
				return $header;
			}

			if ( 0 !== fseek( $file, 44 + $size ) || strlen( $pcm ) !== fwrite( $file, $pcm )
				|| ! rewind( $file ) || 44 !== fwrite( $file, $header ) || ! fflush( $file ) ) {
				return $error;
			}

			return true;
		} finally {
			fclose( $file );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPressVIPMinimum.Functions.RestrictedFunctions
	}

	/**
	 * Prepares a chunk's bytes for concatenation based on its position.
	 *
	 * @since 1.5.0
	 *
	 * @param string $bytes    The decoded audio bytes for the chunk.
	 * @param bool   $is_first Whether this is the first chunk of the stream.
	 * @param bool   $is_last  Whether this is the last chunk of the stream.
	 * @return string The prepared bytes.
	 */
	public static function prepare_chunk( string $bytes, bool $is_first, bool $is_last ): string {
		if ( ! $is_first ) {
			$bytes = self::strip_id3v2( $bytes );
		}

		if ( ! $is_last ) {
			$bytes = self::strip_id3v1( $bytes );
		}

		return $bytes;
	}

	/**
	 * Appends an audio chunk to the combined output file.
	 *
	 * The first append truncates any pre-existing file contents so a
	 * restarted job never inherits stale bytes.
	 *
	 * @since 1.5.0
	 *
	 * @param string $file_path The absolute path of the combined output file.
	 * @param string $bytes     The decoded audio bytes for this chunk.
	 * @param bool   $is_first  Whether this is the first chunk of the job.
	 * @param bool   $is_last   Whether this is the last chunk of the job.
	 * @return true|\WP_Error True on success, WP_Error on failure.
	 */
	public static function append_chunk( string $file_path, string $bytes, bool $is_first, bool $is_last ) {
		$bytes = self::prepare_chunk( $bytes, $is_first, $is_last );

		if ( '' === $bytes ) {
			return new WP_Error(
				'empty_audio_chunk',
				esc_html__( 'An audio chunk contained no audio data.', 'ai' )
			);
		}

		$written = file_put_contents( $file_path, $bytes, $is_first ? 0 : FILE_APPEND ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents

		if ( false === $written ) {
			return new WP_Error(
				'write_failed',
				esc_html__( 'Failed to write audio data to the temporary file.', 'ai' )
			);
		}

		return true;
	}

	/**
	 * Strips a leading ID3v2 tag from the given bytes, if present.
	 *
	 * An ID3v2 tag starts with "ID3" followed by a 10-byte header whose last
	 * four bytes are a syncsafe integer describing the tag body length.
	 *
	 * @since 1.5.0
	 *
	 * @param string $bytes The audio bytes.
	 * @return string The bytes without a leading ID3v2 tag.
	 */
	public static function strip_id3v2( string $bytes ): string {
		if ( strlen( $bytes ) < 10 || 'ID3' !== substr( $bytes, 0, 3 ) ) {
			return $bytes;
		}

		$size = ( ( ord( $bytes[6] ) & 0x7F ) << 21 )
			| ( ( ord( $bytes[7] ) & 0x7F ) << 14 )
			| ( ( ord( $bytes[8] ) & 0x7F ) << 7 )
			| ( ord( $bytes[9] ) & 0x7F );

		$tag_length = 10 + $size;

		if ( strlen( $bytes ) <= $tag_length ) {
			return '';
		}

		return substr( $bytes, $tag_length );
	}

	/**
	 * Strips a trailing ID3v1 tag (final 128 bytes starting "TAG") from the
	 * given bytes, if present.
	 *
	 * @since 1.5.0
	 *
	 * @param string $bytes The audio bytes.
	 * @return string The bytes without a trailing ID3v1 tag.
	 */
	public static function strip_id3v1( string $bytes ): string {
		if ( strlen( $bytes ) >= 128 && 'TAG' === substr( $bytes, -128, 3 ) ) {
			return substr( $bytes, 0, -128 );
		}

		return $bytes;
	}
}
