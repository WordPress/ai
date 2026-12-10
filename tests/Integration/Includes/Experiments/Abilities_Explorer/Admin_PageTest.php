<?php
/**
 * Integration tests for the Admin_Page class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Abilities_Explorer
 */

namespace WordPress\AI\Tests\Integration\Experiments\Abilities_Explorer;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Abilities_Explorer\Admin_Page;
use WordPress\AI\Experiments\Abilities_Explorer\REST\Abilities_Controller;

/**
 * Admin_Page test case.
 *
 * @since 0.2.0
 */
class Admin_PageTest extends WP_UnitTestCase {
	/**
	 * Admin page instance.
	 *
	 * @var \WordPress\AI\Experiments\Abilities_Explorer\Admin_Page
	 */
	private $admin_page;

	/**
	 * Set up test case.
	 *
	 * @since 0.2.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->admin_page = new Admin_Page();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.2.0
	 */
	public function tearDown(): void {
		wp_dequeue_script( 'ai_abilities_explorer' );
		wp_deregister_script( 'ai_abilities_explorer' );
		wp_dequeue_style( 'ai_abilities_explorer' );
		wp_deregister_style( 'ai_abilities_explorer' );
		wp_dequeue_style( 'ai-dataviews' );
		wp_deregister_style( 'ai-dataviews' );
		wp_deregister_style( 'wp-dataviews' );
		remove_all_actions( 'admin_enqueue_scripts' );

		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * For an administrator, the menu is registered under Tools and the page renders only the React root,
	 * with no heading of its own.
	 *
	 * @since 0.2.0
	 */
	public function test_admin_menu_and_page_for_admin() {
		global $submenu;

		$this->log_in_as( 'administrator' );

		$this->admin_page->init();
		do_action( 'admin_menu' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		// Abilities Explorer is a submenu under Tools; submenu slugs are at index 2.
		$tools_submenus = $submenu['tools.php'] ?? array();
		$submenu_slugs  = array_column( $tools_submenus, 2 );
		$this->assertContains( 'ai-abilities-explorer', $submenu_slugs, 'The page is a Tools submenu.' );

		$output = $this->render();

		$this->assertStringContainsString( '<div id="ai-abilities-explorer-root"></div>', $output, 'The React root renders.' );
		$this->assertStringContainsString( 'ability-explorer-wrap', $output, 'The wrapper renders.' );
		// The admin-ui Page component provides the single h1.
		$this->assertStringNotContainsString( '<h1', $output, 'The page renders no heading of its own.' );
		// The legacy PHP views no longer render.
		$this->assertStringNotContainsString( 'ability-explorer-stats', $output, 'The legacy stats view does not render.' );
		$this->assertStringNotContainsString( '<table', $output, 'The legacy table does not render.' );
	}

	/**
	 * The bundle, its stylesheet and the DataViews stylesheet fallback enqueue for an administrator, with
	 * localized settings whose route map carries exactly the controller's four route constants.
	 *
	 * @since 1.5.0
	 */
	public function test_enqueue_assets_enqueues_bundle_and_localizes_settings() {
		$this->log_in_as( 'administrator' );

		$this->admin_page->enqueue_assets();

		$this->assertTrue( wp_script_is( 'ai_abilities_explorer', 'enqueued' ), 'The bundle is enqueued.' );
		$this->assertTrue( wp_style_is( 'ai_abilities_explorer', 'enqueued' ), 'The stylesheet is enqueued.' );
		$this->assertTrue( wp_style_is( 'ai-dataviews', 'enqueued' ), 'The DataViews fallback is enqueued.' );

		$settings = $this->localized_settings();

		$this->assertSame(
			array(
				'abilities' => Abilities_Controller::ABILITIES_ROUTE,
				'item'      => Abilities_Controller::ITEM_ROUTE,
				'invoke'    => Abilities_Controller::INVOKE_ROUTE,
				'surface'   => Abilities_Controller::SURFACE_ROUTE,
			),
			$settings['rest']['routes'],
			'The route map matches the controller constants.'
		);
		$this->assertSame( wp_create_nonce( 'wp_rest' ), $settings['rest']['nonce'], 'The REST nonce is localized.' );
		$this->assertSame( esc_url_raw( rest_url() ), $settings['rest']['root'], 'The REST root is localized.' );
		$this->assertSame( Admin_Page::PAGE_SLUG, $settings['pageSlug'], 'The page slug is localized.' );
	}

	/**
	 * The bundled DataViews stylesheet is skipped when WordPress registers its own.
	 *
	 * @since 1.5.0
	 */
	public function test_enqueue_assets_skips_dataviews_fallback_when_core_registers_it() {
		$this->log_in_as( 'administrator' );
		wp_register_style( 'wp-dataviews', 'https://example.com/dataviews.css', array(), '1.0.0' );

		$this->admin_page->enqueue_assets();

		$this->assertTrue( wp_script_is( 'ai_abilities_explorer', 'enqueued' ) );
		$this->assertFalse( wp_style_is( 'ai-dataviews', 'enqueued' ) );
	}

	/**
	 * Nothing is enqueued or rendered for a user without `manage_options`.
	 *
	 * @since 1.5.0
	 */
	public function test_editor_gets_no_assets_or_page() {
		$this->log_in_as( 'editor' );

		$this->admin_page->enqueue_assets();

		$this->assertFalse( wp_script_is( 'ai_abilities_explorer', 'enqueued' ), 'The bundle is not enqueued.' );
		$this->assertFalse( wp_style_is( 'ai-dataviews', 'enqueued' ), 'The DataViews fallback is not enqueued.' );
		$this->assertSame( '', $this->render(), 'The page renders nothing.' );
	}

	/**
	 * Logs in a new user with the given role.
	 *
	 * @param string $role The role.
	 */
	private function log_in_as( string $role ): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * Renders the page and returns its output.
	 *
	 * @return string The output.
	 */
	private function render(): string {
		ob_start();
		$this->admin_page->render_page();

		return (string) ob_get_clean();
	}

	/**
	 * Decodes the settings localized onto the Explorer script.
	 *
	 * @return array<string, mixed> The settings.
	 */
	private function localized_settings(): array {
		$data = wp_scripts()->get_data( 'ai_abilities_explorer', 'data' );

		$this->assertIsString( $data );
		$this->assertSame( 1, preg_match( '/var aiAbilitiesExplorer = (\{.*\});/s', $data, $matches ) );

		$settings = json_decode( $matches[1], true );
		$this->assertIsArray( $settings );

		return $settings;
	}
}
