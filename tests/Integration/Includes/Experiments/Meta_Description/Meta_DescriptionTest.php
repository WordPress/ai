<?php
/**
 * Integration tests for the Meta_Description experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Meta_Description
 */

namespace WordPress\AI\Tests\Integration\Experiments\Meta_Description;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Experiments\Meta_Description\Meta_Description;
use WordPress\AI\Features\Registry;

/**
 * Meta_Description experiment test case.
 *
 * @since 0.7.0
 */
class Meta_DescriptionTest extends WP_UnitTestCase {

	/**
	 * Set up test case.
	 *
	 * @since 0.7.0
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'wp_ai_client_provider_credentials', array( 'openai' => 'test-api-key' ) );
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );

		update_option( 'wpai_feature_meta-description_enabled', true );

		$registry = new Registry();
		// Register the feature directly to avoid side effects from Loader::init()
		// (e.g. register_post_meta) that would interfere with individual test assertions.
		$registry->register_feature( new Meta_Description() );

		$experiment = $registry->get_feature( 'meta-description' );
		$this->assertInstanceOf(
			Meta_Description::class,
			$experiment,
			'Meta description experiment should be registered in the registry.'
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.7.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		wp_cache_delete( 'wpai_active_seo_plugin', 'wpai' );
		delete_option( 'wpai_feature_meta-description_enabled' );
		delete_option( 'wp_ai_client_provider_credentials' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		parent::tearDown();
	}

	/**
	 * Tests that the experiment reports correct metadata, register() hooks all required actions and meta,
	 * and that disabling the experiment via the filter keeps the meta description out of the head.
	 *
	 * @since 0.7.0
	 */
	public function test_experiment_registration(): void {
		$experiment = new Meta_Description();

		$this->assertEquals( 'meta-description', $experiment->get_id(), 'Experiment ID.' );
		$this->assertEquals( 'Meta Description Generation', $experiment->get_label(), 'Experiment label.' );
		$this->assertEquals( Experiment_Category::EDITOR, $experiment->get_category(), 'Experiment category.' );
		$this->assertTrue( $experiment->is_enabled(), 'Experiment is enabled.' );

		$experiment->register();
		$experiment->register_ui();

		$this->assertNotFalse(
			has_action( 'wp_abilities_api_init', array( $experiment, 'register_abilities' ) ),
			'register_abilities should be hooked to wp_abilities_api_init'
		);
		$this->assertNotFalse(
			has_action( 'admin_enqueue_scripts', array( $experiment, 'enqueue_assets' ) ),
			'enqueue_assets should be hooked to admin_enqueue_scripts'
		);

		$meta = get_registered_meta_keys( 'post', 'post' );
		$this->assertArrayHasKey( 'wpai_meta_description', $meta, 'register_post_meta should be called during register()' );

		add_filter( 'wpai_feature_meta-description_enabled', '__return_false' );

		try {
			$experiment = new Meta_Description();

			$this->assertFalse( $experiment->is_enabled(), 'The experiment can be disabled via the filter.' );

			$experiment->register();

			$this->assertFalse( has_action( 'wp_head', array( $experiment, 'output_meta_description' ) ), 'Meta description should not be output when experiment is disabled' );
		} finally {
			remove_all_filters( 'wpai_feature_meta-description_enabled' );
		}
	}

	/**
	 * Tests that register_post_meta() registers the fallback meta for posts, edit context only, and skips
	 * the attachment post type.
	 *
	 * @since 0.7.0
	 */
	public function test_register_post_meta_registers_fallback(): void {
		$experiment = new Meta_Description();
		$experiment->register_post_meta();

		$meta = get_registered_meta_keys( 'post', 'post' );
		$this->assertArrayHasKey( 'wpai_meta_description', $meta, 'Fallback meta key should be registered for post type' );
		$this->assertSame( array( 'edit' ), $meta['wpai_meta_description']['show_in_rest']['schema']['context'], 'Meta key should only be exposed in the REST API edit context' );
		$this->assertEquals( 'string', $meta['wpai_meta_description']['type'], 'Meta key type should be string' );

		$meta = get_registered_meta_keys( 'post', 'attachment' );
		$this->assertArrayNotHasKey( 'wpai_meta_description', $meta, 'Meta key should not be registered for attachment post type' );
	}

