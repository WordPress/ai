<?php
/**
 * Integration tests for AI request log repository.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_UnitTestCase;
use WordPress\AI\Logging\AI_Request_Log_Repository;
use WordPress\AI\Logging\AI_Request_Log_Schema;

/**
 * AI_Request_Log_Repository test case.
 *
 * @since 1.0.0
 *
 * @covers \WordPress\AI\Logging\AI_Request_Log_Repository
 */
class AI_Request_Log_RepositoryTest extends WP_UnitTestCase {

	/**
	 * Repository instance under test.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Repository
	 */
	private AI_Request_Log_Repository $repository;

	/**
	 * Schema instance.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Schema
	 */
	private AI_Request_Log_Schema $schema;

	/**
	 * Set up test case.
	 *
	 * @since 1.0.0
	 */
	protected function setUp(): void {
		parent::setUp();

		// Force schema recreation in case a prior test's TRUNCATE broke the table state.
		delete_option( 'wpai_request_logs_schema_version' );

		$this->schema = new AI_Request_Log_Schema();
		$this->schema->maybe_upgrade_table();

		$this->repository = new AI_Request_Log_Repository( $this->schema );

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( "DELETE FROM {$table} WHERE 1=1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.0.0
	 */
	protected function tearDown(): void {
		$this->repository->invalidate_caches();
		parent::tearDown();
	}

	/**
	 * Inserts a sample log entry and returns its ID.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $overrides Optional field overrides.
	 * @return string The log ID.
	 */
	private function insert_log( array $overrides = array() ): string {
		$defaults = array(
			'type'          => 'ai_client',
			'operation'     => 'openai:completions',
			'provider'      => 'openai',
			'model'         => 'gpt-4o',
			'duration_ms'   => 150,
			'tokens_input'  => 100,
			'tokens_output' => 50,
			'status'        => 'success',
			'user_id'       => get_current_user_id(),
			'context'       => array(
				'input_preview'  => 'Test input prompt',
				'output_preview' => 'Test output response',
			),
		);

		$log_id = $this->repository->insert( array_merge( $defaults, $overrides ) );
		$this->assertIsString( $log_id );

		return $log_id;
	}

	/**
	 * Tests that insert stores a log, fires its action, and find() returns it formatted.
	 *
	 * @since 1.0.0
	 */
	public function test_insert_and_find(): void {
		$hook_fired = false;

		add_action(
			'wpai_request_logged',
			static function () use ( &$hook_fired ): void {
				$hook_fired = true;
			}
		);

		$log_id = $this->insert_log(
			array(
				'tokens_input'  => 500,
				'tokens_output' => 500,
				'duration_ms'   => 2000,
				'context'       => array(
					'input_preview'  => 'The request preview text',
					'output_preview' => 'The response preview text',
				),
			)
		);

		remove_all_actions( 'wpai_request_logged' );

		$this->assertTrue( $hook_fired, 'The wpai_request_logged action should fire after insert.' );
		$this->assertMatchesRegularExpression(
			'/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/',
			$log_id,
			'Insert should return a UUID string.'
		);

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT request_preview, response_preview FROM {$table} WHERE log_id = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$log_id
			),
			ARRAY_A
		);

		$this->assertSame( 'The request preview text', $row['request_preview'], 'Insert should store the request preview from context.' );
		$this->assertSame( 'The response preview text', $row['response_preview'], 'Insert should store the response preview from context.' );

		$log = $this->repository->find( $log_id );

		$this->assertIsArray( $log, 'find() should return an array.' );
		$this->assertSame( $log_id, $log['id'], 'find() should return the log ID.' );
		$this->assertArrayHasKey( 'timestamp', $log, 'find() should include the timestamp.' );
		$this->assertArrayHasKey( 'type', $log, 'find() should include the type.' );
		$this->assertArrayHasKey( 'operation', $log, 'find() should include the operation.' );
		$this->assertArrayHasKey( 'provider', $log, 'find() should include the provider.' );
		$this->assertSame( 1000, $log['tokens_total'], 'Insert should calculate the token total.' );
		// 1000 tokens / 2 seconds = 500 tokens/sec.
		$this->assertEqualsWithDelta( 500.0, $log['tokens_per_second'], 0.1, 'find() should calculate tokens per second.' );

		$this->assertNull( $this->repository->find( '00000000-0000-0000-0000-000000000000' ), 'find() should return null for a nonexistent ID.' );
	}

