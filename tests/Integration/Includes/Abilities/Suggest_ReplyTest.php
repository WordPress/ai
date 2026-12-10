<?php
/**
 * Integration tests for the Suggest_Reply Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Suggest_Reply\Suggest_Reply;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Suggest_Reply Ability tests.
 *
 * @since 1.2.0
 */
class Test_Suggest_Reply_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'suggest-reply';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Suggest Reply',
			'description' => 'Adds a "Suggest Reply" action to the Comments screen, enabling moderators to generate AI-powered reply suggestions.',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 1.2.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Suggest_Reply Ability test case.
 *
 * @since 1.2.0
 */
class Suggest_ReplyTest extends WP_UnitTestCase {
	/**
	 * Suggest_Reply ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Suggest_Reply\Suggest_Reply
	 */
	private $ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Suggest_Reply_Experiment
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since 1.2.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment = new Test_Suggest_Reply_Experiment();
		$this->ability    = new Suggest_Reply(
			'ai/suggest-reply',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.2.0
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
	 * Test the ability definition: category, schemas, meta and system instruction.
	 *
	 * @since 1.2.0
	 */
	public function test_ability_definition() {
		$this->assertSame( 'ai-experiments', $this->invoke( 'category' ), 'Category should be ai-experiments' );

		$schema = $this->invoke( 'input_schema' );
		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertSame( 'object', $schema['type'], 'Input schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Input schema should have properties' );
		$this->assertArrayHasKey( 'comment_id', $schema['properties'], 'Input schema should have comment_id' );
		$this->assertSame( 'integer', $schema['properties']['comment_id']['type'], 'comment_id should be an integer' );
		$this->assertArrayHasKey( 'tone', $schema['properties'], 'Input schema should have tone' );
		$this->assertSame( 'string', $schema['properties']['tone']['type'], 'tone should be a string' );
		$this->assertSame( array( 'professional', 'friendly', 'casual' ), $schema['properties']['tone']['enum'], 'tone enum should match' );
		$this->assertSame( 'friendly', $schema['properties']['tone']['default'], 'tone should default to friendly' );
		$this->assertContains( 'comment_id', $schema['required'], 'comment_id should be required' );

		$schema = $this->invoke( 'output_schema' );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertSame( 'string', $schema['type'], 'Output schema type should be string' );

		$meta = $this->invoke( 'meta' );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );

		$system_instruction = $this->ability->get_system_instruction();
		$this->assertIsString( $system_instruction, 'System instruction should be a string' );
		$this->assertNotEmpty( $system_instruction, 'System instruction should not be empty' );
		$this->assertStringContainsString( 'helpful assistant that helps manage comments', $system_instruction, 'System instruction should describe the assistant' );
		$this->assertStringContainsString( 'tone', $system_instruction, 'System instruction should mention tone' );
		$this->assertStringContainsString( 'reply', $system_instruction, 'System instruction should mention reply' );
	}

	/**
	 * Test that execute_callback() returns the expected error for invalid input.
	 *
	 * @dataProvider data_execute_callback_errors
	 *
	 * @since 1.2.0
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
			'missing comment ID'   => array( array(), 'missing_comment_id' ),
			'non-existent comment' => array( array( 'comment_id' => 999999 ), 'comment_not_found' ),
		);
	}

	/**
	 * Test that permission_callback() requires the moderate_comments capability.
	 *
	 * @since 1.2.0
	 */
	public function test_permission_callback_requires_moderate_comments() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $this->invoke( 'permission_callback', array( 'comment_id' => 1 ) ), 'Administrator should be allowed' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->invoke( 'permission_callback', array( 'comment_id' => 1 ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Subscriber should get WP_Error' );
		$this->assertSame( 'insufficient_capabilities', $result->get_error_code(), 'Error code should be insufficient_capabilities' );
	}

	/**
	 * Test that build_context() includes every part, and omits post sections when they are empty.
	 *
	 * @since 1.2.0
	 */
	public function test_build_context() {
		$post_id    = self::factory()->post->create(
			array(
				'post_title'   => 'Test Post Title',
				'post_content' => 'This is the test post content for the reply suggestion.',
			)
		);
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_author'  => 'Jane Doe',
				'comment_content' => 'This is a great article!',
			)
		);

		$context = $this->invoke(
			'build_context',
			get_comment( $comment_id ),
			'Test Post Title',
			'This is the test post content for the reply suggestion.',
			'professional'
		);

		$this->assertIsString( $context, 'Context should be a string' );
		$this->assertStringContainsString( '<post-title>Test Post Title</post-title>', $context, 'Context should include the post title' );
		$this->assertStringContainsString( '<post-context>', $context, 'Context should include the post context' );
		$this->assertStringContainsString( '<comment-author>Jane Doe</comment-author>', $context, 'Context should include the comment author' );
		$this->assertStringContainsString( '<comment>This is a great article!</comment>', $context, 'Context should include the comment' );
		$this->assertStringContainsString( '<requested-tone>professional</requested-tone>', $context, 'Context should include the tone' );

		$comment_id = self::factory()->comment->create(
			array(
				'comment_author'  => 'John Smith',
				'comment_content' => 'Nice work!',
			)
		);

		$context = $this->invoke( 'build_context', get_comment( $comment_id ), '', '', 'casual' );

