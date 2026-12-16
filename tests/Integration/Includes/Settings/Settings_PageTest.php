<?php
/**
 * Integration tests for the Settings_Page class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Settings
 */

namespace WordPress\AI\Tests\Integration\Includes\Settings;

use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Experiments\Title_Generation\Title_Generation;
use WordPress\AI\Features\Feature_Category;
use WordPress\AI\Features\Image_Generation\Image_Generation;
use WordPress\AI\Features\Registry;
use WordPress\AI\Settings\Settings_Page;

/**
 * Stub feature for testing with a known category.
 */
class Stub_Editor_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'stub-editor';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Stub Editor Feature',
			'description' => 'An editor feature for testing.',
			'category'    => Experiment_Category::EDITOR,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Stub feature with a custom AI capability.
 */
class Stub_Image_Capability_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'stub-image-capability';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Stub Image Capability',
			'description' => 'A feature with a custom capability.',
			'category'    => Experiment_Category::EDITOR,
			'capability'  => 'image_generation',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Stub feature for admin category.
 */
class Stub_Admin_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'stub-admin';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Stub Admin Feature',
			'description' => 'An admin feature for testing.',
			'category'    => Experiment_Category::ADMIN,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Stub feature with an unknown category.
 */
class Stub_Custom_Category_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'stub-custom';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Stub Custom Feature',
			'description' => 'A feature with an unknown category.',
			'category'    => 'custom-category',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Stub feature with an empty category (should fall back to OTHER).
 */
class Stub_No_Category_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'stub-no-category';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Stub No Category',
			'description' => 'A feature without a category.',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Stub feature with custom settings fields.
 */
class Stub_Feature_With_Settings extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'stub-with-settings';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Stub With Settings',
			'description' => 'A feature with custom settings.',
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
				'id'       => 'mode',
				'label'    => 'Mode',
				'type'     => 'text',
				'default'  => 'auto',
				'elements' => array(
					array(
						'value' => 'auto',
						'label' => 'Auto',
					),
					array(
						'value' => 'manual',
						'label' => 'Manual',
					),
				),
			),
			array(
				'id'      => 'limit',
				'label'   => 'Limit',
				'type'    => 'integer',
				'default' => 10,
			),
		);
	}
}

/**
 * Stub feature with HTML in its description.
 */
class Stub_HTML_Description_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'stub-html-desc';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'HTML Description Feature',
			'description' => 'A <strong>bold</strong> feature with <em>emphasis</em>.',
			'category'    => Experiment_Category::EDITOR,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Tests for get_settings_feature_metadata().
 *
 * @since 0.6.0
 */
class Settings_PageTest extends WP_UnitTestCase {
	/**
	 * Registry instance.
	 *
	 * @var \WordPress\AI\Features\Registry
	 */
	private Registry $registry;

	/**
	 * {@inheritDoc}
	 */
	public function setUp(): void {
		parent::setUp();
		$this->registry = new Registry();
	}

	/**
	 * {@inheritDoc}
	 */
	public function tearDown(): void {
		remove_all_filters( 'wpai_settings_feature_groups' );
		remove_all_filters( 'wpai_settings_feature_metadata' );
		remove_all_filters( 'wp_redirect' );
		$_GET = array();
		parent::tearDown();
	}

	private function get_settings_feature_metadata( Registry $registry ): array {
		$method = new \ReflectionMethod( Settings_Page::class, 'get_settings_feature_metadata' );
		$method->setAccessible( true );
		return $method->invoke( null, $registry );
	}

