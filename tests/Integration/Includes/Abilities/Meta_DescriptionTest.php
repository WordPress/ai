<?php
/**
 * Integration tests for the Meta_Description Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Meta_Description\Meta_Description;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Meta_Description Ability tests.
 *
 * @since 0.7.0
 */
class Test_Meta_Description_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'meta-description';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Meta Description',
			'description' => 'Generates meta description suggestions with SEO plugin integration',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 0.7.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Meta_Description Ability test case.
 *
 * @since 0.7.0
 */
class Meta_DescriptionTest extends WP_UnitTestCase {

	/**
	 * Meta_Description ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Meta_Description\Meta_Description
	 */
	private $ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Meta_Description_Experiment
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since 0.7.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment = new Test_Meta_Description_Experiment();
		$this->ability    = new Meta_Description(
			'ai/meta-description',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.7.0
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
	 * Test the ability definition: category, schemas, system instruction and meta.
	 *
	 * @since 0.7.0
	 */
	public function test_ability_definition() {
		$this->assertEquals( 'ai-experiments', $this->invoke( 'category' ), 'Category should be ai-experiments' );

		$schema = $this->invoke( 'input_schema' );
		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Schema should have properties' );
		$this->assertArrayHasKey( 'content', $schema['properties'], 'Schema should have content property' );
		$this->assertArrayHasKey( 'title', $schema['properties'], 'Schema should have title property' );
		$this->assertArrayHasKey( 'post_id', $schema['properties'], 'Schema should have post_id property' );
		$this->assertEquals( 'string', $schema['properties']['content']['type'], 'Content should be string type' );
		$this->assertEquals( 'string', $schema['properties']['title']['type'], 'Title should be string type' );
		$this->assertEquals( 'integer', $schema['properties']['post_id']['type'], 'Post ID should be integer type' );

		$schema = $this->invoke( 'output_schema' );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Output schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Output schema should have properties' );
		$this->assertArrayHasKey( 'description', $schema['properties'], 'Output schema should have description property' );
		$this->assertEquals( 'object', $schema['properties']['description']['type'], 'Description should be object type' );
		$this->assertArrayHasKey( 'text', $schema['properties']['description']['properties'], 'Description should have text property' );
		$this->assertArrayHasKey( 'character_count', $schema['properties']['description']['properties'], 'Description should have character_count property' );

		$system_instruction = $this->ability->get_system_instruction();
		$this->assertIsString( $system_instruction, 'System instruction should be a string' );
		$this->assertNotEmpty( $system_instruction, 'System instruction should not be empty' );
		$this->assertStringContainsString( 'meta description', $system_instruction, 'System instruction should mention meta descriptions' );

		$meta = $this->invoke( 'meta' );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );
	}

	/**
	 * Test that execute_callback() generates a description from content, a post, or a post with overrides.
	 *
	 * @dataProvider data_execute_callback_inputs
	 *
	 * @since 0.7.0
	 *
	 * @param bool                 $use_post Whether to pass a post ID.
	 * @param array<string, mixed> $input    Ability input.
	 */
	public function test_execute_callback_generates_description( bool $use_post, array $input ) {
		if ( $use_post ) {
			$input['post_id'] = $this->factory->post->create(
				array(
					'post_content' => 'Content about testing meta descriptions in WordPress plugins.',
					'post_title'   => 'Post Title',
				)
			);
		}

		try {
			$result = $this->invoke( 'execute_callback', $input );
		} catch ( \Throwable $e ) {
			$this->markTestSkipped( 'AI client not available in test environment: ' . $e->getMessage() );
			return;
		}

		if ( is_wp_error( $result ) ) {
			$this->markTestSkipped( 'AI client not available in test environment: ' . $result->get_error_message() );
			return;
		}

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertArrayHasKey( 'description', $result, 'Result should have description key' );
		$this->assertIsArray( $result['description'], 'Description should be an array' );

		$description = $result['description'];
		$this->assertArrayHasKey( 'text', $description, 'Description should have text key' );
		$this->assertArrayHasKey( 'character_count', $description, 'Description should have character_count key' );
		$this->assertIsString( $description['text'], 'Description text should be a string' );
		$this->assertIsInt( $description['character_count'], 'Character count should be an integer' );
		$this->assertEquals( mb_strlen( $description['text'] ), $description['character_count'], 'Character count should match text length' );
	}

	/**
	 * Data provider for test_execute_callback_generates_description().
	 *
	 * @return array<string, array{0: bool, 1: array<string, mixed>}>
	 */
	public function data_execute_callback_inputs(): array {
		return array(
			'content and title'                => array(
				false,
				array(
					'content' => 'This is some test content about artificial intelligence and machine learning in modern healthcare systems.',
					'title'   => 'AI in Healthcare',
				),
			),
			'post ID with post title fallback' => array( true, array() ),
			'explicit content overrides post'  => array( true, array( 'content' => 'This explicit content should be used instead.' ) ),
			'explicit title overrides post'    => array( true, array( 'title' => 'Custom Override Title' ) ),
		);
	}

