<?php
/**
 * Integration tests for the Guide_Notices class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Onboarding
 */

namespace WordPress\AI\Tests\Integration\Includes\Onboarding;

use WPDieException;
use WP_Admin_Bar;
use WP_Connector_Registry;
use WP_UnitTestCase;
use WordPress\AI\Features\Registry;
use WordPress\AI\Onboarding\Guide_Notices;
use WordPress\AI\Onboarding\Onboarding;

/**
 * Guide_Notices test case.
 *
 * @covers \WordPress\AI\Onboarding\Guide_Notices
 * @since 1.6.0
 */
class Guide_NoticesTest extends WP_UnitTestCase {

	/**
	 * Instance under test.
	 *
	 * @since 1.6.0
	 *
	 * @var \WordPress\AI\Onboarding\Guide_Notices
	 */
	private Guide_Notices $notices;

	/**
	 * Administrator used by the tests.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	private int $admin_id;

	/**
	 * Connectors registered by a test, removed again in tearDown().
	 *
	 * @since 1.6.0
	 *
	 * @var list<string>
	 */
	private array $test_connector_ids = array();

	/**
	 * Set up test case.
	 *
	 * @since 1.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->notices  = new Guide_Notices( new Onboarding( new Registry() ) );
		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $this->admin_id );
		update_option( Onboarding::OPTION_WELCOME, '1' );
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		unset( $_GET['wpai_guide_dismiss'], $_GET['_wpnonce'] );

		$registry = WP_Connector_Registry::get_instance();
		foreach ( $this->test_connector_ids as $connector_id ) {
			if ( null === $registry || ! $registry->is_registered( $connector_id ) ) {
				continue;
			}

			$registry->unregister( $connector_id );
		}
		$this->test_connector_ids = array();

		remove_all_filters( 'wp_redirect' );
		remove_all_filters( 'wpai_has_ai_credentials' );
		remove_all_filters( 'wpai_pre_has_valid_credentials_check' );
		delete_option( Onboarding::OPTION_WELCOME );
		delete_option( Onboarding::OPTION_USE_CASES );
		delete_option( Onboarding::OPTION_COMPLETED );
		wp_dequeue_style( 'wpai-onboarding-guide' );
		wp_deregister_style( 'wpai-onboarding-guide' );
		set_current_screen( 'front' );

		parent::tearDown();
	}

	/**
	 * Makes the plugin report a connected provider that can generate text.
	 *
	 * @since 1.6.0
	 */
	private function connect_provider(): void {
		add_filter( 'wpai_has_ai_credentials', '__return_true' );
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
	}

	/**
	 * Returns the output of the welcome notice.
	 *
	 * @since 1.6.0
	 *
	 * @return string The rendered output.
	 */
	private function render_welcome(): string {
		ob_start();
		$this->notices->render_welcome();

		return (string) ob_get_clean();
	}

	/**
	 * Returns the toolbar item added on the current screen, if any.
	 *
	 * @since 1.6.0
	 *
	 * @return object|null The toolbar node, or null when none was added.
	 */
	private function get_toolbar_item(): ?object {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';

		$admin_bar = new WP_Admin_Bar();
		$this->notices->add_connectors_toolbar_item( $admin_bar );

		return $admin_bar->get_node( Guide_Notices::TOOLBAR_NODE_ID );
	}

	/**
	 * Returns the guide's inline styles for the current screen.
	 *
	 * @since 1.6.0
	 *
	 * @return string The CSS, or an empty string when nothing was enqueued.
	 */
	private function get_enqueued_styles(): string {
		$this->notices->enqueue_styles();

		$styles = wp_styles()->get_data( 'wpai-onboarding-guide', 'after' );

		return is_array( $styles ) ? implode( '', $styles ) : '';
	}

