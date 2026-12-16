<?php
/**
 * Integration tests for the Admin_Notice class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Connector_Approval
 */

namespace WordPress\AI\Tests\Integration\Includes\Connector_Approval;

use WPDieException;
use WP_UnitTestCase;
use WordPress\AI\Connector_Approval\Admin_Notice;
use WordPress\AI\Connector_Approval\Approvals_Store;

/**
 * Admin_Notice test case.
 *
 * @since 1.0.0
 */
class Admin_NoticeTest extends WP_UnitTestCase {
	/**
	 * Store instance under test.
	 *
	 * @since 1.0.0
	 *
	 * @var \WordPress\AI\Connector_Approval\Approvals_Store
	 */
	private Approvals_Store $store;

	/**
	 * Set up test case.
	 *
	 * @since 1.0.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->store = new Approvals_Store();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.0.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		unset( $_GET['wpai_ca_notice_dismiss'], $_GET['_wpnonce'] );
		remove_all_filters( 'wp_redirect' );
		delete_option( Approvals_Store::OPTION_APPROVALS );
		delete_option( Approvals_Store::OPTION_PENDING );
		parent::tearDown();
	}

	/**
	 * Creates the notice under test.
	 *
	 * @since 1.5.0
	 *
	 * @return \WordPress\AI\Connector_Approval\Admin_Notice
	 */
	private function make_notice(): Admin_Notice {
		return new Admin_Notice(
			$this->store,
			static function (): string {
				return admin_url( 'tools.php?page=ai-connector-approval' );
			}
		);
	}

	/**
	 * Renders the notice and returns its output.
	 *
	 * @since 1.5.0
	 *
	 * @param \WordPress\AI\Connector_Approval\Admin_Notice $notice Notice to render.
	 * @return string
	 */
	private function render_notice( Admin_Notice $notice ): string {
		ob_start();
		$notice->render();
		return (string) ob_get_clean();
	}

	/**
	 * Records a pending plugin request.
	 *
	 * @since 1.5.0
	 *
	 * @param string $slug      Plugin slug.
	 * @param string $name      Plugin name.
	 * @param string $connector Connector ID.
	 */
	private function record_pending( string $slug, string $name, string $connector ): void {
		$this->store->record_pending(
			array(
				'type'     => 'plugin',
				'basename' => $slug . '/' . $slug . '.php',
				'name'     => $name,
			),
			$connector
		);
	}

	/**
	 * Tests that the notice is not rendered when the pending queue is empty, for
	 * users lacking manage_options, or on the Connector Approvals screen.
	 *
	 * @since 1.5.0
	 */
	public function test_render_skips_when_not_applicable(): void {
		$admin_id      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$notice        = $this->make_notice();

		wp_set_current_user( $admin_id );
		set_current_screen( 'dashboard' );

		$this->assertSame( '', $this->render_notice( $notice ), 'Empty pending queue should render nothing.' );

		$this->record_pending( 'example', 'Example', 'openai' );

		wp_set_current_user( $subscriber_id );
		$this->assertSame( '', $this->render_notice( $notice ), 'Users without manage_options should see nothing.' );

		wp_set_current_user( $admin_id );
		set_current_screen( 'tools_page_ai-connector-approval' );
		$this->assertSame( '', $this->render_notice( $notice ), 'Connector Approvals screen should render nothing.' );
	}

	/**
	 * Tests that render() outputs singular and plural messages with review and
	 * dismiss links, and uses the inline class only on the Request Logs screen.
	 *
	 * @since 1.5.0
	 */
	public function test_render_outputs_messages_links_and_inline_class(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );

		$this->record_pending( 'example-one', 'Example One', 'openai' );

		$notice          = $this->make_notice();
		$singular_output = $this->render_notice( $notice );

		$this->assertStringContainsString( 'class="notice notice-warning ai-connector-approval-notice"', $singular_output );
		$this->assertStringNotContainsString( 'inline', $singular_output, 'Inline class is not used by default.' );
		$this->assertStringContainsString( '1 plugin or theme is requesting access to an AI connector.', $singular_output );
		$this->assertStringContainsString( 'tools.php?page=ai-connector-approval', $singular_output );
		$this->assertStringContainsString( 'wpai_ca_notice_dismiss=1', $singular_output );

