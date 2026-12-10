<?php
/**
 * Integration tests for the Slug_Generation Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Slug_Generation\Slug_Generation;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Slug_Generation Ability tests.
 */
class Test_Slug_Generation_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'slug-generation';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Slug Generation',
			'description' => 'Suggests slug suggestions from content',
		);
	}

	/**
	 * Registers the experiment.
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Testable subclass of Slug_Generation to mock AI prompt generation.
 */
class Testable_Slug_Generation extends Slug_Generation {
	/**
	 * Mock response to return from generate_slugs().
	 *
	 * @var list<string>|\WP_Error|null
	 */
	public $mock_response = null;

	/**
	 * Last prompt passed to generate_slugs().
	 *
	 * @var string|null
	 */
	public $last_prompt = null;

	/**
	 * {@inheritDoc}
	 */
	protected function generate_slugs( string $prompt, $context, int $number_of_suggestions ) {
		$this->last_prompt = $prompt;
		if ( null !== $this->mock_response ) {
			return $this->mock_response;
		}

		return parent::generate_slugs( $prompt, $context, $number_of_suggestions );
	}
}

/**
 * Slug_Generation Ability test case.
 */
class Slug_GenerationTest extends WP_UnitTestCase {

	/**
	 * Slug_Generation ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Slug_Generation\Slug_Generation
	 */
	private $ability;

	/**
	 * Testable Slug_Generation ability instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Testable_Slug_Generation
	 */
	private $testable_ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Slug_Generation_Experiment
	 */
	private $experiment;

	/**
	 * Set up test case.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment       = new Test_Slug_Generation_Experiment();
		$this->ability          = new Slug_Generation(
			'ai/slug-generation',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
		$this->testable_ability = new Testable_Slug_Generation(
			'ai/slug-generation',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
	}

	/**
	 * Tear down test case.
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Invokes a protected or private method on an ability instance.
	 *
	 * @param object $ability Ability instance.
	 * @param string $name    Method name.
	 * @param mixed  ...$args Method arguments.
	 * @return mixed Method return value.
	 */
	private function invoke_on( $ability, string $name, ...$args ) {
		$method = ( new \ReflectionClass( $ability ) )->getMethod( $name );
		$method->setAccessible( true );

		return $method->invoke( $ability, ...$args );
	}

	/**
	 * Hooks a mocked prompt builder that returns the given text.
	 *
	 * @param string $response Raw model response.
	 */
	private function mock_prompt_builder( string $response ): void {
		$mock_builder = $this->getMockBuilder( \WP_AI_Client_Prompt_Builder::class )
			->disableOriginalConstructor()
			->addMethods( array( 'is_supported_for_text_generation', 'generate_text' ) )
			->getMock();

		$mock_builder->method( 'is_supported_for_text_generation' )
			->willReturn( true );

		$mock_builder->expects( $this->once() )
			->method( 'generate_text' )
			->willReturn( $response );

		add_filter(
			'wpai_slug_generation_prompt_builder',
			static function () use ( $mock_builder ) {
				return $mock_builder;
			}
		);
	}

	/**
	 * Test the ability definition: schemas, meta, system instruction, the JSON slugs schema, and the guarded instruction file.
	 */
	public function test_ability_definition() {
		$schema = $this->invoke_on( $this->ability, 'input_schema' );
		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Schema should have properties' );
		foreach ( array( 'title', 'content', 'context', 'number_of_suggestions' ) as $property ) {
			$this->assertArrayHasKey( $property, $schema['properties'], "Schema should have {$property} property" );
		}

		$schema = $this->invoke_on( $this->ability, 'output_schema' );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Output schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Output schema should have properties' );
		$this->assertArrayHasKey( 'slugs', $schema['properties'], 'Output schema should have slugs property' );
		$this->assertEquals( 'array', $schema['properties']['slugs']['type'], 'slugs should be array type' );

		$meta = $this->invoke_on( $this->ability, 'meta' );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertTrue( $meta['show_in_rest'] ?? false, 'show_in_rest should be true' );

		$system_instruction = $this->ability->get_system_instruction();
		$this->assertIsString( $system_instruction, 'System instruction should be a string' );
		$this->assertStringContainsString( 'Return exactly 3 suggestions in the "slugs" array', $system_instruction, 'System instruction should default to 3 suggestions' );

		$system_instruction = $this->ability->get_system_instruction( null, array( 'number_of_suggestions' => 5 ) );
		$this->assertIsString( $system_instruction, 'Custom system instruction should be a string' );
		$this->assertStringContainsString( 'Return exactly 5 suggestions in the "slugs" array', $system_instruction, 'System instruction should use the custom number of suggestions' );

		$schema = $this->invoke_on( $this->ability, 'slugs_schema' );
		$this->assertSame( 'object', $schema['type'], 'Slugs schema should be an object' );
		$this->assertSame( array( 'slugs' ), $schema['required'], 'Slugs schema should require slugs' );
		$this->assertFalse( $schema['additionalProperties'], 'Slugs schema should not allow additional properties' );
		$this->assertSame( 'array', $schema['properties']['slugs']['type'], 'slugs should be an array' );
		$this->assertSame( 'string', $schema['properties']['slugs']['items']['type'], 'slugs items should be strings' );

		$file   = TESTS_REPO_ROOT_DIR . '/includes/Abilities/Slug_Generation/system-instruction.php';
		$output = shell_exec( sprintf( '%s %s 2>&1', escapeshellarg( PHP_BINARY ), escapeshellarg( $file ) ) );
		$this->assertEmpty( trim( (string) $output ), 'Direct access to the system instruction file should exit silently' );
	}

