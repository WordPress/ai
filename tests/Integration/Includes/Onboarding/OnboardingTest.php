<?php
/**
 * Integration tests for the Onboarding class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Onboarding
 */

namespace WordPress\AI\Tests\Integration\Includes\Onboarding;

use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Features\Registry;
use WordPress\AI\Onboarding\Onboarding;

use function WordPress\AI\has_image_generation_support;

/**
 * Stub for Title Generation.
 */
class Onboarding_Test_Title_Generation extends Abstract_Feature {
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
			'description' => 'A stub feature for the onboarding tests.',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Stub for Type-ahead Text.
 */
class Onboarding_Test_Type_Ahead extends Onboarding_Test_Title_Generation {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'type-ahead';
	}
}

/**
 * Stub for Image Generation, the one stable Feature.
 */
class Onboarding_Test_Image_Generation extends Onboarding_Test_Title_Generation {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'image-generation';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Image Generation',
			'description' => 'A stub feature for the onboarding tests.',
			'stability'   => 'stable',
			'capability'  => 'image_generation',
		);
	}
}

/**
 * Onboarding test case.
 *
 * @covers \WordPress\AI\Onboarding\Onboarding
 * @since x.x.x
 */
class OnboardingTest extends WP_UnitTestCase {

	/**
	 * Instance under test.
	 *
	 * @since x.x.x
	 *
	 * @var \WordPress\AI\Onboarding\Onboarding
	 */
	private Onboarding $onboarding;

	/**
	 * Administrator used by the tests.
	 *
	 * @since x.x.x
	 *
	 * @var int
	 */
	private int $admin_id;

	/**
	 * Set up test case.
	 *
	 * @since x.x.x
	 */
	public function setUp(): void {
		parent::setUp();

		/*
		 * Start from a site with no tools turned on. Tests elsewhere in the suite
		 * that force an implicit commit can leave a feature option behind, and a
		 * delete in tearDown() is rolled back with the test's transaction.
		 */
		delete_option( 'wpai_feature_title-generation_enabled' );
		delete_option( 'wpai_feature_type-ahead_enabled' );

		$registry = new Registry();
		$registry->register_feature( new Onboarding_Test_Title_Generation() );
		$registry->register_feature( new Onboarding_Test_Type_Ahead() );

		$this->onboarding = new Onboarding( $registry );
		$this->onboarding->register_settings();

		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
	}

	/**
	 * Tear down test case.
	 *
	 * @since x.x.x
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		delete_option( Onboarding::OPTION_USE_CASES );
		delete_option( Onboarding::OPTION_GUIDE_FEATURES );
		delete_option( Onboarding::OPTION_COMPLETED );
		delete_option( Onboarding::OPTION_WELCOME );
		delete_option( 'wpai_feature_title-generation_enabled' );
		delete_option( 'wpai_feature_type-ahead_enabled' );
		remove_all_filters( 'wpai_has_ai_credentials' );
		remove_all_filters( 'wpai_pre_has_valid_credentials_check' );
		remove_all_filters( 'wpai_has_image_generation_support' );
		has_image_generation_support( true );

		parent::tearDown();
	}

	/**
	 * Tests that the guide's settings and user meta are exposed over REST.
	 *
	 * @since x.x.x
	 */
	public function test_register_settings_exposes_state_over_rest(): void {
		$settings = get_registered_settings();

		$this->assertArrayHasKey( Onboarding::OPTION_USE_CASES, $settings );
		$this->assertArrayHasKey( Onboarding::OPTION_COMPLETED, $settings );
		$this->assertNotEmpty( $settings[ Onboarding::OPTION_USE_CASES ]['show_in_rest'] );
		$this->assertTrue( $settings[ Onboarding::OPTION_COMPLETED ]['show_in_rest'] );
		$this->assertTrue( registered_meta_key_exists( 'user', Onboarding::get_hidden_meta_key() ) );
	}

	/**
	 * Tests that the hidden preference stays out of public REST responses.
	 *
	 * Authors with published posts are listed to signed-out visitors, and
	 * user meta shown in the `view` context is listed with them.
	 *
	 * @since x.x.x
	 */
	public function test_hidden_preference_is_only_in_the_edit_context(): void {
		self::factory()->post->create(
			array(
				'post_author' => $this->admin_id,
				'post_status' => 'publish',
			)
		);
		update_user_meta( $this->admin_id, Onboarding::get_hidden_meta_key(), true );

		// Build the REST server after the meta is registered.
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Rebuilding the REST server for the test.

		wp_set_current_user( 0 );
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wp/v2/users/' . $this->admin_id ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( Onboarding::META_HIDDEN, $data['meta'] ?? array() );

		wp_set_current_user( $this->admin_id );
		$request = new \WP_REST_Request( 'GET', '/wp/v2/users/me' );
		$request->set_param( 'context', 'edit' );
		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertTrue( $data['meta'][ Onboarding::META_HIDDEN ] );

		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Resetting the REST server after the test.
	}

