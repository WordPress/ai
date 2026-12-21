<?php
/**
 * Integration tests for the MCP Adapter Plugin_Installer class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\MCP_Adapter
 */

namespace WordPress\AI\Tests\Integration\Experiments\MCP_Adapter;

use WP_UnitTestCase;
use WordPress\AI\Experiments\MCP_Adapter\Plugin_Installer;

/**
 * Plugin_Installer test case.
 */
class Plugin_InstallerTest extends WP_UnitTestCase {
	/**
	 * Creates a user allowed to install and activate plugins.
	 *
	 * Multisite never installs automatically, so tests that need an attempt
	 * are single-site only.
	 *
	 * @return int The user id.
	 */
	private function create_installer_user(): int {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Multisite never installs automatically.' );
		}

		return self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function tearDown(): void {
		delete_option( Plugin_Installer::HANDLED_OPTION );
		remove_all_filters( 'wpai_mcp_adapter_plugin_slug' );
		remove_all_filters( 'wpai_pre_mcp_adapter_autoinstall' );
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Clears the enable-cycle state and attempt filters between scenarios in one test.
	 */
	private function reset_attempts(): void {
		delete_option( Plugin_Installer::HANDLED_OPTION );
		remove_all_filters( 'wpai_pre_mcp_adapter_autoinstall' );
	}

	/**
	 * Counts attempts by short-circuiting the actual install.
	 *
	 * @param mixed $result The result each attempt should report.
	 * @return callable(): int Callback returning the attempt count.
	 */
	private function count_attempts( $result ): callable {
		$attempts = 0;
		add_filter(
			'wpai_pre_mcp_adapter_autoinstall',
			static function () use ( &$attempts, $result ) {
				++$attempts;
				return $result;
			}
		);

		return static function () use ( &$attempts ): int {
			return $attempts;
		};
	}

	/**
	 * Tests that the plugin state reports a missing plugin, and reports an in-flight claim
	 * as running (not done or failed) but a stale crashed claim as not running.
	 *
	 * The single-file plugin case lives in test_get_state_matches_single_file_plugin(),
	 * which skips without hello.php: a skipped test's assertions and coverage are dropped.
	 */
	public function test_get_state(): void {
		// Tests that the plugin state reports a missing plugin.
		$state = Plugin_Installer::get_state();

		$this->assertSame( 'mcp-adapter', $state['slug'] );
		$this->assertSame( 'missing', $state['status'] );
		$this->assertNull( $state['file'] );

		// Tests that an in-flight claim is reported as running, not as done or failed.
		update_option( Plugin_Installer::HANDLED_OPTION, 'running:' . time(), true );

		$state = Plugin_Installer::get_state();

		$this->assertTrue( $state['autoinstall_running'] );
		$this->assertTrue( $state['autoinstall_handled'] );
		$this->assertNull( $state['autoinstall_error'] );

		// Tests that a stale crashed claim is not reported as running.
		update_option( Plugin_Installer::HANDLED_OPTION, 'running:' . ( time() - HOUR_IN_SECONDS ), true );

		$state = Plugin_Installer::get_state();

		$this->assertFalse( $state['autoinstall_running'], 'A claim old enough to assume a crash is not in progress.' );
		$this->assertNull( $state['autoinstall_error'] );
	}

	/**
	 * Tests that a single-file plugin matching the slug is detected.
	 */
	public function test_get_state_matches_single_file_plugin(): void {
		if ( ! file_exists( WP_PLUGIN_DIR . '/hello.php' ) ) {
			$this->markTestSkipped( 'Requires the bundled hello.php single-file plugin.' );
		}

		add_filter(
			'wpai_mcp_adapter_plugin_slug',
			static function (): string {
				return 'hello';
			}
		);

		$state = Plugin_Installer::get_state();

		$this->assertSame( 'hello.php', $state['file'], 'A main file named after the slug should match even outside a slug directory.' );
		$this->assertNotSame( 'missing', $state['status'] );
	}

	/**
	 * Tests that users without install capability, AJAX requests and the network admin never
	 * trigger or consume an attempt, and that a site-wide install lockdown stops the
	 * per-request checks.
	 */
	public function test_no_attempt_in_unsuitable_requests(): void {
		// Tests that users without install capability never trigger or consume an attempt.
		$installer_id = $this->create_installer_user();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$attempts = $this->count_attempts( true );

		( new Plugin_Installer() )->maybe_install_and_activate();

		$this->assertSame( 0, $attempts(), 'Users without install_plugins must not trigger an install.' );
		$this->assertFalse( get_option( Plugin_Installer::HANDLED_OPTION ), 'An incapable visit must not consume the enable-cycle attempt.' );

		// A capable user afterwards still gets the attempt.
		wp_set_current_user( $installer_id );
		( new Plugin_Installer() )->maybe_install_and_activate();
		$this->assertSame( 1, $attempts() );

		$this->reset_attempts();

		// Tests that no attempt runs during AJAX requests.
		wp_set_current_user( $this->create_installer_user() );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$attempts = $this->count_attempts( true );

		( new Plugin_Installer() )->maybe_install_and_activate();

		remove_filter( 'wp_doing_ajax', '__return_true' );

		$this->assertSame( 0, $attempts(), 'Blocking installs must not run inside AJAX/heartbeat requests.' );
		$this->assertFalse( get_option( Plugin_Installer::HANDLED_OPTION ), 'An AJAX request must not consume the attempt.' );

		$this->reset_attempts();

		// Tests that no attempt runs in the network admin.
		wp_set_current_user( $this->create_installer_user() );
		set_current_screen( 'plugins-network' );
		$attempts = $this->count_attempts( true );

		( new Plugin_Installer() )->maybe_install_and_activate();

		set_current_screen( 'front' );

		$this->assertSame( 0, $attempts(), 'Network admin requests must not trigger a site-level install.' );
		$this->assertFalse( get_option( Plugin_Installer::HANDLED_OPTION ) );

		$this->reset_attempts();

		// Tests that a site-wide install lockdown stops the per-request checks.
		wp_set_current_user( $this->create_installer_user() );
		add_filter( 'file_mod_allowed', '__return_false' );
		$attempts = $this->count_attempts( true );

		( new Plugin_Installer() )->maybe_install_and_activate();

		remove_filter( 'file_mod_allowed', '__return_false' );

		$this->assertSame( 0, $attempts() );
		$state = Plugin_Installer::get_state();
		$this->assertTrue( $state['autoinstall_handled'], 'A permanent lockdown should stop repeated checks.' );
		$this->assertNotNull( $state['autoinstall_error'], 'The lockdown should be surfaced, not presented as success.' );
	}

	/**
	 * Tests that only one attempt happens per enable cycle, recording a failure; that a
	 * successful attempt marks the cycle handled with no error; and that a filter blocking the
	 * install, or a failure without a message, is recorded as a failure rather than success.
	 */
	public function test_attempt_outcomes(): void {
		// Tests that only one attempt happens per enable cycle, even after failure.
		wp_set_current_user( $this->create_installer_user() );
		$attempts = $this->count_attempts( new \WP_Error( 'install_failed', 'Simulated failure.' ) );

		$installer = new Plugin_Installer();
		$installer->maybe_install_and_activate();
		$installer->maybe_install_and_activate();

		$this->assertSame( 1, $attempts(), 'The attempt must run once per enable cycle, not per admin_init.' );
		$this->assertSame( 'Simulated failure.', get_option( Plugin_Installer::HANDLED_OPTION ) );
		$this->assertSame( 'Simulated failure.', Plugin_Installer::get_state()['autoinstall_error'] );

		$this->reset_attempts();

		// Tests that a successful attempt marks the cycle handled with no error.
		wp_set_current_user( $this->create_installer_user() );
		$attempts = $this->count_attempts( true );

		$installer = new Plugin_Installer();
		$installer->maybe_install_and_activate();
		$installer->maybe_install_and_activate();

		$this->assertSame( 1, $attempts() );
		$this->assertSame( '1', get_option( Plugin_Installer::HANDLED_OPTION ) );
		$this->assertNull( Plugin_Installer::get_state()['autoinstall_error'] );

		$this->reset_attempts();

		// Tests that a filter blocking the install is recorded as a failure, not success.
		wp_set_current_user( $this->create_installer_user() );
		add_filter( 'wpai_pre_mcp_adapter_autoinstall', '__return_false' );

		( new Plugin_Installer() )->maybe_install_and_activate();

		$state = Plugin_Installer::get_state();
		$this->assertTrue( $state['autoinstall_handled'] );
		$this->assertNotNull( $state['autoinstall_error'], 'A blocked install must not be presented as success.' );

		$this->reset_attempts();

		// Tests that a failure without a message still reads as a failure.
		wp_set_current_user( $this->create_installer_user() );
		$this->count_attempts( new \WP_Error( 'install_failed' ) );

		( new Plugin_Installer() )->maybe_install_and_activate();

		$state = Plugin_Installer::get_state();
		$this->assertTrue( $state['autoinstall_handled'] );
		$this->assertNotNull( $state['autoinstall_error'], 'A failure with an empty message must not be presented as success.' );
	}

	/**
	 * Tests that a stale in-flight claim does not block the attempt forever, while a fresh
	 * claim blocks concurrent attempts.
	 */
	public function test_running_claims(): void {
		// Tests that a stale in-flight claim does not block the attempt forever.
		wp_set_current_user( $this->create_installer_user() );
		update_option( Plugin_Installer::HANDLED_OPTION, 'running:' . ( time() - HOUR_IN_SECONDS ), false );
		$attempts = $this->count_attempts( true );

		( new Plugin_Installer() )->maybe_install_and_activate();

		$this->assertSame( 1, $attempts(), 'A claim left behind by a crashed attempt must not disable the installer forever.' );
		$this->assertSame( '1', get_option( Plugin_Installer::HANDLED_OPTION ) );

		$this->reset_attempts();

		// Tests that a fresh in-flight claim blocks concurrent attempts.
		wp_set_current_user( $this->create_installer_user() );
		update_option( Plugin_Installer::HANDLED_OPTION, 'running:' . time(), false );
		$attempts = $this->count_attempts( true );

		( new Plugin_Installer() )->maybe_install_and_activate();

		$this->assertSame( 0, $attempts(), 'A fresh claim means another request is installing right now.' );
	}

	/**
	 * Tests that a super admin's site-level visit never installs on Multisite.
	 */
	public function test_no_attempt_on_multisite() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );
		$attempts = $this->count_attempts( true );

