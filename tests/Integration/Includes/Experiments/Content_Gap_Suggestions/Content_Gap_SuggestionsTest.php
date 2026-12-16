<?php
/**
 * Integration tests for the Content_Gap_Suggestions experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Content_Gap_Suggestions
 */

namespace WordPress\AI\Tests\Integration\Experiments\Content_Gap_Suggestions;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Content_Gap_Suggestions\Content_Gap_Suggestions;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Features\Loader;
use WordPress\AI\Features\Registry;

/**
 * Content_Gap_Suggestions experiment test case.
 *
 * @since 1.6.0
 */
class Content_Gap_SuggestionsTest extends WP_UnitTestCase {

	/**
	 * Set up test case.
	 *
	 * @since 1.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'wp_ai_client_provider_credentials', array( 'openai' => 'test-api-key' ) );
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );

		update_option( 'wpai_features_enabled', true );
		update_option( 'wpai_feature_content-gap-suggestions_enabled', true );

		$registry = new Registry();
		$loader   = new Loader( $registry );
		$loader->init();

		$experiment = $registry->get_feature( 'content-gap-suggestions' );
		$this->assertInstanceOf(
			Content_Gap_Suggestions::class,
			$experiment,
			'Content gap suggestions experiment should be registered in the registry.'
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		delete_option( 'wpai_features_enabled' );
		delete_option( 'wpai_feature_content-gap-suggestions_enabled' );
		delete_option( 'wp_ai_client_provider_credentials' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		parent::tearDown();
	}

	/**
	 * Tests that the experiment reports correct metadata, and can be disabled via the filter.
	 *
	 * @since 1.6.0
	 */
	public function test_experiment_registration(): void {
		$experiment = new Content_Gap_Suggestions();

		$this->assertEquals( 'content-gap-suggestions', $experiment->get_id(), 'Experiment ID.' );
		$this->assertEquals( 'Content Gap Suggestions', $experiment->get_label(), 'Experiment label.' );
		$this->assertEquals( Experiment_Category::ADMIN, $experiment->get_category(), 'Experiment category.' );
		$this->assertTrue( $experiment->is_enabled(), 'Experiment is enabled.' );

		add_filter( 'wpai_feature_content-gap-suggestions_enabled', '__return_false' );

		$this->assertFalse( ( new Content_Gap_Suggestions() )->is_enabled(), 'The experiment can be disabled via the filter.' );

		remove_all_filters( 'wpai_feature_content-gap-suggestions_enabled' );
	}

	/**
	 * Tests that the ability is registered under the expected name.
	 *
	 * @since 1.6.0
	 */
	public function test_registers_ability(): void {
		// The shared abilities registry persists across tests and other tests may
		// already have registered other abilities, so fire only this experiment's
		// registration, and only if it isn't registered yet.
		if ( ! wp_has_ability( 'ai/content-gap-suggestions' ) ) {
			remove_all_actions( 'wp_abilities_api_init' );
			add_action( 'wp_abilities_api_init', array( new Content_Gap_Suggestions(), 'register_abilities' ) );
			do_action( 'wp_abilities_api_init' );
		}

		$ability = wp_get_ability( 'ai/content-gap-suggestions' );
		$this->assertNotNull( $ability );
	}

	/**
	 * Tests that enqueue_assets() skips users without manage_options and non-dashboard admin screens, and
	 * enqueues and localizes data on the dashboard.
	 *
	 * @since 1.6.0
	 */
	public function test_enqueue_assets(): void {
		$experiment = new Content_Gap_Suggestions();

		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		$experiment->enqueue_assets( 'index.php' );

		$this->assertFalse( wp_script_is( 'ai_content_gap_suggestions', 'enqueued' ), 'Users without manage_options are skipped.' );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$experiment->enqueue_assets( 'post.php' );

		$this->assertFalse( wp_script_is( 'ai_content_gap_suggestions', 'enqueued' ), 'Non-dashboard screens are skipped.' );

		set_current_screen( 'dashboard' );

		$experiment->enqueue_assets( 'index.php' );

		$this->assertTrue( wp_script_is( 'ai_content_gap_suggestions', 'enqueued' ), 'The dashboard enqueues the script.' );

		$localized = (string) wp_scripts()->get_data( 'ai_content_gap_suggestions', 'data' );

		$this->assertStringContainsString( '"enabled":"1"', $localized, 'The enabled flag is localized.' );
		$this->assertStringContainsString(
			'"widgetRoot":"ai-content-gap-suggestions-root"',
			$localized,
			'The widget root is localized.'
		);
		$this->assertStringContainsString( '"postEditBaseUrl"', $localized, 'The post edit base URL is localized.' );
		$this->assertStringContainsString( admin_url( 'post.php' ), $localized, 'The post edit base URL points at post.php.' );
	}
}