	/**
	 * Tests that only known, unique use case and add-on IDs are stored.
	 *
	 * @since x.x.x
	 */
	public function test_sanitize_use_case_ids_keeps_known_unique_ids(): void {
		$this->assertSame(
			array( 'write-publish', 'type-ahead' ),
			$this->onboarding->sanitize_use_case_ids( array( 'write-publish', 'unknown', 'type-ahead', 'write-publish', 12 ) )
		);
		$this->assertSame( array(), $this->onboarding->sanitize_use_case_ids( 'write-publish' ) );
	}

	/**
	 * Tests that the list of tools the guide turned on keeps known, unique tool IDs.
	 *
	 * @since x.x.x
	 */
	public function test_sanitize_guide_feature_ids_keeps_known_unique_ids(): void {
		$this->assertSame(
			array( 'title-generation', 'type-ahead' ),
			$this->onboarding->sanitize_guide_feature_ids( array( 'title-generation', 'unknown', 'type-ahead', 'title-generation', 12 ) )
		);
		$this->assertSame( array(), $this->onboarding->sanitize_guide_feature_ids( 'title-generation' ) );
	}

	/**
	 * Tests that the tools the guide turned on are saved over REST and passed to the page.
	 *
	 * @since x.x.x
	 */
	public function test_guide_features_are_registered_and_passed_to_the_page(): void {
		$settings = get_registered_settings();

		$this->assertArrayHasKey( Onboarding::OPTION_GUIDE_FEATURES, $settings );
		$this->assertNotEmpty( $settings[ Onboarding::OPTION_GUIDE_FEATURES ]['show_in_rest'] );

		$this->assertSame( array(), $this->onboarding->add_page_data( array() )['onboarding']['guideFeatures'] );

		update_option( Onboarding::OPTION_GUIDE_FEATURES, array( 'title-generation', 'not-a-tool' ) );

		$this->assertSame( array( 'title-generation' ), $this->onboarding->add_page_data( array() )['onboarding']['guideFeatures'] );
	}

	/**
	 * Tests that the stored choices are sanitized when saved and when read.
	 *
	 * @since x.x.x
	 */
	public function test_get_selected_ids_returns_sanitized_option(): void {
		update_option( Onboarding::OPTION_USE_CASES, array( 'write-publish', 'images-audio' ) );

		$this->assertSame( array( 'write-publish' ), $this->onboarding->get_selected_ids() );
	}

	/**
	 * Tests that setup is pending for an administrator on a new site.
	 *
	 * @since x.x.x
	 */
	public function test_setup_is_pending_on_a_new_site(): void {
		$this->assertTrue( $this->onboarding->is_setup_pending_for_current_user() );
	}