	/**
	 * Tests that with an SEO plugin active, register_post_meta() registers nothing and the meta description
	 * is not output in the head.
	 *
	 * @since 0.7.0
	 */
	public function test_defers_to_active_seo_plugin(): void {
		// Clear the cache from setUp so detect_active_plugin() re-checks.
		wp_cache_delete( 'wpai_active_seo_plugin', 'wpai' );

		// Simulate an active SEO plugin via the active_plugins option.
		$active = get_option( 'active_plugins', array() );
		update_option( 'active_plugins', array_merge( $active, array( 'wordpress-seo/wp-seo.php' ) ) );

		try {
			$experiment = new Meta_Description();
			$experiment->register_post_meta();

			$meta = get_registered_meta_keys( 'post', 'post' );
			$this->assertArrayNotHasKey( '_yoast_wpseo_metadesc', $meta, 'Should not register SEO plugin meta key' );
			$this->assertArrayNotHasKey( 'wpai_meta_description', $meta, 'Should not register fallback meta when SEO plugin is active' );

			$experiment = new Meta_Description();
			$experiment->register();

			$this->assertFalse( has_action( 'wp_head', array( $experiment, 'output_meta_description' ) ), 'Meta description should not be output when SEO plugin is active' );
		} finally {
			update_option( 'active_plugins', $active );
		}
	}

	/**
	 * Tests that the meta description is output in the head on a singular post when no SEO plugin is active,
	 * and not when off a singular post or for a password-protected post.
	 *
	 * @since 0.7.0
	 * @since 1.6.0 Covers password-protected posts.
	 */
	public function test_output_meta_description(): void {
		$experiment = new Meta_Description();

		ob_start();
		$experiment->output_meta_description();
		$output = ob_get_clean();

		$this->assertEmpty( $output, 'Meta description should not be output when not on a singular post' );

		$post_id = self::factory()->post->create( array( 'post_title' => 'Test Post' ) );
		update_post_meta( $post_id, 'wpai_meta_description', 'Test Meta Description' );

		$this->go_to( get_permalink( $post_id ) );

		// Register the experiment after we navigate to the post.
		$experiment->register();

		ob_start();
		wp_head();
		$output = ob_get_clean();

		$this->assertNotEmpty( $output, 'Meta description should be output when all conditions are met' );
		$this->assertStringContainsString( '<meta name="description" content="Test Meta Description" />', $output, 'Meta description should be output in the head' );

		$protected_id = self::factory()->post->create( array( 'post_password' => 'secret' ) );
		update_post_meta( $protected_id, 'wpai_meta_description', 'Test Meta Description' );

		$this->go_to( get_permalink( $protected_id ) );

		ob_start();
		$experiment->output_meta_description();
		$output = ob_get_clean();

		$this->assertEmpty( $output, 'Meta description should not be output for a password-protected post.' );
	}

	/**
	 * Tests that the meta description of a password-protected post is hidden from anonymous REST requests.
	 *
	 * @since 1.6.0
	 */
	public function test_meta_description_is_hidden_from_rest_for_password_protected_post(): void {
		global $wp_rest_server;

		$experiment = new Meta_Description();
		$experiment->register_post_meta();

		try {
			// Core caches each post type's REST controller, and its schema, across tests. Drop them
			// and start a fresh server so the schema is rebuilt with the meta registered above.
			foreach ( array( 'post' ) as $post_type ) {
				get_post_type_object( $post_type )->rest_controller = null;
			}
			$wp_rest_server = new \WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- A fresh server, reset below.
			do_action( 'rest_api_init', $wp_rest_server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

			$post_id = self::factory()->post->create( array( 'post_password' => 'secret' ) );
			update_post_meta( $post_id, 'wpai_meta_description', 'Protected description' );

			$data = $wp_rest_server->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id ) )->get_data();

			$this->assertArrayNotHasKey( 'wpai_meta_description', $data['meta'], 'Anonymous visitors should not see the meta description of a protected post.' );
		} finally {
			$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Reset to the default server.
		}
	}

	/**
	 * Tests that enqueue_assets() does not load on irrelevant screens, and that on the post editor it
	 * localizes the minimum content length, which the wpai_min_content_length filter controls.
	 *
	 * @since 0.7.0
	 * @since 1.1.0 Covers the minimum content length.
	 */
	public function test_enqueue_assets(): void {
		$experiment = new Meta_Description();
		$experiment->register();

		$experiment->enqueue_assets( 'options-general.php' );
		$this->assertFalse( wp_script_is( 'ai_meta_description', 'enqueued' ), 'Script should not be enqueued on options-general.php' );

		set_current_screen( 'post' );

		$experiment->enqueue_assets( 'post.php' );

		$this->assertTrue( wp_script_is( 'ai_meta_description', 'enqueued' ), 'Script is enqueued on post.php.' );
		$this->assertStringContainsString(
			'"minContentLength":"250"',
			(string) wp_scripts()->get_data( 'ai_meta_description', 'data' ),
			'The default minimum content length is localized.'
		);

		wp_dequeue_script( 'ai_meta_description' );
		wp_deregister_script( 'ai_meta_description' );

		$filter = static function () {
			return 400;
		};

		add_filter( 'wpai_min_content_length', $filter );
		$experiment->enqueue_assets( 'post.php' );
		remove_filter( 'wpai_min_content_length', $filter );

		$this->assertStringContainsString(
			'"minContentLength":"400"',
			(string) wp_scripts()->get_data( 'ai_meta_description', 'data' ),
			'The filtered minimum content length is localized.'
		);
	}
}
