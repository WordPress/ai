<?php
/**
 * Integration tests for the Abilities_Explorer experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Abilities_Explorer
 */

namespace WordPress\AI\Tests\Integration\Experiments\Abilities_Explorer;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Abilities_Explorer\Abilities_Explorer;
use WordPress\AI\Experiments\Abilities_Explorer\REST\Abilities_Controller;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Features\Loader;
use WordPress\AI\Features\Registry;

/**
 * Abilities_Explorer test case.
 *
 * @since 0.2.0
 */
class Abilities_ExplorerTest extends WP_UnitTestCase {
	/**
	 * Experiment registry instance.
	 *
	 * @var \WordPress\AI\Features\Registry
	 */
	private $registry;

	/**
	 * Experiment loader instance.
	 *
	 * @var \WordPress\AI\Features\Loader
	 */
	private $loader;

	/**
	 * Set up test case.
	 *
	 * @since 0.2.0
	 */
	public function setUp(): void {
		parent::setUp();

		// Set up mock AI credentials so has_ai_credentials() returns true.
		update_option( 'wp_ai_client_provider_credentials', array( 'openai' => 'test-api-key' ) );

		// Mock has_valid_ai_credentials to return true for tests.
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );

		// Enable the experiment.
		update_option( 'wpai_feature_abilities-explorer_enabled', true );

		$this->registry = new Registry();
		$this->loader   = new Loader( $this->registry );
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.2.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		delete_option( 'wpai_feature_abilities-explorer_enabled' );
		delete_option( 'wp_ai_client_provider_credentials' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		parent::tearDown();
	}

	/**
	 * Test that the experiment has correct metadata, registers in the registry, and follows its option.
	 *
	 * @since 0.2.0
	 */
	public function test_experiment_metadata() {
		$experiment = new Abilities_Explorer();

		$this->assertEquals( 'abilities-explorer', $experiment->get_id(), 'Experiment ID.' );
		$this->assertEquals( 'Abilities Explorer', $experiment->get_label(), 'Experiment label.' );
		$this->assertNotEmpty( $experiment->get_description(), 'Experiment description.' );
		$this->assertEquals( Experiment_Category::ADMIN, $experiment->get_category(), 'Experiment category.' );
		$this->assertTrue( $experiment->is_enabled(), 'Enabled when the option is set.' );

		$this->registry->register_feature( $experiment );
		$this->assertTrue( $this->registry->has_feature( 'abilities-explorer' ), 'The registry holds the experiment.' );
		$this->assertInstanceOf( Abilities_Explorer::class, $this->registry->get_feature( 'abilities-explorer' ), 'The registry returns the experiment.' );

		delete_option( 'wpai_feature_abilities-explorer_enabled' );

		$this->assertFalse( ( new Abilities_Explorer() )->is_enabled(), 'Disabled when the option is not set.' );
	}

	/**
	 * Registering the experiment hooks no global asset loader.
	 *
	 * Assets are hooked from the Explorer screen's own `load-{hook}` action,
	 * so no `admin_enqueue_scripts` callback exists to fire on other pages.
	 *
	 * @since 0.2.0
	 * @since 1.5.0 Asserts on the screen-scoped hook instead of the removed global one.
	 */
	public function test_assets_not_enqueued_on_wrong_page() {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$experiment = new Abilities_Explorer();
		$experiment->register();

		$this->assertFalse( has_action( 'admin_enqueue_scripts', array( $experiment, 'enqueue_assets' ) ) );
		$this->assertFalse( wp_script_is( 'ai_abilities_explorer', 'registered' ) );
	}

	/**
	 * The REST routes are registered while the experiment is on, and do not exist while it is off.
	 *
	 * @since 1.5.0
	 *
	 * @dataProvider data_experiment_enabled
	 *
	 * @param bool $enabled Whether the experiment is on.
	 */
	public function test_rest_routes_follow_the_experiment_toggle( bool $enabled ) {
		if ( ! $enabled ) {
			delete_option( 'wpai_feature_abilities-explorer_enabled' );
		}

		$this->assertSame( $enabled ? $this->expected_routes() : array(), $this->explorer_routes_after_boot() );
	}

	/**
	 * Data provider for test_rest_routes_follow_the_experiment_toggle().
	 *
	 * @return array<string, array{bool}>
	 */
	public function data_experiment_enabled(): array {
		return array(
			'enabled'  => array( true ),
			'disabled' => array( false ),
		);
	}

	/**
	 * Boots the loader on a fresh REST server and returns the Explorer routes it holds.
	 *
	 * @since 1.5.0
	 *
	 * @return list<string> The registered Explorer routes, sorted.
	 */
	private function explorer_routes_after_boot(): array {
		global $wp_rest_server;

		$previous = $wp_rest_server;

		try {
			$this->loader->init();

			$wp_rest_server = new \WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh server, restored below.
			do_action( 'rest_api_init', $wp_rest_server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

			$routes = array_values( array_intersect( array_keys( $wp_rest_server->get_routes() ), $this->expected_routes() ) );
		} finally {
			$wp_rest_server = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the server.
		}

		sort( $routes );

		return $routes;
	}

	/**
	 * Returns the Explorer routes as the REST server keys them, sorted.
	 *
	 * @since 1.5.0
	 *
	 * @return list<string> The routes.
	 */
	private function expected_routes(): array {
		// The surface route also needs the AI Workspace on, which these tests leave off.
		$routes = array(
			'/' . Abilities_Controller::ABILITIES_ROUTE,
			'/' . Abilities_Controller::ITEM_ROUTE,
			'/' . Abilities_Controller::INVOKE_ROUTE,
		);

		sort( $routes );

		return $routes;
	}
}
