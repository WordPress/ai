<?php
/**
 * Integration tests for the role limit REST routes.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_REST_Request;
use WP_UnitTestCase;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\Monthly_Usage;
use WordPress\AI\Logging\REST\AI_Request_Log_Controller;
use WordPress\AI\Logging\Role_Limit_Enforcer;
use WordPress\AI\Logging\Role_Token_Limits;
use WordPress\AI\Logging\Source_Limit_Enforcer;
use WordPress\AI\Logging\Source_Token_Limits;

/**
 * Role limit REST route test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Logging\REST\AI_Request_Log_Controller
 */
class Role_Limits_RestTest extends WP_UnitTestCase {

	/**
	 * Route under test.
	 */
	private const ROUTE = '/ai/v1/logs/role-limits';

	/**
	 * Set up test case.
	 */
	protected function setUp(): void {
		parent::setUp();

		delete_option( 'wpai_request_logs_schema_version' );
		delete_option( Role_Token_Limits::OPTION );
		Monthly_Usage::flush();

		$manager = new AI_Request_Log_Manager();
		$manager->init();

		$usage      = new Monthly_Usage( $manager );
		$enforcer   = new Role_Limit_Enforcer( $usage, $manager, new Role_Token_Limits(), 80 );
		$controller = new AI_Request_Log_Controller( $manager, new Source_Limit_Enforcer( $usage, $manager, new Source_Token_Limits(), 80 ), $enforcer );

		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );
		do_action( 'rest_api_init', rest_get_server() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		delete_option( Role_Token_Limits::OPTION );
		Monthly_Usage::flush();
		wp_set_current_user( 0 );
		wp_clear_scheduled_hook( 'wpai_request_logs_cleanup' );

		parent::tearDown();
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
	 * GET lists every role; POST sets and removes a limit.
	 */
	public function test_get_and_post(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$data = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) )->get_data();
		$this->assertContains( 'author', array_column( $data['roles'], 'role' ) );
		$this->assertArrayHasKey( 'users', $data );
		$this->assertArrayHasKey( 'resets_at', $data );

		$response = $this->post(
			array(
				'role'  => 'author',
				'limit' => 5000,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 5000, array_column( $response->get_data()['roles'], 'limit', 'role' )['author'] );
		$this->assertSame( 5000, ( new Role_Token_Limits() )->get_limit( 'author' ) );

		$this->post(
			array(
				'role'  => 'author',
				'limit' => 0,
			)
		);
		$this->assertFalse( ( new Role_Token_Limits() )->has_limits() );
	}

	/**
	 * Unknown roles, negative limits, and non-administrators are rejected.
	 */
	public function test_rejects_invalid_requests(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame(
			400,
			$this->post(
				array(
					'role'  => 'not-a-role',
					'limit' => 10,
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->post(
				array(
					'role'  => 'author',
					'limit' => -1,
				)
			)->get_status()
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) )->get_status() );
		$this->assertSame(
			403,
			$this->post(
				array(
					'role'  => 'author',
					'limit' => 10,
				)
			)->get_status()
		);
		$this->assertFalse( ( new Role_Token_Limits() )->has_limits() );
	}
}
