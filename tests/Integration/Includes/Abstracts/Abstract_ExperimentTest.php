<?php
/**
 * Integration tests for the Abstract_Feature class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abstracts
 */

namespace WordPress\AI\Tests\Integration\Includes\Abstracts;

use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Features\Feature_Category;

/**
 * Test experiment with an explicit category.
 *
 * @since 0.4.0
 */
class Test_Categorized_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-categorized';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Test Categorized',
			'description' => 'Test experiment with explicit category',
			'category'    => Experiment_Category::EDITOR,
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 0.4.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Test experiment without a category key in metadata.
 *
 * @since 0.4.0
 */
class Test_Uncategorized_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-uncategorized';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Test Uncategorized',
			'description' => 'Test experiment without category key',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 0.4.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Mock categorised experiment for get_stability test
 *
 * @since 0.4.0
 */
class Mock_Custom_Stability_Experiment extends Test_Uncategorized_Experiment {
	/**
	 * @return string
	 */
	public static function get_id(): string {
		return 'test-custom-stability';
	}

	/**
	 * @return array
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Test Custom Stability',
			'description' => 'Test description',
			'stability'   => 'stable',
		);
	}
}

/**
 * Mock experiment with custom capability metadata.
 *
 * @since 0.9.0
 */
class Mock_Custom_Capability_Experiment extends Test_Uncategorized_Experiment {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-custom-capability';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Test Custom Capability',
			'description' => 'Test description',
			'capability'  => 'none',
		);
	}
}

/**
 * Mock experiment with usage metadata.
 *
 * @since 1.5.0
 */
class Mock_Usage_Experiment extends Test_Uncategorized_Experiment {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-usage';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Test Usage',
			'description' => 'Test description',
			'usage'       => array(
				'trigger'  => 'automatic',
				'runs'     => 'On each new comment',
				'sends'    => 'Comment text',
				'requests' => 'One request per comment',
			),
		);
	}
}

/**
 * Mock experiment with usage details instead of requests.
 *
 * @since 1.5.0
 */
class Mock_Details_Usage_Experiment extends Test_Uncategorized_Experiment {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-details-usage';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Test Details Usage',
			'description' => 'Test description',
			'usage'       => array(
				'trigger' => 'none',
				'runs'    => 'On each upload',
				'sends'   => 'Nothing',
				'details' => 'Stores data with each image',
			),
		);
	}
}

/**
 * Mock experiment with invalid usage metadata.
 *
 * @since 1.5.0
 */
class Mock_Invalid_Usage_Experiment extends Test_Uncategorized_Experiment {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-invalid-usage';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Test Invalid Usage',
			'description' => 'Test description',
			'usage'       => array(
				'trigger' => 'sometimes',
				'runs'    => 'When you click Generate',
				'sends'   => array( 'not a string' ),
			),
		);
	}
}

/**
 * Test experiment with an empty string category.
 *
 * @since 0.4.0
 */
class Test_Empty_Category_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-empty-category';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Test Empty Category',
			'description' => 'Test experiment with empty string category',
			'category'    => '',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 0.4.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Test feature with custom settings fields.
 *
 * @since 0.7.0
 */
class Test_Feature_With_Settings extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-with-settings';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Test With Settings',
			'description' => 'Test feature with custom settings fields',
			'category'    => Experiment_Category::EDITOR,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}

	/**
	 * {@inheritDoc}
	 */
	public function get_settings_fields(): array {
		return array(
			array(
				'id'       => 'color',
				'label'    => 'Color',
				'type'     => 'text',
				'default'  => 'blue',
				'elements' => array(
					array(
						'value' => 'blue',
						'label' => 'Blue',
					),
					array(
						'value' => 'red',
						'label' => 'Red',
					),
				),
			),
			array(
				'id'      => 'count',
				'label'   => 'Count',
				'type'    => 'integer',
				'default' => 3,
			),
		);
	}
}

/**
 * Abstract_Feature test case.
 *
 * @since 0.4.0
 */