	/**
	 * Test that an empty registry returns empty groups and features, and that a
	 * single feature produces the correct metadata structure with only its own
	 * category as a group.
	 */
	public function test_single_feature_produces_correct_metadata() {
		$result = $this->get_settings_feature_metadata( $this->registry );

		$this->assertSame( array(), $result['groups'], 'Empty registry should have no groups.' );
		$this->assertSame( array(), $result['features'], 'Empty registry should have no features.' );

		$this->registry->register_feature( new Stub_Editor_Feature() );

		$result = $this->get_settings_feature_metadata( $this->registry );

		$this->assertCount( 1, $result['features'] );
		$this->assertCount( 1, $result['groups'], 'Only categories with registered features appear as groups.' );

		$feature = $result['features'][0];
		$this->assertSame( 'stub-editor', $feature['id'] );
		$this->assertSame( 'wpai_feature_stub-editor_enabled', $feature['settingName'] );
		$this->assertSame( 'Stub Editor Feature', $feature['label'] );
		$this->assertSame( 'An editor feature for testing.', $feature['description'] );
		$this->assertSame( Experiment_Category::EDITOR, $feature['category'] );
		$this->assertSame( 'text_generation', $feature['capability'] );
		$this->assertSame( array(), $feature['usage'] );
		$this->assertSame( '', $feature['docsUrl'], 'Features registered outside the plugin should not link to its docs' );
		$this->assertArrayHasKey( 'settingsFields', $feature );
		$this->assertSame( array(), $feature['settingsFields'], 'Feature without custom settings should have empty settingsFields' );

		$group = $result['groups'][0];
		$this->assertSame( Experiment_Category::EDITOR, $group['id'] );
		$this->assertSame( 'Editor Experiments', $group['label'] );
		$this->assertArrayNotHasKey( 'order', $group, 'Order should be stripped from output' );
	}

	/**
	 * Test that the plugin's own Experiments and Features link to their docs.
	 */
	public function test_built_in_features_link_to_their_docs() {
		$this->registry->register_feature( new Title_Generation() );
		$this->registry->register_feature( new Image_Generation() );

		$result     = $this->get_settings_feature_metadata( $this->registry );
		$docs_by_id = array_column( $result['features'], 'docsUrl', 'id' );

		$this->assertSame(
			'https://github.com/WordPress/ai/blob/trunk/docs/experiments/title-generation.md#at-a-glance',
			$docs_by_id['title-generation']
		);
		$this->assertSame(
			'https://github.com/WordPress/ai/blob/trunk/docs/features/image-generation.md#at-a-glance',
			$docs_by_id['image-generation']
		);
	}

	/**
	 * Test that groups are sorted by order, that features in the same category
	 * share a single group, and that HTML is stripped from descriptions.
	 */
	public function test_groups_are_sorted_and_shared() {
		$this->registry->register_feature( new Stub_Admin_Feature() );
		$this->registry->register_feature( new Stub_Editor_Feature() );
		$this->registry->register_feature( new Stub_HTML_Description_Feature() );

		$result = $this->get_settings_feature_metadata( $this->registry );

		$this->assertCount( 3, $result['features'] );
		$this->assertCount( 2, $result['groups'], 'Features in the same category share a group.' );
		// Editor (order 10) should come before Admin (order 20).
		$this->assertSame( Experiment_Category::EDITOR, $result['groups'][0]['id'] );
		$this->assertSame( Experiment_Category::ADMIN, $result['groups'][1]['id'] );

		$descriptions = array_column( $result['features'], 'description', 'id' );
		$this->assertSame( 'A bold feature with emphasis.', $descriptions['stub-html-desc'], 'HTML should be stripped from descriptions.' );
	}

	/**
	 * Test that an unknown category creates a dynamic group, that a feature
	 * without a category falls back to OTHER, and that a custom capability is
	 * passed through.
	 */
	public function test_unknown_and_missing_categories_and_custom_capability() {
		$this->registry->register_feature( new Stub_Custom_Category_Feature() );
		$this->registry->register_feature( new Stub_No_Category_Feature() );
		$this->registry->register_feature( new Stub_Image_Capability_Feature() );

		$result   = $this->get_settings_feature_metadata( $this->registry );
		$groups   = array_column( $result['groups'], null, 'id' );
		$features = array_column( $result['features'], null, 'id' );

		$this->assertCount( 3, $groups );

		$this->assertSame( 'Custom Category', $groups['custom-category']['label'], 'Unknown category creates a dynamic group.' );
		$this->assertSame( '', $groups['custom-category']['description'] );

		$this->assertSame( Feature_Category::OTHER, $features['stub-no-category']['category'], 'Missing category falls back to OTHER.' );
		$this->assertArrayHasKey( Feature_Category::OTHER, $groups );
		$this->assertSame( 'Other Features', $groups[ Feature_Category::OTHER ]['label'] );

		$this->assertSame( 'image_generation', $features['stub-image-capability']['capability'], 'Custom capability is included.' );
	}

