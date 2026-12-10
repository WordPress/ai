<?php
/**
 * Integration tests for the Site_Health class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Admin
 */

namespace WordPress\AI\Tests\Integration\Includes\Admin;

use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Admin\Site_Health;
use WordPress\AI\Features\Registry;
use WordPress\AI\Settings\Settings_Registration;

/**
 * Stub feature used to populate the feature registry during tests.
 */
class Site_Health_Test_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'site-health-test-feature';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Site Health Test Feature',
			'description' => 'A feature for Site Health testing.',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Site_Health test case.
 *
 * @since 1.3.0
 */
class Site_HealthTest extends WP_UnitTestCase {

	/**
	 * Instance under test.
	 *
	 * @var \WordPress\AI\Admin\Site_Health
	 */
	private Site_Health $site_health;

	/**
	 * {@inheritDoc}
	 */
	public function setUp(): void {
		parent::setUp();

		$this->site_health = new Site_Health();

		// Register test feature settings.
		$registry = new Registry();
		$registry->register_feature( new Site_Health_Test_Feature() );
		$registration = new Settings_Registration( $registry );
		$registration->register_settings();
	}

	/**
	 * {@inheritDoc}
	 */
	public function tearDown(): void {
		remove_all_filters( 'debug_information' );
		remove_all_filters( 'site_status_tests' );
		remove_all_filters( 'wpai_has_ai_credentials' );
		remove_all_filters( 'wpai_features_enabled' );
		delete_option( 'wpai_feature_site-health-test-feature_enabled' );
		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_feature_site-health-test-feature_enabled' );
		unregister_setting( Settings_Registration::OPTION_GROUP, 'wpai_feature_site-health-test-feature_field_developer' );
		parent::tearDown();
	}

	/**
	 * Tests that init() registers the debug_information and site_status_tests
	 * filters, and that add_status_tests() injects the credentials test.
	 *
	 * @since 1.3.0
	 */
	public function test_init_registers_filters_and_injects_status_test(): void {
		$this->site_health->init();

		$this->assertNotFalse(
			has_filter( 'debug_information', array( $this->site_health, 'add_debug_information' ) ),
			'debug_information filter should be registered.'
		);
		$this->assertNotFalse(
			has_filter( 'site_status_tests', array( $this->site_health, 'add_status_tests' ) ),
			'site_status_tests filter should be registered.'
		);

		$result = $this->site_health->add_status_tests( array( 'direct' => array() ) );

		$this->assertArrayHasKey( 'wpai_credentials', $result['direct'] );
	}

	/**
	 * Tests the debug information section: its structure and required fields,
	 * the ai_enabled field following the wpai_features_enabled filter, the
	 * enabled-features count, and that no credentials are exposed.
	 *
	 * @since 1.3.0
	 */
	public function test_add_debug_information(): void {
		update_option( 'wpai_feature_site-health-test-feature_enabled', true );

		$result = $this->site_health->add_debug_information( array() );

		$this->assertArrayHasKey( 'ai-plugin', $result );
		$this->assertArrayHasKey( 'label', $result['ai-plugin'] );
		$this->assertArrayHasKey( 'fields', $result['ai-plugin'] );

		$fields = $result['ai-plugin']['fields'];

		foreach ( array( 'ai_enabled', 'plugin_version', 'credentials_configured', 'configured_providers', 'enabled_features' ) as $key ) {
			$this->assertArrayHasKey( $key, $fields, "Debug section should contain '{$key}'." );
		}

		$this->assertSame( 'yes', $fields['ai_enabled']['debug'], 'Should default to yes when the filter is untouched.' );
		$this->assertSame( 1, $fields['enabled_features']['value'], 'Should count enabled features.' );

		$all_strings = array_merge( array_column( $fields, 'value' ), array_filter( array_column( $fields, 'debug' ) ) );
		foreach ( $all_strings as $value ) {
			// No field value should contain something that looks like a credential.
			if ( ! is_string( $value ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression(
				'/sk-[a-zA-Z0-9]{10,}|Bearer [a-zA-Z0-9]{10,}/',
				$value,
				'Debug information must not expose API keys or bearer tokens.'
			);
		}

		add_filter( 'wpai_features_enabled', '__return_false' );

		$fields = $this->site_health->add_debug_information( array() )['ai-plugin']['fields'];

		$this->assertSame( 'no', $fields['ai_enabled']['debug'], 'Should report no when the filter disables features.' );
	}

	/**
	 * Tests the credentials status test: "good" with credentials, "recommended"
	 * without, and the required result structure with an "AI" badge.
	 *
	 * @dataProvider data_credentials_states
	 *
	 * @since 1.3.0
	 *
	 * @param bool   $has_credentials Whether credentials are configured.
	 * @param string $expected_status Expected status.
	 */
	public function test_credentials_test( bool $has_credentials, string $expected_status ): void {
		add_filter( 'wpai_has_ai_credentials', $has_credentials ? '__return_true' : '__return_false' );

		$result = $this->site_health->run_credentials_test();

		$this->assertSame( $expected_status, $result['status'] );
		foreach ( array( 'label', 'status', 'badge', 'description', 'test' ) as $key ) {
			$this->assertArrayHasKey( $key, $result, "Result should contain '{$key}'." );
		}
		$this->assertSame( 'wpai_credentials', $result['test'] );
		$this->assertSame( 'AI', $result['badge']['label'] );
	}

	/**
	 * Data provider for test_credentials_test.
	 *
	 * @return array<string, array{0: bool, 1: string}>
	 */
	public function data_credentials_states(): array {
		return array(
			'credentials present' => array( true, 'good' ),
			'no credentials'      => array( false, 'recommended' ),
		);
	}
}
