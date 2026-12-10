<?php
/**
 * Integration tests for the Http_Guard class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Connector_Approval
 */

namespace WordPress\AI\Tests\Integration\Includes\Connector_Approval;

use ReflectionMethod;
use ReflectionProperty;
use WP_Connector_Registry;
use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Connector_Approval\Approvals_Store;
use WordPress\AI\Connector_Approval\Caller_Identifier;
use WordPress\AI\Connector_Approval\Connector_Key_Index;
use WordPress\AI\Connector_Approval\Http_Guard;
use WordPress\AiClient\AiClient;

/**
 * Http_Guard test case.
 *
 * Exercises the enforcement decision tree end-to-end with real collaborators.
 * The test file itself lives under the `ai` plugin, so the real
 * `Caller_Identifier` naturally resolves the calling plugin as `ai/...` for
 * the approved/unapproved cases.
 *
 * @since 1.0.0
 */
class Http_GuardTest extends WP_UnitTestCase {
	/**
	 * Test connector ID registered during setUp.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const TEST_CONNECTOR_ID = 'wpai_test_provider';

	/**
	 * Setting name holding the test connector's credential.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const TEST_SETTING = 'wpai_test_provider_key';

	/**
	 * Credential long enough to clear the index's minimum-length filter.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const TEST_CREDENTIAL = 'test-credential-value-1234567890';

	/**
	 * Approvals store used by each test.
	 *
	 * @since 1.0.0
	 *
	 * @var \WordPress\AI\Connector_Approval\Approvals_Store
	 */
	private Approvals_Store $store;

	/**
	 * Caller identifier used by each test.
	 *
	 * @since 1.0.0
	 *
	 * @var \WordPress\AI\Connector_Approval\Caller_Identifier
	 */
	private Caller_Identifier $identifier;

	/**
	 * Key index used by each test.
	 *
	 * @since 1.0.0
	 *
	 * @var \WordPress\AI\Connector_Approval\Connector_Key_Index
	 */
	private Connector_Key_Index $key_index;

