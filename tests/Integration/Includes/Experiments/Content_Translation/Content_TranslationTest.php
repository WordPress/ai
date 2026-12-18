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
		delete_option( Content_Translation::get_field_option_name( 'custom_languages' ) );
		remove_all_filters( 'wpai_content_translation_languages' );
		delete_option( 'wp_ai_client_provider_credentials' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		parent::tearDown();
	}

	/**
	 * Test that the experiment is registered correctly.
	 *
	 * @since 1.3.0
	 */
	public function test_experiment_registration(): void {
		$experiment = new Content_Translation();

		$this->assertEquals( 'content-translation', $experiment->get_id() );
		$this->assertEquals( 'Content Translation', $experiment->get_label() );
		$this->assertEquals(
			Experiment_Category::EDITOR,
			$experiment->get_category()
		);
		$this->assertTrue( $experiment->is_enabled() );
	}

	/**
	 * Test that the experiment can be disabled via filter.
	 *
	 * @since 1.3.0
	 */
	public function test_experiment_can_be_disabled(): void {
		add_filter( 'wpai_feature_content-translation_enabled', '__return_false' );

		$experiment = new Content_Translation();
		$this->assertFalse( $experiment->is_enabled() );

		remove_filter( 'wpai_feature_content-translation_enabled', '__return_false' );
	}

	/**
	 * Test that the experiment metadata is correct.
	 *
	 * @since 1.3.0
	 */
	public function test_experiment_metadata(): void {
		$experiment = new Content_Translation();

		$this->assertEquals( 'content-translation', $experiment->get_id() );
		$this->assertNotEmpty(
			$experiment->get_label(),
			'Label should not be empty'
		);
		$this->assertNotEmpty(
			$experiment->get_description(),
			'Description should not be empty'
		);
	}

	/**
	 * Test that register() hooks all required actions.
	 *
	 * @since 1.3.0
	 */
	public function test_register_hooks_actions(): void {
		$experiment = new Content_Translation();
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
	 * Test that enqueue_assets() does not enqueue the assets on the wrong admin page.
	 *
	 * @since 1.3.0
	 */
	public function test_enqueue_assets_does_not_enqueue_on_wrong_admin_page(): void {
		$experiment = new Content_Translation();
		$experiment->register();
		$experiment->enqueue_assets( 'edit.php' );

		$this->assertFalse(
			wp_script_is( 'ai_content_translation', 'enqueued' ),
			'Script should not be enqueued on edit.php'
		);
	}

	/**
	 * Test that enqueue_assets() localizes the default minimum content length.
	 *
	 * @since 1.3.0
	 */
	public function test_enqueue_assets_localizes_default_min_content_length(): void {
		$experiment = new Content_Translation();
		$experiment->enqueue_assets( 'post.php' );

		$this->assertTrue(
			wp_script_is( 'ai_content_translation', 'enqueued' )
		);
		$this->assertStringContainsString(
			'"minContentLength":"1"',
			(string) wp_scripts()->get_data( 'ai_content_translation', 'data' ),
			'Data should contain the default minimum content length'
		);
	}

	/**
	 * Test that enqueue_assets() localizes the filtered minimum content length.
	 *
	 * @since 1.3.0
	 */
	public function test_enqueue_assets_localizes_filtered_min_content_length(): void {
		$filter = static function () {
			return 250;
		};

		add_filter( 'wpai_min_content_length', $filter );

		$experiment = new Content_Translation();
		$experiment->enqueue_assets( 'post.php' );

		remove_filter( 'wpai_min_content_length', $filter );

		$this->assertStringContainsString(
			'"minContentLength":"250"',
			(string) wp_scripts()->get_data( 'ai_content_translation', 'data' ),
			'Data should contain the filtered minimum content length'
		);
	}
	/**
	 * Test that the custom languages settings field lists the locked default codes.
	 *
	 * @since x.x.x
	 */
	public function test_custom_languages_settings_field(): void {
		add_filter(
			'wpai_content_translation_languages',
			static function ( array $languages ): array {
				$languages['eo'] = 'Esperanto';

				return $languages;
			}
		);

		update_option(
			Content_Translation::get_field_option_name( 'custom_languages' ),
			array(
				array(
					'code' => 'mr',
					'name' => 'Marathi',
				),
			)
		);

		$fields = ( new Content_Translation() )->get_settings_fields_metadata();

		$this->assertCount( 1, $fields );
		$this->assertSame( Content_Translation::get_field_option_name( 'custom_languages' ), $fields[0]['id'] );
		$this->assertSame( 'custom-languages', $fields[0]['edit'] );
		$this->assertSame( 50, $fields[0]['props']['maxLanguages'] );
		$default_codes = array_column( $fields[0]['props']['defaultLanguages'], 'code' );
		$this->assertContains( 'fr-fr', $default_codes );
		$this->assertContains( 'eo', $default_codes, 'Filter-added languages should be locked' );
		$this->assertNotContains( 'mr', $default_codes, 'Custom languages should not be locked' );
	}

	/**
	 * Test that the custom languages setting is registered and exposed to REST.
	 *
	 * @since x.x.x
	 */
	public function test_custom_languages_setting_is_registered(): void {
		$experiment = new Content_Translation();
		$experiment->register_settings();

		$settings = get_registered_settings();
		$option   = Content_Translation::get_field_option_name( 'custom_languages' );

		$this->assertArrayHasKey( $option, $settings );
		$this->assertSame( 'array', $settings[ $option ]['type'] );
		$this->assertSame( array(), $settings[ $option ]['default'] );
		$this->assertNotEmpty( $settings[ $option ]['show_in_rest'] );
		$this->assertContains( $option, $experiment->get_preloaded_options() );
	}

	/**
	 * Test that sanitize_custom_languages() normalizes and de-duplicates entries.
	 *
	 * @since x.x.x
	 */
	public function test_sanitize_custom_languages(): void {
		$experiment = new Content_Translation();

		$this->assertSame(
			array(
				array(
					'code' => 'mr',
					'name' => 'Marathi',
				),
				array(
					'code' => 'sw-ke',
					'name' => 'Swahili (Kenya)',
				),
			),
			$experiment->sanitize_custom_languages(
				array(
					array(
						'code' => 'MR',
						'name' => ' Marathi ',
					),
					array(
						'code' => 'sw-KE',
						'name' => 'Swahili <b>(Kenya)</b>',
					),
					'not-an-array',
					array( 'code' => 'xx' ),
					array(
						'code' => '!!',
						'name' => 'Empty code',
					),
					array(
						'code' => 'yy',
						'name' => '   ',
					),
				)
			)
		);
		$this->assertSame( array(), $experiment->sanitize_custom_languages( 'not-an-array' ) );
	}

	/**
	 * Test that sanitize_custom_languages() caps the number of entries.
	 *
	 * @since x.x.x
	 */
	public function test_sanitize_custom_languages_caps_entries(): void {
		$experiment = new Content_Translation();
		$languages  = array();

		for ( $i = 0; $i < 60; $i++ ) {
			$languages[] = array(
				'code' => "lang-{$i}",
				'name' => "Language {$i}",
			);
		}

		$this->assertCount( 50, $experiment->sanitize_custom_languages( $languages ) );
	}
}
