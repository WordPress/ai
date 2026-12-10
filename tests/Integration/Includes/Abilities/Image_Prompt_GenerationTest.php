<?php
/**
 * Integration tests for the Image_Prompt_Generation Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Image\Generate_Image_Prompt;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Image_Prompt_Generation Ability tests.
 *
 * @since 0.3.0
 */
class Test_Image_Prompt_Generation_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'image-prompt-generation';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Image Prompt Generation',
			'description' => 'Generates a prompt from post content that can be used to generate an image',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 0.3.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Image_Prompt_Generation Ability test case.
 *
 * @since 0.3.0
 */
class Image_Prompt_GenerationTest extends WP_UnitTestCase {

	/**
	 * Image_Prompt_Generation ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Image\Generate_Image_Prompt
	 */
	private $ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Image_Prompt_Generation_Experiment
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since 0.3.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment = new Test_Image_Prompt_Generation_Experiment();
		$this->ability    = new Generate_Image_Prompt(
			'ai/image-prompt-generation',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.3.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Invokes a protected or private method on the ability.
	 *
	 * @param string $name    Method name.
	 * @param mixed  ...$args Method arguments.
	 * @return mixed Method return value.
	 */
	private function invoke( string $name, ...$args ) {
		$method = ( new \ReflectionClass( $this->ability ) )->getMethod( $name );
		$method->setAccessible( true );

		return $method->invoke( $this->ability, ...$args );
	}

	/**
	 * Test the ability definition: guideline categories, category, schemas and meta.
	 *
	 * @since 0.3.0
	 */
	public function test_ability_definition() {
		$this->assertSame( array( 'site', 'images' ), $this->invoke( 'guideline_categories' ), 'Guideline categories should be site and images' );
		$this->assertEquals( 'ai-experiments', $this->invoke( 'category' ), 'Category should be ai-experiments' );

		$schema = $this->invoke( 'input_schema' );
		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Schema should have properties' );
		$this->assertArrayHasKey( 'content', $schema['properties'], 'Schema should have content property' );
		$this->assertArrayHasKey( 'context', $schema['properties'], 'Schema should have context property' );
		$this->assertArrayHasKey( 'style', $schema['properties'], 'Schema should have style property' );
		$this->assertArrayHasKey( 'required', $schema, 'Schema should have required array' );
		$this->assertContains( 'content', $schema['required'], 'Content should be required' );
		$this->assertEquals( 'string', $schema['properties']['content']['type'], 'Content should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['content']['sanitize_callback'], 'Content should use sanitize_text_field' );
		$this->assertEquals( 'string', $schema['properties']['context']['type'], 'Context should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['context']['sanitize_callback'], 'Context should use sanitize_text_field' );
		$this->assertEquals( 'string', $schema['properties']['style']['type'], 'Style should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['style']['sanitize_callback'], 'Style should use sanitize_text_field' );

		$schema = $this->invoke( 'output_schema' );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertEquals( 'string', $schema['type'], 'Output schema type should be string' );
		$this->assertArrayHasKey( 'description', $schema, 'Output schema should have description' );
		$this->assertEquals( 'The image generation prompt.', $schema['description'], 'Description should match' );

		$meta = $this->invoke( 'meta' );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );
		$this->assertArrayHasKey( 'mcp', $meta, 'Meta should have mcp' );
		$this->assertIsArray( $meta['mcp'], 'mcp should be an array' );
		$this->assertArrayHasKey( 'public', $meta['mcp'], 'mcp should have public' );
		$this->assertTrue( $meta['mcp']['public'], 'mcp public should be true' );
		$this->assertArrayHasKey( 'type', $meta['mcp'], 'mcp should have type' );
		$this->assertEquals( 'prompt', $meta['mcp']['type'], 'mcp type should be prompt' );
	}

	/**
	 * Test that execute_callback() generates a prompt from content, context, style or a post ID.
	 *
	 * @dataProvider data_execute_callback_inputs
	 *
	 * @since 0.3.0
	 *
	 * @param bool                 $use_post Whether to pass a post ID as context.
	 * @param array<string, mixed> $input    Ability input.
	 */
	public function test_execute_callback_generates_prompt( bool $use_post, array $input ) {
		if ( $use_post ) {
			$input['context'] = (string) $this->factory->post->create(
				array(
					'post_content' => 'This article discusses the benefits of renewable energy.',
					'post_title'   => 'Renewable Energy Solutions',
				)
			);
		}

		try {
			$result = $this->invoke( 'execute_callback', $input );
		} catch ( \Throwable $e ) {
			$this->markTestSkipped( 'AI client not available in test environment: ' . $e->getMessage() );
			return;
		}

		// Result may be string (success) or WP_Error (if AI client unavailable).
		if ( is_wp_error( $result ) ) {
			$this->markTestSkipped( 'AI client not available in test environment: ' . $result->get_error_message() );
			return;
		}

		$this->assertIsString( $result, 'Result should be a string' );
		$this->assertNotEmpty( $result, 'Result should not be empty' );
	}

	/**
	 * Data provider for test_execute_callback_generates_prompt().
	 *
	 * @return array<string, array{0: bool, 1: array<string, mixed>}>
	 */
	public function data_execute_callback_inputs(): array {
		return array(
			'content only'               => array( false, array( 'content' => 'This article discusses the benefits of renewable energy and solar power installations.' ) ),
			'content, context and style' => array(
				false,
				array(
					'content' => 'This article discusses modern office design trends.',
					'context' => 'Title: Modern Office Design\nType: post',
					'style'   => 'Editorial style, professional photography',
				),
			),
			'post ID context'            => array( true, array() ),
			'content overrides post'     => array( true, array( 'content' => 'This content should be used instead of post content.' ) ),
		);
	}

	/**
	 * Test that execute_callback() returns the expected error for invalid input.
	 *
	 * @dataProvider data_execute_callback_errors
	 *
	 * @since 0.3.0
	 *
	 * @param array<string, mixed> $input         Ability input.
	 * @param string               $expected_code Expected error code.
	 */
	public function test_execute_callback_returns_error( array $input, string $expected_code ) {
		$result = $this->invoke( 'execute_callback', $input );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertEquals( $expected_code, $result->get_error_code(), 'Unexpected error code' );
	}

	/**
	 * Data provider for test_execute_callback_returns_error().
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public function data_execute_callback_errors(): array {
		return array(
			'non-existent post' => array( array( 'context' => '99999' ), 'post_not_found' ),
			'no content'        => array( array(), 'content_not_provided' ),
			'empty content'     => array( array( 'content' => '' ), 'content_not_provided' ),
		);
	}

	/**
	 * Test permission_callback() without a post: editors pass, subscribers and logged out users fail.
	 *
	 * @since 0.3.0
	 */
	public function test_permission_callback_without_post() {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->invoke( 'permission_callback', array() ), 'Permission should be granted for user with edit_posts capability' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->invoke( 'permission_callback', array() );
		$this->assertInstanceOf( WP_Error::class, $result, 'Subscriber should get WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Subscriber error code should be insufficient_capabilities' );

		wp_set_current_user( 0 );
		$result = $this->invoke( 'permission_callback', array() );
		$this->assertInstanceOf( WP_Error::class, $result, 'Logged out user should get WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Logged out error code should be insufficient_capabilities' );
	}

	/**
	 * Test that permission_callback() returns an error for a post the user cannot edit.
	 *
	 * @since 0.3.0
	 */
	public function test_permission_callback_returns_error_for_post_user_cannot_edit() {
		$post_id = $this->factory->post->create( array( 'post_author' => $this->factory->user->create( array( 'role' => 'editor' ) ) ) );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'contributor' ) ) );

		$result = $this->invoke( 'permission_callback', array( 'context' => (string) $post_id ) );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertSame( 'insufficient_capabilities', $result->get_error_code(), 'Error code should be insufficient_capabilities' );
		$this->assertSame( 'You do not have permission to generate image prompts for this post.', $result->get_error_message(), 'Error message should mention the post' );
	}

	/**
	 * Test that execute_callback() keeps percent signs in the image prompt.
	 *
	 * @since 1.6.0
	 */
	public function test_execute_callback_keeps_percent_signs_in_output(): void {
		$ability = new class(
			'ai/image-prompt-generation',
			array(
				'label'       => 'Image Prompt Generation',
				'description' => 'Test',
			)
		) extends Generate_Image_Prompt {
			protected function generate_prompt( string $content, $context, string $style ) {
				return 'Üzerinde "%50 indirim" yazan bir mağaza vitrini.';
			}
		};

		$reflection = new \ReflectionClass( $ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$result = $method->invoke( $ability, array( 'content' => 'Tüm ürünlerde %50 indirim.' ) );

		$this->assertSame( 'Üzerinde "%50 indirim" yazan bir mağaza vitrini.', $result );
	}
}
