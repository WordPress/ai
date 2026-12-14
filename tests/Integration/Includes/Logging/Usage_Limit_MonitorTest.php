<?php
/**
 * Integration tests for Usage_Limit_Monitor.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use DateTimeImmutable;
use DateTimeZone;
use WP_UnitTestCase;
use WordPress\AI\Embeddings\Sync\Embedding_Client;
use WordPress\AI\Embeddings\Sync\Embedding_Client_Exception;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\AI_Request_Log_Schema;
use WordPress\AI\Logging\Usage_Limit_Monitor;
use WordPress\AiClient\Common\Exception\TokenLimitReachedException;
use WordPress\AiClient\Events\BeforeGenerateEmbeddingEvent;
use WordPress\AiClient\Events\BeforeGenerateResultEvent;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;

/**
 * Usage_Limit_Monitor test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Logging\Usage_Limit_Monitor
 */
class Usage_Limit_MonitorTest extends WP_UnitTestCase {

	/**
	 * Log manager backed by the real request log table.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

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

		delete_option( 'wpai_request_logs_schema_version' );

		$this->manager = new AI_Request_Log_Manager();
		$this->manager->init();

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( "DELETE FROM {$table} WHERE 1=1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		delete_transient( Usage_Limit_Monitor::USAGE_TRANSIENT );
		delete_option( Usage_Limit_Monitor::ALERTS_OPTION );

		$this->emails = array();
		add_filter( 'pre_wp_mail', array( $this, 'capture_email' ), 10, 2 );
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_email' ) );
		delete_transient( Usage_Limit_Monitor::USAGE_TRANSIENT );
		delete_option( Usage_Limit_Monitor::ALERTS_OPTION );
		delete_option( 'wpai_request_logs_schema_version' );
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Records an email instead of sending it.
	 *
	 * @param bool|null            $short_circuit Short-circuit value.
	 * @param array<string, mixed> $atts          Email arguments.
	 * @return bool
	 */
	public function capture_email( $short_circuit, array $atts ): bool {
		$this->emails[] = $atts;

		return true;
	}

	/**
	 * Builds a before-generate event for a text request.
	 *
	 * @return \WordPress\AiClient\Events\BeforeGenerateResultEvent
	 */
	private function get_result_event(): BeforeGenerateResultEvent {
		return new BeforeGenerateResultEvent( array(), $this->createMock( ModelInterface::class ), CapabilityEnum::textGeneration() );
	}

	/**
	 * Logs a request that used the given number of tokens.
	 *
	 * @param int $tokens Total tokens.
	 */
	private function log_tokens( int $tokens ): void {
		$this->manager->log(
			array(
				'type'          => 'ai_client',
				'operation'     => 'openai:completions',
				'provider'      => 'openai',
				'tokens_input'  => $tokens,
				'tokens_output' => 0,
				'status'        => 'success',
			)
		);
	}

	/**
	 * A limit of zero disables the monitor.
	 */
	public function test_zero_limit_is_disabled(): void {
		$monitor = new Usage_Limit_Monitor( $this->manager, 0, 80 );
		$monitor->register();

		$this->assertFalse( $monitor->is_enabled() );

		$status = $monitor->get_status();
		$this->assertSame( Usage_Limit_Monitor::STATE_OK, $status['state'] );
		$this->assertSame( 0, $status['used'] );
	}

	/**
	 * Usage counts only this calendar month.
	 */
	public function test_month_usage_excludes_previous_months(): void {
		global $wpdb;

		$this->log_tokens( 300 );
		$this->log_tokens( 200 );

		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET timestamp = %s WHERE tokens_total = 200", gmdate( 'Y-m-d H:i:s', strtotime( '-40 days' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$monitor = new Usage_Limit_Monitor( $this->manager, 1000, 80 );

		$this->assertSame( 300, $monitor->get_month_usage( true ) );
	}

