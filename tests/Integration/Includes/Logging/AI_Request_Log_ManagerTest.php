<?php
/**
 * Integration tests for AI request logging manager.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_UnitTestCase;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\AI_Request_Log_Repository;
use WordPress\AI\Logging\AI_Request_Log_Schema;
use WordPress\AI\Logging\REST\AI_Request_Log_Controller;

/**
 * AI_Request_Log_Manager test case.
 *
 * @since 1.0.0
 *
 * @covers \WordPress\AI\Logging\AI_Request_Log_Manager
 */
class AI_Request_Log_ManagerTest extends WP_UnitTestCase {

	/**
	 * Manager instance under test.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * Set up test case.
	 *
	 * @since 1.0.0
	 */
	protected function setUp(): void {
		parent::setUp();

		// Force schema recreation in case a prior test's TRUNCATE broke the table state.
		delete_option( 'wpai_request_logs_schema_version' );

		$this->manager = new AI_Request_Log_Manager();
		$this->manager->init();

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
		delete_option( 'wpai_request_logs_schema_version' );
		wp_clear_scheduled_hook( 'wpai_request_logs_cleanup' );
		remove_all_filters( 'wpai_request_log_retention_days' );

		parent::tearDown();
	}

	/**
	 * Tests that log persists an entry with its context and fires the write action.
	 *
	 * @since 1.0.0
	 */
	public function test_log_persists_entry_and_fires_action(): void {
		$captured = array();

		// Removed by callback rather than with remove_all_actions(), since
		// wpai_request_logged is a public hook other code may listen on.
		$listener = static function ( $log_id, $data ) use ( &$captured ) {
			$captured[] = array( $log_id, $data );
		};

		add_action( 'wpai_request_logged', $listener, 10, 2 );

		$log_id = $this->manager->log(
			array(
				'type'          => 'ai_client',
				'operation'     => 'completion',
				'provider'      => 'openai',
				'model'         => 'gpt-5-nano',
				'duration_ms'   => 120,
				'tokens_input'  => 200,
				'tokens_output' => 50,
				'status'        => 'success',
				'user_id'       => get_current_user_id(),
				'context'       => array(
					'ability' => 'ai/example',
					'source'  => array(
						'type' => 'plugin',
						'slug' => 'ai',
						'name' => 'AI',
						'file' => 'ai/includes/Abilities/Title_Generation/Title_Generation.php',
					),
				),
			)
		);

		remove_action( 'wpai_request_logged', $listener, 10 );

		$this->assertIsString( $log_id, 'log() should return the log ID.' );

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$sql   = "SELECT operation, status, tokens_total FROM {$table} WHERE log_id = %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$log_id,
			),
			ARRAY_A
		);

		$this->assertIsArray( $row, 'The row should be stored.' );
		$this->assertSame( 'completion', $row['operation'], 'The operation should be stored.' );
		$this->assertSame( 'success', $row['status'], 'The status should be stored.' );
		$this->assertSame( 250, (int) $row['tokens_total'], 'The token total should be stored.' );

		$log = $this->manager->get_log( $log_id );

		$this->assertSame( 'plugin', $log['context']['source']['type'], 'The context source type should be retrievable.' );
		$this->assertSame( 'ai', $log['context']['source']['slug'], 'The context source slug should be retrievable.' );

		$this->assertCount( 1, $captured, 'The write action should fire once.' );
		$this->assertSame( $log_id, $captured[0][0], 'The write action should receive the log ID.' );
		$this->assertSame( 'ai_client', $captured[0][1]['type'], 'The write action should receive the stored row.' );
	}

	/**
	 * Tests that previews can be omitted while preserving request errors and metrics.
	 *
	 * @since 1.6.0
	 */
	public function test_log_can_omit_request_and_response_content(): void {
		add_filter( 'wpai_request_log_include_content', '__return_false' );
		try {
			$log_id = $this->manager->log(
				array(
					'type'          => 'ai_client',
					'operation'     => 'completion',
					'status'        => 'error',
					'error_message' => 'The provider request timed out.',
					'context'       => array(
						'input_preview'  => 'Unpublished draft.',
						'output_preview' => 'Response quoting the draft.',
						'request_kind'   => 'text',
					),
				)
			);
		} finally {
			remove_filter( 'wpai_request_log_include_content', '__return_false' );
		}

		$this->assertIsString( $log_id );
		$log = $this->manager->get_log( $log_id );
		$this->assertIsArray( $log );
		$this->assertSame( array( 'request_kind' => 'text' ), $log['context'] );
		$this->assertSame( 'The provider request timed out.', $log['error_message'] );
	}

	/**
	 * Tests that search matches request_preview content and falls back to LIKE for short terms.
	 *
	 * @since 1.0.0
	 */
	public function test_get_logs_search_matches_request_preview(): void {
		$short_id = $this->manager->log(
			array(
				'type'      => 'ai_client',
				'operation' => 'openai:responses',
				'status'    => 'success',
				'context'   => array(
					'input_preview' => 'AI prompt about colors',
				),
			)
		);

		$result = $this->manager->get_logs( array( 'search' => 'AI' ) );

		$this->assertSame( 1, $result['total'], 'Short terms should fall back to LIKE.' );
		$this->assertSame( $short_id, $result['items'][0]['id'], 'Short-term search should return the matching log.' );

		$matching_id = $this->manager->log(
			array(
				'type'      => 'ai_client',
				'operation' => 'openai:images/generations',
				'status'    => 'success',
				'context'   => array(
					'input_preview' => 'Prompt: A llama sitting on a mountain',
				),
			)
		);

		// Non matching entry to ensure search filters correctly.
		$this->manager->log(
			array(
				'type'      => 'ai_client',
				'operation' => 'openai:images/generations',
				'status'    => 'success',
				'context'   => array(
					'input_preview' => 'Prompt: Sunset over the ocean',
				),
			)
		);

		$result = $this->manager->get_logs( array( 'search' => 'llama' ) );

		$this->assertSame( 1, $result['total'], 'Search should match the request preview.' );
		$this->assertSame( $matching_id, $result['items'][0]['id'], 'Search should return the matching log.' );
	}

	/**
	 * Tests that retention defaults to forever, is filterable, and that cleanup_old_logs respects the default.
	 *
	 * @since 1.0.0
	 */
	public function test_retention_days_and_cleanup_old_logs(): void {
		$this->manager->log(
			array(
				'type'      => 'ai_client',
				'operation' => 'openai:completions',
				'status'    => 'success',
			)
		);

		$this->assertSame( 0, $this->manager->get_retention_days(), 'Retention should default to 0 (forever).' );
		$this->assertSame( 0, $this->manager->cleanup_old_logs(), 'Nothing should be deleted with the default retention.' );

		add_filter(
			'wpai_request_log_retention_days',
			static function () {
				return 14;
			}
		);

		$this->assertSame( 14, $this->manager->get_retention_days(), 'Retention should be filterable.' );
	}

	/**
	 * Tests that purge_all_logs returns the deleted row count.
	 *
	 * This test uses TRUNCATE internally, so it must run last
	 * in the class to avoid breaking the transaction.
	 *
	 * @since 1.0.0
	 */
	public function test_purge_all_logs_returns_deleted_count(): void {
			$this->manager->log(
				array(
					'type'      => 'ai_client',
					'operation' => 'openai:completions',
					'status'    => 'success',
				)
			);

		$deleted = $this->manager->purge_all_logs();

		$this->assertIsInt( $deleted );
	}

	/**
	 * Inserts a log entry with a timestamp the given number of days in the past.
	 *
	 * @since 1.5.0
	 *
	 * @param int $days_ago How many days old the entry should be.
	 */
	private function insert_log_days_ago( int $days_ago ): void {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME,
			array(
				'log_id'    => wp_generate_uuid4(),
				'timestamp' => gmdate( 'Y-m-d H:i:s', strtotime( "-{$days_ago} days" ) ),
				'type'      => 'ai_client',
				'operation' => 'openai:completions',
				'status'    => 'success',
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Tests that delete_logs_older_than only deletes older entries, ignores the retention
	 * filter, and invalidates caches when entries are deleted.
	 *
	 * @since 1.5.0
	 */
	public function test_delete_logs_older_than_deletes_only_older_entries(): void {
		add_filter(
			'wpai_request_log_retention_days',
			static function () {
				return 7;
			}
		);

		$this->insert_log_days_ago( 400 );
		$this->insert_log_days_ago( 100 );
		$this->insert_log_days_ago( 60 );
		$this->insert_log_days_ago( 10 );
		$this->manager->log(
			array(
				'type'      => 'ai_client',
				'operation' => 'openai:completions',
				'status'    => 'success',
			)
		);

		set_transient( 'wpai_request_logs_summary_all', array( 'total_requests' => 99 ), 300 );
		set_transient( 'wpai_request_logs_filter_options', array( 'providers' => array( 'stale' ) ), 300 );

		$this->assertSame( 1, $this->manager->delete_logs_older_than( 365 ), 'Only entries older than 365 days should be deleted.' );
		$this->assertFalse( get_transient( 'wpai_request_logs_summary_all' ), 'Deleting should invalidate the summary cache.' );
		$this->assertFalse( get_transient( 'wpai_request_logs_filter_options' ), 'Deleting should invalidate the filter options cache.' );
		$this->assertSame( 4, $this->manager->get_logs()['total'], 'Newer entries should remain.' );

		$this->assertSame( 2, $this->manager->delete_logs_older_than( 30 ), 'Only entries older than 30 days should be deleted, ignoring the retention filter.' );
		$this->assertSame( 2, $this->manager->get_logs()['total'], 'Entries within 30 days should remain.' );
	}

	/**
	 * Tests that delete_logs_older_than returns 0 and keeps caches when no entries are old enough.
	 *
	 * @since 1.5.0
	 */
	public function test_delete_logs_older_than_returns_zero_when_nothing_is_old_enough(): void {
		$this->insert_log_days_ago( 10 );

		set_transient( 'wpai_request_logs_summary_all', array( 'total_requests' => 99 ), 300 );

		$this->assertSame( 0, $this->manager->delete_logs_older_than( 30 ), 'Nothing should be deleted.' );
		$this->assertSame( 1, $this->manager->get_logs()['total'], 'The entry should remain.' );
		$this->assertSame( array( 'total_requests' => 99 ), get_transient( 'wpai_request_logs_summary_all' ), 'Caches should be kept when nothing is deleted.' );
	}

	/**
	 * Tests that delete_logs_older_than with 0 or a negative value deletes all logs.
	 *
	 * This test uses TRUNCATE internally, which commits the open transaction,
	 * so it avoids writing anything (such as transients) that would leak into
	 * later tests. setUp() recreates the table state for later tests.
	 *
	 * @since 1.5.0
	 *
	 * @dataProvider data_delete_all_days
	 *
	 * @param int $days Days value that should delete every log.
	 */
	public function test_delete_logs_older_than_non_positive_deletes_all( int $days ): void {
		$this->insert_log_days_ago( 400 );
		$this->insert_log_days_ago( 0 );

		$this->assertSame( 2, $this->manager->delete_logs_older_than( $days ) );
		$this->assertSame( 0, $this->manager->get_logs()['total'] );
	}

	/**
	 * Data provider for test_delete_logs_older_than_non_positive_deletes_all().
	 *
	 * @since 1.5.0
	 *
	 * @return array<string, array{0: int}>
	 */
	public function data_delete_all_days(): array {
		return array(
			'zero'     => array( 0 ),
			'negative' => array( -1 ),
		);
	}

	/**
	 * Tests the delegating accessors, summary and filter option structures, and the timer.
	 *
	 * @since 1.0.0
	 */
	public function test_delegates_return_expected_structures(): void {
		$this->assertInstanceOf( AI_Request_Log_Schema::class, $this->manager->get_schema(), 'get_schema() should return the schema.' );
		$this->assertInstanceOf( AI_Request_Log_Repository::class, $this->manager->get_repository(), 'get_repository() should return the repository.' );

		$summary = $this->manager->get_summary( 'all' );

		$this->assertArrayHasKey( 'total_requests', $summary, 'Summary should include total_requests.' );
		$this->assertArrayHasKey( 'total_tokens', $summary, 'Summary should include total_tokens.' );
		$this->assertArrayHasKey( 'avg_duration_ms', $summary, 'Summary should include avg_duration_ms.' );
		$this->assertArrayHasKey( 'success_rate', $summary, 'Summary should include success_rate.' );

		$options = $this->manager->get_filter_options();

		$this->assertArrayHasKey( 'types', $options, 'Filter options should include types.' );
		$this->assertArrayHasKey( 'providers', $options, 'Filter options should include providers.' );
		$this->assertArrayHasKey( 'statuses', $options, 'Filter options should include statuses.' );
		$this->assertArrayHasKey( 'operations', $options, 'Filter options should include operations.' );

		$duration = $this->manager->end_timer( $this->manager->start_timer() );

		$this->assertIsInt( $duration, 'The timer should return an integer duration.' );
		$this->assertGreaterThanOrEqual( 0, $duration, 'The timer should return a non-negative duration.' );
	}

	/**
	 * Tests that every supported type can be recorded and matches the values the REST API advertises.
	 *
	 * @since 1.3.0
	 */
	public function test_log_accepts_every_supported_type(): void {
		foreach ( AI_Request_Log_Manager::get_types() as $type ) {
			$log_id = $this->manager->log(
				array(
					'type'      => $type,
					'operation' => 'example',
					'status'    => 'success',
				)
			);

			$this->assertIsString( $log_id, "Type \"{$type}\" should be accepted." );
		}

		$controller = new AI_Request_Log_Controller( $this->manager );
		$params     = $controller->get_collection_params();

		$this->assertSame(
			array_merge( array( '' ), AI_Request_Log_Manager::get_types() ),
			$params['type']['enum'],
			'The supported types should match the REST collection enum.'
		);
	}

	/**
	 * Tests that an invalid entry is rejected rather than written, and that the action does not fire.
	 *
	 * A row carrying a type outside the supported set can never be filtered
	 * through the REST API, so it is refused at the point of writing.
	 *
	 * @since 1.3.0
	 *
	 * @dataProvider data_invalid_log_entries
	 *
	 * @param array<string, mixed> $data Invalid log data.
	 */
	public function test_log_rejects_invalid_entry( array $data ): void {
		$this->setExpectedIncorrectUsage( 'WordPress\AI\Logging\AI_Request_Log_Manager::log' );

		$fired = false;

		$listener = static function () use ( &$fired ) {
			$fired = true;
		};

		add_action( 'wpai_request_logged', $listener );

		$log_id = $this->manager->log( $data );

		remove_action( 'wpai_request_logged', $listener );

		$this->assertFalse( $log_id, 'The entry should be rejected.' );
		$this->assertFalse( $fired, 'The write action should not fire for a rejected entry.' );
	}

	/**
	 * Data provider for invalid log entries.
	 *
	 * @since 1.3.0
	 *
	 * @return array<string, array{array<string, mixed>}> Test data.
	 */
	public function data_invalid_log_entries(): array {
		return array(
			'unsupported type'  => array(
				array(
					'type'      => 'not-a-real-type',
					'operation' => 'example',
					'status'    => 'success',
				),
			),
			'missing type'      => array(
				array(
					'operation' => 'example',
					'status'    => 'success',
				),
			),
			'missing operation' => array(
				array(
					'type'   => 'mcp_tool',
					'status' => 'success',
				),
			),
			'empty operation'   => array(
				array(
					'type'      => 'mcp_tool',
					'operation' => '',
					'status'    => 'success',
				),
			),
			'missing status'    => array(
				array(
					'type'      => 'mcp_tool',
					'operation' => 'example',
				),
			),
			'empty status'      => array(
				array(
					'type'      => 'mcp_tool',
					'operation' => 'example',
					'status'    => '',
				),
			),
		);
	}
}
