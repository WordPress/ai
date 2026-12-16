<?php
/**
 * Integration tests for the Alt_Text_Generation experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Alt_Text_Generation
 */

namespace WordPress\AI\Tests\Integration\Experiments\Alt_Text_Generation;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Alt_Text_Generation\Alt_Text_Generation;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Features\Loader;
use WordPress\AI\Features\Registry;

/**
 * Alt_Text_Generation experiment test case.
 *
 * @since 0.3.0
 */
class Alt_Text_GenerationTest extends WP_UnitTestCase {
	/**
	 * Set up test case.
	 *
	 * @since 0.3.0
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'wp_ai_client_provider_credentials', array( 'openai' => 'test-api-key' ) );
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );

		update_option( 'wpai_feature_alt-text-generation_enabled', true );

		$registry = new Registry();
		$loader   = new Loader( $registry );
		$loader->init();

		$experiment = $registry->get_feature( 'alt-text-generation' );
		$this->assertInstanceOf(
			Alt_Text_Generation::class,
			$experiment,
			'Alt Text Generation experiment should be registered in the registry.'
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.3.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		delete_option( 'wpai_feature_alt-text-generation_enabled' );
		delete_option( 'wp_ai_client_provider_credentials' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		unset( $_GET['wpai_bulk_alt_text'], $_GET['wpai_attachment_ids'], $_GET['_wpai_bulk_nonce'] );
		wp_dequeue_script( 'ai_alt_text_generation_bulk' );
		wp_deregister_script( 'ai_alt_text_generation_bulk' );

		// Gutenberg media editor experiment
		wp_dequeue_script( 'ai_alt_text_generation_media_editor' );
		wp_deregister_script( 'ai_alt_text_generation_media_editor' );
		wp_dequeue_script_module( '@ai/alt-text-field' );
		delete_option( 'gutenberg-experiments' );
		delete_option( 'active_plugins' );

		parent::tearDown();
	}

	/**
	 * Test that the experiment is registered correctly and offers its bulk action, and that disabling it via
	 * filter disables it and withdraws the bulk action.
	 *
	 * @since 0.3.0
	 * @since 0.7.0 Covers the bulk action.
	 */
	public function test_experiment_registration() {
		$experiment = new Alt_Text_Generation();

		$this->assertEquals( 'alt-text-generation', $experiment->get_id(), 'Experiment ID.' );
		$this->assertEquals( 'Alt Text Generation', $experiment->get_label(), 'Experiment label.' );
		$this->assertEquals( Experiment_Category::EDITOR, $experiment->get_category(), 'Experiment category.' );
		$this->assertTrue( $experiment->is_enabled(), 'Experiment is enabled.' );

		$actions = $experiment->register_bulk_action( array() );

		$this->assertArrayHasKey( 'wpai_generate_alt_text', $actions, 'The bulk action is registered.' );
		$this->assertSame( 'Generate Alt Text', $actions['wpai_generate_alt_text'], 'The bulk action label.' );

		add_filter( 'wpai_feature_alt-text-generation_enabled', '__return_false' );

		try {
			$experiment = new Alt_Text_Generation();
			$initial    = array( 'delete' => 'Delete Permanently' );
			$actions    = $experiment->register_bulk_action( $initial );

			$this->assertFalse( $experiment->is_enabled(), 'The experiment can be disabled via filter.' );
			$this->assertSame( $initial, $actions, 'A disabled experiment leaves the actions untouched.' );
			$this->assertArrayNotHasKey( 'wpai_generate_alt_text', $actions, 'A disabled experiment adds no bulk action.' );
		} finally {
			remove_all_filters( 'wpai_feature_alt-text-generation_enabled' );
		}
	}

