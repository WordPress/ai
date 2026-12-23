<?php
/**
 * Integration tests for the AI Workspace context picker search route.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace;

use WP_REST_Request;
use WP_UnitTestCase;
use WordPress\AI\Access_Control\Feature_Access;
use WordPress\AI\Experiments\AI_Workspace\AI_Workspace;
use WordPress\AI\Experiments\AI_Workspace\REST\Context_Controller;

/**
 * Context_Controller test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Experiments\AI_Workspace\REST\Context_Controller
 */
class Context_ControllerTest extends WP_UnitTestCase {

	/**
	 * Set up test case.
	 *
	 * @since x.x.x
	 */
	public function setUp(): void {
		parent::setUp();

		get_post_type_object( 'post' )->show_in_abilities = true;
		get_post_type_object( 'page' )->show_in_abilities = true;

		// Let contributors into the workspace.
		update_option( Feature_Access::enabled_option( AI_Workspace::get_id() ), true );
		update_option( Feature_Access::roles_option( AI_Workspace::get_id() ), array( 'administrator', 'author', 'contributor' ) );

		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Rebuilding the REST server for each test.
		rest_get_server();

		( new Context_Controller() )->register_routes();
	}

	/**
	 * Tear down test case.
	 *
	 * @since x.x.x
	 */
	public function tearDown(): void {
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Resetting the REST server after the test.

		foreach ( array( 'post', 'page' ) as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( ! $object ) {
				continue;
			}

			// Unsetting a property WordPress 7.2 declares leaves it uninitialized, so restore the default.
			if ( property_exists( \WP_Post_Type::class, 'show_in_abilities' ) ) {
				$object->show_in_abilities = true;
			} else {
				unset( $object->show_in_abilities );
			}
		}

		delete_option( Feature_Access::enabled_option( AI_Workspace::get_id() ) );
		delete_option( Feature_Access::roles_option( AI_Workspace::get_id() ) );
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Dispatches a search.
	 *
	 * @since x.x.x
	 *
	 * @param string $search The search term.
	 * @return \WP_REST_Response The response.
	 */
	private function search( string $search ) {
		$request = new WP_REST_Request( 'GET', '/' . Context_Controller::CONTEXT_ROUTE );
		$request->set_param( 'search', $search );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * An author finds their own draft, shaped as a picker row.
	 *
	 * @since x.x.x
	 */
	public function test_search_returns_readable_drafts_for_author(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );

		$draft = self::factory()->post->create(
			array(
				'post_title'  => "Zebra\nplan",
				'post_status' => 'draft',
				'post_author' => $author,
			)
		);

		$response = $this->search( 'Zebra' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'id'     => $draft,
					'title'  => 'Zebra plan',
					'type'   => 'post',
					'status' => 'draft',
				),
			),
			$response->get_data()
		);
	}

	/**
	 * A contributor never sees another author's draft.
	 *
	 * @since x.x.x
	 */
	public function test_search_hides_other_authors_drafts_from_contributor(): void {
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		self::factory()->post->create(
			array(
				'post_title'  => 'Giraffe secret',
				'post_status' => 'draft',
				'post_author' => $other,
			)
		);
		$published = self::factory()->post->create(
			array(
				'post_title'  => 'Giraffe public',
				'post_status' => 'publish',
				'post_author' => $other,
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$response = $this->search( 'Giraffe' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $published ), wp_list_pluck( $response->get_data(), 'id' ) );
	}

	/**
	 * An author, who can't query other people's pages, still finds a published page.
	 *
	 * @since x.x.x
	 */
	public function test_search_returns_published_pages_for_author(): void {
		$page = self::factory()->post->create(
			array(
				'post_title'  => 'Heron page',
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertSame( array( $page ), wp_list_pluck( $this->search( 'Heron' )->get_data(), 'id' ) );
	}

	/**
	 * A page still shows when the author's search also matches ten newer posts.
	 *
	 * @since x.x.x
	 */
	public function test_search_keeps_pages_for_author_among_many_posts(): void {
		$page = self::factory()->post->create(
			array(
				'post_title' => 'Heron page',
				'post_type'  => 'page',
				'post_date'  => '2020-01-01 00:00:00',
			)
		);
		self::factory()->post->create_many( 10, array( 'post_title' => 'Heron note' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$ids = wp_list_pluck( $this->search( 'Heron' )->get_data(), 'id' );

		$this->assertCount( 10, $ids );
		$this->assertContains( $page, $ids );
	}

	/**
	 * Private posts the person can read are listed, without duplicates.
	 *
	 * @since x.x.x
	 */
	public function test_search_returns_readable_private_posts(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$mine   = self::factory()->post->create(
			array(
				'post_title'  => 'Lynx mine',
				'post_status' => 'private',
				'post_author' => $author,
			)
		);
		$theirs = self::factory()->post->create(
			array(
				'post_title'  => 'Lynx theirs',
				'post_status' => 'private',
				'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ),
			)
		);
		$public = self::factory()->post->create( array( 'post_title' => 'Lynx public' ) );

		wp_set_current_user( $author );
		$ids = wp_list_pluck( $this->search( 'Lynx' )->get_data(), 'id' );
		$this->assertEqualSets( array( $mine, $public ), $ids );
		$this->assertCount( count( array_unique( $ids ) ), $ids );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		update_option( Feature_Access::roles_option( AI_Workspace::get_id() ), array( 'editor' ) );
		$this->assertEqualSets( array( $mine, $theirs, $public ), wp_list_pluck( $this->search( 'Lynx' )->get_data(), 'id' ) );
	}

	/**
	 * Result titles are plain text, matching the chip titles a turn returns.
	 *
	 * @since x.x.x
	 */
	public function test_search_returns_plain_titles(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$quoted  = self::factory()->post->create( array( 'post_title' => "Ocelot's den & lair" ) );
		$private = self::factory()->post->create(
			array(
				'post_title'  => 'Ocelot private',
				'post_status' => 'private',
			)
		);

		$titles = wp_list_pluck( $this->search( 'Ocelot' )->get_data(), 'title', 'id' );

		$this->assertSame( 'Ocelot’s den & lair', $titles[ $quoted ] );
		$this->assertSame( 'Ocelot private', $titles[ $private ] );
	}

	/**
	 * Post types not exposed to abilities are not searched.
	 *
	 * @since x.x.x
	 */
	public function test_search_excludes_types_without_show_in_abilities(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$post = self::factory()->post->create( array( 'post_title' => 'Walrus post' ) );
		self::factory()->post->create(
			array(
				'post_title' => 'Walrus page',
				'post_type'  => 'page',
			)
		);

		get_post_type_object( 'page' )->show_in_abilities = false;

		$response = $this->search( 'Walrus' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $post ), wp_list_pluck( $response->get_data(), 'id' ) );
	}

	/**
	 * Results stop at ten.
	 *
	 * @since x.x.x
	 */
	public function test_search_returns_at_most_ten_results(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		self::factory()->post->create_many( 12, array( 'post_title' => 'Otter note' ) );

		$this->assertCount( 10, $this->search( 'Otter' )->get_data() );
	}

	/**
	 * The route needs workspace access; logged out is 401, no feature access is 403.
	 *
	 * @since x.x.x
	 */
	public function test_search_requires_workspace_permission(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->search( 'anything' )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->search( 'anything' )->get_status() );
	}
}
