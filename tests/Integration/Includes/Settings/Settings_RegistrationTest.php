<?php
/**
 * Integration tests for the Settings_Registration class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Settings
 */

namespace WordPress\AI\Tests\Integration\Includes\Settings;

use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Features\Registry;
use WordPress\AI\Settings\Settings_Registration;

/**
 * Stub feature for settings registration tests.
 */
class Settings_Registration_Test_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'settings-registration-test';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Settings Registration Test',
			'description' => 'A test feature for settings registration.',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Stub feature with a separate developer text model setting.
 */
class Settings_Registration_Text_Model_Test_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'settings-registration-text-model-test';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'              => 'Settings Registration Text Model Test',
			'description'        => 'A test feature with a separate text model setting.',
			'capability'         => 'image_generation',
			'text_model_setting' => true,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Settings_Registration test case.
 *
 * @since 0.9.0
 */
class Settings_RegistrationTest extends WP_UnitTestCase {
	/**
	 * {@inheritDoc}
	 */
	public function tearDown(): void {
		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_feature_settings-registration-test_enabled' );
		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_feature_settings-registration-test_field_developer' );
		delete_option( 'wpai_feature_settings-registration-test_field_developer' );
		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_feature_settings-registration-text-model-test_enabled' );
		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_feature_settings-registration-text-model-test_field_developer' );
		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_feature_settings-registration-text-model-test_field_developer_text' );
		parent::tearDown();
	}

	/**
	 * Test that register_settings() registers developer model settings for each feature.
	 *
	 * @since 0.9.0
	 */
	public function test_register_settings_registers_developer_model_setting(): void {
		global $wp_registered_settings;

		$registry = new Registry();
		$registry->register_feature( new Settings_Registration_Test_Feature() );

		$registration = new Settings_Registration( $registry );
		$registration->register_settings();

		$setting_name = 'wpai_feature_settings-registration-test_field_developer';

		$this->assertArrayHasKey( $setting_name, $wp_registered_settings );
		$this->assertSame( 'object', $wp_registered_settings[ $setting_name ]['type'] );
		$this->assertSame( array(), $wp_registered_settings[ $setting_name ]['default'] );
		$this->assertSame(
			array( 'provider', 'model' ),
			array_keys( $wp_registered_settings[ $setting_name ]['show_in_rest']['schema']['properties'] )
		);
	}

	/**
	 * Test that register_settings() registers a separate developer text model setting
	 * only for features that opt in with `text_model_setting`.
	 *
	 * @since x.x.x
	 */
	public function test_register_settings_registers_text_model_setting_only_when_opted_in(): void {
		global $wp_registered_settings;

		$registry = new Registry();
		$registry->register_feature( new Settings_Registration_Test_Feature() );
		$registry->register_feature( new Settings_Registration_Text_Model_Test_Feature() );

		$registration = new Settings_Registration( $registry );
		$registration->register_settings();

		$text_setting = 'wpai_feature_settings-registration-text-model-test_field_developer_text';

		$this->assertArrayHasKey( 'wpai_feature_settings-registration-text-model-test_field_developer', $wp_registered_settings );
		$this->assertArrayHasKey( $text_setting, $wp_registered_settings );
		$this->assertSame(
			array( 'provider', 'model' ),
			array_keys( $wp_registered_settings[ $text_setting ]['show_in_rest']['schema']['properties'] )
		);
		$this->assertArrayNotHasKey( 'wpai_feature_settings-registration-test_field_developer_text', $wp_registered_settings );
	}

	/**
	 * Tests that register_settings() no longer registers the retired global toggle option.
	 *
	 * @since 1.4.0
	 */
	public function test_register_settings_does_not_register_global_option(): void {
		global $wp_registered_settings;

		$registration = new Settings_Registration( new Registry() );
		$registration->register_settings();

		$this->assertArrayNotHasKey( 'wpai_features_enabled', $wp_registered_settings );
	}

	/**
	 * Test that init() registers the provider discovery REST route hook.
	 *
	 * @since 0.9.0
	 */
	public function test_init_registers_provider_discovery_rest_hook(): void {
		global $wp_filter;

		$registry     = new Registry();
		$registration = new Settings_Registration( $registry );
		$before       = isset( $wp_filter['rest_api_init'] ) ? count( $wp_filter['rest_api_init']->callbacks, COUNT_RECURSIVE ) : 0;

		$registration->init();

		$after = isset( $wp_filter['rest_api_init'] ) ? count( $wp_filter['rest_api_init']->callbacks, COUNT_RECURSIVE ) : 0;

		$this->assertGreaterThan( $before, $after );
	}

	/**
	 * Tests that init() registers the revalidation-timeout dispatch hook.
	 *
	 * @since 1.4.0
	 */
	public function test_init_registers_revalidation_timeout_hook(): void {
		$registration = new Settings_Registration( new Registry() );
		$registration->init();

		$this->assertNotFalse(
			has_filter( 'rest_post_dispatch', array( $registration, 'maybe_extend_revalidation_timeout' ) ),
			'init() should hook maybe_extend_revalidation_timeout onto rest_post_dispatch.'
		);
		$this->assertNotFalse(
			has_filter( 'rest_post_dispatch', array( $registration, 'restore_default_timeout' ) ),
			'init() should hook restore_default_timeout onto rest_post_dispatch.'
		);

		remove_filter( 'rest_post_dispatch', array( $registration, 'maybe_extend_revalidation_timeout' ), 9 );
		remove_filter( 'rest_post_dispatch', array( $registration, 'restore_default_timeout' ), 11 );
	}