	/**
	 * Tests the query filters, search and next cursor against a shared set of logs.
	 *
	 * Search uses the LIKE-based fallback because fulltext is disabled in transactions.
	 *
	 * @since 1.0.0
	 */
	public function test_query_filters(): void {
		$user_id = $this->factory()->user->create( array( 'role' => 'editor' ) );

		$this->insert_log(
			array(
				'type'          => 'ai_client',
				'status'        => 'success',
				'provider'      => 'openai',
				'operation'     => 'openai:completions',
				'user_id'       => $user_id,
				'tokens_input'  => 50,
				'tokens_output' => 50,
			)
		);
		$this->insert_log(
			array(
				'type'          => 'ability',
				'status'        => 'error',
				'error_message' => 'timeout',
				'provider'      => 'anthropic',
				'operation'     => 'anthropic:messages',
				'user_id'       => 0,
				'tokens_input'  => 0,
				'tokens_output' => 0,
			)
		);
		$this->insert_log(
			array(
				'type'          => 'ai_client',
				'status'        => 'success',
				'provider'      => 'openai',
				'operation'     => 'openai:images/generations',
				'user_id'       => 0,
				'tokens_input'  => 1000,
				'tokens_output' => 500,
			)
		);

		$result = $this->repository->query();
		$this->assertSame( 3, $result['total'], 'No filters should return all logs.' );
		$this->assertCount( 3, $result['items'], 'No filters should return all items.' );
		$this->assertArrayHasKey( 'id', $result['next_cursor'], 'The next cursor should include an ID.' );
		$this->assertArrayHasKey( 'timestamp', $result['next_cursor'], 'The next cursor should include a timestamp.' );

		$result = $this->repository->query( array( 'type' => 'ability' ) );
		$this->assertSame( 1, $result['total'], 'Should filter by type.' );
		$this->assertSame( 'ability', $result['items'][0]['type'], 'Type filter should return matching items.' );

		$result = $this->repository->query( array( 'status' => 'error' ) );
		$this->assertSame( 1, $result['total'], 'Should filter by status.' );
		$this->assertSame( 'error', $result['items'][0]['status'], 'Status filter should return matching items.' );

		$result = $this->repository->query( array( 'provider' => 'anthropic' ) );
		$this->assertSame( 1, $result['total'], 'Should filter by provider.' );
		$this->assertSame( 'anthropic', $result['items'][0]['provider'], 'Provider filter should return matching items.' );

		$result = $this->repository->query( array( 'operation' => 'openai:completions' ) );
		$this->assertSame( 1, $result['total'], 'Should filter by a single operation.' );

		$result = $this->repository->query( array( 'operation' => 'openai:completions,anthropic:messages' ) );
		$this->assertSame( 2, $result['total'], 'Should filter by multiple comma-separated operations.' );

		$result = $this->repository->query( array( 'operation' => ',openai:completions' ) );
		$this->assertSame( 1, $result['total'], 'Should ignore leading empty operation segments.' );
		$this->assertSame( 'openai:completions', $result['items'][0]['operation'], 'Operation filter should return matching items.' );

		$result = $this->repository->query( array( 'user_id' => $user_id ) );
		$this->assertSame( 1, $result['total'], 'Should filter by user ID.' );

		$result = $this->repository->query( array( 'tokens_filter' => 'none' ) );
		$this->assertSame( 1, $result['total'], 'tokens_filter none should match entries without tokens.' );

		$result = $this->repository->query( array( 'tokens_filter' => 'gt:500' ) );
		$this->assertSame( 1, $result['total'], 'tokens_filter gt:N should match entries above N.' );

		$result = $this->repository->query(
			array(
				'date_from' => gmdate( 'Y-m-d 00:00:00' ),
				'date_to'   => gmdate( 'Y-m-d 23:59:59' ),
			)
		);
		$this->assertSame( 3, $result['total'], 'Should filter by date range.' );

		$result = $this->repository->query( array( 'search' => 'completions' ) );
		$this->assertSame( 1, $result['total'], 'Search should match the operation.' );

		$result = $this->repository->query( array( 'orderby' => 'invalid_column' ) );
		$this->assertSame( 3, $result['total'], 'An invalid orderby column should fall back to timestamp.' );
	}

