<?php
/**
 * Integration tests for the Custom_Abilities experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\Custom_Abilities;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Custom_Abilities\Custom_Abilities;
use WordPress\AI\Experiments\Experiment_Category;

/**
 * Custom_Abilities experiment test case.
 *
 * @since 1.3.0
 */
class Custom_AbilitiesTest extends WP_UnitTestCase {

	/**
	 * Tear down test case.
	 *
	 * @since 1.3.0
	 */
	public function tearDown(): void {
		delete_option( 'wpai_feature_custom-abilities_enabled' );
		parent::tearDown();
	}

	/**
	 * Tests the experiment id, metadata, and enabled state, and that the experiment is disabled when its
	 * own toggle is off.
	 *
	 * @since 1.3.0
	 * @since 1.4.0 Covers the individual toggle.
	 */
	public function test_experiment_registration(): void {
		update_option( 'wpai_feature_custom-abilities_enabled', true );

		$experiment = new Custom_Abilities();

		$this->assertSame( 'custom-abilities', $experiment->get_id(), 'Experiment ID.' );
		$this->assertSame( 'Custom Abilities', $experiment->get_label(), 'Experiment label.' );
		$this->assertSame( Experiment_Category::ADMIN, $experiment->get_category(), 'Experiment category.' );
		$this->assertNotEmpty( $experiment->get_description(), 'Experiment description.' );
		$this->assertTrue( $experiment->is_enabled(), 'Experiment is enabled.' );

		update_option( 'wpai_feature_custom-abilities_enabled', false );

		$this->assertFalse( ( new Custom_Abilities() )->is_enabled(), 'The experiment is disabled when its own toggle is off.' );
	}
}
