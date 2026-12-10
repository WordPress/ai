<?php
/**
 * Integration tests for log data extraction.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_UnitTestCase;
use WordPress\AI\Logging\Log_Data_Extractor;

/**
 * Log_Data_Extractor test case.
 *
 * @since 1.0.0
 *
 * @covers \WordPress\AI\Logging\Log_Data_Extractor
 */
class Log_Data_ExtractorTest extends WP_UnitTestCase {

	/**
	 * Extractor instance under test.
	 *
	 * @var \WordPress\AI\Logging\Log_Data_Extractor
	 */
	private Log_Data_Extractor $extractor;

	/**
	 * Set up test case.
	 *
	 * @since 1.0.0
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->extractor = new Log_Data_Extractor();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.0.0
	 */
	protected function tearDown(): void {
		remove_all_filters( 'wpai_request_log_providers' );
		remove_all_filters( 'wpai_request_log_tokens' );
		remove_all_filters( 'wpai_request_log_kind' );
		remove_all_filters( 'wpai_request_log_context' );
		parent::tearDown();
	}

	/**
	 * Tests that providers are detected from request URLs.
	 *
	 * @since 1.0.0
	 *
	 * @dataProvider data_detect_provider
	 *
	 * @param string      $url      Request URL.
	 * @param string|null $expected Expected provider slug.
	 */
	public function test_detect_provider( string $url, ?string $expected ): void {
		$this->assertSame( $expected, $this->extractor->detect_provider( $url ) );
	}

	/**
	 * Data provider for test_detect_provider().
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{string, string|null}> Test cases.
	 */
	public function data_detect_provider(): array {
		return array(
			'openai connector slug'      => array( 'https://api.openai.com/v1/chat/completions', 'openai' ),
			'anthropic connector slug'   => array( 'https://api.anthropic.com/v1/messages', 'anthropic' ),
			'google googleapis override' => array( 'https://generativelanguage.googleapis.com/v1/models/gemini-pro', 'google' ),
			'unknown host'               => array( 'https://example.com/api/v1', null ),
			'no host'                    => array( '/relative/path', null ),
		);
	}

	/**
	 * Tests that the wpai_request_log_providers filter can extend the map.
	 *
	 * @since 1.0.0
	 */
	public function test_detect_provider_filter_can_add_patterns(): void {
		add_filter(
			'wpai_request_log_providers',
			static function ( $patterns ) {
				$patterns['custom'] = array( 'my-ai.example' );
				return $patterns;
			}
		);

		$extractor = new Log_Data_Extractor();

		$this->assertSame( 'custom', $extractor->detect_provider( 'https://my-ai.example/v1/run' ) );
	}

	/**
	 * Tests that request kinds are classified from the provider and path.
	 *
	 * Every Gemini text generation URL has the form `.../v1beta/models/{model}:generateContent`,
	 * which would otherwise match the `/models/` metadata rule.
	 *
	 * @since 1.0.0
	 *
	 * @dataProvider data_detect_request_kind
	 *
	 * @param string $provider Provider slug.
	 * @param string $path     Request path.
	 * @param string $expected Expected request kind.
	 */
	public function test_detect_request_kind( string $provider, string $path, string $expected ): void {
		$this->assertSame( $expected, $this->extractor->detect_request_kind( $provider, $path, null ) );
	}

	/**
	 * Data provider for test_detect_request_kind().
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{string, string, string}> Test cases.
	 */
	public function data_detect_request_kind(): array {
		return array(
			'models endpoint is metadata'          => array( 'anthropic', '/v1/models', 'metadata' ),
			'models with query params'             => array( 'openai', '/v1/models?limit=10', 'metadata' ),
			'specific model path'                  => array( 'openai', '/v1/models/gpt-4o', 'metadata' ),
			'fal is always image'                  => array( 'fal', '/fal-ai/flux', 'image' ),
			'embeddings path'                      => array( 'openai', '/v1/embeddings', 'embeddings' ),
			'image generation path'                => array( 'openai', '/v1/images/generations', 'image' ),
			'audio path'                           => array( 'openai', '/v1/audio/speech', 'audio' ),
			'chat path defaults to text'           => array( 'openai', '/v1/chat/completions', 'text' ),
			'gemini generateContent is text'       => array( 'google', '/v1beta/models/gemini-2.0-flash:generateContent', 'text' ),
			'gemini streamGenerateContent is text' => array( 'google', '/v1beta/models/gemini-2.0-flash:streamGenerateContent', 'text' ),
		);
	}

