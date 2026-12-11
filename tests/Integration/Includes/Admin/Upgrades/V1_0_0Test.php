<?php
/**
 * Integration tests for V1_0_0.
 *
 * @package WordPress\AI\Tests\Integration\Admin\Upgrades
 */

namespace WordPress\AI\Tests\Integration\Admin\Upgrades;

use WP_UnitTestCase;
use WordPress\AI\Admin\Upgrades\V1_0_0;

/**
 * V1_0_0 test case.
 *
 * @covers \WordPress\AI\Admin\Upgrades\V1_0_0
 * @since 1.0.0
 */
class V1_0_0Test extends WP_UnitTestCase {

	/**
	 * Removes options before each test.
	 *
	 * @since 1.0.0
	 */
	public function setUp(): void {
		parent::setUp();

		delete_option( 'wpai_version' );
		delete_option( 'ai_experiments_enabled' );
		delete_option( 'ai_experiment_enabled' );
		delete_option( 'wpai_features_enabled' );
		delete_option( 'wpai_feature_enabled' );
		delete_option( 'wpai_feature_review-notes_enabled' );
		delete_option( 'wpai_feature_editorial-notes_enabled' );
		delete_option( 'wpai_feature_refine-notes_enabled' );
		delete_option( 'wpai_feature_editorial-updates_enabled' );
	}

	/**
	 * Cleans up options after each test.
	 *
	 * @since 1.0.0
	 */
	public function tearDown(): void {
		delete_option( 'wpai_version' );
		delete_option( 'ai_experiments_enabled' );
		delete_option( 'ai_experiment_enabled' );
		delete_option( 'wpai_features_enabled' );
		delete_option( 'wpai_feature_enabled' );
		delete_option( 'wpai_feature_review-notes_enabled' );
		delete_option( 'wpai_feature_editorial-notes_enabled' );
		delete_option( 'wpai_feature_refine-notes_enabled' );
		delete_option( 'wpai_feature_editorial-updates_enabled' );

		parent::tearDown();
	}

	/**
	 * Tests that run() migrates the review-notes and refine-notes options to
	 * editorial-notes and editorial-updates in a single pass, deletes the old
	 * options, and returns true.
	 *
	 * @since 1.0.0
	 */
	public function test_run_migrates_both_options() {
		update_option( 'wpai_feature_review-notes_enabled', '1' );
		update_option( 'wpai_feature_refine-notes_enabled', '1' );

		$result = ( new V1_0_0( '' ) )->run();

		$this->assertTrue( $result, 'run() should return true on success.' );
		$this->assertEquals( '1', get_option( 'wpai_feature_editorial-notes_enabled' ) );
		$this->assertEquals( '1', get_option( 'wpai_feature_editorial-updates_enabled' ) );
		$this->assertNull( $this->get_option_from_db( 'wpai_feature_review-notes_enabled' ), 'Old review-notes option should be deleted after migration' );
		$this->assertNull( $this->get_option_from_db( 'wpai_feature_refine-notes_enabled' ), 'Old refine-notes option should be deleted after migration' );
	}

	/**
	 * Data provider for legacy global enabled option names.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_legacy_global_options(): array {
		return array(
			'legacy experiments option' => array( 'ai_experiments_enabled' ),
			'singular feature option'   => array( 'wpai_feature_enabled' ),
		);
	}

	/**
	 * Tests that run() repairs a legacy global enabled option into the current
	 * global features option and deletes it.
	 *
	 * @dataProvider data_legacy_global_options
	 *
	 * @since 1.0.0
	 *
	 * @param string $legacy_option The legacy global option name.
	 */
	public function test_run_repairs_legacy_global_option( string $legacy_option ) {
		update_option( $legacy_option, '1' );

		( new V1_0_0( '0.9.0' ) )->run();

		$this->assertEquals(
			'1',
			get_option( 'wpai_features_enabled' ),
			'Legacy global option should migrate to the current global features option'
		);
		$this->assertNull(
			$this->get_option_from_db( $legacy_option ),
			'Legacy global option should be deleted after migration'
		);
	}

	/**
	 * Tests that run() neither overwrites the current global enabled option nor
	 * repairs an empty legacy global option, leaving the legacy option in place.
	 *
	 * @since 1.0.0
	 */
	public function test_run_skips_legacy_global_repair_when_current_set_or_legacy_empty() {
		update_option( 'ai_experiments_enabled', '1' );
		add_option( 'wpai_features_enabled', false );

		( new V1_0_0( '0.9.0' ) )->run();

		$this->assertFalse(
			get_option( 'wpai_features_enabled' ),
			'Current global features option should not be overwritten by stale legacy values'
		);
		$this->assertEquals(
			'1',
			get_option( 'ai_experiments_enabled' ),
			'Legacy option should remain when migration is skipped'
		);

		delete_option( 'wpai_features_enabled' );
		update_option( 'ai_experiments_enabled', '' );

		( new V1_0_0( '0.9.0' ) )->run();

		$this->assertNull(
			$this->get_option_from_db( 'wpai_features_enabled' ),
			'Current global features option should not be written for empty legacy values'
		);
		$this->assertEquals(
			'',
			get_option( 'ai_experiments_enabled' ),
			'Empty legacy option should remain when migration is skipped'
		);
	}

	/**
	 * Tests that run() skips the notes migration on a fresh install, for empty
	 * old values, when the new option already has a value, and when the version
	 * is already at target.
	 *
	 * @since 1.0.0
	 */
	public function test_run_skips_notes_migration() {
		( new V1_0_0( '' ) )->run();

		$this->assertNull( $this->get_option_from_db( 'wpai_feature_editorial-notes_enabled' ), 'editorial-notes option should not be written on fresh install' );
		$this->assertNull( $this->get_option_from_db( 'wpai_feature_editorial-updates_enabled' ), 'editorial-updates option should not be written on fresh install' );

		update_option( 'wpai_feature_review-notes_enabled', '' );

		( new V1_0_0( '' ) )->run();

		$this->assertNull( $this->get_option_from_db( 'wpai_feature_editorial-notes_enabled' ), 'New option should not be set when old option is empty string' );

		update_option( 'wpai_feature_review-notes_enabled', '1' );
		update_option( 'wpai_feature_editorial-notes_enabled', 'already-set' );

		( new V1_0_0( '' ) )->run();

		$this->assertEquals( 'already-set', get_option( 'wpai_feature_editorial-notes_enabled' ), 'New option should not be overwritten' );
		$this->assertEquals( '1', get_option( 'wpai_feature_review-notes_enabled' ), 'Old option should remain when migration is skipped' );

		delete_option( 'wpai_feature_editorial-notes_enabled' );
		update_option( 'wpai_feature_refine-notes_enabled', '1' );

		( new V1_0_0( '1.0.0' ) )->run();

		$this->assertNull( $this->get_option_from_db( 'wpai_feature_editorial-notes_enabled' ), 'Should not migrate when version is already current' );
		$this->assertNull( $this->get_option_from_db( 'wpai_feature_editorial-updates_enabled' ), 'Should not migrate when version is already current' );
	}

	/**
	 * Returns the raw option value directly from the database, bypassing all filters.
	 *
	 * Returns null if the option row does not exist.
	 *
	 * @since 1.0.0
	 *
	 * @param string $option_name The option name to look up.
	 * @return string|null The raw value, or null if the row is absent.
	 */
	private function get_option_from_db( string $option_name ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				$option_name
			)
		);
	}
}
