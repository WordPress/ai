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
		$registry     = new Registry();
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

	// Route registration

	/**
	 * Tests that the export REST route is registered.
	 *
	 * @since 1.3.0
	 */
	public function test_register_routes_registers_export_route(): void {
		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$routes = rest_get_server()->get_routes();

		$this->assertArrayHasKey( '/ai/v1/settings/export', $routes );
	}

	/**
	 * Tests that the import REST route is registered.
	 *
	 * @since 1.3.0
	 */
	public function test_register_routes_registers_import_route(): void {
		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$routes = rest_get_server()->get_routes();

		$this->assertArrayHasKey( '/ai/v1/settings/import', $routes );
	}

	// Permission checks

	/**
	 * Tests that the permission check returns true for administrators.
	 *
	 * @since 1.3.0
	 */
	public function test_check_permission_allows_manage_options_users(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->assertTrue( $this->controller->check_permission() );
	}

	/**
	 * Tests that the permission check returns false for subscribers.
	 *
	 * @since 1.3.0
	 */
	public function test_check_permission_denies_subscribers(): void {
		$subscriber_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		$this->assertFalse( $this->controller->check_permission() );
	}

	/**
	 * Tests that unauthenticated users cannot access the export endpoint.
	 *
	 * @since 1.3.0
	 */
	public function test_export_requires_manage_options(): void {
		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$subscriber_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		$request  = new WP_REST_Request( 'GET', '/ai/v1/settings/export' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * Tests that unauthenticated users cannot access the import endpoint.
	 *
	 * @since 1.3.0
	 */
	public function test_import_requires_manage_options(): void {
		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$subscriber_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'version' => 1, 'settings' => array(), 'providers' => array() ) ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 403, $response->get_status() );
	}

	// Export

	/**
	 * Tests that the export endpoint returns the correct payload structure.
	 *
	 * @since 1.3.0
	 */
	public function test_export_returns_correct_structure(): void {
		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request  = new WP_REST_Request( 'GET', '/ai/v1/settings/export' );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'version', $data );
		$this->assertArrayHasKey( 'exported_at', $data );
		$this->assertArrayHasKey( 'plugin_version', $data );
		$this->assertArrayHasKey( 'providers', $data );
		$this->assertArrayHasKey( 'settings', $data );
		$this->assertSame( Settings_IO_Controller::SCHEMA_VERSION, $data['version'] );
	}

	/**
	 * Tests that the export payload includes a feature toggle.
	 *
	 * @since 1.3.0
	 */
	public function test_export_includes_feature_toggle(): void {
		update_option( 'wpai_feature_io-test-feature_enabled', true );

		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request  = new WP_REST_Request( 'GET', '/ai/v1/settings/export' );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'wpai_feature_io-test-feature_enabled', $data['settings'] );
	}

	/**
	 * Tests that the export payload no longer includes the retired global toggle,
	 * even when the legacy option still exists in the database.
	 *
	 * @since 1.4.0
	 */
	public function test_export_excludes_legacy_global_option(): void {
		update_option( 'wpai_features_enabled', true );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$data = $this->controller->export_settings()->get_data();

		$this->assertArrayNotHasKey( 'wpai_features_enabled', $data['settings'] );
		$this->assertArrayNotHasKey( 'wpai_features_enabled', $data['providers'] );
	}

	/**
	 * Tests that export preserves an explicitly disabled feature toggle.
	 *
	 * @since 1.3.0
	 */
	public function test_export_includes_explicitly_disabled_feature_toggle(): void {
		update_option( 'wpai_feature_io-test-feature_enabled', false );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$response = $this->controller->export_settings();
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'wpai_feature_io-test-feature_enabled', $data['settings'] );
		$this->assertFalse( (bool) $data['settings']['wpai_feature_io-test-feature_enabled'] );
	}

	/**
	 * Tests that export includes registered defaults for settings that have
	 * never been saved.
	 *
	 * @since 1.3.0
	 */
	public function test_export_includes_default_for_never_saved_feature_toggle(): void {
		delete_option( 'wpai_feature_io-test-feature_enabled' );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$response = $this->controller->export_settings();
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'wpai_feature_io-test-feature_enabled', $data['settings'] );
		$this->assertFalse( (bool) $data['settings']['wpai_feature_io-test-feature_enabled'] );
	}

	/**
	 * Tests that export writes a disabled boolean setting as `false`, not as
	 * the empty string WordPress stores for it.
	 *
	 * @since x.x.x
	 */
	public function test_export_writes_disabled_boolean_setting_as_false(): void {
		// WordPress stores a boolean option saved as false as an empty string.
		update_option( 'wpai_feature_io-test-feature_enabled', '' );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$response = $this->controller->export_settings();
		$data     = $response->get_data();

		$this->assertFalse( $data['settings']['wpai_feature_io-test-feature_enabled'] );
	}

	/**
	 * Tests that developer config options appear in the providers section.
	 *
	 * @since 1.3.0
	 */
	public function test_export_places_developer_config_in_providers_section(): void {
		$dev_config = array( 'provider' => 'openai', 'model' => 'gpt-4.1-mini' );
		update_option( 'wpai_feature_io-test-feature_field_developer', $dev_config );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$response = $this->controller->export_settings();
		$data     = $response->get_data();

		$this->assertArrayHasKey(
			'wpai_feature_io-test-feature_field_developer',
			$data['providers']
		);
		$this->assertArrayNotHasKey(
			'wpai_feature_io-test-feature_field_developer',
			$data['settings']
		);
	}

	/**
	 * Tests that sensitive option names are excluded from the exportable list.
	 *
	 * @since 1.3.0
	 */
	public function test_get_exportable_option_names_excludes_sensitive_options(): void {
		// Temporarily register a fake sensitive option in our group.
		register_setting(
			Settings_Registration::OPTION_GROUP,
			'wpai_some_api_key',
			array( 'type' => 'string' )
		);

		$exportable = $this->controller->get_exportable_option_names();

		$this->assertNotContains( 'wpai_some_api_key', $exportable );

		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_some_api_key' );
	}

	/**
	 * Tests that non-sensitive options are included in the exportable list.
	 *
	 * @since 1.3.0
	 */
	public function test_get_exportable_option_names_includes_safe_options(): void {
		$exportable = $this->controller->get_exportable_option_names();

		$this->assertContains( 'wpai_feature_io-test-feature_enabled', $exportable );
		$this->assertNotContains( 'wpai_features_enabled', $exportable );
	}

	// Import

	/**
	 * Tests that a valid import payload succeeds.
	 *
	 * @since 1.3.0
	 */
	public function test_import_with_valid_payload_succeeds(): void {
		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$payload = array(
			'version'   => 1,
			'settings'  => array( 'wpai_feature_io-test-feature_enabled' => true ),
			'providers' => array(),
		);

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $payload ) );

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'imported', $data );
		$this->assertGreaterThan( 0, $data['imported'] );
		$this->assertTrue( (bool) get_option( 'wpai_feature_io-test-feature_enabled' ) );
	}

	/**
	 * Tests that import with an unsupported schema version returns 422.
	 *
	 * @since 1.3.0
	 */
	public function test_import_rejects_unsupported_schema_version(): void {
		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$payload = array(
			'version'   => 999,
			'settings'  => array(),
			'providers' => array(),
		);

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $payload ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'unsupported_schema_version', $response->as_error()->get_error_code() );
	}

	/**
	 * Tests that import ignores unknown option names silently.
	 *
	 * @since 1.3.0
	 */
	public function test_import_ignores_unknown_option_names(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', 1 );
		$request->set_param(
			'settings',
			array( 'completely_unknown_option_xyz' => true )
		);
		$request->set_param( 'providers', array() );

		$response = $this->controller->import_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 0, $data['imported'] );
	}

	/**
	 * Tests that an import payload from an older version that still contains
	 * the retired global toggle is accepted, and the legacy key is silently
	 * ignored rather than written or rejected.
	 *
	 * @since 1.4.0
	 */
	public function test_import_silently_ignores_legacy_global_option(): void {
		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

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
	 * Tests that import does not write sensitive-named options even if they are
	 * somehow registered in the plugin's option group.
	 *
	 * @since 1.3.0
	 */
	public function test_import_does_not_write_sensitive_options(): void {
		// Register a fake sensitive setting.
		register_setting(
			Settings_Registration::OPTION_GROUP,
			'wpai_some_api_key',
			array( 'type' => 'string' )
		);

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', 1 );
		$request->set_param(
			'settings',
			array( 'wpai_some_api_key' => 'should-not-be-written' )
		);
		$request->set_param( 'providers', array() );

		$this->controller->import_settings( $request );

		$stored = get_option( 'wpai_some_api_key', false );
		$this->assertFalse( $stored );

		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_some_api_key' );
	}

	/**
	 * Tests that import returns 400 when the version parameter is missing.
	 *
	 * @since 1.3.0
	 */
	public function test_import_returns_400_when_version_missing(): void {
		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_header( 'Content-Type', 'application/json' );
		// 'version' is required — omit it.
		$request->set_body( (string) wp_json_encode( array( 'settings' => array() ) ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
	}

	// Type validation / sanitization on import.

	/**
	 * Tests that a boolean-typed setting rejects a value that cannot be
	 * interpreted as a boolean, and does not write it to the database.
	 *
	 * @since 1.3.0
	 */
	public function test_import_rejects_invalid_boolean_value(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		// Force a known baseline rather than assuming the registered default.
		update_option( 'wpai_feature_io-test-feature_enabled', false );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', 1 );
		$request->set_param(
			'settings',
			array( 'wpai_feature_io-test-feature_enabled' => 'not_a_boolean' )
		);
		$request->set_param( 'providers', array() );

		$response = $this->controller->import_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 0, $data['imported'] );
		$this->assertSame( 1, $data['rejected'] );
		// The option should remain unchanged, never having been written.
		// Note: WordPress stores scalar option values as raw strings, so
		// get_option() may return "" rather than a native `false`; casting
		// to bool normalizes this for the comparison.
		$this->assertFalse( (bool) get_option( 'wpai_feature_io-test-feature_enabled' ) );
	}

	/**
	 * Tests that a boolean-ish string value (e.g. "true"/"1") is sanitized
	 * into a proper boolean rather than rejected or stored verbatim.
	 *
	 * @since 1.3.0
	 */
	public function test_import_sanitizes_boolean_like_string_value(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		// Force a known baseline so the transition to `true` is meaningful
		// regardless of what other tests in the suite left behind.
		update_option( 'wpai_feature_io-test-feature_enabled', false );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', 1 );
		$request->set_param(
			'settings',
			array( 'wpai_feature_io-test-feature_enabled' => 'true' )
		);
		$request->set_param( 'providers', array() );

		$response = $this->controller->import_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 1, $data['imported'] );
		$this->assertSame( 0, $data['rejected'] );
		// Note: WordPress stores scalar option values as raw strings in the
		// database (no serialization for scalars), so get_option() returns
		// "1" rather than a native PHP `true`. Casting to bool confirms the
		// sanitized value is truthy without relying on strict type identity.
		$this->assertTrue( (bool) get_option( 'wpai_feature_io-test-feature_enabled' ) );
	}

	/**
	 * Tests that an empty string for a boolean setting, as written by exports
	 * made before booleans were normalized, imports as `false`.
	 *
	 * @since x.x.x
	 */
	public function test_import_treats_empty_string_boolean_as_false(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		update_option( 'wpai_feature_io-test-feature_enabled', true );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', 1 );
		$request->set_param(
			'settings',
			array( 'wpai_feature_io-test-feature_enabled' => '' )
		);
		$request->set_param( 'providers', array() );

		$response = $this->controller->import_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 1, $data['imported'] );
		$this->assertSame( 0, $data['rejected'] );
		$this->assertFalse( (bool) get_option( 'wpai_feature_io-test-feature_enabled' ) );
	}

	/**
	 * Tests that a developer config option rejects a value that does not
	 * match its registered object schema (e.g. a plain string).
	 *
	 * @since 1.3.0
	 */
	public function test_import_rejects_malformed_developer_config_object(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', 1 );
		$request->set_param( 'settings', array() );
		$request->set_param(
			'providers',
			array( 'wpai_feature_io-test-feature_field_developer' => 'not-an-object' )
		);

		$response = $this->controller->import_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 0, $data['imported'] );
		$this->assertSame( 1, $data['rejected'] );
		$this->assertSame(
			array(),
			get_option( 'wpai_feature_io-test-feature_field_developer', array() )
		);
	}

	/**
	 * Tests that a valid developer config object is imported and its string
	 * properties are sanitized (e.g. extraneous whitespace trimmed).
	 *
	 * @since 1.3.0
	 */
	public function test_import_accepts_valid_developer_config_object(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', 1 );
		$request->set_param( 'settings', array() );
		$request->set_param(
			'providers',
			array(
				'wpai_feature_io-test-feature_field_developer' => array(
					'provider' => 'openai',
					'model'    => 'gpt-4.1-mini',
				),
			)
		);

		$response = $this->controller->import_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 1, $data['imported'] );
		$this->assertSame( 0, $data['rejected'] );
		$this->assertSame(
			array(
				'provider' => 'openai',
				'model'    => 'gpt-4.1-mini',
			),
			get_option( 'wpai_feature_io-test-feature_field_developer' )
		);
	}

	/**
	 * Tests that the response message reflects rejected values when a batch
	 * import contains a mix of valid and invalid values.
	 *
	 * @since 1.3.0
	 */
	public function test_import_response_message_reports_rejected_count(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', 1 );
		$request->set_param(
			'settings',
			array( 'wpai_feature_io-test-feature_enabled' => 'garbage-not-boolean' )
		);
		$request->set_param(
			'providers',
			array(
				'wpai_feature_io-test-feature_field_developer' => array(
					'provider' => 'openai',
					'model'    => 'gpt-4.1-mini',
				),
			)
		);

		$response = $this->controller->import_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 1, $data['imported'] );
		$this->assertSame( 1, $data['rejected'] );
		$this->assertStringContainsString( '1', $data['message'] );
	}

	/**
	 * Tests that importing an exported disabled setting turns off the target
	 * environment to match the source environment exactly.
	 *
	 * @since 1.3.0
	 */
	public function test_import_of_exported_disabled_setting_preserves_disabled_state(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		update_option( 'wpai_feature_io-test-feature_enabled', false );
		$export          = $this->controller->export_settings()->get_data();
		$expected_import = count( $export['settings'] ) + count( $export['providers'] );

		// Simulate a different target environment where the feature is enabled.
		update_option( 'wpai_feature_io-test-feature_enabled', true );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', $export['version'] );
		$request->set_param( 'settings', $export['settings'] );
		$request->set_param( 'providers', $export['providers'] );

		$response = $this->controller->import_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( $expected_import, $data['imported'] );
		$this->assertSame( 0, $data['rejected'] );
		$this->assertFalse( (bool) get_option( 'wpai_feature_io-test-feature_enabled' ) );
	}

	/**
	 * Tests that importing an export from an environment with unset options
	 * applies the registered default values in the target environment.
	 *
	 * @since 1.3.0
	 */
	public function test_import_of_exported_default_setting_restores_default_state(): void {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		// Simulate a source environment where the option was never saved.
		delete_option( 'wpai_feature_io-test-feature_enabled' );
		$export          = $this->controller->export_settings()->get_data();
		$expected_import = count( $export['settings'] ) + count( $export['providers'] );

		$this->assertArrayHasKey( 'wpai_feature_io-test-feature_enabled', $export['settings'] );
		$this->assertFalse( (bool) $export['settings']['wpai_feature_io-test-feature_enabled'] );

		// Simulate a target environment whose value drifted away from default.
		update_option( 'wpai_feature_io-test-feature_enabled', true );

		$request = new WP_REST_Request( 'POST', '/ai/v1/settings/import' );
		$request->set_param( 'version', $export['version'] );
		$request->set_param( 'settings', $export['settings'] );
		$request->set_param( 'providers', $export['providers'] );

		$response = $this->controller->import_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( $expected_import, $data['imported'] );
		$this->assertSame( 0, $data['rejected'] );
		$this->assertFalse( (bool) get_option( 'wpai_feature_io-test-feature_enabled' ) );
	}

	/**
	 * Access control policies are site-specific and must never travel in exports.
	 *
	 * @since 1.6.0
	 */
	public function test_export_excludes_access_control_settings(): void {
		update_option( Feature_Access::enabled_option( 'io-test-feature' ), true );
		update_option( Feature_Access::roles_option( 'io-test-feature' ), array( 'editor' ) );
		update_option( Feature_Access::users_option( 'io-test-feature' ), array( 1 ) );

		$this->controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'rest_api_init' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$data = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/ai/v1/settings/export' ) )->get_data();

		$this->assertArrayHasKey( 'wpai_feature_io-test-feature_enabled', $data['settings'] );
		$this->assertArrayNotHasKey( Feature_Access::enabled_option( 'io-test-feature' ), $data['settings'] );
		$this->assertArrayNotHasKey( Feature_Access::roles_option( 'io-test-feature' ), $data['settings'] );
		$this->assertArrayNotHasKey( Feature_Access::users_option( 'io-test-feature' ), $data['settings'] );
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

