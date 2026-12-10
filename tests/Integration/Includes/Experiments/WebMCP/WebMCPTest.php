<?php
/**
 * Integration tests for the WebMCP experiment.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\WebMCP
 */

namespace WordPress\AI\Tests\Integration\Experiments\WebMCP;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Experiments\WebMCP\WebMCP;
use WordPress\AI\Features\Loader;
use WordPress\AI\Features\Registry;

/**
 * WebMCP experiment test case.
 *
 * @since 1.5.0
 */
class WebMCPTest extends WP_UnitTestCase {

	/**
	 * Enables the experiment.
	 */
	public function setUp(): void {
		parent::setUp();
		update_option( 'wpai_feature_webmcp_enabled', true );
	}

	/**
	 * Cleans up.
	 */
	public function tearDown(): void {
		delete_option( 'wpai_feature_webmcp_enabled' );
		remove_all_filters( 'wpai_webmcp_screens' );
		remove_all_filters( 'wpai_webmcp_max_tools' );
		remove_all_actions( 'wpai_register_features' );
		wp_dequeue_script( 'ai_webmcp' );
		wp_deregister_script( 'ai_webmcp' );
		parent::tearDown();
	}

	/**
	 * Skips a test that needs the built script when the build has not run.
	 */
	private function require_built_script(): void {
		if ( file_exists( WPAI_PLUGIN_DIR . 'build-scripts/experiments/webmcp.asset.php' ) ) {
			return;
		}

		$this->markTestSkipped( 'Scripts are not built.' );
	}

	/**
	 * Tests the metadata, registration through the plugin's loader, and that the experiment is
	 * on when its option is set and off otherwise.
	 */
	public function test_experiment_metadata_and_enablement(): void {
		// Tests the metadata.
		$experiment = new WebMCP();

		$this->assertSame( 'webmcp', $experiment->get_id() );
		$this->assertSame( 'WebMCP', $experiment->get_label() );
		$this->assertSame( Experiment_Category::EDITOR, $experiment->get_category() );
		$this->assertSame( 'experimental', $experiment->get_stability() );
		$this->assertSame( 'none', $experiment->get_capability() );

		// Tests registration through the plugin's loader.
		$registry = new Registry();
		$loader   = new Loader( $registry );

		add_action(
			'wpai_register_features',
			static function ( $reg ) {
				$reg->register_feature( new WebMCP() );
			}
		);

		$loader->init();

		$this->assertInstanceOf( WebMCP::class, $registry->get_feature( 'webmcp' ) );

		// Tests that the experiment is on when its option is set.
		$this->assertTrue( ( new WebMCP() )->is_enabled() );

		// Tests that the experiment is off unless its option is set.
		delete_option( 'wpai_feature_webmcp_enabled' );

		$this->assertFalse( ( new WebMCP() )->is_enabled() );
	}

	/**
	 * Tests that a screens filter returning a non-array keeps the default screens, the default
	 * screens and the filter, and the tool cap and its filter.
	 */
	public function test_screens_and_max_tools(): void {
		// Tests that a filter returning a non-array keeps the default screens.
		$experiment = new WebMCP();

		add_filter( 'wpai_webmcp_screens', static fn() => 'post.php' );

		$this->assertSame( array( 'post.php', 'post-new.php' ), $experiment->get_screens() );

		remove_all_filters( 'wpai_webmcp_screens' );

		// Tests the default screens and the filter.
		$experiment = new WebMCP();

		$this->assertSame( array( 'post.php', 'post-new.php' ), $experiment->get_screens() );

		add_filter(
			'wpai_webmcp_screens',
			static function ( array $screens ) {
				$screens[] = 'site-editor.php';
				$screens[] = 42;
				return $screens;
			}
		);

		$this->assertSame( array( 'post.php', 'post-new.php', 'site-editor.php' ), $experiment->get_screens() );

		remove_all_filters( 'wpai_webmcp_screens' );

		// Tests the cap and its filter.
		$experiment = new WebMCP();

		$this->assertSame( 30, $experiment->get_max_tools() );

		add_filter( 'wpai_webmcp_max_tools', static fn() => 0 );
		$this->assertSame( 1, $experiment->get_max_tools(), 'The cap never drops below one.' );
	}

	/**
	 * Tests that the bridge is not loaded on screens without an editor, that the editor screen
	 * gets the bridge and its data, and that the built bridge declares the editor stores it
	 * dispatches into.
	 *
	 * CI builds the scripts before the PHP tests run, so the asset file exists there.
	 */
	public function test_bridge_enqueueing(): void {
		// Tests that the bridge is not loaded on screens without an editor.
		$experiment = new WebMCP();
		$experiment->register();
		$experiment->enqueue_assets( 'index.php' );

		$this->assertFalse( wp_script_is( 'ai_webmcp', 'enqueued' ) );

		// Tests that the editor screen gets the bridge and its data.
		$this->require_built_script();

		$experiment = new WebMCP();
		$experiment->register();
		$experiment->enqueue_assets( 'post.php' );

		$this->assertTrue( wp_script_is( 'ai_webmcp', 'enqueued' ) );

		$localized = wp_scripts()->get_data( 'ai_webmcp', 'data' );
		$this->assertIsString( $localized );
		$printed = str_replace( '\\/', '/', $localized );
		$this->assertStringContainsString( 'var aiWebMCP = ', $printed );
		$this->assertStringContainsString( '"screen":"post.php"', $printed );
		$this->assertStringContainsString( '"maxTools":"30"', $printed );

		// Tests that the built bridge declares the editor stores it dispatches into.
		$asset = include WPAI_PLUGIN_DIR . 'build-scripts/experiments/webmcp.asset.php';

		$this->assertContains( 'wp-data', $asset['dependencies'] );
		$this->assertContains( 'wp-blocks', $asset['dependencies'] );
		$this->assertContains( 'wp-hooks', $asset['dependencies'] );
	}
}
