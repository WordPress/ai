<?php
/**
 * Integration tests for the Alt_Text_Command WP-CLI class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\CLI
 */

namespace WordPress\AI\Tests\Integration\Includes\CLI;

use WP_UnitTestCase;
use WordPress\AI\CLI\Alt_Text_Command;

require_once __DIR__ . '/wp-cli-stubs.php';

/**
 * Alt_Text_Command test case.
 *
 * @covers \WordPress\AI\CLI\Alt_Text_Command
 *
 * @since 0.9.0
 */
class Alt_Text_CommandTest extends WP_UnitTestCase {

	/**
	 * The command instance.
	 *
	 * @var \WordPress\AI\CLI\Alt_Text_Command
	 */
	private $command;

	/**
	 * Set up test case.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->command = new Alt_Text_Command();

		if ( ! class_exists( '\WP_CLI' ) || ! method_exists( '\WP_CLI', 'reset' ) ) {
			return;
		}

		\WP_CLI::reset();
	}

	/**
	 * Tear down test case.
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		$this->unregister_fake_ability();
		remove_all_filters( 'wpai_has_ai_credentials' );
		remove_all_filters( 'wpai_pre_has_valid_credentials_check' );
		remove_all_actions( 'wp_abilities_api_init' );
		parent::tearDown();
	}

	/**
	 * Invokes a private method on the command instance via reflection.
	 *
	 * @param string $method_name The method name to invoke.
	 * @param array  $args        Arguments to pass to the method.
	 * @return mixed The method return value.
	 */
	private function invoke_private_method( string $method_name, array $args = array() ) {
		$reflection = new \ReflectionClass( $this->command );
		$method     = $reflection->getMethod( $method_name );

		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		return $method->invoke( $this->command, ...$args );
	}

	/**
	 * Gets captured WP_CLI messages at a given level.
	 *
	 * @param string|null $level The level to filter by, or null for all.
	 * @return array<int, string> The captured messages.
	 */
	private function get_cli_messages( ?string $level = null ): array {
		$messages = array();
		foreach ( \WP_CLI::$messages as $entry ) {
			if ( null !== $level && $entry['level'] !== $level ) {
				continue;
			}

			$messages[] = $entry['message'];
		}
		return $messages;
	}

	/**
	 * Registers a real ai/alt-text-generation ability with a canned response.
	 *
	 * Uses the WP core test pattern of faking the current filter to satisfy
	 * `doing_action( 'wp_abilities_api_init' )` without triggering registered
	 * callbacks. This avoids re-entrant init calls from the registry singleton.
	 *
	 * @param array|\WP_Error $response The response from execute_callback.
	 */
	private function register_fake_ability( $response ): void {
		global $wp_current_filter;

		// Ensure the registry singleton is initialized so its own init action
		// fires before we fake the filter state.
		$registry = \WP_Abilities_Registry::get_instance();

		if ( null !== $registry && $registry->is_registered( 'ai/alt-text-generation' ) ) {
			wp_unregister_ability( 'ai/alt-text-generation' );
		}

		$previous_filter     = $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';

		try {
			wp_register_ability(
				'ai/alt-text-generation',
				array(
					'label'               => 'Fake Alt Text',
					'description'         => 'Fake ability for testing.',
					'category'            => WPAI_DEFAULT_ABILITY_CATEGORY,
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'attachment_id' => array( 'type' => 'integer' ),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'alt_text' => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => static function () use ( $response ) {
						return $response;
					},
					'permission_callback' => '__return_true',
				)
			);
		} finally {
			$wp_current_filter = $previous_filter;
		}
	}

	/**
	 * Unregisters the test ability.
	 */
	private function unregister_fake_ability(): void {
		if ( ! function_exists( 'wp_unregister_ability' ) ) {
			return;
		}

		$registry = \WP_Abilities_Registry::get_instance();
		if ( null === $registry || ! $registry->is_registered( 'ai/alt-text-generation' ) ) {
			return;
		}

		wp_unregister_ability( 'ai/alt-text-generation' );
	}

	/**
	 * Test ensure_admin_user keeps an existing user and sets an admin when no user is set.
	 */
	public function test_ensure_admin_user_preserves_existing_user_or_sets_admin(): void {
		$this->factory->user->create( array( 'role' => 'administrator' ) );
		$user_id = $this->factory->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		$this->invoke_private_method( 'ensure_admin_user' );

		$this->assertEquals( $user_id, get_current_user_id(), 'An existing user should be kept.' );

		wp_set_current_user( 0 );
		$this->assertEquals( 0, get_current_user_id() );

		$this->invoke_private_method( 'ensure_admin_user' );

		$this->assertNotEquals( 0, get_current_user_id(), 'A user should be set when none is.' );
		$this->assertTrue( current_user_can( 'upload_files' ), 'The user set should be an admin.' );
	}

