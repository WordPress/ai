<?php
/**
 * Integration tests for the Type_Ahead Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Type_Ahead\Type_Ahead;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Type_Ahead Ability tests.
 *
 * @since 1.1.0
 */
class Test_Type_Ahead_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'type-ahead';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.1.0
	 *
	 * @return array{label: string, description: string}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Type-ahead Text',
			'description' => 'Ghost text suggestions while writing paragraphs in the block editor.',
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.1.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Type_Ahead Ability test case.
 *
 * @since 1.1.0
 */
class Type_AheadTest extends WP_UnitTestCase {
	/**
	 * Ability instance.
	 *
	 * @since 1.1.0
	 *
	 * @var \WordPress\AI\Abilities\Type_Ahead\Type_Ahead
	 */
	private $ability;

	/**
	 * Sets up the test case.
	 *
	 * @since 1.1.0
	 */
	public function setUp(): void {
		parent::setUp();

		$experiment    = new Test_Type_Ahead_Experiment();
		$this->ability = new Type_Ahead(
			'ai/type-ahead',
			array(
				'label'       => $experiment->get_label(),
				'description' => $experiment->get_description(),
			)
		);
	}

	/**
	 * Tears down the test case.
	 *
	 * @since 1.1.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Returns an accessible reflection method.
	 *
	 * @since 1.1.0
	 *
	 * @param string $name Method name.
	 * @return \ReflectionMethod
	 */
	private function get_method( string $name ): \ReflectionMethod {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( $name );
		$method->setAccessible( true );
		return $method;
	}

	/**
	 * Test the ability definition (guideline categories, schemas, suggestion schema, meta and system instruction)
	 * and the prompt helpers.
	 *
	 * @since 1.1.0
	 */
	public function test_ability_definition() {
		$this->assertSame( array( 'site', 'copy' ), $this->get_method( 'guideline_categories' )->invoke( $this->ability ), 'Guideline categories should be site and copy' );

		$schema = $this->get_method( 'input_schema' )->invoke( $this->ability );
		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertSame( 'object', $schema['type'], 'Input schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Input schema should have properties' );
		foreach ( array( 'block_content', 'preceding_text', 'following_text', 'surrounding_context', 'cursor_position', 'mode', 'max_words', 'manual_trigger' ) as $property ) {
			$this->assertArrayHasKey( $property, $schema['properties'], "Input schema should have {$property}" );
		}
		$this->assertContains( 'block_content', $schema['required'], 'block_content should be required' );

		$schema = $this->get_method( 'output_schema' )->invoke( $this->ability );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertSame( 'object', $schema['type'], 'Output schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Output schema should have properties' );
		foreach ( array( 'suggestion', 'confidence', 'cursor_position' ) as $property ) {
			$this->assertArrayHasKey( $property, $schema['properties'], "Output schema should have {$property}" );
		}

		$schema = $this->get_method( 'suggestion_schema' )->invoke( $this->ability );
		$this->assertSame( 'object', $schema['type'], 'Suggestion schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Suggestion schema should have properties' );
		$this->assertArrayHasKey( 'suggestion', $schema['properties'], 'Suggestion schema should have suggestion' );
		$this->assertArrayHasKey( 'confidence', $schema['properties'], 'Suggestion schema should have confidence' );
		$this->assertContains( 'suggestion', $schema['required'], 'suggestion should be required' );
		$this->assertContains( 'confidence', $schema['required'], 'confidence should be required' );

		$meta = $this->get_method( 'meta' )->invoke( $this->ability );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );

		$instruction = $this->ability->get_system_instruction();
		$this->assertIsString( $instruction, 'System instruction should be a string' );
		$this->assertNotEmpty( $instruction, 'System instruction should not be empty' );

		// The prompt helpers: prepare_prompt_context(), truncate_text() and build_cache_key().
		$context = $this->get_method( 'prepare_prompt_context' )->invoke(
			$this->ability,
			'Block text',
			'Before',
			'After',
			'Neighbors',
			6,
			'smart',
			20,
			true
		);

		$this->assertSame( 'smart', $context['mode'], 'Context should carry the mode' );
		$this->assertSame( 20, $context['max_words'], 'Context should carry max_words' );
		$this->assertSame( 6, $context['cursor_position'], 'Context should carry the cursor position' );
		$this->assertSame( 'Block text', $context['block_content'], 'Context should carry the block content' );
		$this->assertTrue( $context['manual_trigger'], 'Context should carry manual_trigger' );

		$long_text = str_repeat( 'a', 5500 );
		$result    = $this->get_method( 'truncate_text' )->invoke( $this->ability, $long_text );
		$this->assertSame( 5000, mb_strlen( $result ), 'truncate_text() should respect the context limit' );
		$this->assertSame( mb_substr( $long_text, -5000 ), $result, 'truncate_text() should keep the end of the text' );