		set_current_screen( 'tools_page_ai-request-logs' );

		$this->assertStringContainsString( 'class="notice notice-warning ai-connector-approval-notice inline"', $this->render_notice( $notice ), 'Request Logs screen uses the inline class.' );

		set_current_screen( 'dashboard' );
		$this->record_pending( 'example-two', 'Example Two', 'google' );

		$this->assertStringContainsString( '2 plugins or themes are requesting access to AI connectors.', $this->render_notice( $notice ) );
	}

	/**
	 * Tests that maybe_handle_dismiss() bails when the dismiss query arg is
	 * absent, the nonce is invalid, or the user lacks manage_options.
	 *
	 * @since 1.5.0
	 */
	public function test_maybe_handle_dismiss_bails(): void {
		$admin_id      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$notice        = $this->make_notice();

		$this->record_pending( 'example', 'Example', 'openai' );

		wp_set_current_user( $admin_id );
		$notice->maybe_handle_dismiss();
		$this->assertSame( '', get_user_meta( $admin_id, 'wpai_connector_approval_notice_dismissed', true ), 'Bails without the query arg.' );

		$_GET['wpai_ca_notice_dismiss'] = '1';
		$_GET['_wpnonce']               = 'invalid-nonce';
		$notice->maybe_handle_dismiss();
		$this->assertSame( '', get_user_meta( $admin_id, 'wpai_connector_approval_notice_dismissed', true ), 'Bails with an invalid nonce.' );

		wp_set_current_user( $subscriber_id );
		$_GET['_wpnonce'] = wp_create_nonce( 'wpai_ca_notice' );
		$notice->maybe_handle_dismiss();
		$this->assertSame( '', get_user_meta( $subscriber_id, 'wpai_connector_approval_notice_dismissed', true ), 'Bails without manage_options.' );
	}

	/**
	 * Tests that maybe_handle_dismiss() stores the pending signature and silences the notice until the queue changes.
	 *
	 * @since 1.5.0
	 */
	public function test_maybe_handle_dismiss_stores_signature_and_silences_notice_until_queue_changes(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		set_current_screen( 'dashboard' );

		$this->store->record_pending(
			array(
				'type'     => 'plugin',
				'basename' => 'example-one/example-one.php',
				'name'     => 'Example One',
			),
			'openai'
		);

		$_GET['wpai_ca_notice_dismiss'] = '1';
		$_GET['_wpnonce']               = wp_create_nonce( 'wpai_ca_notice' );

		add_filter(
			'wp_redirect',
			static function ( string $location ): string {
				throw new WPDieException( esc_html( $location ) );
			}
		);

		$notice = new Admin_Notice(
			$this->store,
			static function (): string {
				return admin_url( 'tools.php?page=ai-connector-approval' );
			}
		);

		try {
			$notice->maybe_handle_dismiss();
			$this->fail( 'Expected wp_safe_redirect to be intercepted.' );
		} catch ( WPDieException $e ) {
			$this->assertStringNotContainsString( 'wpai_ca_notice_dismiss', $e->getMessage() );
		}

		$dismissed_signature = (string) get_user_meta( $admin_id, 'wpai_connector_approval_notice_dismissed', true );
		$this->assertNotSame( '', $dismissed_signature );

		ob_start();
		$notice->render();
		$output_after_dismiss = (string) ob_get_clean();

		$this->assertSame( '', $output_after_dismiss );

		// Recording a new pending item changes the signature and causes the notice to reappear.
		$this->store->record_pending(
			array(
				'type'     => 'plugin',
				'basename' => 'example-two/example-two.php',
				'name'     => 'Example Two',
			),
			'google'
		);

		ob_start();
		$notice->render();
		$output_after_new_pending = (string) ob_get_clean();

		$this->assertStringContainsString( '2 plugins or themes are requesting access to AI connectors.', $output_after_new_pending );
	}
}
