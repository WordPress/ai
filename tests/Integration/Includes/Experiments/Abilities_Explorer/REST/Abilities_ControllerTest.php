<?php
/**
 * Integration tests for the Abilities Explorer REST controller.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Abilities_Explorer\REST
 */

namespace WordPress\AI\Tests\Integration\Experiments\Abilities_Explorer\REST;

use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use WordPress\AI\Experiments\AI_Workspace\Tool_Policy;
use WordPress\AI\Experiments\AI_Workspace\Tool_Selector;
use WordPress\AI\Experiments\Abilities_Explorer\REST\Abilities_Controller;

/**
 * Abilities_Controller test case.
 *
 * Cookie authentication is simulated by setting `$GLOBALS['wp_rest_auth_cookie']`
 * to `true`, which is what core's `rest_cookie_collect_status()` leaves behind
 * once a valid logged-in cookie was seen. `dispatch()` skips the authentication
 * pass `serve_request()` runs, so every request also carries a valid `wp_rest`
 * nonce in `X-WP-Nonce` for the current user, which the controller checks
 * itself. {@see self::$nonce} changes or drops it.
 *
 * @since 1.5.0
 *
 * @covers \WordPress\AI\Experiments\Abilities_Explorer\REST\Abilities_Controller
 */
class Abilities_ControllerTest extends WP_UnitTestCase {

	/**
	 * Administrator user ID.
	 *
	 * @var int
	 */
	private int $admin_id;

	/**
	 * Fixture ability names registered by the current test.
	 *
	 * @var list<string>
	 */
	private array $registered = array();

	/**
	 * Fixture category slugs registered by the current test.
	 *
	 * @var list<string>
	 */
	private array $categories = array();

	/**
	 * Inputs the fixture abilities were executed with, in order.
	 *
	 * @var list<mixed>
	 */
	private array $executions = array();

	/**
	 * The `X-WP-Nonce` header value requests carry.
	 *
	 * `null` sends a valid `wp_rest` nonce for the current user, created at
	 * dispatch time; an empty string sends no header at all.
	 *
	 * @var string|null
	 */
	private ?string $nonce = null;