	/**
	 * Tests that extend_revalidation_timeout() raises WordPress's default timeout.
	 *
	 * @since 1.4.0
	 */
	public function test_extend_revalidation_timeout_raises_default(): void {
		$registration = new Settings_Registration( new Registry() );

		$this->assertSame( 30.0, $registration->extend_revalidation_timeout( 5 ) );
	}

	/**
	 * Tests that extend_revalidation_timeout() never lowers a longer timeout.
	 *
	 * @since 1.4.0
	 */
	public function test_extend_revalidation_timeout_never_lowers(): void {
		$registration = new Settings_Registration( new Registry() );

		$this->assertSame( 60.0, $registration->extend_revalidation_timeout( 60 ) );
	}

	/**
	 * Tests that maybe_extend_revalidation_timeout() adds the timeout filter on a
	 * settings write and returns the response unchanged.
	 *
	 * @since 1.4.0
	 */
	public function test_maybe_extend_adds_filter_on_settings_write(): void {
		$registration = new Settings_Registration( new Registry() );
		$request      = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$response     = new WP_REST_Response( array() );

		$result = $registration->maybe_extend_revalidation_timeout( $response, null, $request );

		$this->assertSame( $response, $result, 'The response should pass through unchanged.' );
		$this->assertNotFalse(
			has_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) ),
			'The http_request_timeout filter should be registered for a settings write.'
		);

		remove_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) );
	}

	/**
	 * Tests that maybe_extend_revalidation_timeout() adds the timeout filter when
	 * the settings route is requested with different casing, since the REST
	 * server matches routes case-insensitively.
	 *
	 * @since 1.6.0
	 */
	public function test_maybe_extend_adds_filter_on_mixed_case_settings_route(): void {
		$registration = new Settings_Registration( new Registry() );
		$request      = new WP_REST_Request( 'POST', '/wp/v2/Settings' );

		$registration->maybe_extend_revalidation_timeout( null, null, $request );

		$this->assertNotFalse(
			has_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) ),
			'The http_request_timeout filter should be registered for a mixed-case settings route.'
		);

		remove_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) );
	}

	/**
	 * Tests that maybe_extend_revalidation_timeout() ignores routes that only
	 * start with the settings route.
	 *
	 * @since 1.6.0
	 */
	public function test_maybe_extend_ignores_routes_with_settings_prefix(): void {
		$registration = new Settings_Registration( new Registry() );
		$request      = new WP_REST_Request( 'POST', '/wp/v2/settings-extra' );

		$registration->maybe_extend_revalidation_timeout( null, null, $request );

		$this->assertFalse(
			has_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) ),
			'The timeout filter should not be added for a route that only starts with the settings route.'
		);
	}

	/**
	 * Tests that maybe_extend_revalidation_timeout() ignores non-settings routes.
	 *
	 * @since 1.4.0
	 */
	public function test_maybe_extend_ignores_other_routes(): void {
		$registration = new Settings_Registration( new Registry() );
		$request      = new WP_REST_Request( 'POST', '/wp/v2/posts' );

		$registration->maybe_extend_revalidation_timeout( null, null, $request );

		$this->assertFalse(
			has_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) ),
			'The timeout filter should not be added for a non-settings route.'
		);
	}

	/**
	 * Tests that maybe_extend_revalidation_timeout() ignores read (GET) requests.
	 *
	 * @since 1.4.0
	 */
	public function test_maybe_extend_ignores_get_requests(): void {
		$registration = new Settings_Registration( new Registry() );
		$request      = new WP_REST_Request( 'GET', '/wp/v2/settings' );

		$registration->maybe_extend_revalidation_timeout( null, null, $request );

		$this->assertFalse(
			has_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) ),
			'The timeout filter should not be added for a read request.'
		);
	}

	/**
	 * Tests that restore_default_timeout() removes the extended timeout filter so
	 * it does not leak into later requests.
	 *
	 * @since 1.4.0
	 */
	public function test_restore_default_timeout_removes_filter(): void {
		$registration = new Settings_Registration( new Registry() );
		$request      = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$response     = new WP_REST_Response( array() );

		// Simulate the dispatch: extend the timeout, then restore it.
		$registration->maybe_extend_revalidation_timeout( $response, null, $request );
		$this->assertNotFalse(
			has_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) ),
			'Sanity check: the timeout filter should be registered before restore.'
		);

		$result = $registration->restore_default_timeout( $response );

		$this->assertSame( $response, $result, 'The response should pass through unchanged.' );
		$this->assertFalse(
			has_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) ),
			'restore_default_timeout() should remove the extended timeout filter.'
		);
	}
}