	/**
	 * Test ensure_admin_user errors when no admin exists.
	 */
	public function test_ensure_admin_user_errors_without_admin(): void {
		wp_set_current_user( 0 );
		// Delete all users.
		foreach ( get_users( array( 'fields' => 'ID' ) ) as $uid ) {
			wp_delete_user( (int) $uid );
		}

		$this->expectException( \WP_CLI_Test_Error_Exception::class );
		$this->invoke_private_method( 'ensure_admin_user' );
	}

	/**
	 * Test fetch_attachment_batch and count_matching_attachments honor alt text, force, batch size and cursor.
	 */
	public function test_fetch_and_count_attachments(): void {
		$image_without_alt = $this->factory->attachment->create_upload_object( TESTS_REPO_ROOT_DIR . '/tests/data/sample.png' );
		$image_with_alt    = $this->factory->attachment->create_upload_object( TESTS_REPO_ROOT_DIR . '/tests/data/sample.png' );
		update_post_meta( $image_with_alt, '_wp_attachment_image_alt', 'Existing alt text' );

		$ids = $this->invoke_private_method( 'fetch_attachment_batch', array( false, 50, 0 ) );

		$this->assertContains( $image_without_alt, $ids, 'Images without alt text should be returned.' );
		$this->assertNotContains( $image_with_alt, $ids, 'Images with alt text should be skipped without force.' );

		$ids = $this->invoke_private_method( 'fetch_attachment_batch', array( true, 50, 0 ) );

		$this->assertContains( $image_without_alt, $ids, 'Force should include images without alt text.' );
		$this->assertContains( $image_with_alt, $ids, 'Force should include images with alt text.' );

		$this->assertCount( 1, $this->invoke_private_method( 'fetch_attachment_batch', array( true, 1, 0 ) ), 'The batch size should be respected.' );

		$ids = $this->invoke_private_method( 'fetch_attachment_batch', array( true, 50, $image_without_alt ) );

		$this->assertNotContains( $image_without_alt, $ids, 'The cursor ID should be excluded.' );
		$this->assertContains( $image_with_alt, $ids, 'IDs after the cursor should be included.' );

		$this->assertEquals( 1, $this->invoke_private_method( 'count_matching_attachments', array( false ) ), 'Only images missing alt text should be counted by default.' );
		$this->assertEquals( 2, $this->invoke_private_method( 'count_matching_attachments', array( true ) ), 'All images should be counted with force.' );
	}

	/**
	 * Test parse_ids_flag filters to valid images only.
	 */
	public function test_parse_ids_flag_filters_invalid(): void {
		$image_id = $this->factory->attachment->create_upload_object( TESTS_REPO_ROOT_DIR . '/tests/data/sample.png' );
		$post_id  = $this->factory->post->create();

		$ids = $this->invoke_private_method( 'parse_ids_flag', array( "$image_id,$post_id,99999" ) );

		$this->assertContains( $image_id, $ids, 'Valid images should be kept.' );
		$this->assertNotContains( $post_id, $ids, 'Non-attachments should be removed.' );
		$this->assertNotContains( 99999, $ids, 'Missing IDs should be removed.' );

		$this->assertEmpty( $this->invoke_private_method( 'parse_ids_flag', array( '99999,88888' ) ), 'No valid images should return an empty list.' );
	}

	/**
	 * Test free_batch_memory clears the query log.
	 */
	public function test_free_batch_memory_clears_query_log(): void {
		global $wpdb;

		$wpdb->queries = array( 'some query' );

		$this->invoke_private_method( 'free_batch_memory' );

		$this->assertEmpty( $wpdb->queries );
	}

	/**
	 * Test print_summary outputs a success total, or a log message when nothing was generated.
	 */
	public function test_print_summary(): void {
		ob_start();
		$this->invoke_private_method(
			'print_summary',
			array(
				array(
					'generated'  => 0,
					'decorative' => 0,
					'skipped'    => 0,
					'failed'     => 0,
				),
			)
		);
		ob_end_clean();

		$this->assertEmpty( $this->get_cli_messages( 'success' ), 'No success message should be shown without results.' );
		$this->assertContains( 'No alt text was generated.', $this->get_cli_messages( 'log' ), 'A log message should be shown without results.' );

		ob_start();
		$this->invoke_private_method(
			'print_summary',
			array(
				array(
					'generated'  => 5,
					'decorative' => 1,
					'skipped'    => 2,
					'failed'     => 1,
				),
			)
		);
		ob_end_clean();

		$success_messages = $this->get_cli_messages( 'success' );
		$this->assertNotEmpty( $success_messages, 'A success message should be shown with results.' );
		$this->assertStringContainsString( '6', $success_messages[0], 'The success message should include the processed total.' );
	}

