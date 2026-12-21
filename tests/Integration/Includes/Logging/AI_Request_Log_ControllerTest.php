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
use WordPress\AI\Logging\Monthly_Usage;
use WordPress\AI\Logging\REST\AI_Request_Log_Controller;
use WordPress\AI\Logging\Source_Limit_Enforcer;
use WordPress\AI\Logging\Source_Token_Limits;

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

		$this->controller = new AI_Request_Log_Controller( $this->manager, new Source_Limit_Enforcer( new Monthly_Usage( $this->manager ), $this->manager, new Source_Token_Limits(), 80 ) );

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
	 * Tests that get_logs returns items with pagination headers.
	 *
	 * @since 1.0.0
	 */
	public function test_get_logs_returns_items_with_headers(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();
		$this->insert_log();

		$request  = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '2', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '1', $response->get_headers()['X-WP-TotalPages'] );
	}

	/**
	 * Tests that get_logs returns cursor headers when items exist.
	 *
	 * @since 1.0.0
	 */
	public function test_get_logs_includes_cursor_headers(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();

		$request  = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$response = rest_get_server()->dispatch( $request );

		$headers = $response->get_headers();
		$this->assertArrayHasKey( 'X-WP-NextCursorId', $headers );
		$this->assertArrayHasKey( 'X-WP-NextCursorTimestamp', $headers );
	}

	/**
	 * Tests that get_logs applies filters from query parameters.
	 *
	 * @since 1.0.0
	 */
	public function test_get_logs_filters_by_provider(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log( array( 'provider' => 'openai' ) );
		$this->insert_log( array( 'provider' => 'anthropic' ) );

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$request->set_param( 'provider', 'anthropic' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '1', $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * Tests source and failure filters, including older logs without a source.
	 *
	 * @since x.x.x
	 */
	public function test_get_logs_filters_by_source_and_failure(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$context = array(
			'source' => array(
				'type' => 'plugin',
				'slug' => 'example',
			),
		);
		$success = $this->insert_log( array( 'context' => $context ) );
		$error   = $this->insert_log(
			array(
				'context' => $context,
				'status'  => 'error',
			)
		);
		$timeout = $this->insert_log(
			array(
				'context' => $context,
				'status'  => 'timeout',
			)
		);

		$other_source = $this->insert_log(
			array(
				'context' => array(
					'source' => array(
						'type' => 'plugin',
						'slug' => 'Example',
					),
				),
				'status'  => 'error',
			)
		);
		$skipped = $this->insert_log(
			array(
				'context' => $context,
				'status'  => 'skipped',
			)
		);
		// An empty source stands for a row logged before sources were recorded.
		$unattributed = $this->insert_log( array( 'context' => array( 'source' => array() ) ) );

		$cases = array(
			array( 'plugin:example', '', array( $success, $error, $timeout, $skipped ) ),
			array( 'plugin:example', 'skipped', array( $skipped ) ),
			array( 'plugin:example', 'failed', array( $error, $timeout ) ),
			array( 'plugin:Example', 'failed', array( $other_source ) ),
			array( 'unattributed', '', array( $unattributed ) ),
			array( 'unattributed', 'failed', array() ),
		);

		foreach ( $cases as [ $source, $status, $expected_ids ] ) {
			$request = new WP_REST_Request( 'GET', '/ai/v1/logs' );
			$request->set_query_params(
				array(
					'source' => $source,
					'status' => $status,
				)
			);
			$response = rest_get_server()->dispatch( $request );

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( (string) count( $expected_ids ), $response->get_headers()['X-WP-Total'] );
			$this->assertEqualsCanonicalizing( $expected_ids, array_column( $response->get_data(), 'id' ) );
		}
	}

	/**
	 * Tests that get_log returns a single entry.
	 *
	 * @since 1.0.0
	 */
	public function test_get_log_returns_entry(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$log_id = $this->insert_log();

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs/' . $log_id );
		$request->set_param( 'id', $log_id );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( $log_id, $data['id'] );
	}

	/**
	 * Tests that get_log returns 404 for a nonexistent entry.
	 *
	 * @since 1.0.0
	 */
	public function test_get_log_returns_404_for_nonexistent(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs/00000000-0000-0000-0000-000000000000' );
		$request->set_param( 'id', '00000000-0000-0000-0000-000000000000' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * Tests that get_summary returns expected structure.
	 *
	 * @since 1.0.0
	 */
	public function test_get_summary_returns_stats(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs/summary' );
		$request->set_param( 'period', 'all' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'total_requests', $data );
		$this->assertSame( 1, $data['total_requests'] );
	}

	/**
	 * Tests that get_filters returns filter options.
	 *
	 * @since 1.0.0
	 */
	public function test_get_filters_returns_options(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();

		$request  = new WP_REST_Request( 'GET', '/ai/v1/logs/filters' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'types', $data );
		$this->assertArrayHasKey( 'providers', $data );
		$this->assertContains( 'openai', $data['providers'] );
	}

	/**
	 * Tests that purge_logs without before_days deletes all logs.
	 *
	 * This test uses TRUNCATE internally via purge_all(), so it must
	 * run last in the class to avoid breaking the transaction.
	 *
	 * @since 1.0.0
	 */
	public function test_purge_logs_returns_success(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();
		$this->insert_log_days_ago( 400 );

		$request  = new WP_REST_Request( 'DELETE', '/ai/v1/logs' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertTrue( $data['success'] );
		$this->assertSame( 2, $data['deleted'] );
		$this->assertSame( 'Successfully deleted 2 log entries.', $data['message'] );
		$this->assertSame( 0, $this->manager->get_logs()['total'] );
	}

	/**
	 * Tests that before_days=0 deletes all logs.
	 *
	 * This test uses TRUNCATE internally via purge_all(), so it can break
	 * the transaction; setUp() recreates the table state for later tests.
	 *
	 * @since 1.5.0
	 */
	public function test_purge_logs_with_zero_before_days_deletes_all(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();
		$this->insert_log_days_ago( 400 );

		$request = new WP_REST_Request( 'DELETE', '/ai/v1/logs' );
		$request->set_param( 'before_days', 0 );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 2, $response->get_data()['deleted'] );
		$this->assertSame( 0, $this->manager->get_logs()['total'] );
	}

	/**
	 * Tests that before_days only deletes logs older than that many days.
	 *
	 * @since 1.5.0
	 */
	public function test_purge_logs_with_before_days_deletes_only_older_entries(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log_days_ago( 100 );
		$this->insert_log_days_ago( 60 );
		$this->insert_log();

		$request = new WP_REST_Request( 'DELETE', '/ai/v1/logs' );
		$request->set_param( 'before_days', 90 );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertTrue( $data['success'] );
		$this->assertSame( 1, $data['deleted'] );
		$this->assertSame( 'Successfully deleted 1 log entry.', $data['message'] );
		$this->assertSame( 2, $this->manager->get_logs()['total'] );
	}

	/**
	 * Tests that a negative before_days value is rejected without deleting anything.
	 *
	 * @since 1.5.0
	 */
	public function test_purge_logs_rejects_negative_before_days(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log_days_ago( 100 );
		$this->insert_log();

		$request = new WP_REST_Request( 'DELETE', '/ai/v1/logs' );
		$request->set_param( 'before_days', -1 );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( 2, $this->manager->get_logs()['total'] );
	}

	/**
	 * Tests that subscribers cannot purge logs.
	 *
	 * @since 1.0.0
	 */
	public function test_purge_logs_requires_manage_options(): void {
		$subscriber_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		$request  = new WP_REST_Request( 'DELETE', '/ai/v1/logs' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * Tests that get_collection_params returns all expected parameter definitions.
	 *
	 * @since 1.0.0
	 */
	public function test_get_collection_params_returns_expected_keys(): void {
		$params = $this->controller->get_collection_params();

		$expected_keys = array(
			'type',
			'status',
			'source',
			'provider',
			'operation',
			'user_id',
			'date_from',
			'date_to',
			'search',
			'tokens_filter',
			'page',
			'per_page',
			'orderby',
			'order',
			'cursor_id',
			'cursor_timestamp',
		);

		foreach ( $expected_keys as $key ) {
			$this->assertArrayHasKey( $key, $params );
		}
	}

	/**
	 * Tests that the operation filter returns only matching logs.
	 *
	 * @since 1.3.0
	 */
	public function test_get_logs_filters_by_operation(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log( array( 'operation' => 'openai:completions' ) );
		$this->insert_log( array( 'operation' => 'google:generateContent' ) );

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$request->set_param( 'operation', 'google:generateContent' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertCount( 1, $data );
		$this->assertSame( 'google:generateContent', $data[0]['operation'] );
	}

	/**
	 * Tests that a non-string operation parameter is handled without a fatal error.
	 *
	 * The operation filter is parsed server-side with explode(), which requires a
	 * string. Registering the parameter lets the REST framework reject non-string
	 * input instead of letting it reach explode() and raise a TypeError.
	 *
	 * @since 1.3.0
	 */
	public function test_get_logs_rejects_non_string_operation(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();

		$request = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$request->set_param( 'operation', array( 'openai:completions', 'google:generateContent' ) );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * Tests that agent rows can be filtered by type and by the `denied` status.
	 *
	 * @since 1.6.0
	 */
	public function test_get_logs_filters_agent_rows_by_type_and_denied_status(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$this->insert_log();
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

		$by_type = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$by_type->set_param( 'type', 'agent' );
		$response = rest_get_server()->dispatch( $by_type );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '2', $response->get_headers()['X-WP-Total'] );

		$denied = new WP_REST_Request( 'GET', '/ai/v1/logs' );
		$denied->set_param( 'type', 'agent' );
		$denied->set_param( 'status', 'denied' );
		$response = rest_get_server()->dispatch( $denied );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '1', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 'core/get-site-info', $response->get_data()[0]['operation'] );
	}
}