	/**
	 * Tests offset-based pagination and ordering by a column.
	 *
	 * @since 1.0.0
	 */
	public function test_query_paginates_and_orders(): void {
		foreach ( array( 50, 200, 100, 150, 120 ) as $duration_ms ) {
			$this->insert_log( array( 'duration_ms' => $duration_ms ) );
		}

		$result = $this->repository->query(
			array(
				'per_page' => 2,
				'page'     => 1,
			)
		);

		$this->assertSame( 5, $result['total'], 'Pagination should report the full total.' );
		$this->assertCount( 2, $result['items'], 'Pagination should limit the items per page.' );
		$this->assertSame( 3, $result['pages'], 'Pagination should report the page count.' );

		$result = $this->repository->query(
			array(
				'orderby' => 'duration_ms',
				'order'   => 'ASC',
			)
		);

		$this->assertSame( 50, $result['items'][0]['duration_ms'], 'Ordering should put the shortest duration first.' );
		$this->assertSame( 200, $result['items'][4]['duration_ms'], 'Ordering should put the longest duration last.' );
	}

	/**
	 * Tests that get_summary aggregates statistics, caches the result, and that the cache can be invalidated.
	 *
	 * @since 1.0.0
	 */
	public function test_get_summary_aggregates_and_caches(): void {
		$summary = $this->repository->get_summary( 'all', true );

		$this->assertSame( 0, $summary['total_requests'], 'An empty table should have no requests.' );
		$this->assertSame( 0, $summary['total_tokens'], 'An empty table should have no tokens.' );

		$this->insert_log(
			array(
				'provider'      => 'openai',
				'tokens_input'  => 100,
				'tokens_output' => 50,
				'status'        => 'success',
			)
		);
		$this->insert_log(
			array(
				'provider'      => 'anthropic',
				'tokens_input'  => 200,
				'tokens_output' => 100,
				'status'        => 'error',
				'error_message' => 'rate limited',
			)
		);

		$summary = $this->repository->get_summary( 'all', true );

		$this->assertSame( 2, $summary['total_requests'], 'Summary should count all requests.' );
		$this->assertGreaterThan( 0, $summary['total_tokens'], 'Summary should total the tokens.' );
		$this->assertArrayHasKey( 'by_type', $summary, 'Summary should group by type.' );
		$this->assertArrayHasKey( 'by_provider', $summary, 'Summary should group by provider.' );
		$this->assertArrayHasKey( 'success', $summary['by_status'], 'Summary should count successes.' );
		$this->assertArrayHasKey( 'error', $summary['by_status'], 'Summary should count errors.' );

		// Manually set the transient to a known value to verify the cache is used.
		$cached         = $summary;
		$cached['test'] = 'cached_marker';
		set_transient( 'wpai_request_logs_summary_all', $cached, 300 );

		$this->assertSame( 'cached_marker', $this->repository->get_summary( 'all', false )['test'], 'Summary should be served from the cache.' );

		$this->repository->invalidate_summary_cache();

		$this->assertFalse( get_transient( 'wpai_request_logs_summary_all' ), 'invalidate_summary_cache() should clear the cached summary.' );
	}

