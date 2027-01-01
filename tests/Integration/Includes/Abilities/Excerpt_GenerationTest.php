<?php
/**
 * Integration tests for the Excerpt_Generation Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Excerpt_Generation\Excerpt_Generation;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Excerpt_Generation Ability tests.
 *
 * @since 0.1.0
 */
class Test_Excerpt_Generation_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'excerpt-generation';
	}

	/**
	 * Loads experiment metadata.
	 *
	 * @since 0.1.0
	 *
	 * @return array{label: string, description: string} Experiment metadata.
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Excerpt Generation',
			'description' => 'Generates excerpt suggestions from content',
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
 * Excerpt_Generation Ability test case.
 *
 * @since 0.1.0
 */
class Excerpt_GenerationTest extends WP_UnitTestCase {

	/**
	 * Excerpt_Generation ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Excerpt_Generation\Excerpt_Generation
	 */
	private $ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Excerpt_Generation_Experiment
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since 0.1.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment = new Test_Excerpt_Generation_Experiment();
		$this->ability    = new Excerpt_Generation(
			'ai/excerpt-generation',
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
	 * Test the ability's definition, the execute_callback() error paths and how it cleans the model's excerpt.
	 *
	 * @since 0.1.0
	 */
	public function test_ability_definition_and_execute_callback_output(): void {
		// guideline_categories() returns site and copy.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'guideline_categories' );
		$method->setAccessible( true );

		$this->assertSame(
			array( 'site', 'copy' ),
			$method->invoke( $this->ability )
		);

		// category() returns the correct category.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'category' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->ability );

		$this->assertEquals( 'ai-experiments', $result, 'Category should be ai-experiments' );

		// input_schema() returns the expected schema structure.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'input_schema' );
		$method->setAccessible( true );

		$schema = $method->invoke( $this->ability );

		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Schema should have properties' );
		$this->assertArrayHasKey( 'content', $schema['properties'], 'Schema should have content property' );
		$this->assertArrayHasKey( 'context', $schema['properties'], 'Schema should have context property' );
		$this->assertArrayNotHasKey( 'candidates', $schema['properties'], 'Schema should not have candidates property' );

		// Verify content property.
		$this->assertEquals( 'string', $schema['properties']['content']['type'], 'Content should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['content']['sanitize_callback'], 'Content should use sanitize_text_field' );

		// Verify context property.
		$this->assertEquals( 'string', $schema['properties']['context']['type'], 'Context should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['context']['sanitize_callback'], 'Context should use sanitize_text_field' );

		// output_schema() returns the expected schema structure.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'output_schema' );
		$method->setAccessible( true );

		$schema = $method->invoke( $this->ability );

		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertEquals( 'string', $schema['type'], 'Schema type should be string' );
		$this->assertArrayHasKey( 'description', $schema, 'Schema should have description' );

		// get_system_instruction() returns the system instruction.
		$system_instruction = $this->ability->get_system_instruction();

		// System instruction may be empty if file doesn't exist, or contain content if it does.
		// We just verify it returns a string.
		$this->assertIsString( $system_instruction, 'System instruction should be a string' );

		// meta() returns the expected meta structure.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'meta' );
		$method->setAccessible( true );

		$meta = $method->invoke( $this->ability );

		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );

		// execute_callback() returns error when context points to non-existent post.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$input  = array(
			'context' => '99999', // Non-existent post ID as string.
		);
		$result = $method->invoke( $this->ability, $input );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertEquals( 'post_not_found', $result->get_error_code(), 'Error code should be post_not_found' );

		// execute_callback() returns error when content is missing.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$input  = array();
		$result = $method->invoke( $this->ability, $input );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertEquals( 'content_not_provided', $result->get_error_code(), 'Error code should be content_not_provided' );

		// execute_callback() keeps percent signs in the excerpt.
		$ability = new class(
			'ai/excerpt-generation',
			array(
				'label'       => 'Excerpt Generation',
				'description' => 'Test',
			)
		) extends Excerpt_Generation {
			protected function generate_excerpt( string $content, $context ) {
				return 'Tüm ürünlerde %50 indirim ve %100 pamuk tişörtler.';
			}
		};

		$reflection = new \ReflectionClass( $ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$result = $method->invoke( $ability, array( 'content' => 'Tüm ürünlerde %50 indirim.' ) );

		$this->assertSame( 'Tüm ürünlerde %50 indirim ve %100 pamuk tişörtler.', $result );

		// execute_callback() returns no_results when the excerpt is empty once quotes, markup and whitespace are removed.
		$ability = new class(
			'ai/excerpt-generation',
			array(
				'label'       => 'Excerpt Generation',
				'description' => 'Test',
			)
		) extends Excerpt_Generation {
			/**
			 * The text the fake model returns.
			 *
			 * @var string
			 */
			public $model_output = '';

			protected function generate_excerpt( string $content, $context ) {
				return $this->model_output;
			}
		};

		$reflection = new \ReflectionClass( $ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$empty_outputs = array(
			'empty string'  => '',
			'double quotes' => '""',
			'single quote'  => "'",
			'markup only'   => '<p></p>',
			'whitespace'    => " \n ",
		);

		foreach ( $empty_outputs as $label => $model_output ) {
			$ability->model_output = $model_output;

			$result = $method->invoke( $ability, array( 'content' => 'This is test content for excerpt generation.' ) );

			$this->assertInstanceOf( WP_Error::class, $result, "An empty excerpt should return a WP_Error: {$label}." );
			$this->assertSame( 'no_results', $result->get_error_code(), "Error code should be no_results: {$label}." );
		}
	}

	/**
	 * Test that execute_callback() handles content parameter correctly.
	 *
	 * @since 0.1.0
	 */
	public function test_execute_callback_with_content() {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$input = array(
			'content' => 'This is some test content.',
		);

		try {
			$result = $method->invoke( $this->ability, $input );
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
		$this->assertNotEmpty( $result, 'Excerpt should not be empty' );
	}

	/**
	 * Test that execute_callback() handles context parameter with post ID correctly.
	 *
	 * @since 0.1.0
	 */
	public function test_execute_callback_with_post_id() {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		// Create a test post.
		$post_id = $this->factory->post->create(
			array(
				'post_content' => 'This is post content.',
				'post_title'   => 'Test Post',
			)
		);

		$input = array(
			'context' => (string) $post_id,
		);

		try {
			$result = $method->invoke( $this->ability, $input );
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
		$this->assertNotEmpty( $result, 'Excerpt should not be empty' );
	}

	/**
	 * Test that execute_callback() prioritizes context (post ID) over content.
	 *
	 * @since 0.1.0
	 */
	public function test_execute_callback_post_id_overrides_content() {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		// Create a test post.
		$post_id = $this->factory->post->create(
			array(
				'post_content' => 'Post content takes priority.',
				'post_title'   => 'Test Post',
			)
		);

		$input = array(
			'content' => 'This content should be ignored.',
			'context' => (string) $post_id,
		);

		try {
			$result = $method->invoke( $this->ability, $input );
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
		// The feature's generate_excerpt uses the post content, verified by excerpt being generated.
		$this->assertNotEmpty( $result, 'Should generate excerpt from post content' );
	}

	/**
	 * Test that execute_callback() returns a single, sanitized and trimmed excerpt.
	 *
	 * @since 0.1.0
	 */
	public function test_execute_callback_sanitizes_and_trims_excerpt() {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$input = array(
			'content' => 'This is test content for excerpt generation.',
		);

		try {
			$result = $method->invoke( $this->ability, $input );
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
		$this->assertArrayHasKey( 'excerpt', $result, 'Result should have excerpt key' );
		$this->assertIsString( $result['excerpt'], 'Excerpt should be a string, not an array' );
		$this->assertArrayNotHasKey( 'excerpts', $result, 'Result should not have excerpts key' );

		// Verify excerpt doesn't start or end with quotes (should be trimmed).
		$excerpt = $result['excerpt'];
		$this->assertStringNotStartsWith( '"', $excerpt, 'Excerpt should not start with double quote' );
		$this->assertStringNotEndsWith( '"', $excerpt, 'Excerpt should not end with double quote' );
		$this->assertStringNotStartsWith( "'", $excerpt, 'Excerpt should not start with single quote' );
		$this->assertStringNotEndsWith( "'", $excerpt, 'Excerpt should not end with single quote' );
	}

	/**
	 * Test permission_callback() for capabilities, post IDs and post types without show_in_rest.
	 *
	 * @since 0.1.0
	 */
	public function test_permission_callback() {
		// permission_callback() returns true for user with edit_posts capability.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		// Create a user with edit_posts capability.
		$user_id = $this->factory->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		$result = $method->invoke( $this->ability, array() );

		$this->assertTrue( $result, 'Permission should be granted for user with edit_posts capability' );

		// permission_callback() returns error for user without edit_posts capability.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		// Create a user without edit_posts capability.
		$user_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );

		$result = $method->invoke( $this->ability, array() );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Error code should be insufficient_capabilities' );

		// permission_callback() returns error for logged out user.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		// Ensure no user is logged in.
		wp_set_current_user( 0 );

		$result = $method->invoke( $this->ability, array() );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Error code should be insufficient_capabilities' );

		// permission_callback() returns true for user with edit_post capability.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		// Create a test post.
		$post_id = $this->factory->post->create(
			array(
				'post_content' => 'Test content',
				'post_status'  => 'publish',
			)
		);

		// Create a user with edit capability (editor role has edit_post for all posts).
		$user_id = $this->factory->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		$result = $method->invoke( $this->ability, array( 'context' => (string) $post_id ) );

		$this->assertTrue( $result, 'Permission should be granted for user with edit_post capability' );

		// permission_callback() returns error for user without edit_post capability.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		// Create a test post.
		$post_id = $this->factory->post->create(
			array(
				'post_content' => 'Test content',
				'post_status'  => 'publish',
			)
		);

		// Create a user with only read capability (subscriber role has read_post but not edit_post).
		$user_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );

		$result = $method->invoke( $this->ability, array( 'context' => (string) $post_id ) );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Error code should be insufficient_capabilities' );

		// permission_callback() returns error for non-existent post.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		$user_id = $this->factory->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		$result = $method->invoke( $this->ability, array( 'context' => '99999' ) );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertEquals( 'post_not_found', $result->get_error_code(), 'Error code should be post_not_found' );

		// permission_callback() returns false for post type without show_in_rest.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		// Register a custom post type without show_in_rest.
		register_post_type(
			'test_no_rest',
			array(
				'public'       => true,
				'show_in_rest' => false,
			)
		);

		// Create a test post with this post type.
		$post_id = $this->factory->post->create(
			array(
				'post_content' => 'Test content',
				'post_type'    => 'test_no_rest',
				'post_status'  => 'publish',
			)
		);

		$user_id = $this->factory->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		$result = $method->invoke( $this->ability, array( 'context' => (string) $post_id ) );

		$this->assertFalse( $result, 'Permission should be denied for post type without show_in_rest' );

		// Clean up.
		unregister_post_type( 'test_no_rest' );
	}
}
