<?php
/**
 * Tests for the AI_Status_Widget class.
 *
 * @package WordPress\AI\Tests\Integration\Dashboard
 */

namespace WordPress\AI\Tests\Integration\Dashboard;

use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Admin\Dashboard\AI_Status_Widget;
use WordPress\AI\Features\Registry;

/**
 * Stub feature A for status widget tests.
 *
 * @since 0.8.0
 */
class Status_Test_Feature_A extends Abstract_Feature {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-feature-a';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'First Feature',
			'description' => 'A test feature',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Stub feature B for status widget tests.
 *
 * @since 0.8.0
 */
class Status_Test_Feature_B extends Abstract_Feature {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-feature-b';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Second Feature',
			'description' => 'Another test feature',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Additional stub features for threshold tests.
 *
 * @since 1.5.0
 */
class Status_Test_Feature_C extends Status_Test_Feature_A {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-feature-c';
	}
}

/**
 * Additional stub features for threshold tests.
 *
 * @since 1.5.0
 */
class Status_Test_Feature_D extends Status_Test_Feature_A {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-feature-d';
	}
}

/**
 * Additional stub features for threshold tests.
 *
 * @since 1.5.0
 */
class Status_Test_Feature_E extends Status_Test_Feature_A {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-feature-e';
	}
}

/**
 * Additional stub features for threshold tests.
 *
 * @since 1.5.0
 */
class Status_Test_Feature_F extends Status_Test_Feature_A {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-feature-f';
	}
}

/**
 * Stable stub feature A for the Features column.
 *
 * @since 1.5.0
 */
class Status_Test_Stable_Feature_A extends Status_Test_Feature_A {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-stable-feature-a';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Stable Feature A',
			'description' => 'A stable test feature',
			'stability'   => 'stable',
		);
	}
}

/**
 * Stable stub feature B for the Features column.
 *
 * @since 1.5.0
 */
class Status_Test_Stable_Feature_B extends Status_Test_Feature_A {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-stable-feature-b';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Stable Feature B',
			'description' => 'Another stable test feature',
			'stability'   => 'stable',
		);
	}
}

/**
 * Additional stable stub features for threshold tests.
 *
 * @since 1.5.0
 */
class Status_Test_Stable_Feature_C extends Status_Test_Stable_Feature_A {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-stable-feature-c';
	}
}

/**
 * Additional stable stub features for threshold tests.
 *
 * @since 1.5.0
 */
class Status_Test_Stable_Feature_D extends Status_Test_Stable_Feature_A {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-stable-feature-d';
	}
}

/**
 * Additional stable stub features for threshold tests.
 *
 * @since 1.5.0
 */
class Status_Test_Stable_Feature_E extends Status_Test_Stable_Feature_A {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-stable-feature-e';
	}
}

/**
 * Additional stable stub features for threshold tests.
 *
 * @since 1.5.0
 */
class Status_Test_Stable_Feature_F extends Status_Test_Stable_Feature_A {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'test-stable-feature-f';
	}
}

/**
 * AI_Status_Widget test case.
 *
 * @since 0.8.0
 */
class AI_Status_WidgetTest extends WP_UnitTestCase {

	/**
	 * Tear down after each test.
	 *
	 * @since 0.8.0
	 */
	public function tearDown(): void {
		delete_option( 'wpai_features_enabled' );
		delete_option( 'wpai_feature_test-feature-a_enabled' );
		delete_option( 'wpai_feature_test-feature-b_enabled' );
		delete_option( 'wpai_feature_test-feature-c_enabled' );
		delete_option( 'wpai_feature_test-feature-d_enabled' );
		delete_option( 'wpai_feature_test-feature-e_enabled' );
		delete_option( 'wpai_feature_test-feature-f_enabled' );
		delete_option( 'wpai_feature_test-stable-feature-a_enabled' );
		delete_option( 'wpai_feature_test-stable-feature-b_enabled' );
		delete_option( 'wpai_feature_test-stable-feature-c_enabled' );
		delete_option( 'wpai_feature_test-stable-feature-d_enabled' );
		delete_option( 'wpai_feature_test-stable-feature-e_enabled' );
		delete_option( 'wpai_feature_test-stable-feature-f_enabled' );
		remove_all_filters( 'wpai_feature_test-feature-a_enabled' );
		remove_all_filters( 'wpai_has_ai_credentials' );
		parent::tearDown();
	}

