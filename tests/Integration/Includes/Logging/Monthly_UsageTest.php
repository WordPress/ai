<?php
/**
 * Integration tests for Monthly_Usage.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use DateTimeImmutable;
use DateTimeZone;
use WP_UnitTestCase;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\AI_Request_Log_Schema;
use WordPress\AI\Logging\Monthly_Usage;

/**
 * Monthly_Usage test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Logging\Monthly_Usage
 */
class Monthly_UsageTest extends WP_UnitTestCase {

	/**
	 * Log manager backed by the real request log table.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * Usage counter under test.
	 *
	 * @var \WordPress\AI\Logging\Monthly_Usage
	 */
	private Monthly_Usage $usage;

	/**
	 * Set up test case.
	 */
	protected function setUp(): void {
		parent::setUp();

		delete_option( 'wpai_request_logs_schema_version' );

		$this->manager = new AI_Request_Log_Manager();
		$this->manager->init();
		$this->usage = new Monthly_Usage( $this->manager );

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( "DELETE FROM {$table} WHERE 1=1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		Monthly_Usage::flush();
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		remove_action( 'wpai_request_logged', array( $this->usage, 'handle_request_logged' ), 5 );
		Monthly_Usage::flush();
		delete_option( 'wpai_request_logs_schema_version' );
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Logs a request that used the given number of tokens.
	 *
	 * @param int    $tokens Total tokens.
	 * @param string $slug   Plugin slug, or empty for an unattributed request.
	 */
	private function log_tokens( int $tokens, string $slug = '' ): void {
		$this->manager->log(
			array(
				'type'          => 'ai_client',
				'operation'     => 'openai:completions',
				'tokens_input'  => $tokens,
				'tokens_output' => 0,
				'status'        => 'success',
				'context'       => '' !== $slug ? array(
					'source' => array(
						'type' => 'plugin',
						'slug' => $slug,
					),
				) : array(),
			)
		);
	}

	/**
	 * Logged requests top up the cached total.
	 */
	public function test_total_is_topped_up_when_registered(): void {
		$this->usage->register();
		$this->log_tokens( 100 );

		$this->assertSame( 100, $this->usage->get_total() );

		$this->log_tokens( 40 );

		$this->assertSame( 140, $this->usage->get_total() );
		$this->assertSame( 140, get_transient( Monthly_Usage::TRANSIENT )['total'] );
	}

	/**
	 * Nothing is cached until the total is first read.
	 */
	public function test_logging_without_cache_does_not_create_one(): void {
		$this->usage->register();
		$this->log_tokens( 100 );

		$this->assertFalse( get_transient( Monthly_Usage::TRANSIENT ) );
	}

	/**
	 * Deleting logs drops the cached total.
	 */
	public function test_deleting_logs_flushes_the_cache(): void {
		$this->log_tokens( 100 );
		$this->assertSame( 100, $this->usage->get_total() );

		$this->manager->purge_all_logs();

		$this->assertFalse( get_transient( Monthly_Usage::TRANSIENT ) );
		$this->assertSame( 0, $this->usage->get_total() );
	}

	/**
	 * One count covers the total and each source; unattributed requests count towards the total only.
	 */
	public function test_usage_by_source(): void {
		$this->log_tokens( 100, 'alpha' );
		$this->log_tokens( 50, 'beta' );
		$this->log_tokens( 25 );

		$this->assertSame( 175, $this->usage->get_total( true ) );
		$this->assertSame(
			array(
				'plugin:alpha' => 100,
				'plugin:beta'  => 50,
			),
			$this->usage->get_by_source()
		);

		$this->usage->register();
		$this->log_tokens( 10, 'beta' );
		$this->log_tokens( 5 );

		$this->assertSame( 190, $this->usage->get_total() );
		$this->assertSame( 60, $this->usage->get_by_source()['plugin:beta'] );
	}

	/**
	 * Usage counts only this calendar month.
	 */
	public function test_total_excludes_previous_months(): void {
		global $wpdb;

		$this->log_tokens( 300 );
		$this->log_tokens( 200 );

		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET timestamp = %s WHERE tokens_total = 200", gmdate( 'Y-m-d H:i:s', strtotime( '-40 days' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertSame( 300, $this->usage->get_total( true ) );
	}

	/**
	 * The month starts at midnight in the site's time zone, not in UTC.
	 */
	public function test_month_starts_at_local_midnight(): void {
		global $wpdb;

		update_option( 'timezone_string', 'America/New_York' );

		$month_start = ( new DateTimeImmutable( 'first day of this month 00:00', new DateTimeZone( 'America/New_York' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );

		$this->log_tokens( 200 );
		$this->log_tokens( 300 );

		// A minute before the month starts in New York: already the 1st in UTC, but still last month locally.
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET timestamp = %s WHERE tokens_total = 200", $month_start->modify( '-1 minute' )->format( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET timestamp = %s WHERE tokens_total = 300", $month_start->modify( '+1 minute' )->format( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertSame( 300, $this->usage->get_total( true ) );
	}

	/**
	 * Requests logged while the counter is not listening are only seen after a refresh.
	 */
	public function test_unregistered_requests_need_a_refresh(): void {
		$this->log_tokens( 100 );
		$this->assertSame( 100, $this->usage->get_total() );

		$this->log_tokens( 50 );
		$this->assertSame( 100, $this->usage->get_total() );
		$this->assertSame( 150, $this->usage->get_total( true ) );
	}

	/**
	 * Topping up the cache keeps its original expiry, so busy sites still recount.
	 */
	public function test_top_up_keeps_the_cache_expiry(): void {
		$this->usage->register();

		$this->log_tokens( 100 );
		$this->assertSame( 100, $this->usage->get_total() );

		$expires = get_transient( Monthly_Usage::TRANSIENT )['expires'];
		$this->assertGreaterThan( time(), $expires );

		$this->log_tokens( 25 );

		$cached = get_transient( Monthly_Usage::TRANSIENT );
		$this->assertSame( 125, $cached['total'] );
		$this->assertSame( $expires, $cached['expires'], 'Logging a request should not push back the recount.' );
	}

	/**
	 * A cache past its stored expiry is recounted, even if the transient is still present.
	 */
	public function test_stale_cache_is_recounted(): void {
		$this->log_tokens( 40 );

		set_transient(
			Monthly_Usage::TRANSIENT,
			array(
				'month'     => wp_date( 'Y-m' ),
				'total'     => 99999,
				'by_source' => array(),
				'by_user'   => array(),
				'expires'   => time() - 1,
			)
		);

		$this->assertSame( 40, $this->usage->get_total() );
	}

	/**
	 * A cache from a previous month is ignored.
	 */
	public function test_cache_from_another_month_is_ignored(): void {
		set_transient(
			Monthly_Usage::TRANSIENT,
			array(
				'month'     => '1999-01',
				'total'     => 99999,
				'by_source' => array(),
				'by_user'   => array(),
				'expires'   => time() + 60,
			)
		);
		$this->log_tokens( 10 );

		$this->assertSame( 10, $this->usage->get_total() );
	}

	/**
	 * The same count also covers each logged-in user; requests without a user count towards the total only.
	 */
	public function test_usage_by_user(): void {
		$alice = self::factory()->user->create();
		$bob   = self::factory()->user->create();

		wp_set_current_user( $alice );
		$this->log_tokens( 100, 'alpha' );
		$this->log_tokens( 40, 'beta' );
		wp_set_current_user( $bob );
		$this->log_tokens( 30, 'alpha' );
		wp_set_current_user( 0 );
		$this->log_tokens( 5 );

		$this->assertSame( 175, $this->usage->get_total( true ) );
		$this->assertSame(
			array(
				$alice => 140,
				$bob   => 30,
			),
			$this->usage->get_by_user()
		);

		$this->usage->register();
		wp_set_current_user( $bob );
		$this->log_tokens( 20 );

		$this->assertSame( 50, $this->usage->get_by_user()[ $bob ] );
	}

	/**
	 * A cache written before per-user counts existed is recounted, not read as empty.
	 */
	public function test_recounts_cache_without_user_breakdown(): void {
		$user = self::factory()->user->create();
		wp_set_current_user( $user );
		$this->log_tokens( 70 );

		set_transient(
			Monthly_Usage::TRANSIENT,
			array(
				'month'     => \WordPress\AI\Logging\Usage_Month::key(),
				'total'     => 70,
				'by_source' => array(),
				'expires'   => time() + 60,
			)
		);

		$this->assertSame( array( $user => 70 ), $this->usage->get_by_user() );
	}
}