	/**
	 * Tests that setup is never pending for users who cannot manage options.
	 *
	 * @since x.x.x
	 */
	public function test_setup_is_not_pending_without_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( $this->onboarding->is_setup_pending_for_current_user() );
	}

	/**
	 * Tests that a site with tools already on is treated as set up.
	 *
	 * @since x.x.x
	 */
	public function test_setup_is_not_pending_when_a_feature_is_enabled(): void {
		update_option( 'wpai_feature_title-generation_enabled', true );

		$this->assertSame( 1, $this->onboarding->count_enabled_features() );
		$this->assertFalse( $this->onboarding->is_setup_pending_for_current_user() );
	}

	/**
	 * Tests that setup stops being pending once use cases are chosen.
	 *
	 * @since x.x.x
	 */
	public function test_setup_is_not_pending_after_choosing_use_cases(): void {
		update_option( Onboarding::OPTION_USE_CASES, array( 'write-publish' ) );

		$this->assertFalse( $this->onboarding->is_setup_pending_for_current_user() );
	}

	/**
	 * Tests that hiding the guide only affects the user who hid it.
	 *
	 * @since x.x.x
	 */
	public function test_hiding_the_guide_is_per_user(): void {
		update_user_meta( $this->admin_id, Onboarding::get_hidden_meta_key(), true );

		$this->assertTrue( $this->onboarding->is_hidden_for_current_user() );
		$this->assertFalse( $this->onboarding->is_setup_pending_for_current_user() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertFalse( $this->onboarding->is_hidden_for_current_user() );
		$this->assertTrue( $this->onboarding->is_setup_pending_for_current_user() );
	}

	/**
	 * Tests that the hidden preference is saved for this site only.
	 *
	 * User meta is shared by every site of a network, so the preference is
	 * kept under this site's own key, the way core keeps editor preferences.
	 *
	 * @since x.x.x
	 */
	public function test_hiding_the_guide_is_saved_under_this_sites_key(): void {
		global $wpdb;
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Rebuilding the REST server for the test.

		$request = new \WP_REST_Request( 'POST', '/wp/v2/users/me' );
		$request->set_param( 'meta', array( Onboarding::META_HIDDEN => true ) );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $wpdb->get_blog_prefix() . Onboarding::META_HIDDEN, Onboarding::get_hidden_meta_key() );
		$this->assertNotEmpty( get_user_meta( $this->admin_id, Onboarding::get_hidden_meta_key(), true ) );
		$this->assertSame( '', get_user_meta( $this->admin_id, Onboarding::META_HIDDEN, true ) );
		$this->assertTrue( $this->onboarding->is_hidden_for_current_user() );

		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Resetting the REST server after the test.
	}

	/**
	 * Tests that hiding the guide on one site of a network leaves the others alone.
	 *
	 * @since x.x.x
	 *
	 * @group ms-required
	 */
	public function test_hiding_the_guide_stays_on_the_site_it_was_hidden_on(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network of sites.' );
		}

		update_user_meta( $this->admin_id, Onboarding::get_hidden_meta_key(), true );
		$this->assertTrue( $this->onboarding->is_hidden_for_current_user() );

		$other_site_id = self::factory()->blog->create( array( 'user_id' => $this->admin_id ) );
		switch_to_blog( $other_site_id ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- Reading the preference as the other site sees it.

		$this->assertFalse( $this->onboarding->is_hidden_for_current_user() );

		restore_current_blog();
	}

	/**
	 * Tests that setup is not pending once the guide is complete.
	 *
	 * @since x.x.x
	 */
	public function test_setup_is_not_pending_when_completed(): void {
		update_option( Onboarding::OPTION_COMPLETED, true );

		$this->assertTrue( $this->onboarding->is_completed() );
		$this->assertFalse( $this->onboarding->is_setup_pending_for_current_user() );
	}

	/**
	 * Tests that activation flags the welcome notice, but not on a set-up site.
	 *
	 * @since x.x.x
	 */
	public function test_flag_welcome_skips_completed_sites(): void {
		Onboarding::flag_welcome();
		$this->assertSame( '1', get_option( Onboarding::OPTION_WELCOME ) );

		delete_option( Onboarding::OPTION_WELCOME );
		update_option( Onboarding::OPTION_COMPLETED, true );

		Onboarding::flag_welcome();
		$this->assertFalse( get_option( Onboarding::OPTION_WELCOME ) );
	}

	/**
	 * Tests that opening Settings > AI clears the welcome flag.
	 *
	 * @since x.x.x
	 */
	public function test_clear_welcome_flag_removes_the_option(): void {
		Onboarding::flag_welcome();

		$this->onboarding->clear_welcome_flag();

		$this->assertFalse( get_option( Onboarding::OPTION_WELCOME ) );
	}

	/**
	 * Tests the data passed to the Settings > AI page.
	 *
	 * @since x.x.x
	 */
	public function test_add_page_data_adds_the_guide_state(): void {
		update_option( Onboarding::OPTION_USE_CASES, array( 'write-publish' ) );
		update_option( 'wpai_feature_title-generation_enabled', true );

		$data = $this->onboarding->add_page_data( array( 'existing' => 'value' ) );

		$this->assertSame( 'value', $data['existing'] );
		$this->assertArrayHasKey( 'onboarding', $data );

		$onboarding = $data['onboarding'];

		$this->assertSame( array( 'write-publish' ), $onboarding['selected'] );
		$this->assertFalse( $onboarding['completed'] );
		$this->assertFalse( $onboarding['hidden'] );
		$this->assertSame( 1, $onboarding['enabledCount'] );
		$this->assertSame( array( 'title-generation' ), $onboarding['enabledFeatures'] );
		$this->assertSame( array( 'write-publish' ), wp_list_pluck( $onboarding['useCases'], 'id' ) );
		$this->assertSame( array(), $onboarding['useCases'][0]['unsupported'] );
		$this->assertSame( 'type-ahead', $onboarding['useCases'][0]['addon']['id'] );
		$this->assertStringEndsWith( 'assets/images/wapuu/wapuu-navigating.svg', $onboarding['sprites']['navigating'] );
	}

	/**
	 * Tests that the guide reuses the provider check the settings page already made.
	 *
	 * Each check can be a request to the provider, so one page load should
	 * not make it twice.
	 *
	 * @since x.x.x
	 */
	public function test_add_page_data_reuses_the_settings_page_provider_check(): void {
		$checks = 0;
		add_filter( 'wpai_has_ai_credentials', '__return_true' );
		add_filter(
			'wpai_pre_has_valid_credentials_check',
			static function () use ( &$checks ): bool {
				++$checks;
				return true;
			}
		);

		$data = $this->onboarding->add_page_data( array( 'hasValidCredentials' => false ) );

		$this->assertSame( 0, $checks );
		$this->assertSame( '', $data['onboarding']['suggested'] );

		// Without the settings page's answer, the guide checks for itself.
		$data = $this->onboarding->add_page_data( array() );

		$this->assertSame( 1, $checks );
		$this->assertSame( 'write-publish', $data['onboarding']['suggested'] );
	}

	/**
	 * Tests that the guide adds its page data after the settings page has added its own.
	 *
	 * @since x.x.x
	 */
	public function test_page_data_is_added_after_the_settings_page_data(): void {
		set_current_screen( 'dashboard' );

		$this->onboarding->init();

		$this->assertSame(
			20,
			has_filter( 'script_module_data_ai-wp-admin', array( $this->onboarding, 'add_page_data' ) )
		);

		set_current_screen( 'front' );
	}

	/**
	 * Returns the guide data for a site with a writing tool and Image Generation.
	 *
	 * @since x.x.x
	 *
	 * @param bool $can_make_images Whether the connected provider can generate images.
	 * @return array<string, mixed> The `onboarding` entry of the page data.
	 */
	private function get_guide_data_with_a_connected_provider( bool $can_make_images ): array {
		add_filter( 'wpai_has_ai_credentials', '__return_true' );
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		add_filter( 'wpai_has_image_generation_support', $can_make_images ? '__return_true' : '__return_false' );
		has_image_generation_support( true );

		$registry = new Registry();
		$registry->register_feature( new Onboarding_Test_Title_Generation() );
		$registry->register_feature( new Onboarding_Test_Image_Generation() );

		return ( new Onboarding( $registry ) )->add_page_data( array() )['onboarding'];
	}

	/**
	 * Tests that Wapuu suggests starting with the plugin's stable Feature.
	 *
	 * @since x.x.x
	 */
	public function test_suggests_the_use_case_with_a_stable_feature(): void {
		$onboarding = $this->get_guide_data_with_a_connected_provider( true );

		$this->assertSame( array( 'write-publish', 'images-audio' ), wp_list_pluck( $onboarding['useCases'], 'id' ) );
		$this->assertSame( 'images-audio', $onboarding['suggested'] );
	}

	/**
	 * Tests that the suggestion never points at a tool the provider cannot run.
	 *
	 * @since x.x.x
	 */
	public function test_suggests_a_writing_use_case_when_the_provider_cannot_make_images(): void {
		$onboarding = $this->get_guide_data_with_a_connected_provider( false );

		$this->assertSame( array( 'Image Generation' ), $onboarding['useCases'][1]['unsupported'] );
		$this->assertSame( 'write-publish', $onboarding['suggested'] );
	}

	/**
	 * Tests that nothing is suggested before a provider is connected.
	 *
	 * @since x.x.x
	 */
	public function test_suggests_nothing_before_a_provider_is_connected(): void {
		$data = $this->onboarding->add_page_data( array() );

		$this->assertSame( '', $data['onboarding']['suggested'] );
	}

	/**
	 * Tests that every sprite the guide references ships with the plugin.
	 *
	 * @since x.x.x
	 */
	public function test_sprites_exist_on_disk(): void {
		$data = $this->onboarding->add_page_data( array() );

		$this->assertNotEmpty( $data['onboarding']['sprites'] );

		foreach ( array_keys( $data['onboarding']['sprites'] ) as $pose ) {
			$this->assertFileExists( WPAI_PLUGIN_DIR . 'assets/images/wapuu/wapuu-' . $pose . '.svg' );
		}

		foreach ( $data['onboarding']['useCases'] as $use_case ) {
			$this->assertArrayHasKey( $use_case['sprite'], $data['onboarding']['sprites'] );
		}

		$this->assertSame( '', Onboarding::get_sprite_url( 'not-a-pose' ) );
	}
}