	/**
	 * Test display_dry_run lists explicit IDs, and includes images with alt text only when force is true.
	 *
	 * Reviewer feedback: dry-run results should match what an actual run would
	 * process, so passing --force should show images that already have alt text.
	 */
	public function test_display_dry_run_lists_ids_and_respects_force(): void {
		$image_id       = $this->factory->attachment->create_upload_object( TESTS_REPO_ROOT_DIR . '/tests/data/sample.png' );
		$image_with_alt = $this->factory->attachment->create_upload_object( TESTS_REPO_ROOT_DIR . '/tests/data/sample.png' );
		update_post_meta( $image_with_alt, '_wp_attachment_image_alt', 'Existing alt text' );

		ob_start();
		$this->invoke_private_method( 'display_dry_run', array( array( $image_id ), false, 1 ) );
		$output = ob_get_clean();
		$this->assertStringContainsString( (string) $image_id, $output, 'Explicit IDs should be listed.' );

		ob_start();
		$this->invoke_private_method( 'display_dry_run', array( null, false, 1 ) );
		$without_force = ob_get_clean();
		$this->assertStringNotContainsString( (string) $image_with_alt, $without_force, 'Images with alt text should not appear without force.' );

		ob_start();
		$this->invoke_private_method( 'display_dry_run', array( null, true, 2 ) );
		$with_force = ob_get_clean();
		$this->assertStringContainsString( (string) $image_with_alt, $with_force, 'Images with alt text should appear with force.' );
	}

	/**
	 * Test process_images records each outcome and saves alt text accordingly.
	 *
	 * @dataProvider data_process_images
	 *
	 * @param array|\WP_Error      $response       The ability response.
	 * @param string               $existing_alt   Alt text set before processing.
	 * @param bool                 $force          Whether to overwrite existing alt text.
	 * @param array<string, int>   $expected_stats Expected stats subset.
	 * @param string               $expected_alt   Expected alt text after processing.
	 */
	public function test_process_images( $response, string $existing_alt, bool $force, array $expected_stats, string $expected_alt ): void {
		$image_id = $this->factory->attachment->create_upload_object( TESTS_REPO_ROOT_DIR . '/tests/data/sample.png' );
		if ( '' !== $existing_alt ) {
			update_post_meta( $image_id, '_wp_attachment_image_alt', $existing_alt );
		}

		$fake_ability = new class( $response ) {
			/**
			 * The canned response.
			 *
			 * @var array|\WP_Error
			 */
			private $response;

			/**
			 * Constructor.
			 *
			 * @param array|\WP_Error $response The canned response.
			 */
			public function __construct( $response ) {
				$this->response = $response;
			}

			/**
			 * Returns the canned response.
			 *
			 * @param mixed $input The ability input.
			 * @return array|\WP_Error The canned response.
			 */
			public function execute( $input ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
				return $this->response;
			}
		};

		ob_start();
		$stats = $this->invoke_private_method( 'process_images', array( $fake_ability, array( $image_id ), 1, 10, 0, $force ) );
		ob_end_clean();

		foreach ( $expected_stats as $key => $value ) {
			$this->assertEquals( $value, $stats[ $key ], "The {$key} count should match." );
		}
		$this->assertEquals( $expected_alt, get_post_meta( $image_id, '_wp_attachment_image_alt', true ), 'The saved alt text should match.' );

		if ( ! is_wp_error( $response ) ) {
			return;
		}

		$this->assertStringContainsString( $response->get_error_message(), $this->get_cli_messages( 'warning' )[0], 'The error should be reported as a warning.' );
	}

	/**
	 * Data provider for test_process_images().
	 *
	 * @return array<string, array{array|\WP_Error, string, bool, array<string, int>, string}> Test cases.
	 */
	public function data_process_images(): array {
		return array(
			'generates and saves alt text'          => array(
				array( 'alt_text' => 'A beautiful sunset' ),
				'',
				false,
				array(
					'generated'  => 1,
					'decorative' => 0,
					'skipped'    => 0,
					'failed'     => 0,
				),
				'A beautiful sunset',
			),
			'marks decorative images separately'    => array(
				array(
					'alt_text'      => '',
					'is_decorative' => true,
				),
				'',
				false,
				array(
					'generated'  => 0,
					'decorative' => 1,
				),
				'',
			),
			'skips existing alt text without force' => array(
				array( 'alt_text' => 'New alt text' ),
				'Existing alt text',
				false,
				array(
					'generated' => 0,
					'skipped'   => 1,
				),
				'Existing alt text',
			),
			'force overwrites existing alt text'    => array(
				array( 'alt_text' => 'New alt text' ),
				'Old alt text',
				true,
				array(
					'generated' => 1,
					'skipped'   => 0,
				),
				'New alt text',
			),
			'handles ability errors'                => array(
				new \WP_Error( 'test_error', 'Test error message' ),
				'',
				false,
				array(
					'failed'    => 1,
					'generated' => 0,
				),
				'',
			),
		);
	}

