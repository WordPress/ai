<?php
/**
 * Integration tests for the Settings_IO_Controller class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\REST
 */

namespace WordPress\AI\Tests\Integration\Includes\REST;

use WP_REST_Request;
use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Access_Control\Feature_Access;
use WordPress\AI\Features\Registry;
use WordPress\AI\REST\Settings_IO_Controller;
use WordPress\AI\Settings\Settings_Registration;

/**
 * Stub feature for IO controller tests.
 */
class IO_Test_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'io-test-feature';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'          => 'IO Test Feature',
			'description'    => 'A feature for IO controller testing.',
			'access_control' => true,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Settings_IO_Controller test case.
 *
 * @since 1.3.0
 */
class Settings_IO_ControllerTest extends WP_UnitTestCase {

	/**
	 * Controller under test.
	 *
	 * @var \WordPress\AI\REST\Settings_IO_Controller
	 */
	private Settings_IO_Controller $controller;

	/**
	 * {@inheritDoc}
	 */
	public function setUp(): void {
		parent::setUp();

		$this->controller = new Settings_IO_Controller();

		// Register our test feature settings so the controller can discover them.
		$registry = new Registry();
		$registry->register_feature( new IO_Test_Feature() );
		$registration = new Settings_Registration( $registry );
		$registration->register_settings();
	}

	/**
	 * {@inheritDoc}
	 */
	public function tearDown(): void {
		delete_option( 'wpai_features_enabled' );
		delete_option( 'wpai_feature_io-test-feature_enabled' );
		delete_option( 'wpai_feature_io-test-feature_field_developer' );
		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_feature_io-test-feature_enabled' );
		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_feature_io-test-feature_field_developer' );
		unregister_setting( Settings_Registration::ACCESS_CONTROL_OPTION_GROUP, Feature_Access::enabled_option( 'io-test-feature' ) );
		unregister_setting( Settings_Registration::ACCESS_CONTROL_OPTION_GROUP, Feature_Access::roles_option( 'io-test-feature' ) );
		unregister_setting( Settings_Registration::ACCESS_CONTROL_OPTION_GROUP, Feature_Access::users_option( 'io-test-feature' ) );
		parent::tearDown();
	}