	/**
	 * Tests that windowed summary periods use a fixed 30-day month and compare against UTC.
	 *
	 * The dashboard labels the month period "Last 30 Days" and the logs table filters
	 * it as a fixed 30-day window, so the summary cutoff must also be 30 days. A calendar
	 * INTERVAL 1 MONTH spans 28–31 days depending on the month.
	 *
	 * Timestamps are written with current_time( 'mysql', true ) (UTC), so the period
	 * cutoff in get_date_condition() must also be evaluated in UTC. Otherwise on a
	 * MySQL session whose time zone is ahead of UTC, recent rows are excluded from
	 * "Last Minute"/"Last Hour"/etc. summaries.
	 *
	 * @since 1.1.0
	 */
	public function test_get_summary_windowed_periods(): void {
		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;

		// Just inside the 30-day window (29 days, 23 hours old).
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$table,
			array(
				'log_id'    => wp_generate_uuid4(),
				'timestamp' => gmdate( 'Y-m-d H:i:s', strtotime( '-29 days -23 hours' ) ),
				'type'      => 'ai_client',
				'operation' => 'openai:completions',
				'status'    => 'success',
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);

		// Just outside the 30-day window (30 days, 1 hour old).
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$table,
			array(
				'log_id'    => wp_generate_uuid4(),
				'timestamp' => gmdate( 'Y-m-d H:i:s', strtotime( '-30 days -1 hour' ) ),
				'type'      => 'ai_client',
				'operation' => 'openai:completions',
				'status'    => 'success',
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);

		$this->insert_log();

		$this->assertSame( 2, $this->repository->get_summary( 'month', true )['total_requests'], 'The month period should span a fixed 30-day window.' );

		$wpdb->query( "SET time_zone = '+13:00'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		try {
			$this->assertSame( 1, $this->repository->get_summary( 'hour', true )['total_requests'], 'The hour period should be evaluated in UTC.' );
		} finally {
			$wpdb->query( "SET time_zone = '+00:00'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Tests that get_filter_options returns sorted distinct values, and that its cache can be invalidated.
	 *
	 * @since 1.0.0
	 */
	public function test_get_filter_options_returns_sorted_distinct_values(): void {
		$this->insert_log(
			array(
				'provider' => 'openai',
				'status'   => 'success',
			)
		);
		$this->insert_log(
			array(
				'provider'      => 'anthropic',
				'status'        => 'error',
				'error_message' => 'fail',
			)
		);

		$options = $this->repository->get_filter_options( true );

		$this->assertSame( 'anthropic', $options['providers'][0], 'Providers should be sorted alphabetically (first).' );
		$this->assertSame( 'openai', $options['providers'][1], 'Providers should be sorted alphabetically (second).' );
		$this->assertContains( 'success', $options['statuses'], 'Statuses should include success.' );
		$this->assertContains( 'error', $options['statuses'], 'Statuses should include error.' );

		$this->repository->invalidate_filter_cache();

		$this->assertFalse( get_transient( 'wpai_request_logs_filter_options' ), 'invalidate_filter_cache() should clear the transient.' );
	}

	/**
	 * Tests that cleanup_by_retention deletes old logs and measures the cutoff in UTC.
	 *
	 * A row whose UTC age is still inside the retention window must not be deleted
	 * just because the session time zone shifts NOW() ahead. Using a +13:00 session
	 * with a row 29 days 18 hours old triggers the bug when the cutoff is built
	 * from NOW() but not from UTC_TIMESTAMP().
	 *
	 * @since 1.0.0
	 */
	public function test_cleanup_by_retention_deletes_old_logs_in_utc(): void {
		$this->insert_log();

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;

		foreach ( array( strtotime( '-60 days' ), time() - ( 29 * DAY_IN_SECONDS + 18 * HOUR_IN_SECONDS ) ) as $time ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$table,
				array(
					'log_id'    => wp_generate_uuid4(),
					'timestamp' => gmdate( 'Y-m-d H:i:s', $time ),
					'type'      => 'ai_client',
					'operation' => 'openai:completions',
					'status'    => 'success',
				),
				array( '%s', '%s', '%s', '%s', '%s' )
			);
		}

		$wpdb->query( "SET time_zone = '+13:00'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		try {
			$this->assertSame( 1, $this->repository->cleanup_by_retention( 30 ), 'Only the log outside the retention window should be deleted.' );
			$this->assertSame( 2, $this->repository->query()['total'], 'Logs inside the retention window should remain.' );
		} finally {
			$wpdb->query( "SET time_zone = '+00:00'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Tests that purge_all returns the row count and empties the table.
	 *
	 * This test must run last in the class because purge_all() uses
	 * TRUNCATE TABLE which auto-commits the transaction.
	 *
	 * @since 1.0.0
	 */
	public function test_purge_all_returns_count(): void {
		$this->insert_log();
		$this->insert_log();
		$this->insert_log();

		$deleted = $this->repository->purge_all();

		$this->assertSame( 3, $deleted );
	}
}
