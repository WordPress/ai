<?php
/**
 * Integration tests for the Models_Controller class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\REST
 */

namespace WordPress\AI\Tests\Integration\Includes\REST;

use WP_REST_Request;
use WP_UnitTestCase;
use WordPress\AI\REST\Models_Controller;

/**
 * Models_Controller test case.
 *
 * @since 0.9.0
 */
class Models_ControllerTest extends WP_UnitTestCase {
	/**
	 * Registers the controller's routes on the REST server.
	 *
	 * @since 0.9.0
	 *
	 * @return \WordPress\AI\REST\Models_Controller
	 */
	private function init_routes(): Models_Controller {
		$controller = new Models_Controller();
		$controller->init();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Testing registration on the core REST API hook.
		do_action( 'rest_api_init' );

		return $controller;
	}

	/**
	 * Dispatches a providers request for the given capability.
	 *
	 * @since 0.9.0
	 *
	 * @param string $capability Capability slug.
	 * @return \WP_REST_Response
	 */
	private function request_providers( string $capability ) {
		$request = new WP_REST_Request( 'GET', '/ai/v1/providers' );
		$request->set_param( 'capability', $capability );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Test that the providers REST route is registered and declares the
	 * expected capability argument schema.
	 *
	 * @since 0.9.0
	 */
	public function test_register_routes_registers_providers_route(): void {
		$this->init_routes();

		$routes = rest_get_server()->get_routes();

		$this->assertArrayHasKey( '/ai/v1/providers', $routes );
		$this->assertArrayHasKey( 'methods', $routes['/ai/v1/providers'][0] );

		$capability_argument = $routes['/ai/v1/providers'][0]['args']['capability'];

		$this->assertSame( 'string', $capability_argument['type'] );
		$this->assertTrue( $capability_argument['required'] );
		$this->assertSame(
			array( 'text_generation', 'image_generation', 'vision', 'embedding_generation', 'text_to_speech_conversion' ),
			$capability_argument['enum']
		);
		$this->assertSame( 'sanitize_key', $capability_argument['sanitize_callback'] );
	}

	/**
	 * Test that the providers endpoint requires manage_options, validates the
	 * capability argument, and returns provider data for a valid request.
	 *
	 * @since 0.9.0
	 */
	public function test_providers_route_permissions_validation_and_data(): void {
		$controller = $this->init_routes();

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->request_providers( 'text_generation' )->get_status(), 'Subscribers should be denied.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( $controller->check_permission(), 'Users with manage_options should be allowed.' );

		$response = $this->request_providers( 'unsupported' );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_capability', $response->as_error()->get_error_code() );

		$response = $this->request_providers( 'text_generation' );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertIsArray( $data );

		foreach ( $data as $provider ) {
			$this->assertArrayHasKey( 'id', $provider );
			$this->assertArrayHasKey( 'name', $provider );
			$this->assertArrayHasKey( 'models', $provider );
			$this->assertIsArray( $provider['models'] );
		}
	}

	/**
	 * Test that valid capabilities build model requirements.
	 *
	 * @dataProvider data_valid_capabilities
	 *
	 * @since 0.9.0
	 *
	 * @param string $capability Capability slug.
	 */
	public function test_build_requirements_accepts_valid_capabilities( string $capability ): void {
		$controller = new Models_Controller();
		$method     = new \ReflectionMethod( Models_Controller::class, 'build_requirements' );
		$method->setAccessible( true );

		$result = $method->invoke( $controller, $capability );

		$this->assertInstanceOf( \WordPress\AiClient\Providers\Models\DTO\ModelRequirements::class, $result );
	}

	/**
	 * Data provider for valid capability values.
	 *
	 * @since 0.9.0
	 *
	 * @return array<string, array{string}>
	 */
	public function data_valid_capabilities(): array {
		return array(
			'text generation'  => array( 'text_generation' ),
			'image generation' => array( 'image_generation' ),
			'vision'           => array( 'vision' ),
		);
	}

	/**
	 * Test that unknown capabilities throw at the requirements boundary.
	 *
	 * @since 0.9.0
	 */
	public function test_build_requirements_rejects_unknown_capability(): void {
		$controller = new Models_Controller();
		$method     = new \ReflectionMethod( Models_Controller::class, 'build_requirements' );
		$method->setAccessible( true );

		$this->expectException( \InvalidArgumentException::class );

		$method->invoke( $controller, 'unknown' );
	}
}