	/**
	 * Set up test case.
	 *
	 * @since 1.5.0
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'wpai_workspace_tool_admission_enabled', '__return_true' );
		// The Explorer shows AI Workspace state, and offers the surface route, only while the Workspace is on.
		add_filter( 'wpai_feature_ai-workspace_enabled', '__return_true' );

		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$controller = new Abilities_Controller();
		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );
		do_action( 'rest_api_init', rest_get_server() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		$this->as_cookie_admin();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.5.0
	 */
	public function tearDown(): void {
		remove_filter( 'wpai_workspace_tool_admission_enabled', '__return_true' );
		remove_filter( 'wpai_feature_ai-workspace_enabled', '__return_true' );

		foreach ( $this->registered as $name ) {
			if ( ! wp_has_ability( $name ) ) {
				continue;
			}

			wp_unregister_ability( $name );
		}

		foreach ( $this->categories as $slug ) {
			if ( ! wp_has_ability_category( $slug ) ) {
				continue;
			}

			wp_unregister_ability_category( $slug );
		}

		$this->registered = array();
		$this->categories = array();
		$this->executions = array();
		$this->nonce      = null;

		unset( $GLOBALS['wp_rest_auth_cookie'], $GLOBALS['wp_rest_application_password_uuid'] );

		delete_option( Tool_Policy::OWNER_EXCLUSIONS_OPTION );
		delete_option( Tool_Policy::POLICY_DISABLED_OPTION );

		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/*
	 * ---------------------------------------------------------------------
	 * List route.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * The list holds every registered ability, including one not opted into REST, and every row's origin
	 * is one of the three known origins.
	 *
	 * The provider filter offers Core, Plugin and Theme from these origins, so
	 * a row carrying anything else would add an option no rule can match.
	 *
	 * @since 1.5.0
	 */
	public function test_list_includes_an_ability_not_shown_in_rest(): void {
		$slug = $this->register_fixture( 'wpai-test/rest-hidden', array( 'meta' => array( 'show_in_rest' => false ) ) );

		$response = $this->dispatch( 'GET', Abilities_Controller::ABILITIES_ROUTE );

		$this->assertSame( 200, $response->get_status() );

		$data  = $response->get_data();
		$slugs = array_column( $data['items'], 'slug' );

		$this->assertContains( $slug, $slugs, 'An ability that did not opt into REST must still be listed.' );
		$this->assertCount( count( wp_get_abilities() ), $data['items'], 'Every registered ability must be listed.' );
		$this->assertIsInt( $data['sequence'] );

		$row = $this->row( $data['items'], $slug );

		$this->assertFalse( $row['show_in_rest'] );
		$this->assertArrayNotHasKey( 'input_schema', $row, 'Schemas come only from the item route.' );
		$this->assertArrayNotHasKey( 'raw_data', $row, 'Raw data comes only from the item route.' );
		$this->assertArrayHasKey( 'meta', $row );
		$this->assertSame( array(), $row['unencodable_fields'] );

		$origins = array_values( array_unique( array_column( $data['items'], 'origin' ) ) );

		$this->assertSame(
			array(),
			array_diff( $origins, array( 'Core', 'Plugin', 'Theme' ) ),
			'Every row must resolve to one of the known origins.'
		);
		$this->assertContains( 'Plugin', $origins, 'The plugin fixture must be counted under Plugin.' );
	}

	/**
	 * Origin and provider stay separate, a custom provider label is listed beside the known origins, and
	 * category labels arrive as plain text, whether stored with special characters or escaped by a filter.
	 *
	 * @since 1.5.0
	 */
	public function test_list_keeps_origin_and_provider_apart_and_sends_category_labels_unescaped(): void {
		$category = $this->register_category( 'wpai-test-picks', "Editor's picks & more" );

		$slug    = $this->register_fixture(
			'wpai-test/custom-provider',
			array(
				'category' => $category,
				'meta'     => array( 'provider' => 'My Custom Plugin' ),
			)
		);
		$escaped = $this->register_fixture( 'wpai-test/escaped-category' );

		$filter = static function ( $category, $name ) use ( $escaped ) {
			return $name === $escaped ? esc_html( "Editor's picks" ) : $category;
		};
		add_filter( 'wpai_ability_category', $filter, 10, 2 );

		$items = $this->dispatch( 'GET', Abilities_Controller::ABILITIES_ROUTE )->get_data()['items'];

		remove_filter( 'wpai_ability_category', $filter, 10 );

		$row = $this->row( $items, $slug );

		$this->assertSame( 'Plugin', $row['origin'], 'The origin stays a known origin.' );
		$this->assertSame( 'My Custom Plugin', $row['provider'], 'The provider carries the custom label.' );
		$this->assertSame( 'My Custom Plugin', $row['provider_label'], 'The provider label carries the custom label.' );
		$this->assertSame( "Editor's picks & more", $row['category'], 'The category label arrives unescaped.' );
		$this->assertContains( 'My Custom Plugin', array_column( $items, 'provider' ), 'The custom label must reach the screen so it can be offered as a filter option.' );
		$this->assertNotContains( 'My Custom Plugin', array_column( $items, 'origin' ), 'A custom label must never become an origin.' );
		$this->assertSame( "Editor's picks", $this->row( $items, $escaped )['category'], 'A category label a filter escaped still arrives as plain text.' );
	}

	/**
	 * One ability whose meta cannot be encoded does not take the list down.
	 *
	 * @since 1.5.0
	 */
	public function test_list_survives_an_ability_with_unencodable_meta(): void {
		$good = $this->register_fixture( 'wpai-test/encodable' );
		$bad  = $this->register_fixture( 'wpai-test/unencodable', array( 'meta' => array( 'note' => "bad \xB1\x31 bytes" ) ) );

		$response = $this->dispatch( 'GET', Abilities_Controller::ABILITIES_ROUTE );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();

		$this->assertNotFalse( json_encode( $data ), 'The whole list payload must encode strictly.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Strict encode, without core's repair pass, is the point.

		$bad_row  = $this->row( $data['items'], $bad );
		$good_row = $this->row( $data['items'], $good );

		$this->assertNull( $bad_row['meta'], 'The field that failed to encode must be null.' );
		$this->assertSame( array( 'meta' ), $bad_row['unencodable_fields'], 'The null must be flagged so the screen can say why.' );
		$this->assertSame( 'wpai-test/unencodable', $bad_row['slug'], 'The rest of the bad row must survive.' );
		$this->assertSame( array(), $good_row['unencodable_fields'] );
		$this->assertIsArray( $good_row['meta'] );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Item route.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * The item route sends schemas, raw data and example input, and answers 404 for an unregistered
	 * name and 400 when the name is missing.
	 *
	 * @since 1.5.0
	 */
	public function test_item_returns_schemas_and_example_input(): void {
		$slug = $this->register_fixture(
			'wpai-test/item',
			array(
				'input_schema'  => array(
					'type'       => 'object',
					'properties' => array(
						'title' => array(
							'type'    => 'string',
							'default' => 'Hello',
						),
					),
				),
				'output_schema' => array( 'type' => 'string' ),
			)
		);

		$response = $this->dispatch( 'GET', Abilities_Controller::ITEM_ROUTE, array( 'name' => $slug ) );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();

		$this->assertSame( $slug, $data['slug'] );
		$this->assertSame( 'object', $data['input_schema']['type'] );
		$this->assertSame( array( 'type' => 'string' ), $data['output_schema'] );
		$this->assertSame( $slug, $data['raw_data']['name'] );
		$this->assertSame( array( 'title' => 'Hello' ), $data['example_input'] );
		$this->assertArrayHasKey( 'meta', $data );

		$this->assertSame( 404, $this->dispatch( 'GET', Abilities_Controller::ITEM_ROUTE, array( 'name' => 'wpai-test/never-registered' ) )->get_status(), 'An unregistered name is a 404.' );
		$this->assertSame( 400, $this->dispatch( 'GET', Abilities_Controller::ITEM_ROUTE )->get_status(), 'A missing name is a 400.' );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Invoke route.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Valid input runs the ability and returns its data, and input the Explorer's own validation
	 * rejects returns 400 with the messages.
	 *
	 * @since 1.5.0
	 */
	public function test_invoke_validates_input_before_running(): void {
		$slug = $this->register_echo_fixture( 'wpai-test/echo', $this->message_schema() );

		$response = $this->invoke( $slug, '{}' );

		$this->assertSame( 400, $response->get_status(), 'Input missing a required field is refused.' );
		$this->assertSame( array( 'Required field "message" is missing' ), $response->get_data()['data']['errors'] );
		$this->assertSame( array(), $this->executions, 'Rejected input must never reach the ability.' );

		$response = $this->invoke( $slug, '{"message":"hello"}' );

		$this->assertSame( 200, $response->get_status(), 'Valid input runs.' );
		$this->assertSame(
			array(
				'success' => true,
				'data'    => array( 'message' => 'hello' ),
			),
			$response->get_data()
		);
	}

	/**
	 * Input that passes the Explorer but fails core's schema check is the ability's outcome.
	 *
	 * @since 1.5.0
	 */
	public function test_invoke_with_input_failing_core_validation_returns_the_ability_error(): void {
		$schema = $this->message_schema();

		$schema['properties']['message']['minLength'] = 10;

		$slug = $this->register_echo_fixture( 'wpai-test/echo-min-length', $schema );

		$response = $this->invoke( $slug, '{"message":"short"}' );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();

		$this->assertFalse( $data['success'] );
		$this->assertSame( 'ability_invalid_input', $data['error']['code'] );
		$this->assertNotEmpty( $data['error']['message'] );
		$this->assertArrayHasKey( 'data', $data['error'] );
		$this->assertArrayNotHasKey( 'trace', $data );
	}

	/**
	 * A property typed with a JSON Schema type list invokes instead of erroring.
	 *
	 * @since 1.5.0
	 */
	public function test_invoke_accepts_a_property_typed_with_a_type_list(): void {
		$slug = $this->register_echo_fixture(
			'wpai-test/echo-type-list',
			array(
				'type'       => 'object',
				'properties' => array(
					'note' => array( 'type' => array( 'string', 'null' ) ),
				),
			)
		);

		$response = $this->invoke( $slug, '{"note":"hello"}' );

		$this->assertSame( 200, $response->get_status(), 'A type list must not take the route down.' );
		$this->assertSame(
			array(
				'success' => true,
				'data'    => array( 'note' => 'hello' ),
			),
			$response->get_data()
		);

		$response = $this->invoke( $slug, '{"note":null}' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['success'] );

		$response = $this->invoke( $slug, '{"note":5}' );

		$this->assertSame( 400, $response->get_status(), 'A value matching no listed type is the Explorer\'s rejection, not a 500.' );
		$this->assertSame( array( 'Field "note" should be of type "string, null"' ), $response->get_data()['data']['errors'] );
		$this->assertSame( array( array( 'note' => 'hello' ), array( 'note' => null ) ), $this->executions );
	}

	/**
	 * An empty string, a JSON null and an omitted input all mean "no input", and scalar input is decoded
	 * on the server and reaches the ability as an integer.
	 *
	 * @since 1.5.0
	 */
	public function test_invoke_decodes_input_on_the_server(): void {
		$slug = $this->register_echo_fixture( 'wpai-test/no-input', array() );

		foreach ( array( '', 'null' ) as $raw ) {
			$response = $this->invoke( $slug, $raw );

			$this->assertSame( 200, $response->get_status(), sprintf( 'Input %s must invoke with no input.', wp_json_encode( $raw ) ) );
			$this->assertTrue( $response->get_data()['success'], sprintf( 'Input %s must succeed.', wp_json_encode( $raw ) ) );
		}

		$this->assertSame( array( null, null ), $this->executions, 'Empty and null input reach the ability as no input.' );

		$response = $this->dispatch( 'POST', Abilities_Controller::INVOKE_ROUTE, array( 'name' => $slug ) );

		$this->assertSame( 200, $response->get_status(), 'An omitted input invokes.' );
		$this->assertTrue( $response->get_data()['success'], 'An omitted input succeeds.' );

		$this->executions = array();
		$integer          = $this->register_echo_fixture( 'wpai-test/integer', array( 'type' => 'integer' ) );

		$response = $this->invoke( $integer, '42' );

		$this->assertSame( 200, $response->get_status(), 'Scalar input invokes.' );
		$this->assertTrue( $response->get_data()['success'], 'Scalar input succeeds.' );
		$this->assertSame( array( 42 ), $this->executions, 'Scalar input reaches the ability as an integer.' );
	}

	/**
	 * Malformed JSON and non-string input are route-level 400s, and an unregistered ability is a 404.
	 *
	 * @since 1.5.0
	 */
	public function test_invoke_refuses_malformed_or_unknown_requests(): void {
		$slug = $this->register_echo_fixture( 'wpai-test/malformed', $this->message_schema() );

		$this->assertSame( 400, $this->invoke( $slug, '{' )->get_status(), 'Malformed JSON is a 400.' );

		$response = $this->dispatch(
			'POST',
			Abilities_Controller::INVOKE_ROUTE,
			array(
				'name'  => $slug,
				'input' => array( 'message' => 'hello' ),
			)
		);

		$this->assertSame( 400, $response->get_status(), 'Input must arrive as a string, not a pre-decoded value.' );
		$this->assertSame( array(), $this->executions, 'Refused input never reaches the ability.' );

		$this->assertSame( 404, $this->invoke( 'wpai-test/never-registered', '' )->get_status(), 'An unregistered ability is a 404.' );
	}

	/**
	 * The ability's own permission check still runs, and its denial is the ability's outcome.
	 *
	 * @since 1.5.0
	 */
	public function test_invoke_reports_the_ability_permission_denial_as_its_outcome(): void {
		$slug = $this->register_fixture(
			'wpai-test/denied',
			array(
				'execute_callback'    => function () {
					$this->executions[] = 'ran';
					return true;
				},
				'permission_callback' => '__return_false',
			)
		);

		$response = $this->invoke( $slug, '' );

		$this->assertSame( 200, $response->get_status(), 'An ability refusing the admin is not a route-level 403.' );

		$data = $response->get_data();

		$this->assertFalse( $data['success'] );
		$this->assertSame( 'ability_invalid_permissions', $data['error']['code'] );
		$this->assertSame( array(), $this->executions );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Surface route.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Removes and restores an ability through the route; a repeated remove is "no change".
	 *
	 * @since 1.6.0
	 */
	public function test_surface_remove_and_restore_round_trip(): void {
		$slug = $this->register_declared_fixture( 'wpai-test/surface-remove' );

		$response = $this->surface( 'remove', $slug );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();

		$this->assertTrue( $data['changed'] );
		$this->assertSame( 'remove', $data['change'] );
		$this->assertSame( $slug, $data['item']['slug'] );
		$this->assertTrue( $data['item']['owner_excluded'] );
		$this->assertIsInt( $data['sequence'] );
		$this->assertArrayNotHasKey( 'policy', $data );
		$this->assertContains( $slug, get_option( Tool_Policy::OWNER_EXCLUSIONS_OPTION ) );

		$repeat = $this->surface( 'remove', $slug );

		$this->assertSame( 200, $repeat->get_status(), 'Already removed (another tab) counts as success.' );
		$this->assertFalse( $repeat->get_data()['changed'] );
		$this->assertTrue( $repeat->get_data()['item']['owner_excluded'] );
		$this->assertGreaterThanOrEqual( $data['sequence'], $repeat->get_data()['sequence'] );

		$restore = $this->surface( 'restore', $slug );

		$this->assertSame( 200, $restore->get_status() );
		$this->assertTrue( $restore->get_data()['changed'] );
		$this->assertFalse( $restore->get_data()['item']['owner_excluded'] );
		$this->assertNotContains( $slug, get_option( Tool_Policy::OWNER_EXCLUSIONS_OPTION, array() ) );
	}

	/**
	 * Restoring a never-admitted ability clears the exclusion but keeps it off the assistant.
	 *
	 * @since 1.6.0
	 */
	public function test_surface_restore_of_a_withheld_ability_keeps_it_off_the_assistant(): void {
		$this->require_filtered_discovery();

		$slug = $this->register_declared_fixture( 'wpai-test/surface-withheld' );

		add_filter(
			'wpai_workspace_withheld_abilities',
			static function ( $withheld ) use ( $slug ) {
				$withheld[] = $slug;
				return $withheld;
			}
		);

		( new Tool_Policy() )->exclude_from_surface( $slug );

		$data = $this->surface( 'restore', $slug )->get_data();

		$this->assertFalse( ( new Tool_Policy() )->is_owner_excluded( $slug ) );
		$this->assertFalse( $data['item']['conversational_surface'] );
		$this->assertFalse( $data['item']['owner_excluded'] );
	}

	/**
	 * An unknown change, and a remove with an unregistered or missing name, are refused and change nothing.
	 *
	 * @since 1.6.0
	 */
	public function test_surface_refuses_an_unknown_change_or_name(): void {
		$slug = $this->register_declared_fixture( 'wpai-test/surface-unknown' );

		$this->assertSame( 400, $this->surface( 'obliterate', $slug )->get_status(), 'An unknown change is a 400.' );
		$this->assertSame( 404, $this->surface( 'remove', 'wpai-test/never-registered' )->get_status(), 'An unregistered name is a 404.' );
		$this->assertSame( 400, $this->surface( 'remove' )->get_status(), 'A missing name is a 400.' );
		$this->assertOptionsUntouched();
	}

	/**
	 * Removing an ability takes it out of the model's declarations.
	 *
	 * @since 1.6.0
	 */
	public function test_surface_remove_takes_the_ability_off_the_model_declarations(): void {
		$this->require_filtered_discovery();

		$slug = $this->register_declared_fixture( 'wpai-test/table-removed' );

		$this->assertContains( $slug, ( new Tool_Selector() )->get_tool_names( Tool_Selector::SCOPE_SITE ), 'The fixture must reach the assistant before its removal can prove anything.' );

		$this->assertSame( 200, $this->surface( 'remove', $slug )->get_status() );

		$this->assertTrue( ( new Tool_Policy() )->is_owner_excluded( $slug ), 'The removal must persist.' );
		$this->assertNotContains( $slug, ( new Tool_Selector() )->get_tool_names( Tool_Selector::SCOPE_SITE ), 'An ability the owner removed must not be declared to the model on the next turn.' );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Rows' AI Workspace flags, ported from the retired list table's tests.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * A declared, admitted ability is reported on the assistant with no reason; with admission on, an
	 * ability excluded for any reason but the owner's removal shows nothing; and a removed ability is not
	 * reported as held, with no workspace bootstrap.
	 *
	 * The list carries no reason or reason label, only the two flags the screen shows. The Explorer can
	 * load without the AI Workspace, so removal must not depend on its bootstrap.
	 *
	 * @since 1.6.0
	 */
	public function test_list_marks_the_ai_workspace_flags(): void {
		$this->require_filtered_discovery();

		$admitted   = $this->register_declared_fixture( 'wpai-test/table-admitted' );
		$undeclared = $this->register_fixture(
			'wpai-test/table-undeclared',
			array(
				'meta' => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'open_world'  => false,
					),
				),
			)
		);
		$withheld   = $this->register_declared_fixture( 'wpai-test/table-withheld' );
		$removed    = $this->register_declared_fixture( 'wpai-test/table-explorer-only' );

		add_filter(
			'wpai_workspace_withheld_abilities',
			static function ( $names ) use ( $withheld ) {
				$names[] = $withheld;
				return $names;
			}
		);

		( new Tool_Policy() )->exclude_from_surface( $removed );

		$this->assertTrue( ( new Tool_Policy() )->admission_is_enabled(), 'Admission must be on for the policy reasons to arise.' );

		$data = $this->dispatch( 'GET', Abilities_Controller::ABILITIES_ROUTE )->get_data();

		$this->assertArrayNotHasKey( 'policy', $data, 'The list must not carry the admission policy state.' );

		$row = $this->row( $data['items'], $admitted );

		$this->assertTrue( $row['conversational_surface'], 'A declared, read-only, closed-world ability the workspace admits must be marked as on the assistant.' );
		$this->assertFalse( $row['owner_excluded'], 'An admitted ability is not marked as removed.' );

		$policy = new Tool_Policy();

		foreach ( array( $undeclared, $withheld ) as $slug ) {
			$this->assertNotNull( $policy->get_exclusion_reason( wp_get_ability( $slug ) ), 'The server must still know why the ability is excluded.' );

			$row = $this->row( $data['items'], $slug );

			$this->assertFalse( $row['conversational_surface'], "{$slug} must not be shown as used by the AI Workspace." );
			$this->assertFalse( $row['owner_excluded'], "{$slug} must not be shown as removed from the AI Workspace." );
			$this->assertArrayNotHasKey( 'surface_reason', $row, 'The screen no longer shows exclusion reasons.' );
			$this->assertArrayNotHasKey( 'surface_reason_label', $row, 'The screen no longer shows exclusion reasons.' );
		}

		$row = $this->row( $data['items'], $removed );

		$this->assertFalse( $row['conversational_surface'], 'An ability the owner removed must not be reported as one the assistant holds.' );
		$this->assertTrue( $row['owner_excluded'], 'The row must carry the flag that offers "Restore to AI Workspace".' );
	}

	/**
	 * With the AI Workspace off, the Explorer shows nothing about it and offers no way to change its tools.
	 *
	 * @since 1.6.0
	 */
	public function test_nothing_about_the_workspace_shows_while_it_is_off(): void {
		$this->require_filtered_discovery();

		$used    = $this->register_declared_fixture( 'wpai-test/table-workspace-off-used' );
		$removed = $this->register_declared_fixture( 'wpai-test/table-workspace-off-removed' );

		( new Tool_Policy() )->exclude_from_surface( $removed );

		remove_filter( 'wpai_feature_ai-workspace_enabled', '__return_true' );
		add_filter( 'wpai_feature_ai-workspace_enabled', '__return_false', PHP_INT_MAX );

		// Only this controller's routes, on a fresh server, now with the Workspace off.
		$GLOBALS['wp_rest_server'] = new \WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh server for this test.
		( new Abilities_Controller() )->register_routes();

		$this->assertArrayNotHasKey( '/' . Abilities_Controller::SURFACE_ROUTE, rest_get_server()->get_routes() );

		$items = $this->dispatch( 'GET', Abilities_Controller::ABILITIES_ROUTE )->get_data()['items'];

		foreach ( array( $used, $removed ) as $slug ) {
			$row = $this->row( $items, $slug );

			$this->assertFalse( $row['conversational_surface'], "{$slug} must not be shown as used by the AI Workspace." );
			$this->assertFalse( $row['owner_excluded'], "{$slug} must not be shown as removed from the AI Workspace." );
		}
	}

	/**
	 * An ability exposed by the general public flag is reported on both channels.
	 *
	 * Core resolves `show_in_rest` from `meta.public` (WP 7.1+); nothing does that for `mcp.public`.
	 *
	 * @since 1.6.0
	 */
	public function test_list_reports_the_general_public_flag_on_both_channels(): void {
		$this->require_general_public_flag();

		$slug = $this->register_fixture( 'wpai-test/table-public-only', array( 'meta' => array( 'public' => true ) ) );

		$row = $this->row( $this->dispatch( 'GET', Abilities_Controller::ABILITIES_ROUTE )->get_data()['items'], $slug );

		$this->assertTrue( $row['show_in_rest'], 'Core resolves show_in_rest from the general flag at registration.' );
		$this->assertTrue( $row['show_in_mcp'], 'Nothing resolves mcp.public, so the row has to inherit it from the general flag or it under-reports MCP exposure.' );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Trust boundary.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Every route refuses anyone but a cookie-authenticated administrator with a valid REST nonce.
	 *
	 * An application password is refused even if the cookie flag is also set. An administrator set by a
	 * `determine_current_user` filter is how JWT, OAuth and Basic Auth plugins authenticate, and core's
	 * nonce check never applies to them. Core's cookie check skips the nonce when an earlier
	 * `rest_authentication_errors` filter already answered, so the cookie flag alone does not prove the
	 * nonce was checked.
	 *
	 * @since 1.5.0
	 *
	 * @dataProvider data_refused_requesters
	 *
	 * @param string $scenario Which requester to set up.
	 * @param string $who      Who is being refused, for the messages.
	 */
	public function test_requester_is_refused_on_every_route( string $scenario, string $who ): void {
		switch ( $scenario ) {
			case 'editor':
				wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
				break;

			case 'application_password':
				unset( $GLOBALS['wp_rest_auth_cookie'] );
				$GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's own authentication global, set as core would.
				break;

			case 'application_password_with_cookie':
				$GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's own authentication global, set as core would.
				break;

			case 'determine_current_user':
				unset( $GLOBALS['wp_rest_auth_cookie'] );

				$admin_id = $this->admin_id;

				wp_set_current_user( 0 );
				$GLOBALS['current_user'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Forces core to resolve the user through the filter again.
				add_filter(
					'determine_current_user',
					static function () use ( $admin_id ) {
						return $admin_id;
					},
					100
				);

				$this->assertSame( $admin_id, get_current_user_id(), 'The filter must authenticate the administrator for the refusal to mean anything.' );
				$this->assertTrue( current_user_can( 'manage_options' ) );
				break;

			case 'no_nonce':
				$this->nonce = '';
				break;

			case 'malformed_nonce':
				$this->nonce = 'not-a-nonce';
				break;

			case 'other_action_nonce':
				$this->nonce = wp_create_nonce( 'some-other-action' );
				break;
		}

		$this->assertRefusedEverywhere( $who );
	}

	/**
	 * Data provider for test_requester_is_refused_on_every_route().
	 *
	 * One row per refusal branch of the permission check: the capability, the cookie flag (an
	 * application password with no cookie, and a `determine_current_user` administrator), an
	 * application password alongside the cookie flag, an empty nonce, and nonces that fail
	 * verification (malformed, and minted for another action).
	 *
	 * @return array<string, array{string, string}>
	 */
	public function data_refused_requesters(): array {
		return array(
			'editor'                                => array( 'editor', 'An editor' ),
			'application password, no cookie flag'  => array( 'application_password', 'An application password' ),
			'application password with cookie flag' => array( 'application_password_with_cookie', 'An application password alongside a cookie' ),
			'determine_current_user administrator'  => array( 'determine_current_user', 'A determine_current_user administrator' ),
			'cookie administrator, no nonce'        => array( 'no_nonce', 'A cookie administrator with no nonce' ),
			'cookie administrator, malformed nonce' => array( 'malformed_nonce', 'A cookie administrator with an invalid nonce' ),
			'cookie administrator, other nonce'     => array( 'other_action_nonce', 'A cookie administrator with a nonce for another action' ),
		);
	}

	/**
	 * A cookie-authenticated administrator reaches every route, and a valid nonce sent as the `_wpnonce`
	 * parameter is accepted like the header.
	 *
	 * The positive control for the refusals above.
	 *
	 * @since 1.5.0
	 */
	public function test_cookie_administrator_reaches_every_route(): void {
		$slug = $this->register_echo_fixture( 'wpai-test/control', array() );

		$this->assertSame( 200, $this->dispatch( 'GET', Abilities_Controller::ABILITIES_ROUTE )->get_status(), 'The list route is reached.' );
		$this->assertSame( 200, $this->dispatch( 'GET', Abilities_Controller::ITEM_ROUTE, array( 'name' => $slug ) )->get_status(), 'The item route is reached.' );
		$this->assertSame( 200, $this->invoke( $slug, '' )->get_status(), 'The invoke route is reached.' );
		$this->assertSame( 200, $this->surface( 'remove', $slug )->get_status(), 'The surface route is reached.' );

		$this->nonce = '';

		$response = $this->dispatch( 'GET', Abilities_Controller::ABILITIES_ROUTE, array( '_wpnonce' => wp_create_nonce( 'wp_rest' ) ) );

		$this->assertSame( 200, $response->get_status(), 'A nonce sent as the _wpnonce parameter is accepted.' );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Helpers.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Makes the current request a cookie-authenticated administrator's.
	 *
	 * @since 1.5.0
	 */
	private function as_cookie_admin(): void {
		wp_set_current_user( $this->admin_id );
		$GLOBALS['wp_rest_auth_cookie'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's own authentication global, set as core would.
	}

	/**
	 * Asserts every route refuses the current request and changes nothing.
	 *
	 * @since 1.5.0
	 *
	 * @param string $who Who is being refused, for the messages.
	 */
	private function assertRefusedEverywhere( string $who ): void {
		$slug = 'wpai-test/refused';
		$this->register_fixture(
			$slug,
			array(
				'execute_callback' => function () {
					$this->executions[] = 'ran';
					return true;
				},
			)
		);

		$requests = array(
			array( 'GET', Abilities_Controller::ABILITIES_ROUTE, array() ),
			array( 'GET', Abilities_Controller::ITEM_ROUTE, array( 'name' => $slug ) ),
			array(
				'POST',
				Abilities_Controller::INVOKE_ROUTE,
				array(
					'name'  => $slug,
					'input' => '',
				),
			),
			array(
				'POST',
				Abilities_Controller::SURFACE_ROUTE,
				array(
					'change' => 'remove',
					'name'   => $slug,
				),
			),
		);

		foreach ( $requests as $request ) {
			$response = $this->dispatch( $request[0], $request[1], $request[2] );

			$this->assertSame(
				403,
				$response->get_status(),
				sprintf( '%s must be refused on %s %s.', $who, $request[0], $request[1] )
			);
		}

		$this->assertSame( array(), $this->executions, sprintf( '%s must not run an ability.', $who ) );
		$this->assertOptionsUntouched();
	}

	/**
	 * Asserts neither policy option was written.
	 *
	 * @since 1.6.0
	 */
	private function assertOptionsUntouched(): void {
		$this->assertFalse( get_option( Tool_Policy::OWNER_EXCLUSIONS_OPTION ), 'The exclusion list must be unchanged.' );
		$this->assertFalse( get_option( Tool_Policy::POLICY_DISABLED_OPTION ), 'The policy switch must be unchanged.' );
	}

	/**
	 * Dispatches a request to a full route path.
	 *
	 * @since 1.5.0
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Full route, without the leading slash.
	 * @param array<string, mixed> $params Parameters: query for GET, body otherwise.
	 * @return \WP_REST_Response The response.
	 */
	private function dispatch( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . $route );
		$nonce   = $this->nonce ?? wp_create_nonce( 'wp_rest' );

		if ( '' !== $nonce ) {
			$request->set_header( 'X-WP-Nonce', $nonce );
		}

		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Invokes an ability through the route.
	 *
	 * @since 1.5.0
	 *
	 * @param string $name  Ability name.
	 * @param string $input Raw JSON input.
	 * @return \WP_REST_Response The response.
	 */
	private function invoke( string $name, string $input ): WP_REST_Response {
		return $this->dispatch(
			'POST',
			Abilities_Controller::INVOKE_ROUTE,
			array(
				'name'  => $name,
				'input' => $input,
			)
		);
	}

	/**
	 * Requests a surface change through the route.
	 *
	 * @since 1.6.0
	 *
	 * @param string $change The change.
	 * @param string $name   Optional. Ability name. Default none.
	 * @return \WP_REST_Response The response.
	 */
	private function surface( string $change, string $name = '' ): WP_REST_Response {
		$params = array( 'change' => $change );

		if ( '' !== $name ) {
			$params['name'] = $name;
		}

		return $this->dispatch( 'POST', Abilities_Controller::SURFACE_ROUTE, $params );
	}

	/**
	 * Returns the row for one slug.
	 *
	 * @since 1.5.0
	 *
	 * @param array<int, array<string, mixed>> $items The list items.
	 * @param string                           $slug  The ability name.
	 * @return array<string, mixed> The row.
	 */
	private function row( array $items, string $slug ): array {
		$rows = array_column( $items, null, 'slug' );

		$this->assertArrayHasKey( $slug, $rows );

		return $rows[ $slug ];
	}

	/**
	 * Returns an object schema with one required string property.
	 *
	 * @since 1.5.0
	 *
	 * @return array<string, mixed> The schema.
	 */
	private function message_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'message' => array( 'type' => 'string' ),
			),
			'required'   => array( 'message' ),
		);
	}

	/**
	 * Registers a fixture that records and returns its input.
	 *
	 * @since 1.5.0
	 *
	 * @param string               $slug   The ability name.
	 * @param array<string, mixed> $schema The input schema.
	 * @return string The ability name.
	 */
	private function register_echo_fixture( string $slug, array $schema ): string {
		$args = array(
			'execute_callback' => function ( $input = null ) {
				$this->executions[] = $input;
				return null === $input ? true : $input;
			},
		);

		if ( array() !== $schema ) {
			$args['input_schema'] = $schema;
		}

		return $this->register_fixture( $slug, $args );
	}

	/**
	 * Registers a fixture that declares itself fit for the assistant.
	 *
	 * @since 1.6.0
	 *
	 * @param string $slug The ability name.
	 * @return string The ability name.
	 */
	private function register_declared_fixture( string $slug ): string {
		return $this->register_fixture(
			$slug,
			array(
				'meta' => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'open_world'  => false,
					),
					'ai-workspace' => array( 'public' => true ),
				),
			)
		);
	}

	/**
	 * Registers a fixture ability.
	 *
	 * @since 1.5.0
	 *
	 * @param string               $slug The ability name.
	 * @param array<string, mixed> $args Overrides for the registration arguments.
	 * @return string The ability name.
	 */
	private function register_fixture( string $slug, array $args = array() ): string {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.

		try {
			wp_register_ability(
				$slug,
				array_merge(
					array(
						'label'               => 'Explorer REST fixture',
						'description'         => 'A fixture ability for the Explorer REST routes.',
						'category'            => WPAI_DEFAULT_ABILITY_CATEGORY,
						'execute_callback'    => '__return_true',
						'permission_callback' => '__return_true',
					),
					$args
				)
			);
		} finally {
			array_pop( $wp_current_filter );
		}

		$this->registered[] = $slug;

		return $slug;
	}

	/**
	 * Registers a fixture category.
	 *
	 * @since 1.5.0
	 *
	 * @param string $slug  The category slug.
	 * @param string $label The category label.
	 * @return string The category slug.
	 */
	private function register_category( string $slug, string $label ): string {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_categories_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.

		try {
			wp_register_ability_category(
				$slug,
				array(
					'label'       => $label,
					'description' => 'A fixture category.',
				)
			);
		} finally {
			array_pop( $wp_current_filter );
		}

		$this->categories[] = $slug;

		return $slug;
	}

	/**
	 * Skips a test on a WordPress whose abilities carry no general `public` flag (before 7.1).
	 *
	 * @since 1.6.0
	 */
	private function require_general_public_flag(): void {
		if ( ! version_compare( get_bloginfo( 'version' ), '7.1', '<' ) ) {
			return;
		}

		$this->markTestSkipped( 'This WordPress does not seed the general `public` flag on abilities (added in 7.1).' );
	}

	/**
	 * Skips a test on a WordPress that cannot filter ability discovery.
	 *
	 * @since 1.6.0
	 */
	private function require_filtered_discovery(): void {
		if ( ( new Tool_Policy() )->supports_filtered_discovery() ) {
			return;
		}

		$this->markTestSkipped( 'This WordPress does not support filtered ability discovery.' );
	}
}
