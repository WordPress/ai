<?php
/**
 * Integration tests for the source limit REST routes.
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
 * Source limit REST route test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Logging\REST\AI_Request_Log_Controller
 */
class Source_Limits_RestTest extends WP_UnitTestCase {

	/**
	 * Route under test.
	 */
	private const ROUTE = '/ai/v1/logs/source-limits';

	/**
	 * Log manager.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * Set up test case.
	 */
	protected function setUp(): void {
		parent::setUp();

		delete_option( 'wpai_request_logs_schema_version' );
		delete_option( Source_Token_Limits::OPTION );
		Monthly_Usage::flush();

		$this->manager = new AI_Request_Log_Manager();
		$this->manager->init();

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( "DELETE FROM {$table} WHERE 1=1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		$enforcer   = new Source_Limit_Enforcer( new Monthly_Usage( $this->manager ), $this->manager, new Source_Token_Limits(), 80 );
		$controller = new AI_Request_Log_Controller( $this->manager, $enforcer );

		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );
		do_action( 'rest_api_init', rest_get_server() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		delete_option( Source_Token_Limits::OPTION );
		Monthly_Usage::flush();
		wp_set_current_user( 0 );
		wp_clear_scheduled_hook( 'wpai_request_logs_cleanup' );

		parent::tearDown();
	}

	/**
	 * Logs in as an administrator.
	 */
	private function login_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Sends a POST to the route.
	 *
	 * @param array<string, mixed> $params Body parameters.
	 * @return \WP_REST_Response
	 */
	private function post( array $params ) {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_body_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Gets the saved limits.
	 *
	 * @return array<string, int>
	 */
	private function saved_limits(): array {
		return ( new Source_Token_Limits() )->get_limits();
	}

	/**
	 * POST returns statuses for sources with limits.
	 */
	public function test_post_returns_statuses(): void {
		$this->login_admin();

		$this->manager->log(
			array(
				'type'          => 'ai_client',
				'operation'     => 'openai:completions',
				'tokens_input'  => 250,
				'tokens_output' => 0,
				'status'        => 'success',
				'context'       => array(
					'source' => array(
						'type' => 'plugin',
						'slug' => 'chatty-plugin',
					),
				),
			)
		);

		$response = $this->post(
			array(
				'source' => 'plugin:chatty-plugin',
				'limit'  => 1000,
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $data );
		$this->assertSame( 'plugin:chatty-plugin', $data[0]['source'] );
		$this->assertSame( 250, $data[0]['used'] );
		$this->assertSame( 25, $data[0]['percent'] );
		$this->assertSame( 'ok', $data[0]['state'] );
	}

	/**
	 * The route only accepts POST.
	 */
	public function test_get_is_not_registered(): void {
		$this->login_admin();

		$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) )->get_status() );
	}

	/**
	 * POST refuses a change the `wpai_source_token_limits` filter would replace.
	 */
	public function test_post_refuses_limit_set_in_code(): void {
		$this->login_admin();

		add_filter(
			'wpai_source_token_limits',
			static function ( array $limits ): array {
				$limits['plugin:filtered'] = 500;

				return $limits;
			}
		);

		$response = $this->post(
			array(
				'source' => 'plugin:filtered',
				'limit'  => 0,
			)
		);

		remove_all_filters( 'wpai_source_token_limits' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wpai_source_limit_set_in_code', $response->as_error()->get_error_code() );
		$this->assertFalse( get_option( Source_Token_Limits::OPTION ) );
	}

	/**
	 * POST sets and then removes a limit.
	 */
	public function test_post_sets_and_removes_limit(): void {
		$this->login_admin();

		$response = $this->post(
			array(
				'source' => 'theme:twentytwentyfive',
				'limit'  => 5000,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'theme:twentytwentyfive', $response->get_data()[0]['source'] );
		$this->assertSame( array( 'theme:twentytwentyfive' => 5000 ), $this->saved_limits() );

		$response = $this->post(
			array(
				'source' => 'theme:twentytwentyfive',
				'limit'  => 0,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data() );
		$this->assertSame( array(), $this->saved_limits() );
	}

	/**
	 * POST rejects invalid sources and negative limits.
	 */
	public function test_post_rejects_invalid_input(): void {
		$this->login_admin();

		$this->assertSame(
			400,
			$this->post(
				array(
					'source' => 'widget:foo',
					'limit'  => 10,
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->post(
				array(
					'source' => 'plugin:foo',
					'limit'  => -1,
				)
			)->get_status()
		);
		$this->assertSame( array(), $this->saved_limits() );
	}

	/**
	 * Only administrators can change limits.
	 */
	public function test_requires_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame(
			403,
			$this->post(
				array(
					'source' => 'plugin:foo',
					'limit'  => 10,
				)
			)->get_status()
		);
		$this->assertSame( array(), $this->saved_limits() );
	}
}