	/**
	 * Set up test case.
	 *
	 * @since 1.0.0
	 */
	public function setUp(): void {
		parent::setUp();

		$registry = WP_Connector_Registry::get_instance();
		if ( null !== $registry && ! $registry->is_registered( self::TEST_CONNECTOR_ID ) ) {
			$registry->register(
				self::TEST_CONNECTOR_ID,
				array(
					'name'           => 'Test Provider',
					'description'    => 'Test provider for Http_Guard tests.',
					'type'           => 'ai_provider',
					'authentication' => array(
						'method'       => 'api_key',
						'setting_name' => self::TEST_SETTING,
					),
				)
			);
		}

		update_option( self::TEST_SETTING, self::TEST_CREDENTIAL );

		$this->store      = new Approvals_Store();
		$this->identifier = new Caller_Identifier();
		$this->key_index  = new Connector_Key_Index();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.0.0
	 */
	public function tearDown(): void {
		$registry = WP_Connector_Registry::get_instance();
		if ( null !== $registry && $registry->is_registered( self::TEST_CONNECTOR_ID ) ) {
			$registry->unregister( self::TEST_CONNECTOR_ID );
		}

		$this->set_test_provider_class( null );

		delete_option( self::TEST_SETTING );
		delete_option( Approvals_Store::OPTION_APPROVALS );
		delete_option( Approvals_Store::OPTION_PENDING );

		parent::tearDown();
	}

	/**
	 * Returns a guard wired with the current collaborators.
	 *
	 * @since 1.0.0
	 *
	 * @return \WordPress\AI\Connector_Approval\Http_Guard
	 */
	private function guard(): Http_Guard {
		return new Http_Guard( $this->identifier, $this->store, $this->key_index );
	}

	/**
	 * Returns the `ai` plugin basename as resolved by the real identifier.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	private function ai_plugin_basename(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( array_keys( get_plugins() ) as $basename ) {
			if ( str_starts_with( (string) $basename, 'ai/' ) ) {
				return (string) $basename;
			}
		}

		return 'ai';
	}

	/**
	 * Adds the tests directory to the identifier's skip list so the
	 * caller-identification step returns null for this test file.
	 *
	 * @since 1.0.0
	 */
	private function force_unidentifiable_caller(): void {
		$property = new ReflectionProperty( Caller_Identifier::class, 'skip_prefixes' );
		$property->setAccessible( true );

		$current   = (array) $property->getValue( $this->identifier );
		$current[] = wp_normalize_path( WP_PLUGIN_DIR . '/ai/' );
		$property->setValue( $this->identifier, $current );
	}

	/**
	 * Points the test connector ID at a class in the AI Client registry.
	 *
	 * Writes the registry's ID map directly: registerProvider() would demand
	 * full provider metadata, and only the class's file matters here.
	 *
	 * @since 1.4.0
	 *
	 * @param string|null $class_name Class to register, or null to remove the entry.
	 */
	private function set_test_provider_class( ?string $class_name ): void {
		$registry = AiClient::defaultRegistry();
		$property = new ReflectionProperty( $registry, 'registeredIdsToClassNames' );
		$property->setAccessible( true );

		$map = (array) $property->getValue( $registry );
		if ( null === $class_name ) {
			unset( $map[ self::TEST_CONNECTOR_ID ] );
		} else {
			$map[ self::TEST_CONNECTOR_ID ] = $class_name;
		}
		$property->setValue( $registry, $map );
	}

	/**
	 * Re-registers the test connector with a declared owning plugin file.
	 *
	 * @since 1.4.0
	 *
	 * @param string $plugin_file Plugin basename, e.g. `my-plugin/my-plugin.php`.
	 */
	private function declare_test_connector_plugin( string $plugin_file ): void {
		$registry = WP_Connector_Registry::get_instance();
		if ( null === $registry ) {
			$this->markTestSkipped( 'The connector registry is not available.' );
		}

		$connector = $registry->unregister( self::TEST_CONNECTOR_ID );
		$this->assertIsArray( $connector );

		$connector['plugin']['file'] = $plugin_file;
		$registry->register( self::TEST_CONNECTOR_ID, $connector );
	}

	/**
	 * Calls one of the guard's private methods.
	 *
	 * @since 1.4.0
	 *
	 * @param string $method Method name.
	 * @param mixed  ...$args Arguments to pass.
	 * @return mixed The method's return value.
	 */
	private function invoke_guard( string $method, ...$args ) {
		$reflection = new ReflectionMethod( Http_Guard::class, $method );
		$reflection->setAccessible( true );

		return $reflection->invoke( $this->guard(), ...$args );
	}

	/**
	 * Test that an already short-circuited request is returned unchanged and that
	 * requests without a matched connector credential pass through.
	 *
	 * @since 1.0.0
	 */
	public function test_passes_through_preempted_and_unmatched_requests() {
		$existing = array( 'response' => array( 'code' => 200 ) );

		$this->assertSame(
			$existing,
			$this->guard()->maybe_block_request( $existing, array(), 'https://example.com' ),
			'A non-false preempt value should be returned unchanged.'
		);
		$this->assertFalse(
			$this->guard()->maybe_block_request( false, array(), 'https://example.com/nothing-here' ),
			'Requests without a matched credential should pass through.'
		);
	}

	/**
	 * Test that requests without an identifiable caller are allowed through.
	 *
	 * @since 1.0.0
	 */
	public function test_passes_through_when_caller_cannot_be_identified() {
		$this->force_unidentifiable_caller();

		$args = array(
			'headers' => array(
				'Authorization' => 'Bearer ' . self::TEST_CREDENTIAL,
			),
		);

		$this->assertFalse(
			$this->guard()->maybe_block_request( false, $args, 'https://api.example.com/v1/chat' )
		);
		$this->assertSame( array(), $this->store->get_pending() );
	}

	/**
	 * Test that an approved caller is allowed through without creating a pending entry.
	 *
	 * @since 1.0.0
	 */
	public function test_allows_approved_caller_without_recording_pending() {
		$basename = $this->ai_plugin_basename();
		$this->store->set_approval( $basename, self::TEST_CONNECTOR_ID, true );

		$args = array(
			'headers' => array(
				'Authorization' => 'Bearer ' . self::TEST_CREDENTIAL,
			),
		);

		$this->assertFalse(
			$this->guard()->maybe_block_request( false, $args, 'https://api.example.com/v1/chat' )
		);
		$this->assertSame( array(), $this->store->get_pending() );
	}

	/**
	 * Test that an unapproved caller is blocked and a pending entry is recorded.
	 *
	 * @since 1.0.0
	 */
	public function test_blocks_unapproved_caller_and_records_pending() {
		$basename = $this->ai_plugin_basename();

		$args = array(
			'headers' => array(
				'Authorization' => 'Bearer ' . self::TEST_CREDENTIAL,
			),
		);

		$result = $this->guard()->maybe_block_request( false, $args, 'https://api.example.com/v1/chat' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wpai_connector_not_approved', $result->get_error_code() );

		$data = $result->get_error_data();
		$this->assertSame( 403, $data['status'] );
		$this->assertSame( self::TEST_CONNECTOR_ID, $data['connector_id'] );
		$this->assertSame( $basename, $data['caller']['basename'] );

		$pending = $this->store->get_pending();
		$this->assertArrayHasKey(
			$this->store->pending_key( $basename, self::TEST_CONNECTOR_ID ),
			$pending
		);
	}

	/**
	 * Test that registering the guard hooks both the HTTP and REST filters.
	 *
	 * @since 1.5.0
	 */
	public function test_register_adds_filters() {
		$guard = $this->guard();
		$guard->register();

		$this->assertSame( 5, has_filter( 'pre_http_request', array( $guard, 'maybe_block_request' ) ) );
		$this->assertSame( 10, has_filter( 'rest_request_after_callbacks', array( $guard, 'explain_blocked_rest_error' ) ) );

		remove_filter( 'pre_http_request', array( $guard, 'maybe_block_request' ), 5 );
		remove_filter( 'rest_request_after_callbacks', array( $guard, 'explain_blocked_rest_error' ) );
	}

	/**
	 * Test which REST responses a block rewrites: errors are left alone when
	 * nothing was blocked, successful responses are left alone after a block,
	 * and a block only explains the first REST error that follows it.
	 *
	 * @since 1.5.0
	 */
	public function test_explain_blocked_rest_error_scope() {
		$guard = $this->guard();

		$error = new WP_Error( 'unsupported_model', 'Original message.' );
		$this->assertSame( $error, $guard->explain_blocked_rest_error( $error ), 'Errors without a block are left alone.' );

		$this->block_test_request( $guard );

		$response = new \WP_REST_Response( array( 'ok' => true ) );
		$this->assertSame( $response, $guard->explain_blocked_rest_error( $response ), 'Successful responses are left alone after a block.' );

		$first = $guard->explain_blocked_rest_error( new WP_Error( 'unsupported_model', 'First.' ) );
		$this->assertSame( 'wpai_connector_not_approved', $first->get_error_code(), 'The first error after a block is explained.' );

		$later = new WP_Error( 'some_other_error', 'Second.' );
		$this->assertSame( $later, $guard->explain_blocked_rest_error( $later ), 'A block only applies once.' );
	}

	/**
	 * Test that administrators are told to approve the blocked connector, and
	 * users who can't approve connectors are told to ask an administrator.
	 *
	 * @dataProvider data_explain_roles
	 *
	 * @since 1.5.0
	 *
	 * @param string $role             Role of the current user.
	 * @param string $expected_message Expected error message.
	 */
	public function test_explain_blocked_rest_error_message_by_role( string $role, string $expected_message ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$guard = $this->guard();
		$this->block_test_request( $guard );

		$result = $guard->explain_blocked_rest_error( new WP_Error( 'unsupported_model', 'Original message.' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wpai_connector_not_approved', $result->get_error_code() );
		$this->assertSame( $expected_message, $result->get_error_message() );
		$this->assertSame(
			array(
				'status'       => 403,
				'connector_id' => self::TEST_CONNECTOR_ID,
			),
			$result->get_error_data()
		);
	}

	/**
	 * Data provider for test_explain_blocked_rest_error_message_by_role.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function data_explain_roles(): array {
		return array(
			'administrator' => array( 'administrator', 'The Test Provider connector is pending approval. Please approve it under Tools > Connector Approvals.' ),
			'editor'        => array( 'editor', 'The Test Provider connector is pending approval. Please ask a site administrator to approve it.' ),
		);
	}

	/**
	 * Sends a request carrying the test credential through the guard so it is blocked.
	 *
	 * @since 1.5.0
	 *
	 * @param \WordPress\AI\Connector_Approval\Http_Guard $guard Guard to block with.
	 */
	private function block_test_request( Http_Guard $guard ): void {
		$args = array(
			'headers' => array(
				'Authorization' => 'Bearer ' . self::TEST_CREDENTIAL,
			),
		);

		$this->assertInstanceOf(
			WP_Error::class,
			$guard->maybe_block_request( false, $args, 'https://api.example.com/v1/models' )
		);
	}

	/**
	 * Test that a connector's declared plugin is exempted instead of wherever
	 * its provider class happened to be loaded from.
	 *
	 * @since 1.4.0
	 */
	public function test_exempts_declared_plugin_over_provider_class_location() {
		// The class file lives in the `ai` plugin, standing in for a copy of the
		// provider package bundled by some other plugin.
		$this->set_test_provider_class( self::class );
		$this->declare_test_connector_plugin( 'ai-provider-for-test/plugin.php' );

		$this->assertSame(
			array( 'plugin:ai-provider-for-test' ),
			$this->invoke_guard( 'provider_extension_keys', self::TEST_CONNECTOR_ID )
		);
	}

	/**
	 * Test that nothing is exempted for a connector without a registered
	 * provider, and the provider class's plugin is exempted once one is
	 * registered and no plugin is declared.
	 *
	 * @since 1.4.0
	 */
	public function test_exempts_provider_class_plugin_when_none_declared() {
		$this->assertSame(
			array(),
			$this->invoke_guard( 'provider_extension_keys', self::TEST_CONNECTOR_ID ),
			'Nothing is exempted without a registered provider.'
		);

		$this->set_test_provider_class( self::class );

		$this->assertSame(
			array( 'plugin:ai' ),
			$this->invoke_guard( 'provider_extension_keys', self::TEST_CONNECTOR_ID ),
			'The provider class plugin is exempted.'
		);
	}

	/**
	 * Test which extension a provider class file exempts: nothing for a plugin's
	 * vendor directory (so the bundling plugin can't bypass approval), the
	 * mu-plugin for an mu-plugin, and the theme for a theme.
	 *
	 * The cases only classify file paths, so they run in one test.
	 *
	 * @since 1.4.0
	 */
	public function test_provider_keys_for_file() {
		$roots = array(
			'plugin'    => WP_PLUGIN_DIR,
			'mu-plugin' => WPMU_PLUGIN_DIR,
			'theme'     => get_theme_root(),
		);

		foreach ( $this->provider_file_cases() as $label => $case ) {
			[ $base, $relative, $expected ] = $case;

			$this->assertSame(
				$expected,
				$this->invoke_guard( 'provider_keys_for_file', $roots[ $base ] . $relative ),
				"Unexpected extension keys for case: {$label}."
			);
		}
	}

	/**
	 * Cases for test_provider_keys_for_file: base directory ('plugin',
	 * 'mu-plugin' or 'theme'), path relative to it, and expected extension keys.
	 *
	 * @return array<string, array{0: string, 1: string, 2: list<string>}>
	 */
	private function provider_file_cases(): array {
		return array(
			'vendor directory' => array( 'plugin', '/seo-plugin/vendor/acme/ai-provider/src/Provider.php', array() ),
			'mu-plugin'        => array( 'mu-plugin', '/acme-provider.php', array( 'mu-plugin:acme-provider.php' ) ),
			'theme'            => array( 'theme', '/acme-theme/inc/class-acme-provider.php', array( 'theme:acme-theme' ) ),
		);
	}
}