	/**
	 * Test permission_callback() without a post: editors pass, subscribers and logged out users fail.
	 */
	public function test_permission_callback_without_post() {
		wp_set_current_user( 0 );
		$result = $this->invoke_on( $this->ability, 'permission_callback', array() );
		$this->assertInstanceOf( WP_Error::class, $result, 'Logged out user should get WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Logged out error code should be insufficient_capabilities' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->invoke_on( $this->ability, 'permission_callback', array() );
		$this->assertInstanceOf( WP_Error::class, $result, 'Subscriber should get WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Subscriber error code should be insufficient_capabilities' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->invoke_on( $this->ability, 'permission_callback', array() ), 'Editor should be allowed' );
	}

	/**
	 * Test permission_callback() with a post context: edit_post, missing post, empty post type, non-REST type, and no edit capability.
	 */
	public function test_permission_callback_with_post() {
		$post_id = $this->factory->post->create(
			array(
				'post_title'   => 'Protected Post',
				'post_content' => 'Test content',
				'post_status'  => 'publish',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->invoke_on( $this->ability, 'permission_callback', array( 'context' => (string) $post_id ) ), 'Editor should be allowed for a post' );

		$result = $this->invoke_on( $this->ability, 'permission_callback', array( 'context' => '99999' ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Missing post should return WP_Error' );
		$this->assertEquals( 'post_not_found', $result->get_error_code(), 'Error code should be post_not_found' );

		register_post_type(
			'test_no_rest_slug',
			array(
				'public'       => true,
				'show_in_rest' => false,
			)
		);
		$no_rest_post_id = $this->factory->post->create(
			array(
				'post_type'   => 'test_no_rest_slug',
				'post_status' => 'publish',
			)
		);
		$result          = $this->invoke_on( $this->ability, 'permission_callback', array( 'context' => (string) $no_rest_post_id ) );
		unregister_post_type( 'test_no_rest_slug' );
		$this->assertFalse( $result, 'Non-REST post type should be denied' );

		// get_post_type() returns an empty value.
		$this->setExpectedIncorrectUsage( 'map_meta_cap' );
		$empty_type_post_id = $this->factory->post->create();
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_type' => '' ), array( 'ID' => $empty_type_post_id ) );
		clean_post_cache( $empty_type_post_id );
		$this->assertFalse( $this->invoke_on( $this->ability, 'permission_callback', array( 'context' => (string) $empty_type_post_id ) ), 'Empty post type should be denied' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->invoke_on( $this->ability, 'permission_callback', array( 'context' => (string) $post_id ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Subscriber should get WP_Error for a post' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Error code should be insufficient_capabilities' );
		$this->assertEquals( 'You do not have permission to generate slugs for this post.', $result->get_error_message(), 'Error message should mention the post' );
	}

	/**
	 * Test that execute_callback() returns an error with no title or content, or a missing post.
	 *
	 * @dataProvider data_execute_callback_errors
	 *
	 * @param array<string, mixed> $input         Ability input.
	 * @param string               $expected_code Expected error code.
	 */
	public function test_execute_callback_returns_error( array $input, string $expected_code ) {
		$result = $this->invoke_on( $this->ability, 'execute_callback', $input );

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
			'no title or content' => array( array(), 'insufficient_data' ),
			'non-existent post'   => array( array( 'context' => '99999' ), 'post_not_found' ),
		);
	}

	/**
	 * Test that execute_callback() builds the prompt and sanitizes the model's suggestions into slugs.
	 *
	 * A published post already uses `existing-slug`; without a post in context the suggestion is not uniquified.
	 *
	 * @dataProvider data_mocked_suggestions
	 *
	 * @param array<string, string>|null $post         Post to use as context, if any.
	 * @param array<string, mixed>       $input        Ability input.
	 * @param string[]                   $mock         Mocked model suggestions.
	 * @param string[]                   $expected     Expected slugs.
	 * @param string[]                   $contains     Strings expected in the prompt.
	 * @param string[]                   $not_contains Strings not expected in the prompt.
	 */
	public function test_execute_callback_with_mocked_suggestions( ?array $post, array $input, array $mock, array $expected, array $contains = array(), array $not_contains = array() ): void {
		$this->factory->post->create(
			array(
				'post_name'   => 'existing-slug',
				'post_status' => 'publish',
			)
		);

		if ( null !== $post ) {
			$input['context'] = (string) $this->factory->post->create( $post );
		}

		$this->testable_ability->mock_response = $mock;

		$result = $this->invoke_on( $this->testable_ability, 'execute_callback', $input );

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertArrayHasKey( 'slugs', $result, 'Result should have slugs' );
		$this->assertSame( $expected, $result['slugs'], 'Unexpected slugs' );
		foreach ( $contains as $needle ) {
			$this->assertStringContainsString( $needle, $this->testable_ability->last_prompt, 'Prompt should contain ' . $needle );
		}
		foreach ( $not_contains as $needle ) {
			$this->assertStringNotContainsString( $needle, $this->testable_ability->last_prompt, 'Prompt should not contain ' . $needle );
		}
	}

	/**
	 * Data provider for test_execute_callback_with_mocked_suggestions().
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function data_mocked_suggestions(): array {
		$original_post = array(
			'post_title'   => 'Original Article Title',
			'post_content' => 'Original article content body.',
		);

		return array(
			'sanitizes and limits suggestions' => array(
				null,
				array(
					'title'                 => 'How to create WordPress plugins',
					'content'               => 'Detailed guide about plugin creation.',
					'number_of_suggestions' => 3,
				),
				array( '  my-first-slug  ', '"My Second Slug!"', 'third_slug', 'fourth-slug' ),
				array( 'my-first-slug', 'my-second-slug', 'third-slug' ),
			),
			'dedupes repeated model output'    => array(
				null,
				array(
					'title'                 => 'Duplicate output test',
					'number_of_suggestions' => 3,
				),
				array( 'first-slug', 'First Slug', 'second-slug', 'third-slug' ),
				array( 'first-slug', 'second-slug', 'third-slug' ),
			),
			'no uniquify without a post'       => array(
				null,
				array( 'title' => 'Some standalone title' ),
				array( 'existing-slug' ),
				array( 'existing-slug' ),
			),
			'post context'                     => array(
				array(
					'post_title'   => 'Sample Article',
					'post_content' => 'Sample content body text.',
				),
				array(),
				array( 'sample-article' ),
				array( 'sample-article' ),
				array( 'Sample Article' ),
			),
			'title overrides post title'       => array(
				$original_post,
				array( 'title' => 'Custom Overridden Title' ),
				array( 'overridden-title-slug' ),
				array( 'overridden-title-slug' ),
				array( '<title>Custom Overridden Title</title>' ),
				array( 'Original Article Title' ),
			),
			'content overrides post content'   => array(
				$original_post,
				array( 'content' => 'Custom Overridden Content Body' ),
				array( 'overridden-content-slug' ),
				array( 'overridden-content-slug' ),
				array( '<content>Custom Overridden Content Body</content>' ),
				array( 'Original article content body.' ),
			),
			'list context'                     => array(
				null,
				array(
					'title'   => 'Array Context Article',
					'context' => array( 'Context line 1', 'Context line 2' ),
				),
				array( 'array-context-slug' ),
				array( 'array-context-slug' ),
				array( "<additional-context>Context line 1\nContext line 2</additional-context>" ),
			),
			'associative context'              => array(
				null,
				array(
					'title'   => 'Assoc Context Article',
					'context' => array(
						'post_type'  => 'post',
						'categories' => array( 'Tech', 'AI' ),
					),
				),
				array( 'assoc-context-slug' ),
				array( 'assoc-context-slug' ),
				array( "<additional-context>post_type: post\ncategories: Tech, AI</additional-context>" ),
			),
		);
	}

	/**
	 * Test that execute_callback() uses wp_unique_post_slug() to avoid collisions, including for unpublished posts.
	 *
	 * `wp_unique_post_slug()` short-circuits for draft, pending, and auto-draft posts, which is
	 * the state a post is in while it is being edited in the block editor. The ability maps those
	 * statuses to `publish` so suggestions are still checked against existing content.
	 *
	 * @dataProvider data_post_statuses
	 *
	 * @param string $post_status The status of the post being edited.
	 */
	public function test_execute_callback_generates_unique_slug( string $post_status ): void {
		$this->factory->post->create(
			array(
				'post_name'   => 'existing-slug',
				'post_status' => 'publish',
			)
		);

		$target_post_id = $this->factory->post->create(
			array(
				'post_name'   => 'new-post',
				'post_status' => $post_status,
			)
		);

		$this->testable_ability->mock_response = array( 'existing-slug' );

		$result = $this->invoke_on( $this->testable_ability, 'execute_callback', array( 'context' => (string) $target_post_id ) );

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertSame(
			array( 'existing-slug-2' ),
			$result['slugs'],
			sprintf( 'Slug collisions should be resolved for %s posts.', $post_status )
		);
	}

	/**
	 * Data provider of post statuses, including those wp_unique_post_slug() short-circuits on.
	 *
	 * @return array<string, array{string}> The post statuses to test.
	 */
	public function data_post_statuses(): array {
		return array(
			'publish'    => array( 'publish' ),
			'draft'      => array( 'draft' ),
			'pending'    => array( 'pending' ),
			'auto-draft' => array( 'auto-draft' ),
		);
	}

	/**
	 * Test that execute_callback() returns no_results for empty or unsanitizable output, and passes WP_Error through.
	 */
	public function test_execute_callback_handles_empty_or_error_results() {
		$this->testable_ability->mock_response = array();
		$result                                = $this->invoke_on( $this->testable_ability, 'execute_callback', array( 'title' => 'Test title' ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Empty suggestions should return WP_Error' );
		$this->assertEquals( 'no_results', $result->get_error_code(), 'Empty suggestions should return no_results' );

		$this->testable_ability->mock_response = array( '   ', '""', '!@#$%^&*()' );
		$result                                = $this->invoke_on( $this->testable_ability, 'execute_callback', array( 'title' => 'Unsanitizable Output Test' ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Unsanitizable suggestions should return WP_Error' );
		$this->assertEquals( 'no_results', $result->get_error_code(), 'Unsanitizable suggestions should return no_results' );
		$this->assertEquals( 'No slug suggestion was generated.', $result->get_error_message(), 'Unexpected no_results message' );

		$expected_error                        = new WP_Error( 'test_error', 'Test error message' );
		$this->testable_ability->mock_response = $expected_error;
		$result                                = $this->invoke_on( $this->testable_ability, 'execute_callback', array( 'title' => 'Test title' ) );
		$this->assertSame( $expected_error, $result, 'WP_Error from generate_slugs() should be returned as-is' );
	}

	/**
	 * Test that generate_slugs() returns WP_Error when prompt builder or provider validation fails.
	 */
	public function test_generate_slugs_returns_error_when_prompt_builder_fails(): void {
		$result = $this->invoke_on( $this->ability, 'generate_slugs', '<title>Test Prompt</title>', 'context', 3 );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertEquals(
			'Slug generation failed. Please ensure you have a connected provider that supports text generation.',
			$result->get_error_message(),
			'Unexpected error message'
		);
	}

	/**
	 * Test that generate_slugs() decodes the structured JSON response, discarding non-string entries,
	 * and returns invalid_response when the response cannot be parsed.
	 *
	 * @dataProvider data_model_responses
	 *
	 * @param string        $response The raw model response.
	 * @param string[]|null $expected Expected slugs, or null when an invalid_response error is expected.
	 */
	public function test_generate_slugs_parses_response( string $response, ?array $expected ): void {
		$this->mock_prompt_builder( $response );

		$result = $this->invoke_on( $this->ability, 'generate_slugs', '<title>Test Prompt</title>', '', 3 );

		remove_all_filters( 'wpai_slug_generation_prompt_builder' );

		if ( null === $expected ) {
			$this->assertInstanceOf( WP_Error::class, $result, 'Unparseable response should return WP_Error' );
			$this->assertEquals( 'invalid_response', $result->get_error_code(), 'Error code should be invalid_response' );
			return;
		}

		$this->assertSame( $expected, $result, 'Unexpected slugs' );
	}

	/**
	 * Data provider of model responses for test_generate_slugs_parses_response().
	 *
	 * @return array<string, array{0: string, 1: string[]|null}>
	 */
	public function data_model_responses(): array {
		return array(
			'valid JSON'         => array( '{"slugs":["generated-slug-1","generated-slug-2"]}', array( 'generated-slug-1', 'generated-slug-2' ) ),
			'non-string entries' => array( '{"slugs":["good-slug",42,null,{"nested":"object"},"another-slug"]}', array( 'good-slug', 'another-slug' ) ),
			'plain text'         => array( "my-slug\nanother-slug", null ),
			'empty string'       => array( '', null ),
			'wrong shape'        => array( '{"suggestions":["my-slug"]}', null ),
			'slugs not array'    => array( '{"slugs":"my-slug"}', null ),
		);
	}
}