	/**
	 * Tests that request data extraction fills the provider, model, operation and context.
	 *
	 * @since 1.0.0
	 */
	public function test_extract_request_data(): void {
		$log_data = $this->extractor->extract_request_data(
			'https://api.anthropic.com/v1/models',
			'GET',
			null
		);

		$this->assertSame( 'anthropic:models', $log_data['operation'], 'Model discovery operation should be prefixed with the provider.' );
		$this->assertSame( 'metadata', $log_data['context']['request_kind'], 'Model discovery should be classified as metadata.' );

		$log_data = $this->extractor->extract_request_data(
			'https://api.openai.com/v1/chat/completions',
			'POST',
			null
		);

		$this->assertSame( 'openai:completions', $log_data['operation'], 'Operation should include the provider prefix.' );

		$body     = wp_json_encode(
			array(
				'model'    => 'gpt-4o',
				'messages' => array(
					array(
						'role'    => 'user',
						'content' => 'Hello world',
					),
				),
			)
		);
		$log_data = $this->extractor->extract_request_data(
			'https://api.openai.com/v1/chat/completions',
			'POST',
			$body
		);

		$this->assertSame( 'gpt-4o', $log_data['model'], 'Model should be extracted from the body.' );
		$this->assertSame( 'openai', $log_data['provider'], 'Provider should be detected.' );
		$this->assertSame( 'ai_client', $log_data['type'], 'Type should be ai_client.' );
		$this->assertArrayHasKey( 'input_preview', $log_data['context'], 'Context should include an input preview.' );
		$this->assertStringContainsString( 'Hello world', $log_data['context']['input_preview'], 'Input preview should include the message.' );
	}

	/**
	 * Tests response data extraction for empty, invalid and valid bodies.
	 *
	 * @since 1.0.0
	 */
	public function test_extract_response_data(): void {
		$log_data = array(
			'type'    => 'ai_client',
			'model'   => '',
			'context' => array(),
		);

		$this->assertSame( $log_data, $this->extractor->extract_response_data( null, $log_data ), 'A null body should leave log data unchanged.' );
		$this->assertSame( $log_data, $this->extractor->extract_response_data( 'not json', $log_data ), 'A non-JSON body should leave log data unchanged.' );

		$body   = wp_json_encode(
			array(
				'model' => 'gpt-4o-2024-08-06',
				'usage' => array(
					'prompt_tokens'     => 100,
					'completion_tokens' => 50,
				),
			)
		);
		$result = $this->extractor->extract_response_data( $body, $log_data );

		$this->assertSame( 'gpt-4o-2024-08-06', $result['model'], 'Model should be filled from the response.' );
		$this->assertSame( 100, $result['tokens_input'], 'Input tokens should be extracted.' );
		$this->assertSame( 50, $result['tokens_output'], 'Output tokens should be extracted.' );
	}

	/**
	 * Tests token usage extraction for each provider format.
	 *
	 * @since 1.0.0
	 *
	 * @dataProvider data_extract_token_usage
	 *
	 * @param array<string, mixed> $response        Decoded response body.
	 * @param int|null             $expected_input  Expected input tokens.
	 * @param int|null             $expected_output Expected output tokens.
	 */
	public function test_extract_token_usage( array $response, ?int $expected_input, ?int $expected_output ): void {
		$tokens = $this->extractor->extract_token_usage( $response );

		$this->assertSame( $expected_input, $tokens['input'], 'Input tokens should match.' );
		$this->assertSame( $expected_output, $tokens['output'], 'Output tokens should match.' );
	}

