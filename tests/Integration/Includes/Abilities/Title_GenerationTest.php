<?php
/**
 * Integration tests for the Title_Generation Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Title_Generation\Title_Generation;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Title_Generation Ability tests.
 *
 * @since 0.1.0
 */
class Test_Title_Generation_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'title-generation';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Title Generation',
			'description' => 'Generates title suggestions from content',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Title_Generation Ability test case.
 *
 * @since 0.1.0
 */
class Title_GenerationTest extends WP_UnitTestCase {

	/**
	 * Title_Generation ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Title_Generation\Title_Generation
	 */
	private $ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Title_Generation_Experiment
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since 0.1.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment = new Test_Title_Generation_Experiment();
		$this->ability    = new Title_Generation(
			'ai/title-generation',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.1.0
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
		$this->assertEquals( 'string', $schema['properties']['content']['type'], 'Content should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['content']['sanitize_callback'], 'Content should use sanitize_text_field' );
		$this->assertEquals( 'string', $schema['properties']['context']['type'], 'Context should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['context']['sanitize_callback'], 'Context should use sanitize_text_field' );

		$schema = $this->invoke( 'output_schema' );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Output schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Output schema should have properties' );
		$this->assertArrayHasKey( 'title', $schema['properties'], 'Output schema should have title property' );
		$this->assertEquals( 'string', $schema['properties']['title']['type'], 'Title should be string type' );

		$meta = $this->invoke( 'meta' );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );

		$this->assertIsString( $this->ability->get_system_instruction(), 'System instruction should be a string' );
	}

	/**
	 * Test that execute_callback() generates a title from content, a post ID, or both.
	 *
	 * @dataProvider data_execute_callback_inputs
	 *
	 * @since 0.1.0
	 *
	 * @param bool        $use_post Whether to pass a post ID as context.
	 * @param string|null $content  Content to pass, if any.
	 */
	public function test_execute_callback_generates_title( bool $use_post, ?string $content ) {
		$input = array();
		if ( null !== $content ) {
			$input['content'] = $content;
		}
		if ( $use_post ) {
			$input['context'] = $this->factory->post->create(
				array(
					'post_content' => 'Post content takes priority.',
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

		// Result may be array (success) or WP_Error (if AI client unavailable).
		if ( is_wp_error( $result ) ) {
			$this->markTestSkipped( 'AI client not available in test environment: ' . $result->get_error_message() );
			return;
		}

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertArrayHasKey( 'title', $result, 'Result should have title key' );
		$this->assertIsString( $result['title'], 'Title should be a string' );
		$this->assertNotEmpty( $result['title'], 'Should generate a title' );
	}

	/**
	 * Data provider for test_execute_callback_generates_title().
	 *
	 * @return array<string, array{0: bool, 1: string|null}>
	 */
	public function data_execute_callback_inputs(): array {
		return array(
			'content only'        => array( false, 'This is some test content.' ),
			'post ID only'        => array( true, null ),
			'post ID and content' => array( true, 'This content is passed explicitly.' ),
		);
	}

	/**
	 * Test that execute_callback() returns errors for a missing post or missing content.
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
			'non-existent post' => array( array( 'context' => 99999 ), 'post_not_found' ),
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
	 * Test permission_callback() with a post ID context: edit_post check, missing post and non-REST post type.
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
		$editor  = $this->factory->user->create( array( 'role' => 'editor' ) );

		wp_set_current_user( $editor );
		$this->assertTrue( $this->invoke( 'permission_callback', array( 'context' => $post_id ) ), 'Permission should be granted for user with edit_post capability' );

		$result = $this->invoke( 'permission_callback', array( 'context' => 99999 ) );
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
		$this->assertFalse( $this->invoke( 'permission_callback', array( 'context' => $no_rest_post_id ) ), 'Permission should be denied for post type without show_in_rest' );
		unregister_post_type( 'test_no_rest' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->invoke( 'permission_callback', array( 'context' => $post_id ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Subscriber should get WP_Error for a post' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Error code should be insufficient_capabilities' );
	}
}