	/**
	 * Tests that the welcome notice shows on the Plugins screen after activation,
	 * and only there: it needs the activation flag, the Plugins screen, a user
	 * who can manage options, and a site that is not set up yet.
	 *
	 * @since 1.6.0
	 */
	public function test_welcome_notice_visibility(): void {
		set_current_screen( 'plugins' );

		$output = $this->render_welcome();

		$this->assertStringContainsString( 'AI is installed.', $output );
		$this->assertStringContainsString( 'options-general.php?page=ai-wp-admin', $output );
		$this->assertStringContainsString( 'wapuu-experimenting.svg', $output );
		$this->assertStringContainsString( 'alt=""', $output );

		delete_option( Onboarding::OPTION_WELCOME );
		$this->assertSame( '', $this->render_welcome(), 'Skipped without the activation flag.' );
		update_option( Onboarding::OPTION_WELCOME, '1' );

		set_current_screen( 'dashboard' );
		$this->assertSame( '', $this->render_welcome(), 'Skipped on other screens.' );
		set_current_screen( 'plugins' );

		update_option( Onboarding::OPTION_COMPLETED, true );
		$this->assertSame( '', $this->render_welcome(), 'Skipped once setup is complete.' );
		delete_option( Onboarding::OPTION_COMPLETED );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->render_welcome(), 'Skipped for users without manage_options.' );
	}

	/**
	 * Tests the Connectors toolbar item and script data before a provider is
	 * connected: Wapuu stays with the owner on step one, and the script data
	 * carries both the pending and the connected messages.
	 *
	 * Step one sends the owner to this screen, so the guide follows them there.
	 *
	 * @since 1.6.0
	 */
	public function test_connectors_toolbar_item_and_script_data_before_a_provider_is_connected(): void {
		set_current_screen( 'options-connectors' );

		$node = $this->get_toolbar_item();

		$this->assertNotNull( $node );
		$this->assertStringContainsString( 'options-general.php?page=ai-wp-admin', $node->href );
		$this->assertStringContainsString( 'Step 1 of 3: connect a provider below.', $node->title );
		$this->assertStringContainsString( 'wapuu-navigating.svg', $node->title );

		$data = $this->notices->get_connectors_script_data();

		$this->assertSame( Guide_Notices::TOOLBAR_NODE_ID, $data['nodeId'] );
		$this->assertIsArray( $data['providers'] );
		$this->assertStringContainsString( 'Step 1 of 3', $data['pending']['label'] );
		$this->assertStringEndsWith( 'wapuu-navigating.svg', $data['pending']['sprite'] );
		$this->assertSame( 'Connected. Next: tell me what to help with', $data['connected']['label'] );
		$this->assertStringContainsString( '%s', $data['connected']['labelWithName'] );
		$this->assertStringEndsWith( 'wapuu-working.svg', $data['connected']['sprite'] );
	}

	/**
	 * Tests that the toolbar item watches providers whose plugin is not active
	 * yet, and that a key left behind while the plugin is inactive does not count.
	 *
	 * A new site has no provider plugin, so the owner installs one from the
	 * Connectors screen and then saves a key, all without a reload. The key's
	 * setting has to be in the data for the message to change when that happens.
	 *
	 * @since 1.6.0
	 */
	public function test_connectors_script_data_includes_inactive_provider_plugins(): void {
		$registry = WP_Connector_Registry::get_instance();
		if ( null === $registry ) {
			$this->markTestSkipped( 'WP_Connector_Registry is not available.' );
		}

		$registry->register(
			'wpai_test_guide_provider',
			array(
				'name'           => 'Guide Test Provider',
				'type'           => 'ai_provider',
				'authentication' => array(
					'method'       => 'api_key',
					'setting_name' => 'connectors_ai_wpai_test_guide_provider_api_key',
				),
				'plugin'         => array(
					'file' => 'guide-test-provider/guide-test-provider.php',
				),
			)
		);
		$this->test_connector_ids[] = 'wpai_test_guide_provider';

		set_current_screen( 'options-connectors' );

		$providers = array_column( $this->notices->get_connectors_script_data()['providers'], null, 'settingName' );

		$this->assertArrayHasKey( 'connectors_ai_wpai_test_guide_provider_api_key', $providers );
		$this->assertSame(
			array(
				'settingName' => 'connectors_ai_wpai_test_guide_provider_api_key',
				'name'        => 'Guide Test Provider',
				'isConnected' => false,
				'isFixed'     => false,
			),
			$providers['connectors_ai_wpai_test_guide_provider_api_key']
		);

		update_option( 'connectors_ai_wpai_test_guide_provider_api_key', 'sk-left-behind' );

		$providers = array_column( $this->notices->get_connectors_script_data()['providers'], null, 'settingName' );
		delete_option( 'connectors_ai_wpai_test_guide_provider_api_key' );

		$this->assertArrayHasKey( 'connectors_ai_wpai_test_guide_provider_api_key', $providers );
		$this->assertFalse( $providers['connectors_ai_wpai_test_guide_provider_api_key']['isConnected'], 'A stored key does not count while the plugin is inactive.' );
	}

	/**
	 * Tests that Wapuu takes the place of the decoration in core's AI plugin
	 * banner while setup is pending, and that the banner is left alone once
	 * setup is complete.
	 *
	 * @since 1.6.0
	 */
	public function test_connectors_banner_shows_wapuu_only_while_setup_is_pending(): void {
		update_option( Onboarding::OPTION_COMPLETED, true );
		set_current_screen( 'options-connectors' );

		$this->assertSame( '', $this->get_enqueued_styles(), 'Banner is left alone once setup is complete.' );

		delete_option( Onboarding::OPTION_COMPLETED );

		$styles = $this->get_enqueued_styles();

		$this->assertStringContainsString( '.ai-plugin-callout__decoration', $styles );
		$this->assertStringContainsString( 'wapuu-navigating.svg', $styles );
	}

	/**
	 * Tests that the welcome notice's styles do not touch core's banner, and
	 * that its text stops at the same width as the guide's.
	 *
	 * An admin notice spans the whole screen, so on a wide window the
	 * sentence would otherwise run far too long to read comfortably.
	 *
	 * @since 1.6.0
	 */
	public function test_welcome_styles(): void {
		set_current_screen( 'plugins' );

		$styles = $this->get_enqueued_styles();

		$this->assertStringContainsString( '.wpai-guide', $styles );
		$this->assertStringNotContainsString( '.ai-plugin-callout', $styles, 'Welcome styles must not touch the Connectors banner.' );
		$this->assertMatchesRegularExpression(
			'/\.wpai-guide__body\s*\{[^}]*max-inline-size:\s*640px;/',
			$styles,
			'Welcome text should stop at the guide width.'
		);
	}

	/**
	 * Tests that the Connectors toolbar item points to step two once a provider
	 * is connected, and is skipped on other screens, when the guide is hidden,
	 * and once setup is complete.
	 *
	 * @since 1.6.0
	 */
	public function test_toolbar_item_once_a_provider_is_connected(): void {
		$this->connect_provider();
		set_current_screen( 'options-connectors' );

		$node = $this->get_toolbar_item();

		$this->assertNotNull( $node );
		$this->assertStringContainsString( 'options-general.php?page=ai-wp-admin', $node->href );
		$this->assertStringContainsString( 'Next: tell me what to help with', $node->title );
		$this->assertStringContainsString( 'wapuu-working.svg', $node->title );

		set_current_screen( 'plugins' );
		$this->assertNull( $this->get_toolbar_item(), 'Skipped on other screens.' );
		set_current_screen( 'options-connectors' );

		update_user_meta( $this->admin_id, Onboarding::get_hidden_meta_key(), true );
		$this->assertNull( $this->get_toolbar_item(), 'Skipped when the guide is hidden.' );
		delete_user_meta( $this->admin_id, Onboarding::get_hidden_meta_key() );

		update_option( Onboarding::OPTION_COMPLETED, true );
		$this->assertNull( $this->get_toolbar_item(), 'Skipped once setup is complete.' );
	}

	/**
	 * Tests that dismissing does nothing with an invalid nonce or for users who
	 * cannot manage options.
	 *
	 * @since 1.6.0
	 */
	public function test_dismiss_ignores_invalid_nonce_and_users_without_manage_options(): void {
		$_GET['wpai_guide_dismiss'] = '1';
		$_GET['_wpnonce']           = 'invalid-nonce';

		$this->notices->maybe_handle_dismiss();

		$this->assertSame( '1', get_option( Onboarding::OPTION_WELCOME ), 'Invalid nonce should not dismiss.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_GET['_wpnonce'] = wp_create_nonce( 'wpai_guide_dismiss' );

		$this->notices->maybe_handle_dismiss();

		$this->assertSame( '1', get_option( Onboarding::OPTION_WELCOME ), 'Users without manage_options should not dismiss.' );
	}

	/**
	 * Tests that dismissing the welcome notice clears this site's welcome flag.
	 *
	 * The flag is a site option, so the dismissal stays on the site it was
	 * made on instead of following the user across a network.
	 *
	 * @since 1.6.0
	 */
	public function test_dismissing_welcome_hides_only_the_welcome_notice(): void {
		$_GET['wpai_guide_dismiss'] = '1';
		$_GET['_wpnonce']           = wp_create_nonce( 'wpai_guide_dismiss' );

		add_filter(
			'wp_redirect',
			static function ( string $location ): string {
				throw new WPDieException( esc_html( $location ) );
			}
		);

		try {
			$this->notices->maybe_handle_dismiss();
			$this->fail( 'Expected wp_safe_redirect to be intercepted.' );
		} catch ( WPDieException $e ) {
			$this->assertStringNotContainsString( 'wpai_guide_dismiss', $e->getMessage() );
		}

		$this->assertFalse( get_option( Onboarding::OPTION_WELCOME, false ) );
		$this->assertSame( '', get_user_meta( $this->admin_id, 'wpai_onboarding_welcome_dismissed', true ), 'The dismissal should not be stored against the user.' );
		$this->assertFalse( ( new Onboarding( new Registry() ) )->is_hidden_for_current_user() );

		unset( $_GET['wpai_guide_dismiss'], $_GET['_wpnonce'] );

		set_current_screen( 'plugins' );
		$this->assertSame( '', $this->render_welcome() );

		$this->connect_provider();
		set_current_screen( 'options-connectors' );
		$this->assertNotNull( $this->get_toolbar_item(), 'Dismissing the welcome notice should not hide the rest of the guide.' );
	}
}