class Abstract_FeatureTest extends WP_UnitTestCase {

	/**
	 * Set up test case.
	 *
	 * @since 0.4.0
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'wpai_feature_test-categorized_enabled', true );
		update_option( 'wpai_feature_test-uncategorized_enabled', true );
		update_option( 'wpai_feature_test-empty-category_enabled', true );
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.4.0
	 */
	public function tearDown(): void {
		delete_option( 'wpai_feature_test-categorized_enabled' );
		delete_option( 'wpai_feature_test-uncategorized_enabled' );
		delete_option( 'wpai_feature_test-empty-category_enabled' );
		remove_all_filters( 'wpai_feature_test-categorized_enabled' );
		parent::tearDown();
	}

	/**
	 * Tests the metadata getters fall back to their defaults when metadata keys are absent or empty.
	 *
	 * @since 0.4.0
	 */
	public function test_metadata_getters_default_when_missing(): void {
		$experiment = new Test_Uncategorized_Experiment();

		$this->assertSame(
			Feature_Category::OTHER,
			$experiment->get_category(),
			'get_category() should return OTHER when no category key is present in metadata'
		);
		$this->assertSame(
			Feature_Category::OTHER,
			( new Test_Empty_Category_Experiment() )->get_category(),
			'get_category() should return OTHER when category is an empty string'
		);
		$this->assertEquals( 'experimental', $experiment->get_stability(), 'Default stability should be experimental' );
		$this->assertSame(
			'text_generation',
			$experiment->get_capability(),
			'get_capability() should return text_generation when no capability key is present in metadata'
		);
		$this->assertSame( array(), $experiment->get_usage(), 'get_usage() should return an empty array when no usage key is present.' );
		$this->assertSame( array(), $experiment->get_preloaded_options(), 'No options should be preloaded by default.' );
		$this->assertSame(
			array(),
			$experiment->get_settings_fields(),
			'get_settings_fields() should return an empty array by default'
		);
		$this->assertSame(
			array(),
			$experiment->get_settings_fields_metadata(),
			'get_settings_fields_metadata() should return an empty array when no fields are defined'
		);
	}

	/**
	 * Tests the metadata getters return, and normalize, the values declared in load_metadata().
	 *
	 * @since 0.4.0
	 */
	public function test_metadata_getters_return_declared_values(): void {
		$this->assertSame(
			Experiment_Category::EDITOR,
			( new Test_Categorized_Experiment() )->get_category(),
			'get_category() should return the category declared in load_metadata()'
		);
		$this->assertEquals( 'stable', ( new Mock_Custom_Stability_Experiment() )->get_stability(), 'Custom stability should be returned from metadata' );
		$this->assertSame(
			'none',
			( new Mock_Custom_Capability_Experiment() )->get_capability(),
			'get_capability() should return the capability declared in load_metadata()'
		);
		$this->assertSame(
			array(
				'trigger'  => 'automatic',
				'runs'     => 'On each new comment',
				'sends'    => 'Comment text',
				'requests' => 'One request per comment',
				'details'  => '',
			),
			( new Mock_Usage_Experiment() )->get_usage(),
			'get_usage() should return the values declared in metadata.'
		);
		$this->assertSame(
			array(
				'trigger'  => 'none',
				'runs'     => 'On each upload',
				'sends'    => 'Nothing',
				'requests' => '',
				'details'  => 'Stores data with each image',
			),
			( new Mock_Details_Usage_Experiment() )->get_usage(),
			'get_usage() should return details for features that make no AI requests.'
		);
		$this->assertSame(
			array(
				'trigger'  => 'on_demand',
				'runs'     => 'When you click Generate',
				'sends'    => '',
				'requests' => '',
				'details'  => '',
			),
			( new Mock_Invalid_Usage_Experiment() )->get_usage(),
			'get_usage() should normalize an unknown trigger and non-string values.'
		);
	}