	/**
	 * Test that the wpai_settings_feature_groups filter can modify groups, and
	 * that a non-array result falls back to the default groups.
	 */
	public function test_feature_groups_filter() {
		$this->registry->register_feature( new Stub_Editor_Feature() );

		add_filter( 'wpai_settings_feature_groups', '__return_false' );

		$result = $this->get_settings_feature_metadata( $this->registry );

		// Should still produce valid output using default groups.
		$this->assertCount( 1, $result['groups'] );
		$this->assertSame( 'Editor Experiments', $result['groups'][0]['label'], 'Non-array filter result falls back to defaults.' );

		remove_all_filters( 'wpai_settings_feature_groups' );
		add_filter(
			'wpai_settings_feature_groups',
			static function ( array $groups ): array {
				$groups['custom-category'] = array(
					'label'       => 'My Custom Group',
					'description' => 'Custom group description.',
					'order'       => 5,
				);
				return $groups;
			}
		);

		$registry = new Registry();
		$registry->register_feature( new Stub_Custom_Category_Feature() );

		$result = $this->get_settings_feature_metadata( $registry );

		$group = $result['groups'][0];
		$this->assertSame( 'custom-category', $group['id'] );
		$this->assertSame( 'My Custom Group', $group['label'] );
		$this->assertSame( 'Custom group description.', $group['description'] );
	}

	/**
	 * Test that the wpai_settings_feature_metadata filter can modify the final
	 * output, and that a non-array result falls back to the unfiltered metadata.
	 */
	public function test_metadata_filter() {
		$this->registry->register_feature( new Stub_Editor_Feature() );

		add_filter( 'wpai_settings_feature_metadata', '__return_false' );

		$result = $this->get_settings_feature_metadata( $this->registry );

		// Should fall back to the unfiltered metadata.
		$this->assertCount( 1, $result['features'] );
		$this->assertSame( 'Stub Editor Feature', $result['features'][0]['label'], 'Non-array filter result falls back.' );

		remove_all_filters( 'wpai_settings_feature_metadata' );
		add_filter(
			'wpai_settings_feature_metadata',
			static function ( array $metadata ): array {
				$metadata['features'][0]['label'] = 'Overridden Label';
				return $metadata;
			}
		);

		$result = $this->get_settings_feature_metadata( $this->registry );

		$this->assertSame( 'Overridden Label', $result['features'][0]['label'] );
	}

	/**
	 * Test that settingsFields are included in feature metadata.
	 */
	public function test_feature_with_settings_includes_settings_fields() {
		$this->registry->register_feature( new Stub_Feature_With_Settings() );

		$result = $this->get_settings_feature_metadata( $this->registry );

		$this->assertCount( 1, $result['features'] );
		$feature = $result['features'][0];

		$this->assertArrayHasKey( 'settingsFields', $feature, 'Feature metadata should include settingsFields' );
		$this->assertCount( 2, $feature['settingsFields'], 'Should include two settings fields' );

		// IDs should be resolved to full option names.
		$this->assertSame(
			'wpai_feature_stub-with-settings_field_mode',
			$feature['settingsFields'][0]['id'],
			'Settings field id should be resolved to full option name'
		);
		$this->assertSame(
			'wpai_feature_stub-with-settings_field_limit',
			$feature['settingsFields'][1]['id'],
			'Settings field id should be resolved to full option name'
		);

		// Other properties should be preserved.
		$this->assertSame( 'Mode', $feature['settingsFields'][0]['label'] );
		$this->assertSame( 'text', $feature['settingsFields'][0]['type'] );
		$this->assertCount( 2, $feature['settingsFields'][0]['elements'] );
		$this->assertSame( 'integer', $feature['settingsFields'][1]['type'] );
	}
}
