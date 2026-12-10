<?php
/**
 * Integration tests for the Block_Container_Label_Generation Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Block_Container_Label_Generation\Block_Container_Label_Generation;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Block_Container_Label_Generation Ability tests.
 *
 * @since 1.5.0
 */
class Test_Block_Container_Label_Generation_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'block-container-label-generation';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Block Container Label Generation',
			'description' => 'Generates concise labels for content blocks',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 1.5.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Testable subclass of Block_Container_Label_Generation to mock AI prompt generation.
 *
 * @since 1.5.0
 */
class Testable_Block_Container_Label_Generation extends Block_Container_Label_Generation {
	/**
	 * Mock response to return from generate_label().
	 *
	 * @var string|\WP_Error|null
	 */
	public $mock_response = null;

	/**
	 * Last prompt passed to generate_label().
	 *
	 * @var string|null
	 */
	public $last_prompt = null;

	/**
	 * {@inheritDoc}
	 */
	protected function generate_label( string $prompt ) {
		$this->last_prompt = $prompt;
		if ( null !== $this->mock_response ) {
			return $this->mock_response;
		}

		return parent::generate_label( $prompt );
	}
}

/**
 * Block_Container_Label_Generation Ability test case.
 *
 * @since 1.5.0
 */
class Block_Container_Label_GenerationTest extends WP_UnitTestCase {

	/**
	 * Block_Container_Label_Generation ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Block_Container_Label_Generation\Block_Container_Label_Generation
	 */
	private $ability;