	/**
	 * Fires rest_api_init after initializing the controller so its routes exist.
	 */
	private function init_routes(): void {
		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );
	}

	/**
	 * Builds a direct (non-dispatched) import request.
	 *
	 * @param array<string, mixed> $settings  Settings section.
	 * @param array<string, mixed> $providers Providers section.
	 * @return \WP_REST_Request The request.
	 */
	private function make_import_request( array $settings, array $providers ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', 1 );
		$request->set_param( 'settings', $settings );
		$request->set_param( 'providers', $providers );
		return $request;
	}

	/**
	 * Tests route registration and the manage_options permission gate on both endpoints.
	 *
	 * @since 1.3.0
	 */
	public function test_routes_are_registered_and_require_manage_options(): void {
		$this->init_routes();

		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/ai/v1/settings/export', $routes, 'Export route should be registered.' );
		$this->assertArrayHasKey( '/ai/v1/settings/import', $routes, 'Import route should be registered.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $this->controller->check_permission(), 'Administrators should pass the permission check.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $this->controller->check_permission(), 'Subscribers should fail the permission check.' );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/ai/v1/settings/export' ) );
		$this->assertSame( 403, $response->get_status(), 'Subscribers should get 403 from export.' );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'version'   => 1,
					'settings'  => array(),
					'providers' => array(),
				)
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 403, $response->get_status(), 'Subscribers should get 403 from import.' );
	}

	/**
	 * Tests the export payload: structure, feature toggle in settings, developer
	 * config in providers, and exclusion of the legacy global toggle and of
	 * site-specific access control policies.
	 *
	 * @since 1.3.0
	 */
	public function test_export_payload_structure_and_sections(): void {
		update_option( 'wpai_feature_io-test-feature_enabled', true );
		update_option( 'wpai_features_enabled', true );
		update_option(
			'wpai_feature_io-test-feature_field_developer',
			array(
				'provider' => 'openai',
				'model'    => 'gpt-4.1-mini',
			)
		);
		update_option( Feature_Access::enabled_option( 'io-test-feature' ), true );
		update_option( Feature_Access::roles_option( 'io-test-feature' ), array( 'editor' ) );
		update_option( Feature_Access::users_option( 'io-test-feature' ), array( 1 ) );

		$this->init_routes();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/ai/v1/settings/export' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertIsArray( $data );
		foreach ( array( 'version', 'exported_at', 'plugin_version', 'providers', 'settings' ) as $key ) {
			$this->assertArrayHasKey( $key, $data, "Export should include '{$key}'." );
		}
		$this->assertSame( Settings_IO_Controller::SCHEMA_VERSION, $data['version'] );

		$this->assertArrayHasKey( 'wpai_feature_io-test-feature_enabled', $data['settings'], 'Feature toggle should be exported.' );

		$this->assertArrayNotHasKey( 'wpai_features_enabled', $data['settings'], 'Legacy global toggle should not be in settings.' );
		$this->assertArrayNotHasKey( 'wpai_features_enabled', $data['providers'], 'Legacy global toggle should not be in providers.' );

		$this->assertArrayHasKey( 'wpai_feature_io-test-feature_field_developer', $data['providers'], 'Developer config belongs in providers.' );
		$this->assertArrayNotHasKey( 'wpai_feature_io-test-feature_field_developer', $data['settings'], 'Developer config must not be in settings.' );

		$this->assertArrayNotHasKey( Feature_Access::enabled_option( 'io-test-feature' ), $data['settings'], 'Access control enabled option must not be exported.' );
		$this->assertArrayNotHasKey( Feature_Access::roles_option( 'io-test-feature' ), $data['settings'], 'Access control roles option must not be exported.' );
		$this->assertArrayNotHasKey( Feature_Access::users_option( 'io-test-feature' ), $data['settings'], 'Access control users option must not be exported.' );
	}

	/**
	 * Tests that a disabled or never-saved toggle is exported as false, and that
	 * importing that export into a drifted environment restores the false state.
	 *
	 * @dataProvider data_disabled_toggle_source_states
	 *
	 * @since 1.3.0
	 *
	 * @param bool $never_saved Whether the source option was never saved (true) or explicitly disabled (false).
	 */
	public function test_export_import_round_trip_preserves_disabled_toggle( bool $never_saved ): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		if ( $never_saved ) {
			delete_option( 'wpai_feature_io-test-feature_enabled' );
		} else {
			update_option( 'wpai_feature_io-test-feature_enabled', false );
		}

		$export          = $this->controller->export_settings()->get_data();
		$expected_import = count( $export['settings'] ) + count( $export['providers'] );

		$this->assertArrayHasKey( 'wpai_feature_io-test-feature_enabled', $export['settings'] );
		$this->assertFalse( (bool) $export['settings']['wpai_feature_io-test-feature_enabled'] );

		// Simulate a target environment where the feature is enabled.
		update_option( 'wpai_feature_io-test-feature_enabled', true );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', $export['version'] );
		$request->set_param( 'settings', $export['settings'] );
		$request->set_param( 'providers', $export['providers'] );

		$data = $this->controller->import_settings( $request )->get_data();

		$this->assertSame( $expected_import, $data['imported'] );
		$this->assertSame( 0, $data['rejected'] );
		$this->assertFalse( (bool) get_option( 'wpai_feature_io-test-feature_enabled' ) );
	}

	/**
	 * Data provider for test_export_import_round_trip_preserves_disabled_toggle.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public function data_disabled_toggle_source_states(): array {
		return array(
			'explicitly disabled' => array( false ),
			'never saved'         => array( true ),
		);
	}

	/**
	 * Tests the exportable option list includes safe options and excludes
	 * sensitive and legacy options.
	 *
	 * @since 1.3.0
	 */
	public function test_get_exportable_option_names_filters_options(): void {
		register_setting(
			Settings_Registration::OPTION_GROUP,
			'wpai_some_api_key',
			array( 'type' => 'string' )
		);

		$exportable = $this->controller->get_exportable_option_names();

		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_some_api_key' );

		$this->assertNotContains( 'wpai_some_api_key', $exportable, 'Sensitive options must be excluded.' );
		$this->assertContains( 'wpai_feature_io-test-feature_enabled', $exportable, 'Safe options must be included.' );
		$this->assertNotContains( 'wpai_features_enabled', $exportable, 'Legacy global toggle must be excluded.' );
	}

	/**
	 * Tests that a REST import succeeds, writes known options, and silently
	 * ignores the retired global toggle.
	 *
	 * @since 1.4.0
	 */
	public function test_import_via_rest_writes_options_and_ignores_legacy_global_option(): void {
		$this->init_routes();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		delete_option( 'wpai_features_enabled' );

		$payload = array(
			'version'   => 1,
			'settings'  => array(
				'wpai_features_enabled'                => true,
				'wpai_feature_io-test-feature_enabled' => true,
			),
			'providers' => array(),
		);

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $payload ) );

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $data['imported'] );
		$this->assertSame( 0, $data['rejected'] );
		$this->assertFalse( get_option( 'wpai_features_enabled' ), 'The legacy option should not be written.' );
		$this->assertTrue( (bool) get_option( 'wpai_feature_io-test-feature_enabled' ) );
	}

	/**
	 * Tests the REST import error responses for an unsupported or missing schema version.
	 *
	 * @since 1.3.0
	 */
	public function test_import_rejects_unsupported_or_missing_version(): void {
		$this->init_routes();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'version'   => 999,
					'settings'  => array(),
					'providers' => array(),
				)
			)
		);
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 422, $response->get_status(), 'Unsupported version should return 422.' );
		$this->assertSame( 'unsupported_schema_version', $response->as_error()->get_error_code() );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_header( 'Content-Type', 'application/json' );
		// 'version' is required — omit it.
		$request->set_body( (string) wp_json_encode( array( 'settings' => array() ) ) );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 400, $response->get_status(), 'Missing version should return 400.' );
	}

	/**
	 * Tests that import ignores unknown option names and never writes
	 * sensitive-named options, even when registered in the plugin group.
	 *
	 * @since 1.3.0
	 */
	public function test_import_ignores_unknown_and_sensitive_options(): void {
		register_setting(
			Settings_Registration::OPTION_GROUP,
			'wpai_some_api_key',
			array( 'type' => 'string' )
		);
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$data = $this->controller->import_settings(
			$this->make_import_request(
				array(
					'completely_unknown_option_xyz' => true,
					'wpai_some_api_key'             => 'should-not-be-written',
				),
				array()
			)
		)->get_data();

		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_some_api_key' );

		$this->assertSame( 0, $data['imported'], 'Unknown and sensitive options should not be imported.' );
		$this->assertFalse( get_option( 'wpai_some_api_key', false ), 'Sensitive option must not be written.' );
	}

	/**
	 * Tests a mixed batch: a non-boolean value for a boolean setting is rejected
	 * and left unwritten, a valid developer config object is imported verbatim,
	 * and the message reports the rejected count.
	 *
	 * @since 1.3.0
	 */
	public function test_import_rejects_invalid_boolean_and_accepts_valid_developer_config(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		// Force a known baseline rather than assuming the registered default.
		update_option( 'wpai_feature_io-test-feature_enabled', false );

		$data = $this->controller->import_settings(
			$this->make_import_request(
				array( 'wpai_feature_io-test-feature_enabled' => 'garbage-not-boolean' ),
				array(
					'wpai_feature_io-test-feature_field_developer' => array(
						'provider' => 'openai',
						'model'    => 'gpt-4.1-mini',
					),
				)
			)
		)->get_data();

		$this->assertSame( 1, $data['imported'] );
		$this->assertSame( 1, $data['rejected'] );
		$this->assertStringContainsString( '1', $data['message'], 'Message should report the rejected count.' );
		// WordPress stores scalars as strings, so cast to bool for the comparison.
		$this->assertFalse( (bool) get_option( 'wpai_feature_io-test-feature_enabled' ), 'Rejected boolean must not be written.' );
		$this->assertSame(
			array(
				'provider' => 'openai',
				'model'    => 'gpt-4.1-mini',
			),
			get_option( 'wpai_feature_io-test-feature_field_developer' ),
			'Valid developer config should be stored as-is.'
		);
	}

	/**
	 * Tests a mixed batch: a boolean-like string is sanitized to a boolean,
	 * while a developer config that is not an object is rejected.
	 *
	 * @since 1.3.0
	 */
	public function test_import_sanitizes_boolean_string_and_rejects_malformed_developer_config(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		update_option( 'wpai_feature_io-test-feature_enabled', false );

		$data = $this->controller->import_settings(
			$this->make_import_request(
				array( 'wpai_feature_io-test-feature_enabled' => 'true' ),
				array( 'wpai_feature_io-test-feature_field_developer' => 'not-an-object' )
			)
		)->get_data();

		$this->assertSame( 1, $data['imported'] );
		$this->assertSame( 1, $data['rejected'] );
		// WordPress stores scalars as strings ("1"), so cast to bool.
		$this->assertTrue( (bool) get_option( 'wpai_feature_io-test-feature_enabled' ), 'Boolean-like string should be sanitized to true.' );
		$this->assertSame(
			array(),
			get_option( 'wpai_feature_io-test-feature_field_developer', array() ),
			'Malformed developer config must not be written.'
		);
	}

	/**
	 * Unset roles mean "no role restriction", so the settings endpoint must
	 * report them as null and must be able to return them to unset.
	 *
	 * @since 1.6.0
	 */
	public function test_roles_setting_round_trips_null_as_unset(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$roles_key = Feature_Access::roles_option( 'io-test-feature' );

		$data = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/settings' ) )->get_data();
		$this->assertArrayHasKey( $roles_key, $data );
		$this->assertNull( $data[ $roles_key ] );

		$set = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$set->set_param( $roles_key, array( 'editor' ) );
		rest_get_server()->dispatch( $set );
		$this->assertSame( array( 'editor' ), get_option( $roles_key ) );

		$reset = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$reset->set_param( $roles_key, null );
		rest_get_server()->dispatch( $reset );
		$this->assertSame( 'unset', get_option( $roles_key, 'unset' ) );
	}
}
