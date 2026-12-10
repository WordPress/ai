<?php
/**
 * Integration tests for the Slug_Generation experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments
 */

namespace WordPress\AI\Tests\Integration\Experiments\Slug_Generation;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Experiments\Slug_Generation\Slug_Generation;
use WordPress\AI\Features\Loader;
use WordPress\AI\Features\Registry;

/**
 * Slug_Generation test case.
 */
class Slug_GenerationTest extends WP_UnitTestCase {
	/**
	 * Set up test case.
	 */
	public function setUp(): void {
		parent::setUp();

		// Set up mock AI credentials so has_ai_credentials() returns true.
		update_option( 'wp_ai_client_provider_credentials', array( 'openai' => 'test-api-key' ) );

		// Mock has_valid_ai_credentials to return true for tests.
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );

		// Enable the experiment.
		update_option( 'wpai_feature_slug-generation_enabled', true );

		$registry = new Registry();
		$loader   = new Loader( $registry );
		$loader->init();

		$experiment = $registry->get_feature( 'slug-generation' );
		$this->assertInstanceOf( Slug_Generation::class, $experiment, 'Slug generation experiment should be registered in the registry.' );
	}

	/**
	 * Tear down test case.
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		set_current_screen( 'front' );
		unset( $GLOBALS['current_screen'] );
		wp_dequeue_style( 'ai_slug_generation' );
		wp_deregister_style( 'ai_slug_generation' );
		wp_dequeue_script( 'ai_slug_generation' );
		wp_deregister_script( 'ai_slug_generation' );
		delete_option( 'wpai_feature_slug-generation_enabled' );
		delete_option( 'wp_ai_client_provider_credentials' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		parent::tearDown();
	}

	/**
	 * Test that the experiment is registered correctly, register() adds the expected hooks, and the
	 * experiment is not enabled when individually disabled.
	 */
	public function test_experiment_registration() {
		$experiment = new Slug_Generation();

		$this->assertEquals( 'slug-generation', $experiment->get_id(), 'Experiment ID.' );
		$this->assertEquals( 'Slug Generation', $experiment->get_label(), 'Experiment label.' );
		$this->assertEquals( Experiment_Category::EDITOR, $experiment->get_category(), 'Experiment category.' );
		$this->assertTrue( $experiment->is_enabled(), 'Experiment is enabled.' );

		$experiment->register();
		$experiment->register_ui();
		$this->assertIsInt( has_action( 'wp_abilities_api_init', array( $experiment, 'register_abilities' ) ), 'Should register abilities hook' );
		$this->assertIsInt( has_action( 'admin_enqueue_scripts', array( $experiment, 'enqueue_assets' ) ), 'Should register assets hook' );

		update_option( 'wpai_feature_slug-generation_enabled', false );

		$this->assertFalse( ( new Slug_Generation() )->is_enabled(), 'Should not be enabled when feature toggle is off' );
	}

	/**
	 * Test that enqueue_assets() returns early off the post editor, for attachments, for post types that do
	 * not support title, and when the current screen is null.
	 *
	 * @dataProvider data_screens_without_assets
	 *
	 * @param string      $hook_suffix The admin page hook suffix.
	 * @param string|null $screen      The current screen, or null for none.
	 */
	public function test_enqueue_assets_returns_early( string $hook_suffix, ?string $screen ) {
		register_post_type(
			'no_title_cpt',
			array(
				'supports' => array( 'editor' ),
			)
		);

		if ( null === $screen ) {
			unset( $GLOBALS['current_screen'] );
		} else {
			set_current_screen( $screen );
		}

		$experiment = new Slug_Generation();
		$experiment->enqueue_assets( $hook_suffix );

		$this->assertFalse( wp_script_is( 'ai_slug_generation', 'enqueued' ), 'Should not enqueue script' );
		$this->assertFalse( wp_style_is( 'ai_slug_generation', 'enqueued' ), 'Should not enqueue style' );

		unregister_post_type( 'no_title_cpt' );
	}

	/**
	 * Data provider of screens where the assets must not load.
	 *
	 * @return array<string, array{string, string|null}> Hook suffix and current screen.
	 */
	public function data_screens_without_assets(): array {
		return array(
			'non-post screen'         => array( 'options-general.php', 'post' ),
			'attachment post type'    => array( 'post.php', 'attachment' ),
			'post type without title' => array( 'post.php', 'no_title_cpt' ),
			'no current screen'       => array( 'post.php', null ),
		);
	}

	/**
	 * Tests that enqueue_assets() enqueues scripts, enqueues stylesheet and localizes settings.
	 */
	public function test_enqueue_assets_enqueues_and_localizes() {
		set_current_screen( 'post' );

		$experiment = new Slug_Generation();
		$experiment->enqueue_assets( 'post.php' );

		$this->assertTrue( wp_script_is( 'ai_slug_generation', 'enqueued' ), 'Script should be enqueued' );
		$this->assertTrue( wp_style_is( 'ai_slug_generation', 'enqueued' ), 'Style should be enqueued' );

		$localized_data = wp_scripts()->get_data( 'ai_slug_generation', 'data' );
		$this->assertStringContainsString( '"enabled":"1"', $localized_data );
		$this->assertStringContainsString( '"minContentLength":"250"', $localized_data );
		$this->assertStringContainsString( '"numberOfSuggestions":"3"', $localized_data );
	}

	/**
	 * Test that enqueue_assets() validates and clamps values returned by wpai_slug_generation_number_of_suggestions filter.
	 */
	public function test_enqueue_assets_clamps_filtered_number_of_suggestions() {
		set_current_screen( 'post' );

		add_filter(
			'wpai_slug_generation_number_of_suggestions',
			static function () {
				return 999;
			}
		);

		$experiment = new Slug_Generation();
		$experiment->enqueue_assets( 'post.php' );

		$localized_data = wp_scripts()->get_data( 'ai_slug_generation', 'data' );
		$this->assertStringContainsString( '"numberOfSuggestions":"10"', $localized_data );

		remove_all_filters( 'wpai_slug_generation_number_of_suggestions' );
	}
}