	/**
	 * Data provider for test_extract_token_usage().
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{array<string, mixed>, int|null, int|null}> Test cases.
	 */
	public function data_extract_token_usage(): array {
		return array(
			'openai format'                => array(
				array(
					'usage' => array(
						'prompt_tokens'     => 150,
						'completion_tokens' => 75,
					),
				),
				150,
				75,
			),
			'anthropic format'             => array(
				array(
					'usage' => array(
						'input_tokens'  => 200,
						'output_tokens' => 100,
					),
				),
				200,
				100,
			),
			'google format'                => array(
				array(
					'usageMetadata' => array(
						'promptTokenCount'     => 300,
						'candidatesTokenCount' => 150,
					),
				),
				300,
				150,
			),
			'google sums thoughts'         => array(
				array(
					'usageMetadata' => array(
						'promptTokenCount'     => 300,
						'candidatesTokenCount' => 150,
						'thoughtsTokenCount'   => 20,
					),
				),
				300,
				170,
			),
			'google without output fields' => array(
				array(
					'usageMetadata' => array(
						'promptTokenCount' => 300,
					),
				),
				300,
				null,
			),
			'no usage data'                => array( array( 'id' => 'chatcmpl-abc' ), null, null ),
		);
	}

	/**
	 * Tests input preview extraction from messages and prompt fields.
	 *
	 * @since 1.0.0
	 */
	public function test_extract_input_preview(): void {
		$preview = $this->extractor->extract_input_preview(
			array(
				'messages' => array(
					array(
						'role'    => 'system',
						'content' => 'You are helpful.',
					),
					array(
						'role'    => 'user',
						'content' => 'Write a poem.',
					),
				),
			)
		);

		$this->assertNotNull( $preview, 'Messages format should produce a preview.' );
		$this->assertStringContainsString( '[system]', $preview, 'Preview should label the system message.' );
		$this->assertStringContainsString( '[user]', $preview, 'Preview should label the user message.' );
		$this->assertStringContainsString( 'Write a poem.', $preview, 'Preview should include message content.' );

		$preview = $this->extractor->extract_input_preview(
			array(
				'messages' => array(
					array(
						'role'    => 'system',
						'content' => '',
					),
					array(
						'role'    => 'user',
						'content' => 'Hello',
					),
				),
			)
		);

		$this->assertStringNotContainsString( '[system]', $preview, 'Messages with empty content should be skipped.' );
		$this->assertStringContainsString( '[user] Hello', $preview, 'Non-empty messages should be kept.' );

		$preview = $this->extractor->extract_input_preview(
			array( 'prompt' => 'Generate a title for this content.' )
		);

		$this->assertNotNull( $preview, 'A prompt field should produce a preview.' );
		$this->assertStringContainsString( 'Generate a title', $preview, 'Preview should include the prompt.' );

		$this->assertNull( $this->extractor->extract_input_preview( array( 'model' => 'gpt-4o' ) ), 'No recognized fields should return null.' );
	}