		$this->assertStringNotContainsString( '<post-title>', $context, 'Empty post title should be omitted' );
		$this->assertStringNotContainsString( '<post-context>', $context, 'Empty post context should be omitted' );
		$this->assertStringContainsString( '<comment-author>John Smith</comment-author>', $context, 'Context should include the comment author' );
		$this->assertStringContainsString( '<requested-tone>casual</requested-tone>', $context, 'Context should include the tone' );
	}

	/**
	 * Test that get_post_context() only shares the title and excerpt of publicly readable posts, unless filtered.
	 *
	 * Non-public content must not be sent to the provider.
	 *
	 * @dataProvider data_post_context
	 *
	 * @since 1.5.0
	 *
	 * @param array<string, mixed> $post_args   Post arguments.
	 * @param bool                 $shareable   Whether the title and excerpt are expected to be shared.
	 * @param bool                 $filter_true Whether to force the shareable filter to true.
	 */
	public function test_get_post_context( array $post_args, bool $shareable, bool $filter_true = false ) {
		if ( isset( $post_args['post_type'] ) ) {
			register_post_type( $post_args['post_type'], array( 'public' => false ) ); // phpcs:ignore WordPress.NamingConventions.ValidPostTypeSlug.NotStringLiteral -- Fixture slug comes from the data provider.
		}
		if ( $filter_true ) {
			add_filter( 'wpai_suggest_reply_post_context_shareable', '__return_true' );
		}

		$post_id = self::factory()->post->create(
			array_merge(
				array(
					'post_title'   => 'A post',
					'post_excerpt' => 'An excerpt.',
				),
				$post_args
			)
		);
		$context = $this->invoke( 'get_post_context', get_post( $post_id ) );

		remove_filter( 'wpai_suggest_reply_post_context_shareable', '__return_true' );
		if ( isset( $post_args['post_type'] ) ) {
			unregister_post_type( $post_args['post_type'] );
		}

		$expected = $shareable
			? array(
				'title'   => 'A post',
				'excerpt' => 'An excerpt.',
			)
			: array(
				'title'   => '',
				'excerpt' => '',
			);

		$this->assertSame( $expected, $context, $shareable ? 'Title and excerpt should be shared' : 'Content must not be sent to the provider' );
	}

	/**
	 * Data provider for test_get_post_context().
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: bool, 2?: bool}>
	 */
	public function data_post_context(): array {
		return array(
			'public post'               => array( array(), true ),
			'password-protected post'   => array( array( 'post_password' => 'hunter2' ), false ),
			'draft post'                => array( array( 'post_status' => 'draft' ), false ),
			'private post'              => array( array( 'post_status' => 'private' ), false ),
			'pending post'              => array( array( 'post_status' => 'pending' ), false ),
			'non-viewable post type'    => array( array( 'post_type' => 'wpai_internal_memo' ), false ),
			'private post, filter true' => array( array( 'post_status' => 'private' ), true, true ),
		);
	}

	/**
	 * Test that execute_callback() returns post_not_found for an orphan comment, and unsupported_model without credentials.
	 *
	 * @since 1.2.0
	 */
	public function test_execute_callback_errors_for_existing_comment() {
		$orphan_comment_id = self::factory()->comment->create(
			array(
				'comment_author'  => 'Dave',
				'comment_content' => 'Nice article.',
			)
		);

		$result = $this->invoke(
			'execute_callback',
			array(
				'comment_id' => $orphan_comment_id,
				'tone'       => 'friendly',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $result, 'Orphan comment should return WP_Error' );
		$this->assertSame( 'post_not_found', $result->get_error_code(), 'Error code should be post_not_found' );

		remove_filter( 'wpai_has_ai_credentials', '__return_true' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		delete_option( 'wp_ai_client_provider_credentials' );

		$post_id    = self::factory()->post->create(
			array(
				'post_title'   => 'A test post',
				'post_content' => 'Test content',
			)
		);
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_author'  => 'Carol',
				'comment_content' => 'Interesting read.',
			)
		);

		$result = $this->invoke(
			'execute_callback',
			array(
				'comment_id' => $comment_id,
				'tone'       => 'friendly',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $result, 'Missing text generation model should return WP_Error' );
		$this->assertSame( 'unsupported_model', $result->get_error_code(), 'Error code should be unsupported_model' );
	}

	/**
	 * Test that generate_reply() keeps percent signs in the AI response.
	 *
	 * @since 1.6.0
	 */
	public function test_generate_reply_keeps_percent_signs(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'generate_reply' );
		$method->setAccessible( true );

		$mock_builder = $this->getMockBuilder( \WP_AI_Client_Prompt_Builder::class )
			->disableOriginalConstructor()
			->addMethods( array( 'is_supported_for_text_generation', 'generate_text' ) )
			->getMock();

		$mock_builder->method( 'is_supported_for_text_generation' )
			->willReturn( true );

		$mock_builder->method( 'generate_text' )
			->willReturn( "Teşekkürler! Tüm ürünlerde %50 indirim var.\n\nTişörtler %100 pamuk." );

		add_filter(
			'wpai_suggest_reply_prompt_builder',
			static function () use ( $mock_builder ) {
				return $mock_builder;
			}
		);

		$result = $method->invoke( $this->ability, 'İndirim ne kadar?' );

		remove_all_filters( 'wpai_suggest_reply_prompt_builder' );

		$this->assertSame( "Teşekkürler! Tüm ürünlerde %50 indirim var.\n\nTişörtler %100 pamuk.", $result );
	}
}
