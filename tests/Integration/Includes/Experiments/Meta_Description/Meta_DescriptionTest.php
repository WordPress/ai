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
	 * Tests that the experiment reports correct metadata.
	 *
	 * @since 0.7.0
	 */
	public function test_experiment_registration(): void {
		$experiment = new Meta_Description();

		$this->assertEquals( 'meta-description', $experiment->get_id() );
		$this->assertEquals( 'Meta Description Generation', $experiment->get_label() );
		$this->assertEquals( Experiment_Category::EDITOR, $experiment->get_category() );
		$this->assertTrue( $experiment->is_enabled() );
	}

	/**
	 * Tests that the experiment can be disabled via the filter.
	 *
	 * @since 0.7.0
	 */
	public function test_experiment_can_be_disabled_via_filter(): void {
		add_filter( 'wpai_feature_meta-description_enabled', '__return_false' );

		$experiment = new Meta_Description();
		$this->assertFalse( $experiment->is_enabled() );

		remove_all_filters( 'wpai_feature_meta-description_enabled' );
	}

	/**
	 * Tests that register() hooks all required actions.
	 *
	 * @since 0.7.0
	 */
	public function test_register_hooks_actions(): void {
		$experiment = new Meta_Description();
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
	}

	/**
	 * Tests that register_abilities() hooks into the abilities API.
	 *
	 * @since 0.7.0
	 */
	public function test_register_abilities(): void {
		$experiment = new Meta_Description();
		$experiment->register();

		$this->assertNotFalse(
			has_action( 'wp_abilities_api_init', array( $experiment, 'register_abilities' ) ),
			'register_abilities should be hooked to wp_abilities_api_init'
		);
	}

	/**
	 * Tests that register_post_meta() registers fallback meta when no SEO plugin is active.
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
	}

	/**
	 * Tests that register_post_meta() skips attachment post type.
	 *
	 * @since 0.7.0
	 */
	public function test_register_post_meta_skips_attachment(): void {
		$experiment = new Meta_Description();
		$experiment->register_post_meta();

		$meta = get_registered_meta_keys( 'post', 'attachment' );
		$this->assertArrayNotHasKey( 'wpai_meta_description', $meta, 'Meta key should not be registered for attachment post type' );
	}

	/**
	 * Tests that register_post_meta() does not register when SEO plugin is active.
	 *
	 * @since 0.7.0
	 */
	public function test_register_post_meta_skips_when_seo_plugin_active(): void {
		// Clear the cache from setUp so detect_active_plugin() re-checks.
		wp_cache_delete( 'wpai_active_seo_plugin', 'wpai' );

		// Simulate an active SEO plugin via the active_plugins option.
		$active = get_option( 'active_plugins', array() );
		update_option( 'active_plugins', array_merge( $active, array( 'wordpress-seo/wp-seo.php' ) ) );

		$experiment = new Meta_Description();
		$experiment->register_post_meta();

		$meta = get_registered_meta_keys( 'post', 'post' );
		$this->assertArrayNotHasKey( '_yoast_wpseo_metadesc', $meta, 'Should not register SEO plugin meta key' );
		$this->assertArrayNotHasKey( 'wpai_meta_description', $meta, 'Should not register fallback meta when SEO plugin is active' );

		// Restore.
		update_option( 'active_plugins', $active );
	}

	/**
	 * Tests that maybe_output_meta_description() does not output when the experiment is disabled.
	 *
	 * @since 0.7.0
	 */
	public function test_maybe_output_meta_description_does_not_output_when_experiment_disabled(): void {
		add_filter( 'wpai_feature_meta-description_enabled', '__return_false' );

		$experiment = new Meta_Description();
		$experiment->register();

		$this->assertFalse( has_action( 'wp_head', array( $experiment, 'output_meta_description' ) ), 'Meta description should not be output when experiment is disabled' );
	}

	/**
	 * Tests that maybe_output_meta_description() does not output when not on a singular post.
	 *
	 * @since 0.7.0
	 */
	public function test_maybe_output_meta_description_does_not_output_when_not_singular(): void {
		$experiment = new Meta_Description();
		$experiment->register();

		ob_start();
		$experiment->output_meta_description();
		$output = ob_get_clean();

		$this->assertEmpty( $output, 'Meta description should not be output when not on a singular post' );
	}

	/**
	 * Tests that maybe_output_meta_description() does not output when no SEO plugin is active.
	 *
	 * @since 0.7.0
	 */
	public function test_maybe_output_meta_description_does_not_output_when_seo_plugin_active(): void {
		// Simulate an active SEO plugin via the active_plugins option.
		$active = get_option( 'active_plugins', array() );
		update_option( 'active_plugins', array_merge( $active, array( 'wordpress-seo/wp-seo.php' ) ) );

		$experiment = new Meta_Description();
		$experiment->register();

		$this->assertFalse( has_action( 'wp_head', array( $experiment, 'output_meta_description' ) ), 'Meta description should not be output when SEO plugin is active' );
	}

	/**
	 * Tests that maybe_output_meta_description() outputs when no SEO plugin is active.
	 *
	 * @since 0.7.0
	 */
	public function test_maybe_output_meta_description_outputs_when_no_seo_plugin_active(): void {
		$experiment = new Meta_Description();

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
	}

	/**
	 * Tests that the meta description of a password-protected post is not output in the head.
	 *
	 * @since 1.6.0
	 */
	public function test_output_meta_description_skips_password_protected_post(): void {
		$experiment = new Meta_Description();

		$post_id = self::factory()->post->create( array( 'post_password' => 'secret' ) );
		update_post_meta( $post_id, 'wpai_meta_description', 'Test Meta Description' );

		$this->go_to( get_permalink( $post_id ) );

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
	 * Tests that the REST field is not registered when an SEO plugin is active.
	 *
	 * @since x.x.x
	 */
	public function test_register_description_field_skips_when_seo_plugin_active(): void {
		register_post_type( 'wpai_meta_cpt', array( 'show_in_rest' => true ) );

		// Simulate an active SEO plugin via the active_plugins option.
		$active = get_option( 'active_plugins', array() );
		update_option( 'active_plugins', array_merge( $active, array( 'wordpress-seo/wp-seo.php' ) ) );

		( new Meta_Description() )->register_description_field();

		$this->assertArrayNotHasKey( 'wpai_meta_cpt', $GLOBALS['wp_rest_additional_fields'] ?? array(), 'Should not register the REST field when an SEO plugin is active' );

		// Restore.
		update_option( 'active_plugins', $active );
		unregister_post_type( 'wpai_meta_cpt' );
	}

	/**
	 * Tests that the meta description saves over REST, backslashes included, with and without
	 * custom fields support, only when the user can edit the meta.
	 *
	 * @since x.x.x
	 *
	 * @dataProvider data_meta_description_params
	 *
	 * @param list<string>         $supports      The features the post type supports.
	 * @param array<string, mixed> $params        The request parameters.
	 * @param bool                 $can_edit_meta Whether the user can edit the meta.
	 */
	public function test_meta_description_saves_over_rest( array $supports, array $params, bool $can_edit_meta ): void {
		global $wp_rest_server;

		register_post_type(
			'wpai_meta_cpt',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'supports'     => $supports,
			)
		);
		( new Meta_Description() )->register();

		if ( ! $can_edit_meta ) {
			// The user can still edit the post, but the site restricts the meta.
			add_filter( 'auth_post_meta_wpai_meta_description_for_wpai_meta_cpt', '__return_false', 20 );
		}

		try {
			$wp_rest_server = new \WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- A fresh server, reset below.
			do_action( 'rest_api_init', $wp_rest_server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			$post_id = self::factory()->post->create( array( 'post_type' => 'wpai_meta_cpt' ) );

			$request = new \WP_REST_Request( 'POST', '/wp/v2/wpai_meta_cpt/' . $post_id );
			$request->set_body_params( $params );
			rest_do_request( $request );

			$this->assertSame( $can_edit_meta ? 'A C:\new description.' : '', get_post_meta( $post_id, 'wpai_meta_description', true ) );
		} finally {
			$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Reset to the default server.
			unset( $GLOBALS['wp_rest_additional_fields']['wpai_meta_cpt'] );
			unregister_post_type( 'wpai_meta_cpt' );
		}
	}

	/**
	 * Data provider.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, array{0: list<string>, 1: array<string, mixed>, 2: bool}>
	 */
	public static function data_meta_description_params(): array {
		return array(
			'with custom fields'                     => array( array( 'editor', 'custom-fields' ), array( 'meta' => array( 'wpai_meta_description' => 'A C:\new description.' ) ), true ),
			'without custom fields'                  => array( array( 'editor' ), array( 'wpai_meta_description' => 'A C:\new description.' ), true ),
			'without custom fields, meta restricted' => array( array( 'editor' ), array( 'wpai_meta_description' => 'A C:\new description.' ), false ),
		);
	}

	/**
	 * Tests that enqueue_assets() does not load on irrelevant screens.
	 *
	 * @since 0.7.0
	 */
	public function test_enqueue_assets_skips_irrelevant_screens(): void {
		$experiment = new Meta_Description();
		$experiment->register();

		$experiment->enqueue_assets( 'options-general.php' );
		$this->assertFalse( wp_script_is( 'ai_meta_description', 'enqueued' ), 'Script should not be enqueued on options-general.php' );
	}

	/**
	 * Tests that enqueue_assets() localizes the default minimum content length.
	 *
	 * @since 1.1.0
	 */
	public function test_enqueue_assets_localizes_default_min_content_length(): void {
		set_current_screen( 'post' );

		$experiment = new Meta_Description();
		$experiment->enqueue_assets( 'post.php' );

		$this->assertTrue( wp_script_is( 'ai_meta_description', 'enqueued' ) );
		$this->assertStringContainsString(
			'"minContentLength":"250"',
			(string) wp_scripts()->get_data( 'ai_meta_description', 'data' )
		);
	}

	/**
	 * Tests that enqueue_assets() localizes the filtered minimum content length.
	 *
	 * @since 1.1.0
	 */
	public function test_enqueue_assets_localizes_filtered_min_content_length(): void {
		set_current_screen( 'post' );

		$filter = static function () {
			return 250;
		};

		add_filter( 'wpai_min_content_length', $filter );

		$experiment = new Meta_Description();
		$experiment->enqueue_assets( 'post.php' );

		remove_filter( 'wpai_min_content_length', $filter );

		$this->assertStringContainsString(
			'"minContentLength":"250"',
			(string) wp_scripts()->get_data( 'ai_meta_description', 'data' )
		);
	}
}
