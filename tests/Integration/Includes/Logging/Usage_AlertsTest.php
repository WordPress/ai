<?php
/**
 * Integration tests for Usage_Alerts.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_UnitTestCase;
use WordPress\AI\Logging\Usage_Alerts;
use WordPress\AI\Logging\Usage_Month;

/**
 * Usage_Alerts test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Logging\Usage_Alerts
 */
class Usage_AlertsTest extends WP_UnitTestCase {

	/**
	 * Option used by the alerts under test.
	 */
	private const OPTION = 'wpai_test_usage_alerts';

	/**
	 * Emails captured from wp_mail().
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $emails = array();

	/**
	 * Set up test case.
	 */
	protected function setUp(): void {
		parent::setUp();

		delete_option( self::OPTION );
		$this->emails = array();
		add_filter( 'pre_wp_mail', array( $this, 'capture_email' ), 10, 2 );
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_email' ) );
		remove_all_filters( 'wpai_usage_limit_send_email' );
		remove_all_filters( 'wpai_usage_limit_email_recipients' );
		delete_option( self::OPTION );

		parent::tearDown();
	}

	/**
	 * Records an email instead of sending it.
	 *
	 * @param bool|null            $short_circuit Short-circuit value.
	 * @param array<string, mixed> $atts          Email arguments.
	 * @return bool
	 */
	public function capture_email( $short_circuit, array $atts ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		$this->emails[] = $atts;

		return true;
	}

	/**
	 * Each alert is sent once a month, and an alert can cover others.
	 */
	public function test_alerts_are_sent_once(): void {
		$alerts = new Usage_Alerts( self::OPTION );

		$this->assertTrue( $alerts->send( array( 'exceeded', 'warning' ), 'Subject', array( 'Body.' ), array() ) );
		$this->assertFalse( $alerts->send( array( 'exceeded' ), 'Subject', array( 'Body.' ), array() ) );
		$this->assertFalse( $alerts->send( array( 'warning' ), 'Subject', array( 'Body.' ), array() ), 'Covered by the first alert.' );
		$this->assertTrue( $alerts->send( array( 'plugin:other' ), 'Subject', array( 'Body.' ), array() ) );
		$this->assertFalse( $alerts->send( array(), 'Subject', array( 'Body.' ), array() ) );

		$this->assertCount( 2, $this->emails );
		$this->assertSame(
			array(
				'month' => Usage_Month::key(),
				'sent'  => array( 'exceeded', 'warning', 'plugin:other' ),
			),
			get_option( self::OPTION )
		);
	}

	/**
	 * Alerts from a previous month are forgotten.
	 */
	public function test_alerts_reset_each_month(): void {
		update_option(
			self::OPTION,
			array(
				'month' => '2000-01',
				'sent'  => array( 'warning' ),
			)
		);

		$this->assertTrue( ( new Usage_Alerts( self::OPTION ) )->send( array( 'warning' ), 'Subject', array( 'Body.' ), array() ) );
	}

	/**
	 * Emails go to the admin address with the site title in the subject.
	 */
	public function test_send(): void {
		$sent = ( new Usage_Alerts( self::OPTION ) )->send( array( 'exceeded' ), 'Limit exceeded', array( 'First.', 'Second.' ), array( 'state' => 'exceeded' ) );

		$this->assertTrue( $sent );
		$this->assertSame( get_option( 'admin_email' ), $this->emails[0]['to'] );
		$this->assertSame( '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] Limit exceeded', $this->emails[0]['subject'] );
		$this->assertSame( "First.\n\nSecond.", $this->emails[0]['message'] );
	}

	/**
	 * The filters can stop the email or remove its recipients, and the alert is still recorded.
	 */
	public function test_send_filters(): void {
		$alerts = new Usage_Alerts( self::OPTION );

		add_filter( 'wpai_usage_limit_send_email', '__return_false' );
		$this->assertFalse( $alerts->send( array( 'warning' ), 'Subject', array( 'Body.' ), array() ) );
		remove_filter( 'wpai_usage_limit_send_email', '__return_false' );

		add_filter( 'wpai_usage_limit_email_recipients', '__return_empty_array' );
		$this->assertFalse( $alerts->send( array( 'exceeded' ), 'Subject', array( 'Body.' ), array() ) );
		remove_filter( 'wpai_usage_limit_email_recipients', '__return_empty_array' );

		$this->assertCount( 0, $this->emails );
		$this->assertSame( array( 'warning', 'exceeded' ), get_option( self::OPTION )['sent'] );
		$this->assertFalse( $alerts->send( array( 'warning' ), 'Subject', array( 'Body.' ), array() ) );
	}

	/**
	 * An email that fails to send is not recorded, so it is tried again.
	 */
	public function test_failed_email_is_retried(): void {
		$alerts = new Usage_Alerts( self::OPTION );

		add_filter( 'pre_wp_mail', '__return_false', 20 );
		$this->assertFalse( $alerts->send( array( 'warning' ), 'Subject', array( 'Body.' ), array() ) );
		remove_filter( 'pre_wp_mail', '__return_false', 20 );

		$this->assertFalse( get_option( self::OPTION ) );
		$this->assertTrue( $alerts->send( array( 'warning' ), 'Subject', array( 'Body.' ), array() ) );
	}

	/**
	 * Notices escape the message and link to the AI Usage Limits screen.
	 */
	public function test_render_notice(): void {
		$output = get_echo( array( Usage_Alerts::class, 'render_notice' ), array( 'Used <b>90%</b>.', 'warning', 'wpai-test-notice' ) );

		$this->assertStringContainsString( 'notice-warning', $output );
		$this->assertStringContainsString( 'wpai-test-notice', $output );
		$this->assertStringContainsString( 'Used &lt;b&gt;90%&lt;/b&gt;.', $output );
		$this->assertStringContainsString( 'tools.php?page=ai-usage-limits', $output );
	}
}
