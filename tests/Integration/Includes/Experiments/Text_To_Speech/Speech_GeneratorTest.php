<?php
/**
 * Integration tests for the Speech_Generator class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\Text_To_Speech
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\Text_To_Speech;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Experiments\Text_To_Speech\Audio_Combiner;
use WordPress\AI\Experiments\Text_To_Speech\Speech_Generator;

/**
 * Speech_Generator test case.
 *
 * @since 1.5.0
 */
class Speech_GeneratorTest extends WP_UnitTestCase {

	/**
	 * Tear down test case.
	 *
	 * @since 1.5.0
	 */
	public function tearDown(): void {
		Fake_Speech_Provider::uninstall();

		parent::tearDown();
	}

	/**
	 * Test that check_support() rejects a provider that cannot output MP3
	 * with an explanation (while plain text to speech is still supported),
	 * accepts one that can, and reports a missing provider as unsupported
	 * rather than blaming MP3.
	 *
	 * @since 1.5.0
	 */
	public function test_check_support(): void {
		Fake_Speech_Provider::install( array( 'audio/wav' ) );

		$generator = new Speech_Generator();
		$result    = $generator->check_support( '', Audio_Combiner::MIME_TYPE );

		$this->assertInstanceOf( WP_Error::class, $result, 'A provider without MP3 should fail the MP3 check.' );
		$this->assertSame( 'tts_mp3_unsupported', $result->get_error_code(), 'The MP3 check should explain the failure.' );
		$this->assertTrue( $generator->check_support(), 'Plain text to speech should still be supported.' );

		Fake_Speech_Provider::install( array( 'audio/wav', 'audio/mpeg' ) );

		$this->assertTrue( ( new Speech_Generator() )->check_support( '', Audio_Combiner::MIME_TYPE ), 'A provider with MP3 should pass the MP3 check.' );

		Fake_Speech_Provider::remove_all_providers();

		$result = ( new Speech_Generator() )->check_support( '', Audio_Combiner::MIME_TYPE );

		$this->assertInstanceOf( WP_Error::class, $result, 'No provider should fail the check.' );
		$this->assertSame( 'unsupported_model', $result->get_error_code(), 'No provider should be reported as unsupported, not as MP3.' );
	}

	/**
	 * Test that the pre-generate filter receives the required MIME type and
	 * short-circuits generation, and that a WP_Error from it is returned
	 * as-is.
	 *
	 * @since 1.5.0
	 */
	public function test_pre_generate_filter(): void {
		$received = null;

		add_filter(
			'wpai_tts_pre_generate_chunk',
			static function ( $pre, $text, $voice, $mime_type ) use ( &$received ) {
				$received = $mime_type;

				return array( 'data' => base64_encode( $text . '|' . $voice ) );
			},
			10,
			4
		);

		$result = ( new Speech_Generator() )->generate_chunk( 'Hello.', 'nova', Audio_Combiner::MIME_TYPE );

		$this->assertSame( Audio_Combiner::MIME_TYPE, $received, 'The required MIME type should reach the filter.' );
		$this->assertIsArray( $result, 'The filter should short-circuit generation.' );
		$this->assertSame( base64_encode( 'Hello.|nova' ), $result['data'], 'The filter result data should be returned.' );
		$this->assertSame( 'audio/mpeg', $result['mime_type'], 'The MIME type should default to MP3.' );
		$this->assertSame( array(), $result['provider_metadata'], 'Provider metadata should default to empty.' );
		$this->assertSame( array(), $result['model_metadata'], 'Model metadata should default to empty.' );

		remove_all_filters( 'wpai_tts_pre_generate_chunk' );

		$error = new WP_Error( 'tts_failed', 'Nope.' );
		add_filter(
			'wpai_tts_pre_generate_chunk',
			static function () use ( $error ) {
				return $error;
			}
		);

		$this->assertSame( $error, ( new Speech_Generator() )->generate_chunk( 'Hello.' ), 'A WP_Error from the filter should pass through.' );
	}

	/**
	 * Test that a result whose MIME type is not audio is rejected, so its
	 * bytes can never reach the media library under a non-audio extension,
	 * while audio MIME types other than MP3 still pass.
	 *
	 * @since 1.5.0
	 */
	public function test_result_mime_type_must_be_audio(): void {
		$result_mime = (object) array( 'type' => 'text/html' );
		add_filter(
			'wpai_tts_pre_generate_chunk',
			static function () use ( $result_mime ) {
				return array(
					'data'      => base64_encode( 'text/html' === $result_mime->type ? '<script>alert(1)</script>' : 'RIFF' ),
					'mime_type' => $result_mime->type,
				);
			}
		);

		$result = ( new Speech_Generator() )->generate_chunk( 'Hello.' );

		$this->assertInstanceOf( WP_Error::class, $result, 'A non-audio result should be rejected.' );
		$this->assertSame( 'tts_invalid_audio_type', $result->get_error_code(), 'A non-audio result should report an invalid audio type.' );

		$result_mime->type = 'audio/wav';
		$result            = ( new Speech_Generator() )->generate_chunk( 'Hello.' );

		$this->assertIsArray( $result, 'Other audio MIME types should pass.' );
		$this->assertSame( 'audio/wav', $result['mime_type'], 'The audio MIME type should be preserved.' );
	}
}
