<?php
/**
 * Integration tests for the Summarization Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Summarization\Summarization;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Summarization Ability tests.
 *
 * @since 0.2.0
 */
class Test_Summarization_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'summarization';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Content Summarization',
			'description' => 'Summarizes long-form content into digestible overviews',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 0.2.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Summarization Ability test case.
 *
 * @since 0.2.0
 */
class SummarizationTest extends WP_UnitTestCase {

	/**
	 * Summarization ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Summarization\Summarization
	 */
	private $ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Summarization_Experiment
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since 0.2.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment = new Test_Summarization_Experiment();
		$this->ability    = new Summarization(
			'ai/summarization',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.2.0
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
	 * Test the ability definition: guideline categories, category, schemas, meta and system instruction.
	 *
	 * @since 0.1.0
	 */
	public function test_ability_definition() {
		$this->assertSame( array( 'site', 'copy' ), $this->invoke( 'guideline_categories' ), 'Guideline categories should be site and copy' );
		$this->assertEquals( 'ai-experiments', $this->invoke( 'category' ), 'Category should be ai-experiments' );

		$schema = $this->invoke( 'input_schema' );
		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Schema should have properties' );
		$this->assertArrayHasKey( 'content', $schema['properties'], 'Schema should have content property' );
		$this->assertArrayHasKey( 'context', $schema['properties'], 'Schema should have context property' );
		$this->assertArrayHasKey( 'length', $schema['properties'], 'Schema should have length property' );
		$this->assertEquals( 'string', $schema['properties']['content']['type'], 'Content should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['content']['sanitize_callback'], 'Content should use sanitize_text_field' );
		$this->assertEquals( 'string', $schema['properties']['context']['type'], 'Context should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['context']['sanitize_callback'], 'Context should use sanitize_text_field' );
		$this->assertEquals( 'string', $schema['properties']['length']['type'], 'Length should be string type' );
		$this->assertEquals( array( 'short', 'medium', 'long' ), $schema['properties']['length']['enum'], 'Length should be enum with values short, medium, long' );

		$schema = $this->invoke( 'output_schema' );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertEquals( 'string', $schema['type'], 'Output schema type should be string' );
		$this->assertArrayHasKey( 'description', $schema, 'Output schema should have description' );

		$meta = $this->invoke( 'meta' );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );

		$this->assertIsString( $this->ability->get_system_instruction(), 'System instruction should be a string' );
	}

	/**
	 * Test that execute_callback() summarizes content, a post ID context, or content with string context.
	 *
	 * @dataProvider data_execute_callback_inputs
	 *
	 * @since 0.1.0
	 *
	 * @param bool                 $use_post Whether to pass a post ID as context.
	 * @param array<string, mixed> $input    Ability input.
	 */
	public function test_execute_callback_summarizes( bool $use_post, array $input ) {
		if ( $use_post ) {
			$input['context'] = (string) $this->factory->post->create(
				array(
					'post_content' => 'This is post content that needs to be summarized. It contains multiple sentences to provide enough context for a meaningful summary.',
					'post_title'   => 'Test Post',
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
	 * Data provider for test_execute_callback_summarizes().
	 *
	 * @return array<string, array{0: bool, 1: array<string, mixed>}>
	 */
	public function data_execute_callback_inputs(): array {
		return array(
			'content only'               => array( false, array( 'content' => 'This is some test content that needs to be summarized. It contains multiple sentences to provide enough context for a meaningful summary.' ) ),
			'post ID context'            => array( true, array() ),
			'content and string context' => array(
				false,
				array(
					'content' => 'This is some test content that needs to be summarized.',
					'context' => 'This is additional context that should be included.',
				),
			),
		);
	}

	/**
	 * Test that execute_callback() returns the expected error for invalid input.
	 *
	 * @dataProvider data_execute_callback_errors
	 *
	 * @since 0.1.0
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
		);
	}

	/**
	 * Test permission_callback() without a post: editors pass, subscribers and logged out users fail.
	 *
	 * @since 0.1.0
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
	 * Test permission_callback() with a post: edit_post check, missing post and non-REST post type.
	 *
	 * @since 0.1.0
	 */
	public function test_permission_callback_with_post() {
		$post_id = $this->factory->post->create(
			array(
				'post_content' => 'Test content',
				'post_status'  => 'publish',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->invoke( 'permission_callback', array( 'context' => (string) $post_id ) ), 'Permission should be granted for user with edit_post capability' );

		$result = $this->invoke( 'permission_callback', array( 'context' => '99999' ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Non-existent post should return WP_Error' );
		$this->assertEquals( 'post_not_found', $result->get_error_code(), 'Error code should be post_not_found' );

		register_post_type(
			'test_no_rest',
			array(
				'public'       => true,
				'show_in_rest' => false,
			)
		);
		$no_rest_post_id = $this->factory->post->create(
			array(
				'post_content' => 'Test content',
				'post_type'    => 'test_no_rest',
				'post_status'  => 'publish',
			)
		);
		$result          = $this->invoke( 'permission_callback', array( 'context' => (string) $no_rest_post_id ) );
		unregister_post_type( 'test_no_rest' );
		$this->assertFalse( $result, 'Permission should be denied for post type without show_in_rest' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->invoke( 'permission_callback', array( 'context' => (string) $post_id ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Subscriber should get WP_Error for a post' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Error code should be insufficient_capabilities' );
	}

	/**
	 * Test that execute_callback() keeps percent signs and paragraph newlines in the output.
	 *
	 * @since 1.6.0
	 */
	public function test_execute_callback_keeps_percent_signs_and_newlines_in_output(): void {
		$ability = new class(
			'ai/summarization',
			array(
				'label'       => 'Content Summarization',
				'description' => 'Test',
			)
		) extends Summarization {
			protected function generate_summary( string $content, $context, string $length ) {
				return "Tüm ürünlerde %50 indirim var.\n\nTişörtler %100 pamuk.";
			}
		};

		$reflection = new \ReflectionClass( $ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$result = $method->invoke( $ability, array( 'content' => 'Some test content.' ) );

		$this->assertSame( "Tüm ürünlerde %50 indirim var.\n\nTişörtler %100 pamuk.", $result, 'Percent signs and double newlines should be preserved' );
	}
}