	/**
	 * Testable Block_Container_Label_Generation ability instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Testable_Block_Container_Label_Generation
	 */
	private $testable_ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Block_Container_Label_Generation_Experiment
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since 1.5.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment       = new Test_Block_Container_Label_Generation_Experiment();
		$this->ability          = new Block_Container_Label_Generation(
			'ai/block-container-label-generation',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
		$this->testable_ability = new Testable_Block_Container_Label_Generation(
			'ai/block-container-label-generation',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.5.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Test the ability's definition: category, meta, schemas and system instruction.
	 *
	 * @since 1.5.0
	 */
	public function test_ability_definition() {
		$this->assertEquals( 'ai-experiments', $this->call_method( $this->ability, 'category' ), 'Category should be ai-experiments' );

		$meta = $this->call_method( $this->ability, 'meta' );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );

		$schema = $this->call_method( $this->ability, 'input_schema' );
		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Schema type should be object' );
		$this->assertArrayHasKey( 'required', $schema, 'Schema should have required' );
		$this->assertContains( 'post_id', $schema['required'], 'Schema required should contain post_id' );
		$this->assertContains( 'content', $schema['required'], 'Schema required should contain content' );
		$this->assertArrayHasKey( 'properties', $schema, 'Schema should have properties' );
		$this->assertArrayHasKey( 'post_id', $schema['properties'], 'Schema should have post_id property' );
		$this->assertArrayHasKey( 'content', $schema['properties'], 'Schema should have content property' );
		$this->assertArrayHasKey( 'document_context', $schema['properties'], 'Schema should have document_context property' );
		$this->assertEquals( 'integer', $schema['properties']['post_id']['type'], 'post_id should be integer type' );
		$this->assertEquals( 'absint', $schema['properties']['post_id']['sanitize_callback'], 'post_id should use absint' );
		$this->assertEquals( 'string', $schema['properties']['content']['type'], 'Content should be string type' );
		$this->assertEquals( 'string', $schema['properties']['document_context']['type'], 'document_context should be string type' );

		$schema = $this->call_method( $this->ability, 'output_schema' );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertEquals( 'string', $schema['type'], 'Schema type should be string' );
		$this->assertArrayHasKey( 'description', $schema, 'Schema should have description property' );

		$instruction = $this->call_method( $this->ability, 'get_system_instruction', array( 'system-instruction.php' ) );
		$this->assertIsString( $instruction, 'System instruction should be a string' );
		$this->assertStringContainsString( 'List View labels', $instruction, 'System instruction should describe List View labels' );
	}

	/**
	 * Test permission_callback() for missing, nonexistent, non-REST and permitted posts.
	 *
	 * @since 1.5.0
	 */
	public function test_permission_callback() {
		$post_id = $this->factory->post->create(
			array(
				'post_content' => 'Test content',
				'post_status'  => 'publish',
			)
		);

		wp_set_current_user( 0 );
		$result = $this->call_method( $this->ability, 'permission_callback', array( array( 'post_id' => $post_id ) ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Logged-out users should be denied' );
		$this->assertEquals( 'insufficient_permissions', $result->get_error_code(), 'Logged-out error code' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->call_method( $this->ability, 'permission_callback', array( array( 'post_id' => $post_id ) ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Users without edit_post should be denied' );
		$this->assertEquals( 'insufficient_permissions', $result->get_error_code(), 'Error code without edit_post' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue(
			$this->call_method( $this->ability, 'permission_callback', array( array( 'post_id' => $post_id ) ) ),
			'Permission should be granted for user with edit_post capability'
		);

		$result = $this->call_method( $this->ability, 'permission_callback', array( array() ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'A missing post_id should be denied' );
		$this->assertEquals( 'missing_post_id', $result->get_error_code(), 'Error code without post_id' );

		$result = $this->call_method( $this->ability, 'permission_callback', array( array( 'post_id' => 999999 ) ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'A nonexistent post should be denied' );
		$this->assertEquals( 'post_not_found', $result->get_error_code(), 'Error code for a nonexistent post' );

		register_post_type(
			'test_no_rest',
			array(
				'public'       => true,
				'show_in_rest' => false,
			)
		);
		$no_rest_post = $this->factory->post->create(
			array(
				'post_content' => 'Test content',
				'post_type'    => 'test_no_rest',
				'post_status'  => 'publish',
			)
		);
		$this->assertFalse(
			$this->call_method( $this->ability, 'permission_callback', array( array( 'post_id' => $no_rest_post ) ) ),
			'Permission should be denied for post type without show_in_rest'
		);
		unregister_post_type( 'test_no_rest' );
	}

	/**
	 * Test execute_callback() content validation, including the filtered minimum length.
	 *
	 * @since 1.5.0
	 */
	public function test_execute_callback_validates_content() {
		$result = $this->call_method( $this->ability, 'execute_callback', array( array() ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Missing content should return a WP_Error' );
		$this->assertEquals( 'content_not_provided', $result->get_error_code(), 'Error code for missing content' );

		$result = $this->call_method( $this->ability, 'execute_callback', array( array( 'content' => '   ' ) ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Whitespace content should return a WP_Error' );
		$this->assertEquals( 'content_not_provided', $result->get_error_code(), 'Error code for whitespace content' );

		$result = $this->call_method( $this->ability, 'execute_callback', array( array( 'content' => 'Short content' ) ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Short content should return a WP_Error' );
		$this->assertEquals( 'content_too_short', $result->get_error_code(), 'Error code for short content' );

		$this->testable_ability->mock_response = 'Short Label';

		$filter = static function () {
			return 10;
		};
		add_filter( 'wpai_min_content_length', $filter );
		$result = $this->call_method( $this->testable_ability, 'execute_callback', array( array( 'content' => 'Valid length' ) ) );
		remove_filter( 'wpai_min_content_length', $filter );

		$this->assertEquals( 'Short Label', $result, 'A filtered minimum length should allow shorter content' );
	}

	/**
	 * Test the prompt execute_callback() builds, with and without document context.
	 *
	 * @since 1.5.0
	 */
	public function test_execute_callback_builds_prompt() {
		$this->testable_ability->mock_response = 'Customer Testimonials';
		$result                                = $this->call_method(
			$this->testable_ability,
			'execute_callback',
			array( array( 'content' => 'This section contains multiple client reviews and customer feedback.' ) )
		);
		$this->assertEquals( 'Customer Testimonials', $result, 'The generated label should be returned' );
		$this->assertStringContainsString( '<content>This section contains multiple client reviews and customer feedback.</content>', $this->testable_ability->last_prompt, 'The prompt should wrap the content' );

		$this->testable_ability->mock_response = 'Hero Section';
		$result                                = $this->call_method(
			$this->testable_ability,
			'execute_callback',
			array(
				array(
					'content'          => 'Deploy code instantly. Ship faster than ever.',
					'document_context' => "Title: Acme Landing Page\nSection 1 (Target): Deploy code <instantly>.\nSection 2: Features",
				),
			)
		);
		$this->assertEquals( 'Hero Section', $result, 'The label should be returned with document context' );
		$this->assertStringContainsString( '<document-context>', $this->testable_ability->last_prompt, 'The prompt should include document context' );
		$this->assertStringContainsString( 'Title: Acme Landing Page', $this->testable_ability->last_prompt, 'The prompt should include the context text' );
		$this->assertStringContainsString( '&lt;instantly&gt;', $this->testable_ability->last_prompt, 'Document context should be escaped' );
		$this->assertStringContainsString( '<content>Deploy code instantly. Ship faster than ever.</content>', $this->testable_ability->last_prompt, 'The prompt should include the content with context' );

		$post_id = $this->factory->post->create(
			array(
				'post_title'   => 'Sample Landing Page',
				'post_content' => '<!-- wp:group --><div class="wp-block-group"><p>Introduction and hero text</p></div><!-- /wp:group -->',
				'post_status'  => 'publish',
			)
		);
		$result  = $this->call_method(
			$this->testable_ability,
			'execute_callback',
			array(
				array(
					'post_id' => $post_id,
					'content' => 'Introduction and hero text for the page.',
				),
			)
		);
		$this->assertEquals( 'Hero Section', $result, 'The label should be returned without document context' );
		$this->assertStringNotContainsString( '<document-context>', $this->testable_ability->last_prompt, 'The prompt should omit document context when not provided' );
		$this->assertStringContainsString( '<content>Introduction and hero text for the page.</content>', $this->testable_ability->last_prompt, 'The prompt should include the content without context' );
	}

	/**
	 * Test how execute_callback() handles empty, failed, HTML and percent-sign responses.
	 *
	 * @since 1.5.0
	 */
	public function test_execute_callback_handles_model_output() {
		$input = array( array( 'content' => 'This section contains multiple client reviews and customer feedback.' ) );

		$this->testable_ability->mock_response = '';
		$result                                = $this->call_method( $this->testable_ability, 'execute_callback', $input );
		$this->assertInstanceOf( WP_Error::class, $result, 'An empty response should return a WP_Error' );
		$this->assertEquals( 'no_results', $result->get_error_code(), 'Error code for an empty response' );

		$this->testable_ability->mock_response = new WP_Error( 'provider_error', 'Failed to reach AI provider.' );
		$result                                = $this->call_method( $this->testable_ability, 'execute_callback', $input );
		$this->assertInstanceOf( WP_Error::class, $result, 'A provider error should be forwarded' );
		$this->assertEquals( 'provider_error', $result->get_error_code(), 'The provider error code should be forwarded' );
		$this->assertEquals( 'Failed to reach AI provider.', $result->get_error_message(), 'The provider error message should be forwarded' );

		$this->testable_ability->mock_response = '"<strong>Pricing Table</strong>"';
		$result                                = $this->call_method(
			$this->testable_ability,
			'execute_callback',
			array( array( 'content' => 'This section lists our product pricing, monthly tiers, and discount details.' ) )
		);
		$this->assertEquals( 'Pricing Table', $result, 'HTML tags and quotes should be stripped' );

		$this->testable_ability->mock_response = '"%50 İndirimli Ürünler"';
		$result                                = $this->call_method(
			$this->testable_ability,
			'execute_callback',
			array( array( 'content' => 'Tüm ürünlerde %50 indirim, sezon sonuna kadar geçerli.' ) )
		);
		$this->assertSame( '%50 İndirimli Ürünler', $result, 'Percent signs should be kept' );
	}

	/**
	 * Test that get_prompt_builder() and generate_label() honor model support.
	 *
	 * @since 1.5.0
	 */
	public function test_prompt_builder_requires_supported_model() {
		$unsupported = $this->getMockBuilder( \WP_AI_Client_Prompt_Builder::class )
			->disableOriginalConstructor()
			->addMethods( array( 'is_supported_for_text_generation' ) )
			->getMock();
		$unsupported->method( 'is_supported_for_text_generation' )->willReturn( false );

		add_filter(
			'wpai_block_container_label_generation_prompt_builder',
			static function () use ( $unsupported ) {
				return $unsupported;
			}
		);

		$result = $this->call_method( $this->ability, 'get_prompt_builder', array( '<content>Test prompt content</content>' ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'An unsupported model should return a WP_Error' );
		$this->assertSame( 'unsupported_model', $result->get_error_code(), 'Error code for an unsupported model' );
		$this->assertSame(
			'Label generation failed. Please ensure you have a connected provider that supports text generation.',
			$result->get_error_message(),
			'Error message for an unsupported model'
		);

		$result = $this->call_method( $this->ability, 'generate_label', array( '<content>Test prompt content</content>' ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'generate_label() should forward the builder error' );
		$this->assertSame( 'unsupported_model', $result->get_error_code(), 'generate_label() error code for an unsupported model' );

		remove_all_filters( 'wpai_block_container_label_generation_prompt_builder' );

		$supported = $this->getMockBuilder( \WP_AI_Client_Prompt_Builder::class )
			->disableOriginalConstructor()
			->addMethods( array( 'is_supported_for_text_generation' ) )
			->getMock();
		$supported->method( 'is_supported_for_text_generation' )->willReturn( true );

		add_filter(
			'wpai_block_container_label_generation_prompt_builder',
			static function () use ( $supported ) {
				return $supported;
			}
		);

		$result = $this->call_method( $this->ability, 'get_prompt_builder', array( '<content>Test prompt content</content>' ) );

		remove_all_filters( 'wpai_block_container_label_generation_prompt_builder' );

		$this->assertSame( $supported, $result, 'A supported builder should be returned' );
	}

	/**
	 * Test that generate_label() and the real execute_callback() return the builder's text.
	 *
	 * @since 1.5.0
	 */
	public function test_generate_label_with_mock_builder() {
		$mock_builder = $this->getMockBuilder( \WP_AI_Client_Prompt_Builder::class )
			->disableOriginalConstructor()
			->addMethods( array( 'is_supported_for_text_generation', 'generate_text' ) )
			->getMock();

		$mock_builder->method( 'is_supported_for_text_generation' )
			->willReturn( true );

		$mock_builder->expects( $this->exactly( 2 ) )
			->method( 'generate_text' )
			->willReturnOnConsecutiveCalls( 'Pricing Table', 'Features Breakdown' );

		add_filter(
			'wpai_block_container_label_generation_prompt_builder',
			static function () use ( $mock_builder ) {
				return $mock_builder;
			}
		);

		$label  = $this->call_method( $this->ability, 'generate_label', array( '<content>Test prompt content</content>' ) );
		$result = $this->call_method(
			$this->ability,
			'execute_callback',
			array( array( 'content' => 'Here is a comprehensive breakdown of our software features and capabilities.' ) )
		);

		remove_all_filters( 'wpai_block_container_label_generation_prompt_builder' );

		$this->assertSame( 'Pricing Table', $label, 'generate_label() should return the generated text' );
		$this->assertSame( 'Features Breakdown', $result, 'execute_callback() should return the generated label' );
	}

	/**
	 * Invoke a non-public method using reflection.
	 *
	 * @since 1.6.0
	 *
	 * @param object $instance    Object to invoke on.
	 * @param string $method_name Name of the method to invoke.
	 * @param array  $args        Arguments to pass to the method.
	 * @return mixed The value returned by the invoked method.
	 */
	private function call_method( $instance, string $method_name, array $args = array() ) {
		$reflection = new \ReflectionClass( $instance );
		$method     = $reflection->getMethod( $method_name );
		$method->setAccessible( true );
		return $method->invokeArgs( $instance, $args );
	}
}