	/**
	 * Test that execute_callback() returns the expected error for invalid input.
	 *
	 * @dataProvider data_execute_callback_errors
	 *
	 * @since 0.7.0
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
			'non-existent post' => array( array( 'post_id' => 99999 ), 'post_not_found' ),
			'no content'        => array( array(), 'content_not_provided' ),
		);
	}

	/**
	 * Test permission_callback() without a post: editors pass, subscribers and logged out users fail.
	 *
	 * @since 0.7.0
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
	 * @since 0.7.0
	 */
	public function test_permission_callback_with_post() {
		$post_id = $this->factory->post->create(
			array(
				'post_content' => 'Test content',
				'post_status'  => 'publish',
			)
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->invoke( 'permission_callback', array( 'post_id' => $post_id ) ), 'Permission should be granted for user with edit_post capability' );

		$result = $this->invoke( 'permission_callback', array( 'post_id' => 99999 ) );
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
		$result          = $this->invoke( 'permission_callback', array( 'post_id' => $no_rest_post_id ) );
		unregister_post_type( 'test_no_rest' );
		$this->assertFalse( $result, 'Permission should be denied for post type without show_in_rest' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->invoke( 'permission_callback', array( 'post_id' => $post_id ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Subscriber should get WP_Error for a post' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Error code should be insufficient_capabilities' );
	}

	/**
	 * Test that generate_description() builds the prompt from content, title and string or array context.
	 *
	 * @dataProvider data_generate_description_prompts
	 *
	 * @since 0.7.0
	 *
	 * @param string               $content  Content.
	 * @param string               $title    Title.
	 * @param string|array<string> $context  Context.
	 * @param string[]             $expected Substrings expected in the prompt.
	 */
	public function test_generate_description_builds_prompt( string $content, string $title, $context, array $expected ) {
		$captured_prompt = '';

		add_filter(
			'wpai_meta_description_prompt',
			static function ( $prompt ) use ( &$captured_prompt ) {
				$captured_prompt = $prompt;
				return $prompt;
			}
		);

		try {
			$this->invoke( 'generate_description', $content, $title, $context );
		} catch ( \Throwable $e ) {
			$this->assertInstanceOf( \Throwable::class, $e );
			// We only care about prompt construction, not AI availability.
		}

		remove_all_filters( 'wpai_meta_description_prompt' );

		$this->assertNotNull( $captured_prompt, 'Filter should have been called' );
		foreach ( $expected as $needle ) {
			$this->assertStringContainsString( $needle, $captured_prompt, 'Prompt should contain ' . $needle );
		}
	}

	/**
	 * Data provider for test_generate_description_builds_prompt().
	 *
	 * @return array<string, array{0: string, 1: string, 2: string|array<string>, 3: string[]}>
	 */
	public function data_generate_description_prompts(): array {
		return array(
			'content and title' => array( 'Test content here.', 'Test Title', '', array( '<content>Test content here.</content>', '<title>Test Title</title>' ) ),
			'string context'    => array( 'Test content.', '', 'Extra context here', array( '<additional-context>Extra context here</additional-context>' ) ),
			'array context'     => array(
				'Test content.',
				'',
				array(
					'post_type' => 'post',
					'category'  => 'News',
				),
				array( 'Post Type: post', 'Category: News' ),
			),
		);
	}

	/**
	 * Test that generate_description() keeps percent signs in the AI response.
	 *
	 * @since 1.6.0
	 */
	public function test_generate_description_keeps_percent_signs(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'generate_description' );
		$method->setAccessible( true );

		$mock_builder = $this->getMockBuilder( \WP_AI_Client_Prompt_Builder::class )
			->disableOriginalConstructor()
			->addMethods( array( 'is_supported_for_text_generation', 'generate_text' ) )
			->getMock();

		$mock_builder->method( 'is_supported_for_text_generation' )
			->willReturn( true );

		$mock_builder->method( 'generate_text' )
			->willReturn( '"Tüm ürünlerde %50 indirim, tişörtler %100 pamuk."' );

		add_filter(
			'wpai_meta_description_prompt_builder',
			static function () use ( $mock_builder ) {
				return $mock_builder;
			}
		);

		$result = $method->invoke( $this->ability, 'Tüm ürünlerde %50 indirim.', 'Kampanya', '' );

		remove_all_filters( 'wpai_meta_description_prompt_builder' );

		$this->assertSame( 'Tüm ürünlerde %50 indirim, tişörtler %100 pamuk.', $result['text'] );
	}
}
