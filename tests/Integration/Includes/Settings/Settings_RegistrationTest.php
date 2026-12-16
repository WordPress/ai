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
		parent::tearDown();
	}

	/**
	 * Test that register_settings() registers developer model settings for each
	 * feature and no longer registers the retired global toggle option.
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
		$this->assertArrayNotHasKey( 'wpai_features_enabled', $wp_registered_settings, 'Retired global toggle must not be registered.' );
	}

	/**
	 * Test that init() registers the provider discovery REST route hook and the
	 * revalidation-timeout dispatch hooks.
	 *
	 * @since 0.9.0
	 */
	public function test_init_registers_hooks(): void {
		global $wp_filter;

		$registration = new Settings_Registration( new Registry() );
		$before       = isset( $wp_filter['rest_api_init'] ) ? count( $wp_filter['rest_api_init']->callbacks, COUNT_RECURSIVE ) : 0;

		$registration->init();

		$after = isset( $wp_filter['rest_api_init'] ) ? count( $wp_filter['rest_api_init']->callbacks, COUNT_RECURSIVE ) : 0;

		$this->assertGreaterThan( $before, $after, 'init() should hook provider discovery onto rest_api_init.' );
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
	 * Tests that extend_revalidation_timeout() raises WordPress's default timeout
	 * but never lowers a longer one, and that restore_default_timeout() removes
	 * the extended timeout filter so it does not leak into later requests.
	 *
	 * @since 1.4.0
	 */
	public function test_extend_and_restore_revalidation_timeout(): void {
		$registration = new Settings_Registration( new Registry() );

		$this->assertSame( 30.0, $registration->extend_revalidation_timeout( 5 ), 'Default timeout should be raised.' );
		$this->assertSame( 60.0, $registration->extend_revalidation_timeout( 60 ), 'A longer timeout should never be lowered.' );

		$request  = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$response = new WP_REST_Response( array() );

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

	/**
	 * Tests that maybe_extend_revalidation_timeout() adds the timeout filter only
	 * on settings writes (matching the route case-insensitively, as the REST
	 * server does) and always returns the response unchanged.
	 *
	 * @dataProvider data_settings_requests
	 *
	 * @since 1.4.0
	 *
	 * @param string $method       HTTP method.
	 * @param string $route        Request route.
	 * @param bool   $expect_added Whether the timeout filter should be added.
	 */
	public function test_maybe_extend_revalidation_timeout( string $method, string $route, bool $expect_added ): void {
		$registration = new Settings_Registration( new Registry() );
		$response     = new WP_REST_Response( array() );

		$result = $registration->maybe_extend_revalidation_timeout( $response, null, new WP_REST_Request( $method, $route ) );

		$this->assertSame( $response, $result, 'The response should pass through unchanged.' );
		$this->assertSame(
			$expect_added,
			is_int( has_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) ) ),
			"Unexpected timeout filter state for {$method} {$route}."
		);

		remove_filter( 'http_request_timeout', array( $registration, 'extend_revalidation_timeout' ) );
	}

	/**
	 * Data provider for test_maybe_extend_revalidation_timeout.
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public function data_settings_requests(): array {
		return array(
			'settings write'             => array( 'POST', '/wp/v2/settings', true ),
			'mixed-case settings write'  => array( 'POST', '/wp/v2/Settings', true ),
			'route with settings prefix' => array( 'POST', '/wp/v2/settings-extra', false ),
			'settings read'              => array( 'GET', '/wp/v2/settings', false ),
			'non-settings route'         => array( 'POST', '/wp/v2/posts', false ),
		);
	}
}