		( new Plugin_Installer() )->maybe_install_and_activate();

		$this->assertSame( 0, $attempts(), 'A site administrator\'s enable must not install in a super admin\'s session.' );
		$this->assertNotNull( Plugin_Installer::get_state()['autoinstall_error'], 'The screen should explain why nothing was installed.' );
	}

	/**
	 * Tests that corrupted non-scalar override values never fatal.
	 */
	public function test_corrupted_override_values_are_handled() {
		update_option(
			\WordPress\AI\Experiments\MCP_Adapter\Exposure_Overrides::OPTION_NAME,
			array(
				'ai/get-post'    => array( 'oops' ),
				'ai/delete-post' => (object) array( 'oops' => true ),
			)
		);

		$overrides = \WordPress\AI\Experiments\MCP_Adapter\Exposure_Overrides::get_overrides();

		$this->assertIsBool( $overrides['ai/get-post'] );
		$this->assertIsBool( $overrides['ai/delete-post'] );

		delete_option( \WordPress\AI\Experiments\MCP_Adapter\Exposure_Overrides::OPTION_NAME );
	}

	/**
	 * Tests that disabling the experiment re-arms the attempt, while a truthy re-save of the
	 * experiment option keeps the cycle handled.
	 */
	public function test_experiment_toggle_rearms_attempt(): void {
		// Tests that disabling the experiment re-arms the attempt.
		wp_set_current_user( $this->create_installer_user() );
		$attempts = $this->count_attempts( true );

		$installer = new Plugin_Installer();
		$installer->init();
		$installer->maybe_install_and_activate();

		do_action( 'update_option_wpai_feature_mcp-adapter_enabled', '1', '', 'wpai_feature_mcp-adapter_enabled' );
		$installer->maybe_install_and_activate();

		$this->assertSame( 2, $attempts(), 'Toggling the experiment off must re-arm the attempt for the next enable.' );

		$this->reset_attempts();

		// Tests that a truthy re-save of the experiment option keeps the cycle handled.
		wp_set_current_user( $this->create_installer_user() );
		$attempts = $this->count_attempts( true );

		$installer = new Plugin_Installer();
		$installer->init();
		$installer->maybe_install_and_activate();

		do_action( 'update_option_wpai_feature_mcp-adapter_enabled', '1', '1', 'wpai_feature_mcp-adapter_enabled' );
		$installer->maybe_install_and_activate();

		$this->assertSame( 1, $attempts(), 'A truthy re-save is not a disable and must not re-arm the attempt.' );
	}
}