	/**
	 * Test generate command errors when ability is not registered.
	 */
	public function test_generate_errors_when_ability_missing(): void {
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( 0 );

		$this->expectException( \WP_CLI_Test_Error_Exception::class );
		$this->expectExceptionMessageMatches( '/ability is not registered/i' );

		$this->command->generate( array(), array() );
	}

	/**
	 * Test generate errors when AI credentials are not configured.
	 */
	public function test_generate_errors_without_credentials(): void {
		$this->factory->user->create( array( 'role' => 'administrator' ) );
		$this->register_fake_ability( array( 'alt_text' => 'test' ) );
		add_filter( 'wpai_has_ai_credentials', '__return_false' );

		$this->expectException( \WP_CLI_Test_Error_Exception::class );
		$this->expectExceptionMessageMatches( '/No AI credentials found/i' );

		$this->command->generate( array(), array() );
	}

	/**
	 * Test generate with no matching images completes successfully, with or without text generation support.
	 *
	 * Alt text needs vision support, which the ability checks against the real
	 * prompt, so the command no longer pre-checks for text generation.
	 */
	public function test_generate_with_no_images(): void {
		$this->factory->user->create( array( 'role' => 'administrator' ) );
		$this->register_fake_ability( array( 'alt_text' => 'test' ) );
		add_filter( 'wpai_has_ai_credentials', '__return_true' );

		foreach ( array( '__return_false', '__return_true' ) as $valid_credentials_check ) {
			\WP_CLI::reset();
			add_filter( 'wpai_pre_has_valid_credentials_check', $valid_credentials_check );

			$this->command->generate( array(), array() );

			remove_filter( 'wpai_pre_has_valid_credentials_check', $valid_credentials_check );

			$success_messages = $this->get_cli_messages( 'success' );
			$this->assertNotEmpty( $success_messages, "A success message should be shown ({$valid_credentials_check})." );
			$this->assertStringContainsString( 'No images found', $success_messages[0], "The command should report no images ({$valid_credentials_check})." );
		}
	}

	/**
	 * Test generate processes attachments end-to-end across multiple paginated batches,
	 * without holding the full ID set in memory (reviewer feedback for sites with
	 * thousands of attachments).
	 */
	public function test_generate_processes_attachments_in_batches(): void {
		$this->factory->user->create( array( 'role' => 'administrator' ) );
		$this->register_fake_ability( array( 'alt_text' => 'Generated alt' ) );
		add_filter( 'wpai_has_ai_credentials', '__return_true' );
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );

		$image_ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$image_ids[] = $this->factory->attachment->create_upload_object( TESTS_REPO_ROOT_DIR . '/tests/data/sample.png' );
		}

		ob_start();
		$this->command->generate(
			array(),
			array(
				'batch-size' => 2,
				'delay'      => 0,
				'yes'        => true,
			)
		);
		ob_end_clean();

		foreach ( $image_ids as $id ) {
			$this->assertEquals( 'Generated alt', get_post_meta( $id, '_wp_attachment_image_alt', true ), "Image {$id} should have generated alt text." );
		}

		$log_messages = $this->get_cli_messages( 'log' );
		$this->assertTrue(
			(bool) array_filter(
				$log_messages,
				static fn( string $msg ): bool => false !== strpos( $msg, 'Found 5' )
			),
			'The command should log the number of images found.'
		);
	}

	/**
	 * Test generate with --dry-run does not modify alt text, and prompts for confirmation when --yes is not passed.
	 */
	public function test_generate_dry_run_and_confirmation(): void {
		$this->factory->user->create( array( 'role' => 'administrator' ) );
		$this->register_fake_ability( array( 'alt_text' => 'A generated description' ) );
		add_filter( 'wpai_has_ai_credentials', '__return_true' );
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );

		$image_id = $this->factory->attachment->create_upload_object( TESTS_REPO_ROOT_DIR . '/tests/data/sample.png' );

		ob_start();
		$this->command->generate( array(), array( 'dry-run' => true ) );
		ob_end_clean();

		$this->assertEmpty( get_post_meta( $image_id, '_wp_attachment_image_alt', true ), 'A dry run should not modify alt text.' );

		\WP_CLI::reset();

		ob_start();
		$this->command->generate( array(), array( 'delay' => 0 ) );
		ob_end_clean();

		$this->assertNotEmpty(
			$this->get_cli_messages( 'confirm' ),
			'Expected a confirmation prompt when --yes is not provided.'
		);
	}
}
