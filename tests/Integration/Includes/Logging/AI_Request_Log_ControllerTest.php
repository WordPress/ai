<?php
/**
 * Integration tests for the AI request log REST controller.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_REST_Request;
use WP_UnitTestCase;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\AI_Request_Log_Schema;
use WordPress\AI\Logging\REST\AI_Request_Log_Controller;

/**
 * AI_Request_Log_Controller test case.
 *
 * @since 1.0.0
 *
 * @covers \WordPress\AI\Logging\REST\AI_Request_Log_Controller
 */
class AI_Request_Log_ControllerTest extends WP_UnitTestCase {

	/**
	 * Log manager instance.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * REST controller instance.
	 *
	 * @var \WordPress\AI\Logging\REST\AI_Request_Log_Controller
	 */
	private AI_Request_Log_Controller $controller;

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

		$this->controller = new AI_Request_Log_Controller( $this->manager );

		add_action(
			'rest_api_init',
			array( $this->controller, 'register_routes' )
		);
		do_action( 'rest_api_init', rest_get_server() );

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
		wp_set_current_user( 0 );
		wp_clear_scheduled_hook( 'wpai_request_logs_cleanup' );

		parent::tearDown();
	}

	/**
	 * Inserts a sample log entry via the manager and returns its ID.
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
			'duration_ms'   => 100,
			'tokens_input'  => 100,
			'tokens_output' => 50,
			'status'        => 'success',
		);

		$log_id = $this->manager->log( array_merge( $defaults, $overrides ) );
		$this->assertIsString( $log_id );

		return $log_id;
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
	 * Tests that get_logs returns items with pagination and cursor headers, applies
	 * filters, and rejects a non-string operation.
	 *
	 * The operation filter is parsed server-side with explode(), which requires a
	 * string. Registering the parameter lets the REST framework reject non-string
	 * input instead of letting it reach explode() and raise a TypeError.
	 *
	 * @since 1.0.0
	 */
	public function test_get_logs_returns_filtered_items_with_headers(): void {
		$params = $this->controller->get_collection_params();

		foreach ( array( 'type', 'status', 'provider', 'operation', 'user_id', 'date_from', 'date_to', 'search', 'tokens_filter', 'page', 'per_page', 'orderby', 'order', 'cursor_id', 'cursor_timestamp' ) as $key ) {
			$this->assertArrayHasKey( $key, $params, "The {$key} collection param should be defined." );
		}

		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();
		$this->insert_log(
			array(
				'provider'  => 'anthropic',
				'operation' => 'google:generateContent',
			)
		);
		$this->insert_log(
			array(
				'type'      => 'agent',
				'operation' => 'ai/search-content',
				'status'    => 'success',
			)
		);
		$this->insert_log(
			array(
				'type'      => 'agent',
				'operation' => 'core/get-site-info',
				'status'    => 'denied',
			)
		);

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/ai/v1/logs' ) );
		$headers  = $response->get_headers();

		$this->assertSame( 200, $response->get_status(), 'Listing logs should succeed.' );
		$this->assertSame( '4', $headers['X-WP-Total'], 'The total header should count all logs.' );
		$this->assertSame( '1', $headers['X-WP-TotalPages'], 'The total pages header should be set.' );
		$this->assertArrayHasKey( 'X-WP-NextCursorId', $headers, 'The next cursor ID header should be set.' );
		$this->assertArrayHasKey( 'X-WP-NextCursorTimestamp', $headers, 'The next cursor timestamp header should be set.' );

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$request->set_param( 'provider', 'anthropic' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'Filtering by provider should succeed.' );
		$this->assertSame( '1', $response->get_headers()['X-WP-Total'], 'Filtering by provider should return matching logs.' );

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$request->set_param( 'operation', 'google:generateContent' );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), 'Filtering by operation should succeed.' );
		$this->assertCount( 1, $data, 'Filtering by operation should return matching logs.' );
		$this->assertSame( 'google:generateContent', $data[0]['operation'], 'Filtering by operation should return the matching operation.' );

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$request->set_param( 'operation', array( 'openai:completions', 'google:generateContent' ) );

		$this->assertSame( 400, rest_get_server()->dispatch( $request )->get_status(), 'A non-string operation should be rejected.' );

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$request->set_param( 'type', 'agent' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'Filtering by agent type should succeed.' );
		$this->assertSame( '2', $response->get_headers()['X-WP-Total'], 'Filtering by agent type should return agent rows.' );

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$request->set_param( 'type', 'agent' );
		$request->set_param( 'status', 'denied' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'Filtering by denied status should succeed.' );
		$this->assertSame( '1', $response->get_headers()['X-WP-Total'], 'Filtering by denied status should return denied rows.' );
		$this->assertSame( 'core/get-site-info', $response->get_data()[0]['operation'], 'Filtering by denied status should return the denied row.' );
	}

	/**
	 * Tests that get_log returns a single entry, or a 404 for a nonexistent entry.
	 *
	 * @since 1.0.0
	 */
	public function test_get_log_returns_entry_or_404(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$log_id = $this->insert_log();

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs/' . $log_id );
		$request->set_param( 'id', $log_id );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'An existing log should be returned.' );
		$this->assertSame( $log_id, $response->get_data()['id'], 'The returned log should match the ID.' );

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs/00000000-0000-0000-0000-000000000000' );
		$request->set_param( 'id', '00000000-0000-0000-0000-000000000000' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 404, $response->get_status(), 'A nonexistent log should return a 404.' );
	}

	/**
	 * Tests that the summary and filters endpoints return their data.
	 *
	 * @since 1.0.0
	 */
	public function test_get_summary_and_filters(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs/summary' );
		$request->set_param( 'period', 'all' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'The summary endpoint should succeed.' );
		$this->assertSame( 1, $response->get_data()['total_requests'], 'The summary should count the logs.' );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/ai/v1/logs/filters' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), 'The filters endpoint should succeed.' );
		$this->assertArrayHasKey( 'types', $data, 'The filters should include types.' );
		$this->assertContains( 'openai', $data['providers'], 'The filters should include logged providers.' );
	}

	/**
	 * Tests that purging requires manage_options, rejects a negative before_days without
	 * deleting anything, and with before_days only deletes logs older than that many days.
	 *
	 * @since 1.5.0
	 */
	public function test_purge_logs_with_before_days(): void {
		$this->insert_log_days_ago( 100 );
		$this->insert_log_days_ago( 60 );
		$this->insert_log();

		$subscriber_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		$this->assertSame( 403, rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/ai/v1/logs' ) )->get_status(), 'Subscribers should not be able to purge logs.' );

		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request = new WP_REST_Request( 'DELETE', '/ai/v1/logs' );
		$request->set_param( 'before_days', -1 );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 400, $response->get_status(), 'A negative before_days should be rejected.' );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'], 'A negative before_days should be an invalid param.' );
		$this->assertSame( 3, $this->manager->get_logs()['total'], 'Nothing should be deleted for a rejected request.' );

		$request = new WP_REST_Request( 'DELETE', '/ai/v1/logs' );
		$request->set_param( 'before_days', 90 );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), 'Purging with before_days should succeed.' );
		$this->assertTrue( $data['success'], 'The response should report success.' );
		$this->assertSame( 1, $data['deleted'], 'Only logs older than before_days should be deleted.' );
		$this->assertSame( 'Successfully deleted 1 log entry.', $data['message'], 'The message should use the singular form.' );
		$this->assertSame( 2, $this->manager->get_logs()['total'], 'Newer logs should remain.' );
	}

	/**
	 * Tests that purging with an omitted or explicit zero before_days deletes all logs.
	 *
	 * An omitted before_days falls back to the route default of 0. The admin UI sends
	 * before_days=0 explicitly, which must pass the route's minimum of 0.
	 *
	 * This test uses TRUNCATE internally via purge_all(), so it can break
	 * the transaction; setUp() recreates the table state for later tests.
	 *
	 * @dataProvider data_purge_all_before_days
	 *
	 * @since 1.0.0
	 *
	 * @param int|null $before_days The before_days param to send, or null to omit it.
	 */
	public function test_purge_logs_deletes_all( ?int $before_days ): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();
		$this->insert_log_days_ago( 400 );

		$request = new WP_REST_Request( 'DELETE', '/ai/v1/logs' );
		if ( null !== $before_days ) {
			$request->set_param( 'before_days', $before_days );
		}
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'Purging should succeed.' );

		$data = $response->get_data();
		$this->assertTrue( $data['success'], 'The response should report success.' );
		$this->assertSame( 2, $data['deleted'], 'All logs should be deleted.' );
		$this->assertSame( 'Successfully deleted 2 log entries.', $data['message'], 'The message should use the plural form.' );
		$this->assertSame( 0, $this->manager->get_logs()['total'], 'No logs should remain.' );
	}

	/**
	 * Data provider for test_purge_logs_deletes_all().
	 *
	 * @since 1.5.0
	 *
	 * @return array<string, array{0: int|null}>
	 */
	public function data_purge_all_before_days(): array {
		return array(
			'omitted before_days'       => array( null ),
			'explicit zero before_days' => array( 0 ),
		);
	}
}
