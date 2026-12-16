<?php
/**
 * Integration tests for the Content_Translation experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments
 */

namespace WordPress\AI\Tests\Integration\Experiments\Content_Translation;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Content_Translation\Content_Translation;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Features\Loader;
use WordPress\AI\Features\Registry;

/**
 * Content_Translation experiment test case.
 *
 * @since 1.3.0
 */
class Content_TranslationTest extends WP_UnitTestCase {

	/**
	 * Set up test case.
	 *
	 * @since 1.3.0
	 */
	public function setUp(): void {
		parent::setUp();

		// Set up mock AI credentials so has_ai_credentials() returns true.
		update_option(
			'wp_ai_client_provider_credentials',
			array( 'openai' => 'test-api-key' )
		);

		// Mock has_valid_ai_credentials to return true for tests.
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );

		// Enable the experiment.
		update_option( 'wpai_feature_content-translation_enabled', true );

		$registry = new Registry();
		$loader   = new Loader( $registry );
		$loader->init();

		$experiment = $registry->get_feature( 'content-translation' );
		$this->assertInstanceOf(
			Content_Translation::class,
			$experiment,
			'Content Translation experiment should be registered in the registry.'
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.3.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		delete_option( 'wpai_feature_content-translation_enabled' );
		delete_option( 'wp_ai_client_provider_credentials' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		parent::tearDown();
	}

	/**
	 * Test that the experiment is registered correctly with its metadata, register() hooks all required
	 * actions, and the experiment can be disabled via filter.
	 *
	 * @since 1.3.0
	 */
	public function test_experiment_registration(): void {
		$experiment = new Content_Translation();

		$this->assertEquals( 'content-translation', $experiment->get_id(), 'Experiment ID.' );
		$this->assertEquals( 'Content Translation', $experiment->get_label(), 'Experiment label.' );
		$this->assertNotEmpty( $experiment->get_description(), 'Description should not be empty' );
		$this->assertEquals(
			Experiment_Category::EDITOR,
			$experiment->get_category(),
			'Experiment category.'
		);
		$this->assertTrue( $experiment->is_enabled(), 'Experiment is enabled.' );

		$experiment->register();
		$experiment->register_ui();

		$this->assertNotFalse(
			has_action(
				'wp_abilities_api_init',
				array( $experiment, 'register_abilities' )
			),
			'register_abilities should be hooked to wp_abilities_api_init'
		);
		$this->assertNotFalse(
			has_action(
				'admin_enqueue_scripts',
				array( $experiment, 'enqueue_assets' )
			),
			'enqueue_assets should be hooked to admin_enqueue_scripts'
		);
		$this->assertNotFalse(
			has_action(
				'enqueue_block_assets',
				array( $experiment, 'enqueue_block_assets' )
			),
			'enqueue_block_assets should be hooked to enqueue_block_assets'
		);

		add_filter( 'wpai_feature_content-translation_enabled', '__return_false' );

		$this->assertFalse( ( new Content_Translation() )->is_enabled(), 'The experiment can be disabled via filter.' );

		remove_filter( 'wpai_feature_content-translation_enabled', '__return_false' );
	}

	/**
	 * Tests that register_abilities() registers the ai/content-translation ability.
	 *
	 * @since 1.3.0
	 */
	public function test_register_abilities_registers_content_translation_ability(): void {
		// The abilities registry persists across tests, so start from a clean
		// slate to guarantee a single registration with no duplicate notice.
		if ( wp_has_ability( 'ai/content-translation' ) ) {
			wp_unregister_ability( 'ai/content-translation' );
		}

		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			( new Content_Translation() )->register_abilities();
		} finally {
			array_pop( $wp_current_filter );
		}

		$ability = wp_get_ability( 'ai/content-translation' );
		$this->assertNotNull(
			$ability,
			'ai/content-translation ability should be registered'
		);
	}


	/**
	 * Test that enqueue_assets() does not enqueue the assets on the wrong admin page, and on post.php
	 * localizes the minimum content length, which the wpai_min_content_length filter controls.
	 *
	 * @since 1.3.0
	 */
	public function test_enqueue_assets(): void {
		$experiment = new Content_Translation();
		$experiment->register();
		$experiment->enqueue_assets( 'edit.php' );

		$this->assertFalse(
			wp_script_is( 'ai_content_translation', 'enqueued' ),
			'Script should not be enqueued on edit.php'
		);

		$experiment->enqueue_assets( 'post.php' );

		$this->assertTrue(
			wp_script_is( 'ai_content_translation', 'enqueued' ),
			'Script should be enqueued on post.php'
		);
		$this->assertStringContainsString(
			'"minContentLength":"1"',
			(string) wp_scripts()->get_data( 'ai_content_translation', 'data' ),
			'Data should contain the default minimum content length'
		);

		wp_dequeue_script( 'ai_content_translation' );
		wp_deregister_script( 'ai_content_translation' );

		$filter = static function () {
			return 250;
		};

		add_filter( 'wpai_min_content_length', $filter );
		$experiment->enqueue_assets( 'post.php' );
		remove_filter( 'wpai_min_content_length', $filter );

		$this->assertStringContainsString(
			'"minContentLength":"250"',
			(string) wp_scripts()->get_data( 'ai_content_translation', 'data' ),
			'Data should contain the filtered minimum content length'
		);
	}
}