	/**
	 * Tests that the category constants keep their stored string values.
	 *
	 * @since 0.4.0
	 */
	public function test_category_constant_values(): void {
		$this->assertSame( 'editor', Experiment_Category::EDITOR, 'EDITOR should be "editor".' );
		$this->assertSame( 'admin', Experiment_Category::ADMIN, 'ADMIN should be "admin".' );
		$this->assertSame( 'other', Feature_Category::OTHER, 'OTHER should be "other".' );
	}

	/**
	 * Tests that the deprecated is_globally_enabled() always returns true.
	 *
	 * @since 1.4.0
	 */
	public function test_is_globally_enabled_is_deprecated_and_returns_true(): void {
		$this->setExpectedDeprecated( 'WordPress\\AI\\Abstracts\\Abstract_Feature::is_globally_enabled' );

		$experiment = new Test_Categorized_Experiment();

		$this->assertTrue( $experiment->is_globally_enabled() );
	}

	/**
	 * Tests that is_enabled() follows the individual toggle only and ignores a leftover
	 * legacy global option, and that is_individually_enabled() applies the feature enabled filter.
	 *
	 * @since 1.0.1
	 */
	public function test_is_enabled_follows_individual_toggle_and_filter(): void {
		update_option( 'wpai_features_enabled', false );
		update_option( 'wpai_feature_test-categorized_enabled', true );

		$experiment = new Test_Categorized_Experiment();

		$this->assertTrue( $experiment->is_individually_enabled(), 'The individual toggle should enable the feature.' );
		$this->assertTrue( $experiment->is_enabled(), 'The legacy global option should be ignored.' );

		delete_option( 'wpai_features_enabled' );

		update_option( 'wpai_feature_test-categorized_enabled', false );
		add_filter( 'wpai_feature_test-categorized_enabled', '__return_true' );

		$this->assertTrue( $experiment->is_individually_enabled(), 'The feature enabled filter should be applied.' );
	}

	/**
	 * Tests that get_settings_fields() returns declared fields, and that
	 * get_settings_fields_metadata() resolves short IDs to full option names
	 * while preserving other field properties.
	 *
	 * @since 0.7.0
	 */
	public function test_get_settings_fields_and_metadata(): void {
		$feature = new Test_Feature_With_Settings();
		$fields  = $feature->get_settings_fields();

		$this->assertCount( 2, $fields, 'Should return two settings fields' );
		$this->assertSame( 'color', $fields[0]['id'], 'First field should have short id "color"' );
		$this->assertSame( 'count', $fields[1]['id'], 'Second field should have short id "count"' );
		$this->assertSame( 'text', $fields[0]['type'], 'First field type should be text.' );
		$this->assertSame( 'integer', $fields[1]['type'], 'Second field type should be integer.' );

		$fields = $feature->get_settings_fields_metadata();

		$this->assertCount( 2, $fields, 'Metadata should return two settings fields' );
		$this->assertSame(
			'wpai_feature_test-with-settings_field_color',
			$fields[0]['id'],
			'First field id should be resolved to full option name'
		);
		$this->assertSame(
			'wpai_feature_test-with-settings_field_count',
			$fields[1]['id'],
			'Second field id should be resolved to full option name'
		);
		$this->assertSame( 'Color', $fields[0]['label'], 'First field label should be preserved.' );
		$this->assertSame( 'text', $fields[0]['type'], 'First field type should be preserved.' );
		$this->assertSame( 'blue', $fields[0]['default'], 'First field default should be preserved.' );
		$this->assertCount( 2, $fields[0]['elements'], 'First field elements should be preserved.' );
		$this->assertSame( 'blue', $fields[0]['elements'][0]['value'], 'First element value should be preserved.' );
		$this->assertSame( 'red', $fields[0]['elements'][1]['value'], 'Second element value should be preserved.' );
		$this->assertSame( 'Count', $fields[1]['label'], 'Second field label should be preserved.' );
		$this->assertSame( 'integer', $fields[1]['type'], 'Second field type should be preserved.' );
		$this->assertSame( 3, $fields[1]['default'], 'Second field default should be preserved.' );
	}
}