	/**
	 * Test that the bulk action handler adds signed query args for image attachments, and leaves the redirect
	 * unchanged for unrelated actions, non-image attachments, and users without upload_files.
	 *
	 * @since 0.7.0
	 */
	public function test_handle_bulk_action(): void {
		$experiment = new Alt_Text_Generation();
		$redirect   = 'https://example.com/wp-admin/upload.php';

		$this->assertSame( $redirect, $experiment->handle_bulk_action( $redirect, 'delete', array( 1, 2, 3 ) ), 'Unrelated bulk actions are ignored.' );

		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		$this->assertSame(
			$redirect,
			$experiment->handle_bulk_action( $redirect, 'wpai_generate_alt_text', array( 1 ) ),
			'Redirect should be unchanged when user lacks upload_files capability.'
		);

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$non_image_id = self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'text/plain',
			)
		);

		$this->assertSame(
			$redirect,
			$experiment->handle_bulk_action( $redirect, 'wpai_generate_alt_text', array( $non_image_id ) ),
			'Redirect should be unchanged when no image attachments are selected.'
		);

		$image_id = self::factory()->attachment->create_upload_object(
			__DIR__ . '/../../../../data/sample.png'
		);

		$result = $experiment->handle_bulk_action( $redirect, 'wpai_generate_alt_text', array( $image_id ) );

		$this->assertStringContainsString( 'wpai_bulk_alt_text=1', $result, 'The bulk flag is added.' );
		$this->assertStringContainsString( 'wpai_attachment_ids=' . $image_id, $result, 'The image ID is added.' );

		parse_str( (string) wp_parse_url( $result, PHP_URL_QUERY ), $query );

		$this->assertArrayHasKey( '_wpai_bulk_nonce', $query, 'The redirect must be signed so the next request can verify it.' );
		$this->assertNotFalse(
			wp_verify_nonce( $query['_wpai_bulk_nonce'], 'wpai_bulk_alt_text' ),
			'The signed redirect must carry a nonce valid for the bulk alt text action.'
		);
	}

	/**
	 * Test that the bulk alt text trigger params are registered as removable query args, and that the bulk
	 * script enqueue scrubs them from the request URI.
	 *
	 * Core cleans removable args out of the address bar, so a reload of the
	 * results page does not re-trigger the whole generation. Sort header links are built from the request
	 * URI and only strip `paged`, so leaving the params in place re-triggers generation on every sort click.
	 *
	 * @since 1.3.0
	 */
	public function test_bulk_alt_text_params_are_removed_from_urls(): void {
		$experiment = new Alt_Text_Generation();
		$experiment->register();

		$removable = wp_removable_query_args();

		$this->assertContains( 'wpai_bulk_alt_text', $removable, 'The bulk flag is removable.' );
		$this->assertContains( 'wpai_attachment_ids', $removable, 'The attachment IDs are removable.' );
		$this->assertContains( '_wpai_bulk_nonce', $removable, 'The nonce must not linger in the address bar or browser history.' );

		$original_request_uri = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$nonce                       = wp_create_nonce( 'wpai_bulk_alt_text' );
		$_GET['wpai_bulk_alt_text']  = '1';
		$_GET['wpai_attachment_ids'] = '1,2';
		$_GET['_wpai_bulk_nonce']    = $nonce;
		$_SERVER['REQUEST_URI']      = '/wp-admin/upload.php?mode=list&wpai_bulk_alt_text=1&wpai_attachment_ids=1,2&_wpai_bulk_nonce=' . $nonce . '&orderby=date'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		try {
			$experiment = new Alt_Text_Generation();
			$experiment->maybe_enqueue_media_library_assets( 'upload.php' );

			// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Asserting on the raw value.
			$this->assertStringNotContainsString( 'wpai_bulk_alt_text', $_SERVER['REQUEST_URI'], 'The bulk flag is scrubbed.' );
			$this->assertStringNotContainsString( 'wpai_attachment_ids', $_SERVER['REQUEST_URI'], 'The attachment IDs are scrubbed.' );
			$this->assertStringNotContainsString( '_wpai_bulk_nonce', $_SERVER['REQUEST_URI'], 'The nonce is scrubbed.' );
			$this->assertStringContainsString( 'mode=list', $_SERVER['REQUEST_URI'], 'Unrelated query args must survive the scrub.' );
			$this->assertStringContainsString( 'orderby=date', $_SERVER['REQUEST_URI'], 'Unrelated query args must survive the scrub.' );
			// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		} finally {
			unset( $_GET['wpai_bulk_alt_text'], $_GET['wpai_attachment_ids'], $_GET['_wpai_bulk_nonce'] );
			$_SERVER['REQUEST_URI'] = $original_request_uri;
		}
	}

	/**
	 * Test that the bulk script is enqueued on upload.php when valid GET params and capability are present.
	 *
	 * @since 0.7.0
	 */
	public function test_maybe_enqueue_bulk_script_enqueues_with_valid_params(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$_GET['wpai_bulk_alt_text']  = '1';
		$_GET['wpai_attachment_ids'] = '1,2';
		$_GET['_wpai_bulk_nonce']    = wp_create_nonce( 'wpai_bulk_alt_text' );

		// Asset_Loader::enqueue_script() bails early if the compiled JS file does not exist
		// (build and test jobs run in parallel in CI). Create a stub so the enqueue proceeds.
		$script_path  = WPAI_PLUGIN_DIR . 'build-scripts/experiments/alt-text-generation-bulk.js';
		$stub_created = ! file_exists( $script_path );
		if ( $stub_created ) {
			wp_mkdir_p( dirname( $script_path ) );
			file_put_contents( $script_path, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$experiment = new Alt_Text_Generation();
		$experiment->register();
		$experiment->maybe_enqueue_media_library_assets( 'upload.php' );

		$enqueued = wp_script_is( 'ai_alt_text_generation_bulk', 'enqueued' );

		if ( $stub_created ) {
			unlink( $script_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}

		$this->assertTrue( $enqueued );
	}

	/**
	 * Test that the bulk script is not enqueued when the request is not a valid, signed bulk run.
	 *
	 * Enqueueing is the trigger for a run that overwrites alt text, which has no
	 * revision history, so an unsigned request must not start one. Guards against
	 * CSRF where a victim is lured into loading an attacker-supplied admin URL. Nonces
	 * are bound to the user and action, so a URL captured from one user's session or
	 * signed for another action must not unlock the run.
	 *
	 * @since 0.7.0
	 * @since 1.4.0 Covers nonce verification.
	 *
	 * @dataProvider data_invalid_bulk_requests
	 *
	 * @param string $scenario Which part of the request is invalid.
	 */
	public function test_maybe_enqueue_bulk_script_skips_invalid_requests( string $scenario ): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		if ( 'flag absent' !== $scenario ) {
			$_GET['wpai_bulk_alt_text']  = '1';
			$_GET['wpai_attachment_ids'] = 'empty ids' === $scenario ? '0,0' : '1,2';
			$_GET['_wpai_bulk_nonce']    = wp_create_nonce( 'wpai_bulk_alt_text' );
		}

		if ( 'no capability' === $scenario ) {
			wp_set_current_user( 0 );
			unset( $_GET['_wpai_bulk_nonce'] );
		} elseif ( 'missing nonce' === $scenario ) {
			unset( $_GET['_wpai_bulk_nonce'] );
		} elseif ( 'malformed nonce' === $scenario ) {
			$_GET['_wpai_bulk_nonce'] = 'not-a-valid-nonce';
		} elseif ( 'nonce for other action' === $scenario ) {
			$_GET['_wpai_bulk_nonce'] = wp_create_nonce( 'wpai_bulk_summary' );
		} elseif ( 'nonce from other user' === $scenario ) {
			// Nonces are bound to the user, so one minted in another session must not act for this one.
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$_GET['_wpai_bulk_nonce'] = wp_create_nonce( 'wpai_bulk_alt_text' );
			wp_set_current_user( $admin_id );
		}

		$experiment = new Alt_Text_Generation();
		$experiment->register();
		$experiment->maybe_enqueue_media_library_assets( 'upload.php' );

		$this->assertFalse( wp_script_is( 'ai_alt_text_generation_bulk', 'enqueued' ) );
	}

	/**
	 * Data provider of bulk requests that must not start a run.
	 *
	 * One row per early return, plus one row per way the nonce can fail wp_verify_nonce(). The
	 * missing-nonce row catches a refactor that makes the nonce optional.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, array{string}> Invalid request scenarios.
	 */
	public function data_invalid_bulk_requests(): array {
		return array(
			'flag absent'            => array( 'flag absent' ),
			'no capability'          => array( 'no capability' ),
			'empty ids'              => array( 'empty ids' ),
			'missing nonce'          => array( 'missing nonce' ),
			'malformed nonce'        => array( 'malformed nonce' ),
			'nonce for other action' => array( 'nonce for other action' ),
			'nonce from other user'  => array( 'nonce from other user' ),
		);
	}

	/**
	 * Test that the bulk script enqueue caps the batch at the configured maximum.
	 *
	 * Each image in a run costs one billed model call, so the batch is bounded and
	 * the overflow count is handed to the script to report.
	 *
	 * @since 1.4.0
	 */
	public function test_maybe_enqueue_bulk_script_caps_batch_size(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$cap = static function (): int {
			return 2;
		};

		add_filter( 'wpai_bulk_action_max_items', $cap );

		$_GET['wpai_bulk_alt_text']  = '1';
		$_GET['wpai_attachment_ids'] = '11,12,13,14,15';
		$_GET['_wpai_bulk_nonce']    = wp_create_nonce( 'wpai_bulk_alt_text' );

		// Asset_Loader::enqueue_script() bails when the .asset.php metadata file is
		// absent (build and test jobs run in parallel in CI), which would leave no
		// localized data to assert on. Create a stub so the enqueue proceeds.
		$asset_path   = WPAI_PLUGIN_DIR . 'build-scripts/experiments/alt-text-generation-bulk.asset.php';
		$stub_created = ! file_exists( $asset_path );
		if ( $stub_created ) {
			wp_mkdir_p( dirname( $asset_path ) );
			file_put_contents( $asset_path, "<?php return array( 'dependencies' => array(), 'version' => '1.0.0' );" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		try {
			$experiment = new Alt_Text_Generation();
			$experiment->register();
			$experiment->maybe_enqueue_media_library_assets( 'upload.php' );

			$data = wp_scripts()->get_data( 'ai_alt_text_generation_bulk', 'data' );

			$this->assertIsString( $data );
			$this->assertStringContainsString( '"attachmentIds":[11,12]', $data );
			// wp_localize_script() stringifies scalar values.
			$this->assertStringContainsString( '"truncatedCount":"3"', $data );
		} finally {
			if ( $stub_created ) {
				unlink( $asset_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			remove_filter( 'wpai_bulk_action_max_items', $cap );
		}
	}

	/**
	 * Test that the media editor script only enqueues when Gutenberg is active with a media editor
	 * experiment enabled.
	 *
	 * With the Entity Fields API (WordPress 7.2+), the script module replaces the script.
	 *
	 * @since 1.0.0
	 *
	 * @dataProvider data_media_editor_states
	 *
	 * @param array<string>             $active_plugins Active plugins.
	 * @param array<string,string>|null $experiments    Gutenberg experiments option, or null for none.
	 * @param bool                      $enqueues       Whether the media editor integration should load.
	 */
	public function test_maybe_enqueue_media_editor_script( array $active_plugins, ?array $experiments, bool $enqueues ): void {
		update_option( 'active_plugins', $active_plugins );

		if ( null === $experiments ) {
			delete_option( 'gutenberg-experiments' );
		} else {
			update_option( 'gutenberg-experiments', $experiments );
		}

		$this->invoke_maybe_enqueue_media_editor_script( new Alt_Text_Generation() );

		$entity_fields_api = function_exists( 'wp_update_entity_fields' );

		$this->assertSame(
			$enqueues && ! $entity_fields_api,
			wp_script_is( 'ai_alt_text_generation_media_editor', 'enqueued' ),
			'The media editor script enqueue state.'
		);

		if ( ! $enqueues || ! $entity_fields_api ) {
			return;
		}

		$this->assertContains( '@ai/alt-text-field', wp_script_modules()->get_queue(), 'The script module is enqueued.' );
	}

	/**
	 * Data provider of Gutenberg and media editor experiment states.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array{array<string>, array<string,string>|null, bool}> Media editor states.
	 */
	public function data_media_editor_states(): array {
		return array(
			'gutenberg inactive'       => array( array(), null, false ),
			'no experiment enabled'    => array( array( 'gutenberg/gutenberg.php' ), null, false ),
			'route experiment enabled' => array( array( 'gutenberg/gutenberg.php' ), array( 'gutenberg-media-editor' => '1' ), true ),
			'modal experiment enabled' => array( array( 'gutenberg/gutenberg.php' ), array( 'gutenberg-media-editor-modal' => '1' ), true ),
		);
	}

	/**
	 * Tests that update_alt_text_field() hands the attachment alt text field
	 * to the plugin's script module (WordPress 7.2+).
	 *
	 * @since 1.6.0
	 */
	public function test_update_alt_text_field_hands_the_alt_text_field_to_the_script_module(): void {
		if ( ! function_exists( 'wp_update_entity_fields' ) ) {
			$this->markTestSkipped( 'The Entity Fields API needs WordPress 7.2.' );
		}

		// Registers the entity fields anew, so that the experiment's
		// `wp_entity_fields_api_init` callback (hooked in setUp) runs.
		$instance = new \ReflectionProperty( \WP_Entity_Fields_Registry::class, 'instance' );
		$instance->setAccessible( true );
		$original = $instance->getValue();
		$instance->setValue( null, null );

		try {
			$modules = array_column( wp_get_registered_entity_field_modules( 'postType', 'attachment' ), 'fields', 'id' );
			$this->assertSame( array( 'alt_text' ), $modules['@ai/alt-text-field'] ?? null );
		} finally {
			// Restores the registry, so the rebuilt one doesn't leak into later tests.
			$instance->setValue( null, $original );
		}
	}

	/**
	 * Invokes the private `maybe_enqueue_media_editor_script` method via reflection.
	 *
	 * @since 1.0.0
	 *
	 * @param \WordPress\AI\Experiments\Alt_Text_Generation\Alt_Text_Generation $experiment Experiment instance.
	 */
	private function invoke_maybe_enqueue_media_editor_script( Alt_Text_Generation $experiment ): void {
		$method = new \ReflectionMethod( $experiment, 'maybe_enqueue_media_editor_script' );
		$method->setAccessible( true );
		$method->invoke( $experiment );
	}
}