	/**
	 * The month starts at midnight in the site's time zone, not in UTC.
	 */
	public function test_month_usage_starts_at_local_midnight(): void {
		global $wpdb;

		update_option( 'timezone_string', 'America/New_York' );

		$month_start = ( new DateTimeImmutable( 'first day of this month 00:00', new DateTimeZone( 'America/New_York' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );

		$this->log_tokens( 200 );
		$this->log_tokens( 300 );

		// A minute before the month starts in New York: already the 1st in UTC, but still last month locally.
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET timestamp = %s WHERE tokens_total = 200", $month_start->modify( '-1 minute' )->format( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET timestamp = %s WHERE tokens_total = 300", $month_start->modify( '+1 minute' )->format( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertSame( 300, ( new Usage_Limit_Monitor( $this->manager, 1000, 80 ) )->get_month_usage( true ) );
	}

	/**
	 * Usage is cached and the cache is topped up as requests are logged.
	 */
	public function test_month_usage_cache_is_updated_on_logged_requests(): void {
		$monitor = new Usage_Limit_Monitor( $this->manager, 100000, 80 );

		$this->log_tokens( 100 );
		$this->assertSame( 100, $monitor->get_month_usage() );

		// Logged without the hook, so only a refresh sees it.
		$this->log_tokens( 50 );
		$this->assertSame( 100, $monitor->get_month_usage() );
		$this->assertSame( 150, $monitor->get_month_usage( true ) );

		$monitor->register();
		$this->log_tokens( 25 );
		$this->assertSame( 175, $monitor->get_month_usage() );

		remove_action( 'wpai_request_logged', array( $monitor, 'handle_request_logged' ) );
		remove_action( 'admin_notices', array( $monitor, 'render_admin_notice' ) );
	}

	/**
	 * Topping up the cache keeps its original expiry, so busy sites still refresh it.
	 */
	public function test_month_usage_cache_expiry_is_not_extended_by_logged_requests(): void {
		$monitor = new Usage_Limit_Monitor( $this->manager, 100000, 80 );
		$monitor->register();

		$this->log_tokens( 100 );
		$this->assertSame( 100, $monitor->get_month_usage() );

		$expires = get_transient( Usage_Limit_Monitor::USAGE_TRANSIENT )['expires'];
		$this->assertGreaterThan( time(), $expires );

		$this->log_tokens( 25 );

		$cached = get_transient( Usage_Limit_Monitor::USAGE_TRANSIENT );
		$this->assertSame( 125, $cached['tokens'] );
		$this->assertSame( $expires, $cached['expires'], 'Logging a request should not push back the refresh.' );
	}

	/**
	 * A cache past its stored expiry is recounted, even if the transient is still present.
	 */
	public function test_month_usage_recounts_stale_cache(): void {
		$this->log_tokens( 40 );

		set_transient(
			Usage_Limit_Monitor::USAGE_TRANSIENT,
			array(
				'month'   => wp_date( 'Y-m' ),
				'tokens'  => 99999,
				'expires' => time() - 1,
			)
		);

		$this->assertSame( 40, ( new Usage_Limit_Monitor( $this->manager, 1000, 80 ) )->get_month_usage() );
	}

	/**
	 * Deleting logs clears the cached usage, so the next check recounts.
	 */
	public function test_month_usage_recounts_after_logs_are_deleted(): void {
		$monitor = new Usage_Limit_Monitor( $this->manager, 1000, 80 );

		$this->log_tokens( 1200 );
		$this->assertSame( 1200, $monitor->get_month_usage() );

		$this->manager->delete_logs_older_than( 0 );

		$this->assertSame( 0, $monitor->get_month_usage(), 'Deleting logs should not leave a stale total, such as one that keeps blocking requests.' );
	}

	/**
	 * A cache from a previous month is ignored.
	 */
	public function test_month_usage_ignores_cache_from_other_month(): void {
		set_transient(
			Usage_Limit_Monitor::USAGE_TRANSIENT,
			array(
				'month'  => '1999-01',
				'tokens' => 99999,
			)
		);
		$this->log_tokens( 10 );

		$this->assertSame( 10, ( new Usage_Limit_Monitor( $this->manager, 1000, 80 ) )->get_month_usage() );
	}

	/**
	 * The state follows the threshold and the limit.
	 */
	public function test_status_states(): void {
		$monitor = new Usage_Limit_Monitor( $this->manager, 1000, 80 );

		$this->log_tokens( 799 );
		$status = $monitor->get_status( true );
		$this->assertSame( Usage_Limit_Monitor::STATE_OK, $status['state'] );
		$this->assertSame( 79, $status['percent'] );

		$this->log_tokens( 1 );
		$status = $monitor->get_status( true );
		$this->assertSame( Usage_Limit_Monitor::STATE_WARNING, $status['state'] );
		$this->assertSame( 80, $status['percent'] );

		$this->log_tokens( 200 );
		$status = $monitor->get_status( true );
		$this->assertSame( Usage_Limit_Monitor::STATE_EXCEEDED, $status['state'] );
		$this->assertSame( 100, $status['percent'] );
		$this->assertSame( 1000, $status['used'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $status['resets_at'] );
		$this->assertGreaterThan( time(), strtotime( $status['resets_at'] ) );
	}

	/**
	 * Each state is emailed once per month, and the limit email covers the warning.
	 */
	public function test_alerts_are_sent_once_per_state(): void {
		$monitor = new Usage_Limit_Monitor( $this->manager, 1000, 80 );
		$monitor->register();

		$this->log_tokens( 500 );
		$this->assertCount( 0, $this->emails );

		$this->log_tokens( 400 );
		$this->assertCount( 1, $this->emails );
		$this->assertSame( get_option( 'admin_email' ), $this->emails[0]['to'] );
		$this->assertStringContainsString( '90%', $this->emails[0]['subject'] );
		$this->assertStringContainsString( 'tools.php?page=ai-request-logs', $this->emails[0]['message'] );

		$this->log_tokens( 10 );
		$this->assertCount( 1, $this->emails, 'The warning should only be sent once.' );

		$this->log_tokens( 200 );
		$this->assertCount( 2, $this->emails );
		$this->assertStringContainsString( 'limit exceeded', $this->emails[1]['subject'] );

		$this->log_tokens( 200 );
		$this->assertCount( 2, $this->emails, 'The limit email should only be sent once.' );

		remove_action( 'wpai_request_logged', array( $monitor, 'handle_request_logged' ) );
		remove_action( 'admin_notices', array( $monitor, 'render_admin_notice' ) );
	}

	/**
	 * Going straight past the limit sends only the limit email.
	 */
	public function test_exceeding_without_warning_sends_single_email(): void {
		$this->log_tokens( 5000 );

		$monitor = new Usage_Limit_Monitor( $this->manager, 1000, 80 );

		$this->assertTrue( $monitor->maybe_send_alert() );
		$this->assertFalse( $monitor->maybe_send_alert() );
		$this->assertCount( 1, $this->emails );
		$this->assertSame(
			array( Usage_Limit_Monitor::STATE_EXCEEDED, Usage_Limit_Monitor::STATE_WARNING ),
			get_option( Usage_Limit_Monitor::ALERTS_OPTION )['states']
		);
	}

	/**
	 * Alerts recorded for a previous month do not suppress this month's alerts.
	 */
	public function test_alerts_from_previous_month_are_ignored(): void {
		update_option(
			Usage_Limit_Monitor::ALERTS_OPTION,
			array(
				'month'  => '1999-01',
				'states' => array( Usage_Limit_Monitor::STATE_WARNING, Usage_Limit_Monitor::STATE_EXCEEDED ),
			)
		);
		$this->log_tokens( 900 );

		$this->assertTrue( ( new Usage_Limit_Monitor( $this->manager, 1000, 80 ) )->maybe_send_alert() );
		$this->assertCount( 1, $this->emails );
	}

	/**
	 * Below the threshold no alert is sent.
	 */
	public function test_no_alert_below_threshold(): void {
		$this->log_tokens( 100 );

		$this->assertFalse( ( new Usage_Limit_Monitor( $this->manager, 1000, 80 ) )->maybe_send_alert() );
		$this->assertCount( 0, $this->emails );
		$this->assertFalse( get_option( Usage_Limit_Monitor::ALERTS_OPTION ) );
	}

	/**
	 * Emails can be turned off, and the alert is still recorded.
	 */
	public function test_email_can_be_disabled_by_filter(): void {
		add_filter( 'wpai_usage_limit_send_email', '__return_false' );
		$this->log_tokens( 900 );

		$this->assertFalse( ( new Usage_Limit_Monitor( $this->manager, 1000, 80 ) )->maybe_send_alert() );
		$this->assertCount( 0, $this->emails );
		$this->assertSame( array( Usage_Limit_Monitor::STATE_WARNING ), get_option( Usage_Limit_Monitor::ALERTS_OPTION )['states'] );

		remove_filter( 'wpai_usage_limit_send_email', '__return_false' );
	}

	/**
	 * An email that fails to send is not recorded, so it is tried again.
	 */
	public function test_failed_email_is_retried(): void {
		$this->log_tokens( 900 );
		$monitor = new Usage_Limit_Monitor( $this->manager, 1000, 80 );

		add_filter( 'pre_wp_mail', '__return_false', 20 );
		$this->assertFalse( $monitor->maybe_send_alert() );
		remove_filter( 'pre_wp_mail', '__return_false', 20 );

		$this->assertFalse( get_option( Usage_Limit_Monitor::ALERTS_OPTION ) );

		$this->assertTrue( $monitor->maybe_send_alert() );
		$this->assertSame( array( Usage_Limit_Monitor::STATE_WARNING ), get_option( Usage_Limit_Monitor::ALERTS_OPTION )['states'] );
	}

	/**
	 * Recipients can be changed or removed by filter.
	 */
	public function test_email_recipients_are_filterable(): void {
		$this->log_tokens( 900 );

		$recipients = static function (): array {
			return array( 'ops@example.com' );
		};
		add_filter( 'wpai_usage_limit_email_recipients', $recipients );

		( new Usage_Limit_Monitor( $this->manager, 1000, 80 ) )->maybe_send_alert();

		remove_filter( 'wpai_usage_limit_email_recipients', $recipients );

		$this->assertSame( array( 'ops@example.com' ), $this->emails[0]['to'] );

		delete_option( Usage_Limit_Monitor::ALERTS_OPTION );
		add_filter( 'wpai_usage_limit_email_recipients', '__return_empty_array' );

		$this->assertFalse( ( new Usage_Limit_Monitor( $this->manager, 1000, 80 ) )->maybe_send_alert() );
		$this->assertCount( 1, $this->emails );

		remove_filter( 'wpai_usage_limit_email_recipients', '__return_empty_array' );
	}

	/**
	 * Administrators see a warning notice at the threshold.
	 */
	public function test_admin_notice_warning(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->log_tokens( 850 );

		$output = get_echo( array( new Usage_Limit_Monitor( $this->manager, 1000, 80 ), 'render_admin_notice' ) );

		$this->assertStringContainsString( 'notice-warning', $output );
		$this->assertStringContainsString( '85%', $output );
		$this->assertStringContainsString( 'tools.php?page=ai-request-logs', $output );
	}

	/**
	 * Administrators see an error notice once the limit is reached.
	 */
	public function test_admin_notice_exceeded(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->log_tokens( 1200 );

		$output = get_echo( array( new Usage_Limit_Monitor( $this->manager, 1000, 80 ), 'render_admin_notice' ) );

		$this->assertStringContainsString( 'notice-error', $output );
		$this->assertStringContainsString( 'exceeding the monthly limit', $output );
		$this->assertStringNotContainsString( 'paused', $output );
	}

	/**
	 * No notice is shown below the threshold or to users who cannot manage options.
	 */
	public function test_admin_notice_hidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->log_tokens( 100 );

		$this->assertSame( '', get_echo( array( new Usage_Limit_Monitor( $this->manager, 1000, 80 ), 'render_admin_notice' ) ) );

		$this->log_tokens( 2000 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( '', get_echo( array( new Usage_Limit_Monitor( $this->manager, 1000, 80 ), 'render_admin_notice' ) ) );
	}

	/**
	 * Requests are not blocked at the limit by default.
	 */
	public function test_requests_are_not_blocked_by_default(): void {
		$monitor = new Usage_Limit_Monitor( $this->manager, 1000, 80 );
		$monitor->register();
		$this->log_tokens( 1500 );

		$status = $monitor->get_status( true );
		$this->assertSame( Usage_Limit_Monitor::STATE_EXCEEDED, $status['state'] );
		$this->assertFalse( $status['blocking'] );

		// Neither blocker throws.
		do_action( 'wp_ai_client_before_generate_result', $this->get_result_event() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$monitor->maybe_block_embedding();
	}

	/**
	 * The blocking filter stops generation requests once the limit is exceeded.
	 */
	public function test_generation_is_blocked_at_limit_when_filter_enabled(): void {
		$received = null;
		add_filter(
			'wpai_usage_limit_block_requests',
			static function ( $block, $status ) use ( &$received ) {
				$received = $status;
				return true;
			},
			10,
			2
		);

		$monitor = new Usage_Limit_Monitor( $this->manager, 1000, 80 );
		$monitor->register();
		$this->log_tokens( 1000 );

		$this->assertTrue( $monitor->get_status( true )['blocking'] );
		$this->assertIsArray( $received );
		$this->assertSame( Usage_Limit_Monitor::STATE_EXCEEDED, $received['state'] );
		$this->assertArrayNotHasKey( 'blocking', $received );

		$this->expectException( TokenLimitReachedException::class );
		$this->expectExceptionMessage( 'AI requests are paused until' );

		do_action( 'wp_ai_client_before_generate_result', $this->get_result_event() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
	}

	/**
	 * The blocking filter stops embedding requests with a provider error, which sync defers instead of failing.
	 */
	public function test_embeddings_are_blocked_at_limit_when_filter_enabled(): void {
		if ( ! class_exists( BeforeGenerateEmbeddingEvent::class ) ) {
			$this->markTestSkipped( 'Embedding events are not available.' );
		}

		add_filter( 'wpai_usage_limit_block_requests', '__return_true' );

		$monitor = new Usage_Limit_Monitor( $this->manager, 1000, 80 );
		$monitor->register();
		$this->log_tokens( 1000 );

		try {
			do_action(
				'wp_ai_client_before_generate_embedding', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
				new BeforeGenerateEmbeddingEvent( array(), $this->createMock( ModelInterface::class ), CapabilityEnum::embeddingGeneration() )
			);
			$this->fail( 'The embedding request should have been blocked.' );
		} catch ( Embedding_Client_Exception $e ) {
			// Any other class would use up the content's sync attempts and mark it failed before usage resets.
			$this->assertSame( Embedding_Client_Exception::PROVIDER, Embedding_Client::classify( $e ) );
			$this->assertStringContainsString( 'AI requests are paused until', $e->getMessage() );
		}
	}

	/**
	 * The blocking filter has no effect below the limit and is not consulted.
	 */
	public function test_requests_are_not_blocked_below_limit(): void {
		$calls = 0;
		add_filter(
			'wpai_usage_limit_block_requests',
			static function () use ( &$calls ) {
				++$calls;
				return true;
			}
		);

		$monitor = new Usage_Limit_Monitor( $this->manager, 1000, 80 );
		$monitor->register();
		$this->log_tokens( 900 );

		$this->assertFalse( $monitor->get_status( true )['blocking'] );

		do_action( 'wp_ai_client_before_generate_result', $this->get_result_event() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$monitor->maybe_block_embedding();

		$this->assertSame( 0, $calls );
	}

	/**
	 * With no limit set, nothing is blocked.
	 */
	public function test_requests_are_not_blocked_without_limit(): void {
		add_filter( 'wpai_usage_limit_block_requests', '__return_true' );
		$this->log_tokens( 5000 );

		$monitor = new Usage_Limit_Monitor( $this->manager, 0, 80 );
		$monitor->register();

		$this->assertFalse( $monitor->get_status( true )['blocking'] );

		$monitor->maybe_block_generation();
		$monitor->maybe_block_embedding();
	}

	/**
	 * The notice says requests are paused when blocking is on.
	 */
	public function test_admin_notice_when_blocking(): void {
		add_filter( 'wpai_usage_limit_block_requests', '__return_true' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->log_tokens( 1200 );

		$output = get_echo( array( new Usage_Limit_Monitor( $this->manager, 1000, 80 ), 'render_admin_notice' ) );

		$this->assertStringContainsString( 'notice-error', $output );
		$this->assertStringContainsString( 'AI requests are paused until', $output );
		$this->assertStringNotContainsString( 'Requests are not blocked', $output );
	}
}
