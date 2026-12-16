<?php
/**
 * Integration tests for the Title_Generation class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments
 */

namespace WordPress\AI\Tests\Integration\Experiments\Title_Generation;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Experiments\Title_Generation\Title_Generation;
use WordPress\AI\Features\Loader;
use WordPress\AI\Features\Registry;

/**
 * Title_Generation test case.
 *
 * @since 0.1.0
 */
class Title_GenerationTest extends WP_UnitTestCase {
	/**
	 * Set up test case.
	 *
	 * @since 0.1.0
	 */
	public function setUp(): void {
		parent::setUp();

		// Set up mock AI credentials so has_ai_credentials() returns true.
		update_option( 'wp_ai_client_provider_credentials', array( 'openai' => 'test-api-key' ) );

		// Mock has_valid_ai_credentials to return true for tests.
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );

		// Enable the experiment.
		update_option( 'wpai_feature_title-generation_enabled', true );

		$registry = new Registry();
		$loader   = new Loader( $registry );
		$loader->init();

		$experiment = $registry->get_feature( 'title-generation' );
		$this->assertInstanceOf( Title_Generation::class, $experiment, 'Title generation experiment should be registered in the registry.' );
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.1.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		delete_option( 'wpai_feature_title-generation_enabled' );
		delete_option( 'wp_ai_client_provider_credentials' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		parent::tearDown();
	}

	/**
	 * Test that the experiment is registered correctly, register() adds the expected hooks, and the
	 * experiment is not enabled when individually disabled.
	 *
	 * @since 0.1.0
	 * @since 0.7.0 Covers hooks and the feature toggle.
	 */
	public function test_experiment_registration() {
		$experiment = new Title_Generation();

		$this->assertEquals( 'title-generation', $experiment->get_id(), 'Experiment ID.' );
		$this->assertEquals( 'Title Generation', $experiment->get_label(), 'Experiment label.' );
		$this->assertEquals( Experiment_Category::EDITOR, $experiment->get_category(), 'Experiment category.' );
		$this->assertTrue( $experiment->is_enabled(), 'Experiment is enabled.' );

		$experiment->register();
		$experiment->register_ui();
		$this->assertIsInt( has_action( 'wp_abilities_api_init', array( $experiment, 'register_abilities' ) ), 'Should register abilities hook' );
		$this->assertIsInt( has_action( 'admin_enqueue_scripts', array( $experiment, 'enqueue_assets' ) ), 'Should register assets hook' );

		update_option( 'wpai_feature_title-generation_enabled', false );

		$this->assertFalse( ( new Title_Generation() )->is_enabled(), 'Should not be enabled when feature toggle is off' );
	}

	/**
	 * Tests that enqueue_assets() returns early for non-post screens, and on post.php localizes the minimum
	 * content length, which the wpai_min_content_length filter controls.
	 *
	 * @since 0.7.0
	 * @since 1.1.0 Covers the minimum content length.
	 */
	public function test_enqueue_assets() {
		$experiment = new Title_Generation();

		// Should not enqueue for a non-post screen.
		$experiment->enqueue_assets( 'options-general.php' );

		$this->assertFalse( wp_script_is( 'ai_title_generation', 'enqueued' ), 'Should not enqueue on options page' );

		set_current_screen( 'post' );

		$experiment->enqueue_assets( 'post.php' );

		$this->assertTrue( wp_script_is( 'ai_title_generation', 'enqueued' ), 'Should enqueue on post.php' );
		$this->assertStringContainsString(
			'"minContentLength":"250"',
			(string) wp_scripts()->get_data( 'ai_title_generation', 'data' ),
			'The default minimum content length is localized.'
		);

		wp_dequeue_script( 'ai_title_generation' );
		wp_deregister_script( 'ai_title_generation' );

		$filter = static function () {
			return 400;
		};

		add_filter( 'wpai_min_content_length', $filter );
		$experiment->enqueue_assets( 'post.php' );
		remove_filter( 'wpai_min_content_length', $filter );

		$this->assertStringContainsString(
			'"minContentLength":"400"',
			(string) wp_scripts()->get_data( 'ai_title_generation', 'data' ),
			'The filtered minimum content length is localized.'
		);
	}
}