	/**
	 * Tests output preview extraction for each provider format.
	 *
	 * @since 1.0.0
	 */
	public function test_extract_output_preview(): void {
		$preview = $this->extractor->extract_output_preview(
			array(
				'choices' => array(
					array(
						'message' => array( 'content' => 'Here is the answer.' ),
					),
				),
			)
		);
		$this->assertNotNull( $preview, 'OpenAI choices should produce a preview.' );
		$this->assertStringContainsString( 'Here is the answer.', $preview, 'OpenAI preview should include the content.' );

		$preview = $this->extractor->extract_output_preview(
			array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => 'The response text.',
					),
				),
			)
		);
		$this->assertNotNull( $preview, 'Anthropic content should produce a preview.' );
		$this->assertStringContainsString( 'The response text.', $preview, 'Anthropic preview should include the text.' );

		$preview = $this->extractor->extract_output_preview(
			array(
				'candidates' => array(
					array(
						'content' => array(
							'parts' => array( array( 'text' => 'Google response.' ) ),
						),
					),
				),
			)
		);
		$this->assertNotNull( $preview, 'Google candidates should produce a preview.' );

		$preview = $this->extractor->extract_output_preview(
			array( 'output' => 'Direct output text.' )
		);
		$this->assertNotNull( $preview, 'A direct output field should produce a preview.' );
		$this->assertStringContainsString( 'Direct output text.', $preview, 'Direct output preview should include the text.' );

		$this->assertNull( $this->extractor->extract_output_preview( array( 'id' => 'chatcmpl-abc' ) ), 'No recognized format should return null.' );
	}

	/**
	 * Tests media metadata extraction for URL, base64 and images-array formats.
	 *
	 * @since 1.0.0
	 */
	public function test_extract_media_metadata(): void {
		$context = $this->extractor->extract_media_metadata(
			array(
				'data' => array(
					array( 'url' => 'https://example.com/image1.png' ),
					array( 'url' => 'https://example.com/image2.png' ),
				),
			)
		);

		$this->assertSame( 'image', $context['media_type'], 'URL format media type.' );
		$this->assertSame( 2, $context['media_count'], 'URL format media count.' );
		$this->assertCount( 2, $context['image_urls'], 'URL format image URLs.' );
		$this->assertStringContainsString( '2 image(s)', $context['output_preview'], 'URL format output preview.' );

		$context = $this->extractor->extract_media_metadata(
			array(
				'data' => array(
					array( 'b64_json' => 'iVBORw0KGgoAAAANS...' ),
				),
			)
		);

		$this->assertSame( 'image', $context['media_type'], 'Base64 format media type.' );
		$this->assertSame( 1, $context['media_count'], 'Base64 format media count.' );
		$this->assertSame( 'base64', $context['image_metadata'][0]['format'], 'Base64 format image metadata.' );

		$context = $this->extractor->extract_media_metadata(
			array(
				'images' => array(
					array( 'url' => 'https://example.com/img.png' ),
				),
			)
		);

		$this->assertSame( 'image', $context['media_type'], 'Images array media type.' );
		$this->assertSame( 1, $context['media_count'], 'Images array media count.' );

		$this->assertEmpty( $this->extractor->extract_media_metadata( array( 'id' => 'chatcmpl-abc' ) ), 'No media should return an empty array.' );
	}

	/**
	 * Tests that stringify_content() handles strings, text chunks, base64 images, scalars and null.
	 *
	 * @since 1.0.0
	 */
	public function test_stringify_content(): void {
		$this->assertSame( 'hello', $this->extractor->stringify_content( '  hello  ' ), 'Strings should be trimmed.' );
		$this->assertSame( '[base64 image]', $this->extractor->stringify_content( array( 'b64_json' => 'data...' ) ), 'Base64 images should be replaced by a placeholder.' );
		$this->assertSame( '42', $this->extractor->stringify_content( 42 ), 'Scalars should be cast to string.' );
		$this->assertSame( '', $this->extractor->stringify_content( null ), 'Null should return an empty string.' );

		$result = $this->extractor->stringify_content(
			array(
				array( 'text' => 'Part one.' ),
				array( 'text' => 'Part two.' ),
			)
		);

		$this->assertStringContainsString( 'Part one.', $result, 'Text chunks should be concatenated (first).' );
		$this->assertStringContainsString( 'Part two.', $result, 'Text chunks should be concatenated (second).' );
	}

	/**
	 * Tests that truncate_string() keeps short and empty strings and truncates long ones with an ellipsis.
	 *
	 * @since 1.0.0
	 */
	public function test_truncate_string(): void {
		$this->assertSame( 'short', $this->extractor->truncate_string( 'short', 100 ), 'Strings within the limit should be unchanged.' );
		$this->assertSame( '', $this->extractor->truncate_string( '' ), 'Empty strings should be returned as-is.' );

		$result = $this->extractor->truncate_string( 'abcdef', 3 );

		$this->assertSame( 3, mb_strlen( $result ) - 1, 'Truncated length should be the limit plus the ellipsis character.' );
		$this->assertStringContainsString( 'abc', $result, 'Truncated string should keep the leading characters.' );
	}
}