		$method = $this->get_method( 'build_cache_key' );
		$key_a  = $method->invoke( $this->ability, 'Text', 'Before', 'word', 20 );
		$key_b  = $method->invoke( $this->ability, 'Text', 'Before', 'smart', 20 );
		$this->assertIsString( $key_a, 'Cache key should be a string' );
		$this->assertIsString( $key_b, 'Cache key should be a string' );
		$this->assertNotSame( $key_a, $key_b, 'Cache key should change when the mode changes' );
	}

	/**
	 * Test permission_callback(): edit_posts without a post; with a post, edit_post, missing post and non-REST type.
	 *
	 * @since 1.1.0
	 */
	public function test_permission_callback() {
		$method = $this->get_method( 'permission_callback' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $method->invoke( $this->ability, array() );
		$this->assertInstanceOf( WP_Error::class, $result, 'Subscriber should get WP_Error' );
		$this->assertSame( 'insufficient_capabilities', $result->get_error_code(), 'Error code should be insufficient_capabilities' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $method->invoke( $this->ability, array() ), 'Editor should be allowed without a post' );

		$post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
		$this->assertTrue( $method->invoke( $this->ability, array( 'post_id' => $post_id ) ), 'Editor should be allowed for a valid post' );

		$result = $method->invoke( $this->ability, array( 'post_id' => 999999 ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Missing post should return WP_Error' );
		$this->assertSame( 'post_not_found', $result->get_error_code(), 'Error code should be post_not_found' );

		register_post_type(
			'ai_tahead_private',
			array(
				'public'       => true,
				'show_in_rest' => false,
			)
		);
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => 'ai_tahead_private',
				'post_status' => 'publish',
			)
		);
		$result  = $method->invoke( $this->ability, array( 'post_id' => $post_id ) );
		unregister_post_type( 'ai_tahead_private' );
		$this->assertFalse( $result, 'Non-REST post type should be denied' );
	}

	/**
	 * Test that execute_callback() returns a cached suggestion, including for empty block content.
	 *
	 * @dataProvider data_execute_callback_cached_inputs
	 *
	 * @since 1.1.0
	 *
	 * @param string               $block_content Block content to pass.
	 * @param array<string, mixed> $cached        Cached suggestion.
	 */
	public function test_execute_callback_returns_cached_result( string $block_content, array $cached ) {
		$cache_key = $this->get_method( 'build_cache_key' )->invoke( $this->ability, $block_content, '', 'smart', 20 );

		wp_cache_set( $cache_key, $cached, 'ai-type-ahead', 45 );

		$result = $this->get_method( 'execute_callback' )->invoke(
			$this->ability,
			array(
				'block_content' => $block_content,
			)
		);

		wp_cache_delete( $cache_key, 'ai-type-ahead' );

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertSame( $cached, $result, 'Cached suggestion should be returned' );
	}

	/**
	 * Data provider for test_execute_callback_returns_cached_result().
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	public function data_execute_callback_cached_inputs(): array {
		return array(
			'block content'       => array(
				'Hello world',
				array(
					'suggestion'      => ' next',
					'confidence'      => 0.9,
					'cursor_position' => 11,
				),
			),
			'empty block content' => array(
				'',
				array(
					'suggestion'      => 'Start here',
					'confidence'      => 0.7,
					'cursor_position' => 0,
				),
			),
		);
	}

	/**
	 * Test that generate_suggestion() keeps percent signs in the AI response.
	 *
	 * @since 1.6.0
	 */
	public function test_generate_suggestion_keeps_percent_signs(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'generate_suggestion' );
		$method->setAccessible( true );

		$mock_builder = $this->getMockBuilder( \WP_AI_Client_Prompt_Builder::class )
			->disableOriginalConstructor()
			->addMethods( array( 'is_supported_for_text_generation', 'generate_text' ) )
			->getMock();

		$mock_builder->method( 'is_supported_for_text_generation' )
			->willReturn( true );

		$mock_builder->method( 'generate_text' )
			->willReturn( '{"suggestion":"ürünlerde %50 indirim var.","confidence":0.8}' );

		add_filter(
			'wpai_type_ahead_prompt_builder',
			static function () use ( $mock_builder ) {
				return $mock_builder;
			}
		);

		$result = $method->invoke( $this->ability, array( 'block_content' => 'Tüm' ) );

		remove_all_filters( 'wpai_type_ahead_prompt_builder' );

		$this->assertSame( 'ürünlerde %50 indirim var.', $result['suggestion'] );
	}
}