	/**
	 * Tests getting-started mode for a fresh site with an empty registry: the
	 * checklist renders with both steps, error icons, and admin links, and the
	 * retired global toggle step is gone.
	 *
	 * @since 0.8.0
	 */
	public function test_render_getting_started_mode() {
		$widget = new AI_Status_Widget( new Registry() );

		ob_start();
		$widget->render();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'ai-dashboard-status__checklist', $output, 'Should render the getting-started checklist' );
		$this->assertStringContainsString( 'Configure an AI provider', $output );
		$this->assertStringContainsString( 'Enable a feature or experiment', $output );
		$this->assertStringNotContainsString( 'Globally enable AI Features', $output );
		$this->assertStringContainsString( 'dashicons-dismiss', $output, 'Should show error icons for incomplete steps' );
		$this->assertStringContainsString( 'options-connectors.php', $output, 'Should link to connectors page' );
		$this->assertStringContainsString( 'page=ai-wp-admin', $output, 'Should link to features settings' );
	}

	/**
	 * Tests that the feature step is complete when a feature is enabled, whether
	 * by its individual setting or by its individual enabled filter.
	 *
	 * @dataProvider data_feature_enabled_via
	 *
	 * @since 0.8.0
	 *
	 * @param bool $via_filter Whether the feature is enabled by filter (true) or by option (false).
	 */
	public function test_getting_started_shows_success_for_enabled_feature( bool $via_filter ) {
		if ( $via_filter ) {
			update_option( 'wpai_feature_test-feature-a_enabled', false );
			add_filter( 'wpai_feature_test-feature-a_enabled', '__return_true' );
		} else {
			update_option( 'wpai_feature_test-feature-a_enabled', true );
		}

		$registry = new Registry();
		$registry->register_feature( new Status_Test_Feature_A() );
		$registry->register_feature( new Status_Test_Feature_B() );

		$widget = new AI_Status_Widget( $registry );

		ob_start();
		$widget->render();
		$output = ob_get_clean();

		// Still in getting-started mode (no credentials), but feature step is green.
		$this->assertStringContainsString( 'ai-dashboard-status__checklist', $output );

		$this->assertMatchesRegularExpression(
			'/dashicons-yes-alt[^<]*"><\/span>\s*<a [^>]*>\s*Enable a feature or experiment/',
			$output,
			'Should show the feature step as complete when the feature is enabled'
		);
	}

	/**
	 * Data provider for test_getting_started_shows_success_for_enabled_feature.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public function data_feature_enabled_via(): array {
		return array(
			'individual setting' => array( false ),
			'individual filter'  => array( true ),
		);
	}

	/**
	 * Tests that the checklist stays visible when credentials exist but no
	 * feature is enabled.
	 *
	 * @since 1.4.0
	 */
	public function test_getting_started_when_credentials_but_no_enabled_feature() {
		add_filter( 'wpai_has_ai_credentials', '__return_true' );

		$registry = new Registry();
		$registry->register_feature( new Status_Test_Feature_A() );

		$widget = new AI_Status_Widget( $registry );

		ob_start();
		$widget->render();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'ai-dashboard-status__checklist', $output );
		$this->assertStringNotContainsString( 'ai-dashboard-status__columns', $output );
		$this->assertMatchesRegularExpression(
			'/dashicons-yes-alt[^<]*"><\/span>\s*<a [^>]*>\s*Configure an AI provider/',
			$output,
			'Should show the provider step as complete'
		);
	}

	/**
	 * Renders the widget in full status mode.
	 *
	 * Enables credentials (via filter) and the individual setting for
	 * feature A, leaving feature B disabled.
	 *
	 * @since 1.0.2
	 *
	 * @return string The rendered widget output.
	 */
	private function render_status_view(): string {
		return $this->render_status_view_with_features(
			array( new Status_Test_Feature_A(), new Status_Test_Feature_B() ),
			array( 'test-feature-a' )
		);
	}

	/**
	 * Renders status mode with a configurable set of test features.
	 *
	 * @since 1.5.0
	 *
	 * @param array<\WordPress\AI\Contracts\Feature> $features    Test features to register.
	 * @param string[]                               $enabled_ids IDs of enabled test features.
	 * @return string The rendered widget output.
	 */
	private function render_status_view_with_features( array $features, array $enabled_ids ): string {
		add_filter( 'wpai_has_ai_credentials', '__return_true' );

		$registry = new Registry();
		foreach ( $features as $feature ) {
			update_option( 'wpai_feature_' . $feature::get_id() . '_enabled', in_array( $feature::get_id(), $enabled_ids, true ) );
			$registry->register_feature( $feature );
		}

		$widget = new AI_Status_Widget( $registry );

		ob_start();
		$widget->render();

		return ob_get_clean();
	}

	/**
	 * Extracts the Features column from rendered widget markup.
	 *
	 * @since 1.5.0
	 *
	 * @param string $output Rendered widget markup.
	 * @return string Features column markup.
	 */
	private function get_features_section( string $output ): string {
		$start = strpos( $output, 'Features' );
		if ( false === $start ) {
			return '';
		}

		$end = strpos( $output, 'Experiments' );
		if ( false !== $end && $end > $start ) {
			return substr( $output, (int) $start, $end - $start );
		}

		return substr( $output, (int) $start );
	}

	/**
	 * Extracts the Experiments column from rendered widget markup.
	 *
	 * @since 1.5.0
	 *
	 * @param string $output Rendered widget markup.
	 * @return string Experiments column markup.
	 */
	private function get_experiments_section( string $output ): string {
		return substr( $output, (int) strpos( $output, 'Experiments' ) );
	}

	/**
	 * Tests that disabled Features and experiments are summarized with singular
	 * and plural counts, while enabled Features are listed by name.
	 *
	 * @since 1.5.0
	 */
	public function test_status_view_summarizes_disabled_features_and_experiments() {
		$output = $this->render_status_view_with_features(
			array(
				new Status_Test_Stable_Feature_A(),
				new Status_Test_Stable_Feature_B(),
				new Status_Test_Feature_A(),
				new Status_Test_Feature_B(),
				new Status_Test_Feature_C(),
			),
			array( 'test-stable-feature-a', 'test-feature-a' )
		);

		$features_section = $this->get_features_section( $output );

		$this->assertStringContainsString( 'Stable Feature A', $features_section );
		$this->assertStringContainsString( '1 feature not enabled', $features_section );
		$this->assertStringContainsString( '2 experiments not enabled', $this->get_experiments_section( $output ) );
	}

	/**
	 * Tests that more than five enabled Features and experiments are each
	 * summarized into a single line.
	 *
	 * @since 1.5.0
	 */
	public function test_status_view_summarizes_more_than_five_enabled() {
		$output = $this->render_status_view_with_features(
			array(
				new Status_Test_Stable_Feature_A(),
				new Status_Test_Stable_Feature_B(),
				new Status_Test_Stable_Feature_C(),
				new Status_Test_Stable_Feature_D(),
				new Status_Test_Stable_Feature_E(),
				new Status_Test_Stable_Feature_F(),
				new Status_Test_Feature_A(),
				new Status_Test_Feature_B(),
				new Status_Test_Feature_C(),
				new Status_Test_Feature_D(),
				new Status_Test_Feature_E(),
				new Status_Test_Feature_F(),
			),
			array(
				'test-stable-feature-a',
				'test-stable-feature-b',
				'test-stable-feature-c',
				'test-stable-feature-d',
				'test-stable-feature-e',
				'test-stable-feature-f',
				'test-feature-a',
				'test-feature-b',
				'test-feature-c',
				'test-feature-d',
				'test-feature-e',
				'test-feature-f',
			)
		);

		$features_section    = $this->get_features_section( $output );
		$experiments_section = $this->get_experiments_section( $output );

		$this->assertStringContainsString( '6 features enabled', $features_section );
		$this->assertSame( 1, substr_count( $features_section, 'dashicons-yes-alt' ), 'Features should collapse to one line.' );
		$this->assertStringContainsString( '6 experiments enabled', $experiments_section );
		$this->assertSame( 1, substr_count( $experiments_section, 'dashicons-yes-alt' ), 'Experiments should collapse to one line.' );
	}

	/**
	 * Tests that five enabled experiments are still listed individually.
	 *
	 * @since 1.5.0
	 */
	public function test_status_view_lists_five_enabled_experiments_individually() {
		$output              = $this->render_status_view_with_features(
			array(
				new Status_Test_Feature_A(),
				new Status_Test_Feature_B(),
				new Status_Test_Feature_C(),
				new Status_Test_Feature_D(),
				new Status_Test_Feature_E(),
			),
			array(
				'test-feature-a',
				'test-feature-b',
				'test-feature-c',
				'test-feature-d',
				'test-feature-e',
			)
		);
		$experiments_section = $this->get_experiments_section( $output );

		$this->assertSame( 5, substr_count( $experiments_section, 'dashicons-yes-alt' ) );
		$this->assertStringNotContainsString( '5 experiments enabled', $experiments_section );
	}

	/**
	 * Tests the status view: three-column layout once credentials exist and a
	 * feature is enabled (even with the legacy global option false), a success
	 * icon for enabled experiments, a neutral (not error) icon for disabled
	 * ones, and state exposed to screen readers.
	 *
	 * Disabled experiments are an expected state, not a problem, so they
	 * should not be rendered with the red error cross.
	 *
	 * @since 1.0.2
	 */
	public function test_status_view_renders_columns() {
		update_option( 'wpai_features_enabled', false );

		$output = $this->render_status_view();

		$this->assertStringContainsString( 'ai-dashboard-status__columns', $output, 'Should render the status view when setup is complete' );
		$this->assertStringNotContainsString( 'ai-dashboard-status__checklist', $output, 'Legacy global option should be ignored' );

		$this->assertMatchesRegularExpression(
			'/dashicons-yes-alt.*First Feature/s',
			$output,
			'Enabled experiments should show a success icon'
		);

		$this->assertMatchesRegularExpression(
			'/ai-dashboard-status__icon--neutral.*1 experiment not enabled/s',
			$output,
			'Disabled experiments should show a neutral icon'
		);

		// The Experiments column is rendered last, so everything after the
		// section title belongs to it. Disabled experiments must not use
		// the error icon there.
		$experiments_section = $this->get_experiments_section( $output );
		$this->assertStringNotContainsString(
			'ai-dashboard-status__icon--error',
			$experiments_section,
			'Disabled experiments should not show the error icon'
		);
		$this->assertStringNotContainsString(
			'dashicons-no',
			$experiments_section,
			'Disabled experiments should not use the dashicons-no icon'
		);

		$this->assertMatchesRegularExpression(
			'/screen-reader-text">[^<]*Enabled:/s',
			$output,
			'Enabled state should be announced to screen readers'
		);
	}
}
