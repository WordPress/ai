<?php
/**
 * Integration tests for Upgrades.
 *
 * @package WordPress\AI\Tests\Integration\Admin
 */

namespace WordPress\AI\Tests\Integration\Admin;

use WP_UnitTestCase;
use WordPress\AI\Admin\Upgrades;

/**
 * Upgrades test case.
 *
 * @covers \WordPress\AI\Admin\Upgrades
 * @since 0.6.0
 */
class UpgradesTest extends WP_UnitTestCase {

	/**
	 * Cleans up options before each test.
	 *
	 * @since 0.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		delete_option( 'wpai_version' );
		delete_option( 'wpai_failed_upgrade_message' );
		delete_option( 'ai_experiments_enabled' );
		delete_option( 'ai_experiment_enabled' );
		delete_option( 'ai_experiment_excerpt-generation_enabled' );
		delete_option( 'wpai_features_enabled' );
		delete_option( 'wpai_feature_enabled' );
		delete_option( 'wpai_feature_excerpt-generation_enabled' );
		delete_option( 'wpai_global_toggle_removed' );
	}

	/**
	 * Cleans up options after each test.
	 *
	 * @since 0.6.0
	 */
	public function tearDown(): void {
		delete_option( 'wpai_version' );
		delete_option( 'wpai_failed_upgrade_message' );
		delete_option( 'ai_experiments_enabled' );
		delete_option( 'ai_experiment_enabled' );
		delete_option( 'ai_experiment_excerpt-generation_enabled' );
		delete_option( 'wpai_features_enabled' );
		delete_option( 'wpai_feature_enabled' );
		delete_option( 'wpai_feature_excerpt-generation_enabled' );
		delete_option( 'wpai_global_toggle_removed' );

		parent::tearDown();
	}

	/**
	 * Tests that do_upgrades() sets the version to WPAI_VERSION on a fresh
	 * install and clears a failed upgrade message on success, then skips all
	 * upgrades when already at the latest version.
	 *
	 * @since 0.6.0
	 */
	public function test_do_upgrades_fresh_install_and_current_version() {
		update_option(
			'wpai_failed_upgrade_message',
			array(
				'version' => '0.5.0',
				'error'   => 'Previous failure',
			)
		);

		Upgrades::do_upgrades();

		$this->assertEquals( WPAI_VERSION, get_option( 'wpai_version' ), 'Version should be set on fresh install.' );
		$this->assertFalse(
			get_option( 'wpai_failed_upgrade_message', false ),
			'Failed upgrade message should be cleared'
		);

		update_option( 'wpai_version', '99.0.0' );
		update_option( 'ai_experiment_excerpt-generation_enabled', '1' );

		Upgrades::do_upgrades();

		$this->assertEquals(
			'1',
			get_option( 'ai_experiment_excerpt-generation_enabled' ),
			'Old option should remain when skipped'
		);
		$this->assertNull(
			get_option( 'wpai_feature_excerpt-generation_enabled', null ),
			'New option should not be set when skipped'
		);
	}

	/**
	 * Tests that do_upgrades() migrates or repairs a legacy global option, and
	 * that the migrated global value carries through to the removal of the
	 * global toggle, so the enabled feature stays enabled.
	 *
	 * @dataProvider data_legacy_global_options
	 *
	 * @since 0.6.0
	 *
	 * @param string $version        Stored version, or '' for none.
	 * @param string $legacy_option  Legacy global option name.
	 * @param string $feature_option Feature option enabled before the upgrade.
	 */
	public function test_do_upgrades_migrates_legacy_global_option( string $version, string $legacy_option, string $feature_option ) {
		if ( '' !== $version ) {
			update_option( 'wpai_version', $version );
		}
		update_option( $legacy_option, '1' );
		update_option( $feature_option, '1' );

		Upgrades::do_upgrades();

		$this->assertTrue(
			(bool) get_option( 'wpai_feature_excerpt-generation_enabled' ),
			'An enabled feature should stay enabled when the legacy global option was on'
		);
		$this->assertFalse(
			get_option( 'wpai_features_enabled' ),
			'The global features option should be removed'
		);
		$this->assertNull(
			get_option( $legacy_option, null ),
			'Legacy global option should be deleted after migration'
		);
	}

	/**
	 * Data provider for test_do_upgrades_migrates_legacy_global_option.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function data_legacy_global_options(): array {
		return array(
			'legacy experiments option, no version' => array( '', 'ai_experiments_enabled', 'ai_experiment_excerpt-generation_enabled' ),
			'legacy experiments option from 0.9.0'  => array( '0.9.0', 'ai_experiments_enabled', 'wpai_feature_excerpt-generation_enabled' ),
			'singular feature option from 0.9.0'    => array( '0.9.0', 'wpai_feature_enabled', 'wpai_feature_excerpt-generation_enabled' ),
		);
	}

	/**
	 * Tests that init() doesn't throw errors and registers hooks.
	 *
	 * @since 0.6.0
	 */
	public function test_init_registers_admin_init_hook() {
		$upgrades = new Upgrades();
		$upgrades->init();

		$this->assertTrue( has_action( 'admin_init', array( $upgrades, 'do_upgrades' ) ) !== false );
		$this->assertTrue( has_action( 'admin_notices', array( $upgrades, 'failed_upgrade_notice' ) ) !== false );
	}

	/**
	 * Tests that failed_upgrade_notice() outputs nothing when there is no
	 * failure, clears invalid failure data, and outputs the error message.
	 *
	 * @since 0.6.0
	 */
	public function test_failed_upgrade_notice() {
		$upgrades = new Upgrades();

		ob_start();
		$upgrades->failed_upgrade_notice();
		$this->assertEmpty( ob_get_clean(), 'Nothing should be output without a failure.' );

		update_option(
			'wpai_failed_upgrade_message',
			array(
				'version' => '',
				'error'   => '',
			)
		);

		ob_start();
		$upgrades->failed_upgrade_notice();
		ob_end_clean();

		$this->assertFalse(
			get_option( 'wpai_failed_upgrade_message', false ),
			'Invalid failure data should be cleared'
		);

		update_option(
			'wpai_failed_upgrade_message',
			array(
				'version' => WPAI_VERSION,
				'error'   => 'Test upgrade failure',
			)
		);

		ob_start();
		$upgrades->failed_upgrade_notice();
		$output = ob_get_clean();

		$this->assertStringContainsString( WPAI_VERSION, $output );
		$this->assertStringContainsString( 'Test upgrade failure', $output );
	}
}
