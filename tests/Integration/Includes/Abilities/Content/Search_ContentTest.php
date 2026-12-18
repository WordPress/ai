<?php
/**
 * Integration tests for the ai/search-content Ability provided by the plugin.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities\Content
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities\Content;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Content\Search_Content;
use WordPress\AI\Abilities\Content\Search_Filters;
use WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures\Workspace_Tools;

/**
 * Search_Content ability test case.
 *
 * @since 1.6.0
 */
class Search_ContentTest extends WP_UnitTestCase {

	/**
	 * The registered ability name.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const ABILITY = 'ai/search-content';

	/**
	 * Shared user IDs keyed by role or fixture name.
	 *
	 * @since 1.6.0
	 *
	 * @var array<string, int>
	 */
	private static $user_ids = array();

	/**
	 * Post ID whose read capability the current test denies, or 0 for none.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	private $denied_post_id = 0;

	/**
	 * Creates the shared users for the search ability tests.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_UnitTest_Factory $factory The unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$user_ids = array(
			'administrator'    => $factory->user->create( array( 'role' => 'administrator' ) ),
			'editor'           => $factory->user->create( array( 'role' => 'editor' ) ),
			'subscriber'       => $factory->user->create( array( 'role' => 'subscriber' ) ),
			'contributor'      => $factory->user->create( array( 'role' => 'contributor' ) ),
			'author'           => $factory->user->create( array( 'role' => 'author' ) ),
			'author_secondary' => $factory->user->create( array( 'role' => 'author' ) ),
		);
	}

	/**
	 * Set up test case.
	 *
	 * @since 1.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		// Expose post and page to abilities.
		get_post_type_object( 'post' )->show_in_abilities = true;
		get_post_type_object( 'page' )->show_in_abilities = true;

		$this->ensure_ability_category( 'content' );
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		if ( wp_has_ability( self::ABILITY ) ) {
			wp_unregister_ability( self::ABILITY );
		}

		foreach ( array( 'post', 'page' ) as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( ! $object ) {
				continue;
			}

			// Unsetting a property WP 7.2 declares leaves it uninitialized, so restore the default.
			if ( property_exists( \WP_Post_Type::class, 'show_in_abilities' ) ) {
				$object->show_in_abilities = true;
			} else {
				unset( $object->show_in_abilities );
			}
		}

		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Ensures an ability category exists for an ability to attach to.
	 *
	 * @since 1.6.0
	 *
	 * @param string $slug The ability category slug.
	 */
	private function ensure_ability_category( string $slug ): void {
		if ( wp_has_ability_category( $slug ) ) {
			return;
		}

		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_categories_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			wp_register_ability_category(
				$slug,
				array(
					'label'       => ucfirst( $slug ),
					'description' => ucfirst( $slug ) . '.',
				)
			);
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/**
	 * Registers the plugin's ai/search-content ability inside a faked init action.
	 *
	 * @since 1.6.0
	 */
	private function register_ability(): void {
		global $wp_current_filter;

		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			Workspace_Tools::register( new Search_Content() );
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/**
	 * Logs in as a user with the given role and returns the user ID.
	 *
	 * @since 1.6.0
	 *
	 * @param string $role The role to log in as.
	 * @return int The user ID.
	 */
	private function login_as( string $role ): int {
		$user_id = self::$user_ids[ $role ] ?? self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Registers the ability and executes it with the given input.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $input The ability input.
	 * @return mixed The ability result.
	 */
	private function execute( array $input ) {
		$this->register_ability();

		return wp_get_ability( self::ABILITY )->execute( $input );
	}

	/**
	 * Returns the post IDs contained in a successful result set.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $result The ability result.
	 * @return list<int> The returned post IDs.
	 */
	private function result_ids( $result ): array {
		$this->assertIsArray( $result, 'The ability should return a result array.' );
		$this->assertArrayHasKey( 'results', $result, 'The result should carry a results list.' );

		return array_map(
			static function ( array $item ): int {
				return (int) $item['id'];
			},
			$result['results']
		);
	}

	/**
	 * The ability is not registered when no post types are exposed to abilities.
	 *
	 * @since 1.6.0
	 */
	public function test_does_not_register_without_exposed_post_types(): void {
		foreach ( array( 'post', 'page' ) as $post_type ) {
			$object = get_post_type_object( $post_type );
			$this->assertNotFalse( $object, "Precondition: the {$post_type} post type should exist." );

			$object->show_in_abilities = false;
		}

		$this->register_ability();

		$this->assertFalse( wp_has_ability( self::ABILITY ), 'The search ability should not register without any exposed post types.' );
	}

	/**
	 * A logged-out invocation is denied before any query runs.
	 *
	 * @since 1.6.0
	 */
	public function test_logged_out_request_returns_permission_error(): void {
		self::factory()->post->create(
			array(
				'post_title'  => 'Zebrafish migration',
				'post_status' => 'publish',
			)
		);

		wp_set_current_user( 0 );

		$result = $this->execute( array( 'search' => 'Zebrafish' ) );

		$this->assertInstanceOf( WP_Error::class, $result, 'Logged-out users should receive an error.' );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), 'Logged-out users should receive a permission error.' );
	}

	/**
	 * Caps a search matching more posts than the cap at 20 items, with correct totals.
	 *
	 * Pagination alone never counts as withholding.
	 *
	 * @since 1.6.0
	 */
	public function test_caps_results_at_twenty_and_reports_total_pages(): void {
		for ( $i = 0; $i < 50; $i++ ) {
			self::factory()->post->create(
				array(
					'post_title'  => 'Zebrafish report ' . $i,
					'post_status' => 'publish',
				)
			);
		}

		$this->login_as( 'editor' );

		$result = $this->execute(
			array(
				'search'   => 'Zebrafish',
				'per_page' => 20,
			)
		);

		$this->assertIsArray( $result, 'A matching search should return a result array.' );
		$this->assertCount( 20, $result['results'], 'The result set should be capped at 20 items.' );
		$this->assertSame( 50, $result['total'], 'The total should report every matching post.' );
		$this->assertSame( 3, $result['total_pages'], 'The total pages should be derived from the clamped page size.' );
		$this->assertSame( 20, $result['examined'], 'Only the rows this page was built from are examined.' );
		$this->assertSame( 0, $result['withheld'], 'Rows on later pages are paginated away, not withheld.' );

		$rejected = $this->execute(
			array(
				'search'   => 'Zebrafish',
				'per_page' => 100,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $rejected, 'A page size above the cap should be rejected.' );
		$this->assertSame( 'ability_invalid_input', $rejected->get_error_code(), 'A page size above the cap is an input error.' );
	}

	/**
	 * The execute callback clamps the page size even when schema validation is bypassed.
	 *
	 * @since 1.6.0
	 */
	public function test_execute_callback_clamps_per_page_without_schema_validation(): void {
		for ( $i = 0; $i < 25; $i++ ) {
			self::factory()->post->create(
				array(
					'post_title'  => 'Zebrafish unclamped ' . $i,
					'post_status' => 'publish',
				)
			);
		}

		$this->login_as( 'editor' );
		$this->register_ability();

		$result = ( new Search_Content() )->execute_search_content(
			array(
				'search'   => 'Zebrafish',
				'per_page' => 500,
			)
		);

		$this->assertCount( 20, $result['results'], 'The callback should clamp the page size to 20 items.' );
	}

	/**
	 * A page beyond the last one is an empty result set, not an error.
	 *
	 * @since 1.6.0
	 */
	public function test_page_beyond_last_returns_empty_list_with_totals(): void {
		self::factory()->post->create(
			array(
				'post_title'  => 'Zebrafish solitary',
				'post_status' => 'publish',
			)
		);

		$this->login_as( 'editor' );

		$result = $this->execute(
			array(
				'search' => 'Zebrafish',
				'page'   => 5,
			)
		);

		$this->assertIsArray( $result, 'An out-of-range page should not be an error.' );
		$this->assertSame( array(), $result['results'], 'An out-of-range page should carry no results.' );
		$this->assertSame( 1, $result['total'], 'The total should still report the matching post.' );
		$this->assertSame( 1, $result['total_pages'], 'The total pages should still be reported.' );
		$this->assertSame( 0, $result['withheld'], 'A page past the end withheld nothing; it simply has no rows.' );
	}

	/**
	 * Results carry a title and an excerpt, and never the full body content.
	 *
	 * @since 1.6.0
	 */
	public function test_results_return_titles_and_excerpts_only(): void {
		$body = 'Zebrafish body sentinel paragraph that must never be returned in full.';

		self::factory()->post->create(
			array(
				'post_title'   => 'Zebrafish excerpt subject',
				'post_content' => $body,
				'post_excerpt' => 'A short zebrafish summary.',
				'post_status'  => 'publish',
			)
		);

		$this->login_as( 'editor' );

		$result = $this->execute( array( 'search' => 'Zebrafish' ) );

		$this->assertCount( 1, $result['results'], 'The matching post should be returned.' );

		$item = $result['results'][0];

		$this->assertSame( 'Zebrafish excerpt subject', $item['title'], 'The rendered title should be returned.' );
		$this->assertSame( 'A short zebrafish summary.', $item['excerpt'], 'The excerpt should be returned as plain text.' );
		$this->assertArrayNotHasKey( 'content', $item, 'Full body content must not be returned.' );
		$this->assertNotContains( $body, $item, 'The body content must not appear in any returned field.' );
	}

	/**
	 * Data provider for the unpublished statuses a contributor may query.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{string}> Test cases.
	 */
	public function data_unpublished_statuses(): array {
		return array(
			'draft'   => array( 'draft' ),
			'pending' => array( 'pending' ),
		);
	}

	/**
	 * Withholds another author's unpublished post from a contributor but returns it to an editor.
	 *
	 * @since 1.6.0
	 *
	 * @dataProvider data_unpublished_statuses
	 *
	 * @param string $status The post status.
	 */
	public function test_unpublished_post_by_another_author_is_absent_for_contributor_present_for_editor( string $status ): void {
		$other_id = self::factory()->post->create(
			array(
				'post_author' => self::$user_ids['author_secondary'],
				'post_title'  => 'Zebrafish theirs',
				'post_status' => $status,
			)
		);

		$own_id = self::factory()->post->create(
			array(
				'post_author' => self::$user_ids['contributor'],
				'post_title'  => 'Zebrafish mine',
				'post_status' => $status,
			)
		);

		$input = array(
			'search' => 'Zebrafish',
			'status' => array( $status ),
		);

		$this->login_as( 'contributor' );

		$contributor_ids = $this->result_ids( $this->execute( $input ) );

		$this->assertNotContains( $other_id, $contributor_ids, "A contributor must not see another author's {$status} post." );
		$this->assertContains( $own_id, $contributor_ids, "A contributor should still see their own {$status} post." );

		$this->login_as( 'editor' );

		$this->assertContains( $other_id, $this->result_ids( $this->execute( $input ) ), "An editor should see another author's {$status} post." );
	}

	/**
	 * Withholds another author's private post from an author who cannot read it.
	 *
	 * Spanning two post types makes WP_Query skip its `perm` gate, so the row filter must drop it.
	 *
	 * @since 1.6.0
	 */
	public function test_private_post_of_another_author_is_absent_for_author(): void {
		$private_id = self::factory()->post->create(
			array(
				'post_author' => self::$user_ids['author_secondary'],
				'post_title'  => 'Zebrafish private',
				'post_status' => 'private',
			)
		);

		$own_private_id = self::factory()->post->create(
			array(
				'post_author' => self::$user_ids['author'],
				'post_title'  => 'Zebrafish private mine',
				'post_status' => 'private',
			)
		);

		$input = array(
			'search'    => 'Zebrafish',
			'status'    => array( 'private' ),
			'post_type' => array( 'post', 'page' ),
		);

		// Grant on the current user object so it applies to this request.
		$this->login_as( 'author' );
		$author = wp_get_current_user();
		$author->add_cap( 'edit_pages' );

		try {
			$result = $this->execute( $input );
		} finally {
			$author->remove_cap( 'edit_pages' );
		}

		$private_ids = $this->result_ids( $result );

		$this->assertNotContains( $private_id, $private_ids, "An author must not see another author's private post when asking for private posts." );
		$this->assertContains( $own_private_id, $private_ids, 'An author should still see their own private post.' );
		$this->assertSame( 1, $result['withheld'], 'Guard: the row filter, not the SQL, dropped the private post.' );

		$this->login_as( 'editor' );

		$this->assertContains( $private_id, $this->result_ids( $this->execute( $input ) ), 'An editor should see the private post.' );
	}

	/**
	 * A subscriber cannot query drafts at all.
	 *
	 * @since 1.6.0
	 */
	public function test_subscriber_draft_query_returns_permission_error(): void {
		$this->login_as( 'subscriber' );

		$result = $this->execute(
			array(
				'search' => 'Zebrafish',
				'status' => array( 'draft' ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result, 'Subscribers cannot query drafts.' );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), 'Subscriber draft queries should return a permission error.' );
	}

	/**
	 * A password-protected post's excerpt is withheld from a user lacking read access.
	 *
	 * @since 1.6.0
	 */
	public function test_password_protected_excerpt_is_withheld_without_read_access(): void {
		$protected_id = self::factory()->post->create(
			array(
				'post_author'   => self::$user_ids['administrator'],
				'post_title'    => 'Zebrafish protected',
				'post_content'  => 'Hidden zebrafish body.',
				'post_excerpt'  => 'Hidden zebrafish excerpt.',
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);

		$this->login_as( 'subscriber' );

		$result = $this->execute( array( 'search' => 'Zebrafish' ) );
		$ids    = $this->result_ids( $result );
		$index  = array_search( $protected_id, $ids, true );

		$this->assertNotFalse( $index, 'A published password-protected post is still listed.' );
		$this->assertSame( '', $result['results'][ $index ]['excerpt'], 'The protected excerpt must be withheld.' );

		$this->login_as( 'administrator' );

		$admin_result = $this->execute( array( 'search' => 'Zebrafish' ) );
		$admin_ids    = $this->result_ids( $admin_result );
		$admin_index  = array_search( $protected_id, $admin_ids, true );

		$this->assertNotFalse( $admin_index, 'The administrator should still see the post.' );
		$this->assertSame(
			'Hidden zebrafish excerpt.',
			$admin_result['results'][ $admin_index ]['excerpt'],
			'An editor of the protected post should receive the real excerpt.'
		);
	}

	/**
	 * Posts of a post type not exposed to abilities are never returned.
	 *
	 * @since 1.6.0
	 */
	public function test_unexposed_post_types_are_never_searched(): void {
		register_post_type(
			'wpai_search_cpt',
			array(
				'public'   => true,
				'supports' => array( 'title', 'editor', 'excerpt' ),
			)
		);

		try {
			$hidden_id = self::factory()->post->create(
				array(
					'post_type'   => 'wpai_search_cpt',
					'post_title'  => 'Zebrafish hidden type',
					'post_status' => 'publish',
				)
			);

			$this->login_as( 'administrator' );

			$ids = $this->result_ids( $this->execute( array( 'search' => 'Zebrafish' ) ) );

			$this->assertNotContains( $hidden_id, $ids, 'Unexposed post types must not be searched.' );
		} finally {
			unregister_post_type( 'wpai_search_cpt' );
		}
	}

	/**
	 * A user who can edit a post receives its editor URL.
	 *
	 * @since 1.6.0
	 */
	public function test_edit_link_is_returned_for_a_post_the_user_can_edit(): void {
		$author_id = $this->login_as( 'author' );

		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Editlinkable subject',
				'post_status' => 'publish',
				'post_author' => $author_id,
			)
		);

		$result = $this->execute( array( 'search' => 'Editlinkable' ) );
		$row    = $this->find_row( $result, $post_id );

		$this->assertNotNull( $row, 'The author should see their own post.' );
		$this->assertNotSame( '', $row['edit_link'], 'A post the user can edit should carry an editor URL.' );
		$this->assertStringContainsString( (string) $post_id, $row['edit_link'], 'The editor URL should address this post.' );
		$this->assertTrue( current_user_can( 'edit_post', $post_id ), 'Guard: the fixture user must actually be able to edit.' );
	}

	/**
	 * A user who can read but not edit a post receives no editor URL for it.
	 *
	 * @since 1.6.0
	 */
	public function test_edit_link_is_withheld_for_a_post_the_user_cannot_edit(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Uneditable subject',
				'post_status' => 'publish',
				'post_author' => self::$user_ids['author_secondary'],
			)
		);

		$this->login_as( 'contributor' );

		$result = $this->execute( array( 'search' => 'Uneditable' ) );
		$row    = $this->find_row( $result, $post_id );

		$this->assertNotNull( $row, 'A published post should be readable by a contributor.' );
		$this->assertFalse( current_user_can( 'edit_post', $post_id ), 'Guard: the contributor must not be able to edit.' );
		$this->assertSame( '', $row['edit_link'], 'A post the user cannot edit must carry no editor URL.' );
	}

	/**
	 * Finds a result row by post ID.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $result  The ability result.
	 * @param int   $post_id The post ID to look for.
	 * @return array<string, mixed>|null The row, or null when absent.
	 */
	private function find_row( $result, int $post_id ): ?array {
		if ( ! is_array( $result ) || ! isset( $result['results'] ) || ! is_array( $result['results'] ) ) {
			return null;
		}

		foreach ( $result['results'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && (int) $row['id'] === $post_id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * The withheld count is exactly the rows the execute-time permission walk dropped.
	 *
	 * Spanning two post types makes WP_Query skip its `perm` gate, so the row filter sees the rows.
	 *
	 * @since 1.6.0
	 */
	public function test_withheld_counts_the_rows_the_permission_walk_dropped(): void {
		$editor_id = self::$user_ids['editor'];
		$draft_ids = array();

		for ( $i = 0; $i < 3; $i++ ) {
			$draft_ids[] = self::factory()->post->create(
				array(
					'post_title'  => 'Zebrafish restricted ' . $i,
					'post_status' => 'draft',
					'post_author' => $editor_id,
				)
			);
		}

		$this->login_as( 'editor' );

		$input = array(
			'search'    => 'Zebrafish',
			'status'    => array( 'draft' ),
			'post_type' => array( 'post', 'page' ),
		);

		$before = $this->execute( $input );

		$this->assertIsArray( $before, 'Guard: the search should succeed.' );
		$this->assertCount( 3, $before['results'], 'Guard: all three drafts should be readable to start with.' );
		$this->assertSame( 0, $before['withheld'], 'Guard: nothing is withheld before the capability is denied.' );

		$this->denied_post_id = $draft_ids[1];
		add_filter( 'map_meta_cap', array( $this, 'deny_read_for_denied_post' ), 10, 4 );

		try {
			$result = $this->execute( $input );
		} finally {
			remove_filter( 'map_meta_cap', array( $this, 'deny_read_for_denied_post' ), 10 );
			$this->denied_post_id = 0;
		}

		$this->assertIsArray( $result, 'The search should still succeed.' );
		$this->assertNotContains( $draft_ids[1], $this->result_ids( $result ), 'The unreadable draft must not be returned.' );
		$this->assertCount( 2, $result['results'], 'The two readable drafts should still be returned.' );
		$this->assertSame( 3, $result['total'], 'Guard: the underlying query still matched three posts.' );
		$this->assertSame( 1, $result['withheld'], 'Exactly one row was dropped by the permission walk.' );
		$this->assertSame( 3, $result['examined'], 'All three matching drafts were looked at, before the permission walk.' );
	}

	/**
	 * A post type dropped for permission reasons reports no withheld count at all.
	 *
	 * Null, not 0: the dropped type's rows never reached the per-row check.
	 *
	 * @since 1.6.0
	 */
	public function test_post_type_dropped_by_the_status_gate_reports_no_withheld_count(): void {
		$contributor_id = self::$user_ids['contributor'];

		self::factory()->post->create(
			array(
				'post_title'  => 'Zebrafish contributor draft',
				'post_status' => 'draft',
				'post_author' => $contributor_id,
			)
		);

		self::factory()->post->create(
			array(
				'post_title'  => 'Zebrafish page draft',
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_author' => $contributor_id,
			)
		);

		$this->login_as( 'contributor' );

		$narrowed = $this->execute(
			array(
				'search'    => 'Zebrafish',
				'status'    => array( 'draft' ),
				'post_type' => array( 'post' ),
			)
		);

		$this->assertIsArray( $narrowed, 'Guard: searching only the post type the role may query should succeed.' );
		$this->assertSame( 0, $narrowed['withheld'], 'Guard: with nothing dropped, the page-level count is the whole story and it is 0.' );

		$result = $this->execute(
			array(
				'search' => 'Zebrafish',
				'status' => array( 'draft' ),
			)
		);

		$this->assertIsArray( $result, 'Searching every exposed post type should still succeed for the types that pass the gate.' );
		$this->assertNotEmpty( $result['results'], 'Guard: the contributor\'s own draft post is still searchable.' );
		$this->assertNull(
			$result['withheld'],
			'A whole post type was excluded for permission reasons, so no page-level number stands for the outcome; 0 would be a false claim that nothing was kept back.'
		);
	}

	/**
	 * Reports no withheld count from the early return when a post type was dropped.
	 *
	 * @since 1.6.0
	 */
	public function test_unmatched_term_filter_reports_no_withheld_count_when_a_post_type_was_dropped(): void {
		self::factory()->post->create(
			array(
				'post_title'  => 'Zebrafish contributor draft',
				'post_status' => 'draft',
				'post_author' => self::$user_ids['contributor'],
			)
		);

		$this->login_as( 'contributor' );

		$result = $this->execute(
			array(
				'status' => array( 'draft' ),
				'tax'    => array(
					'taxonomy' => 'post_tag',
					'terms'    => array( 'no-such-tag' ),
				),
			)
		);

		$this->assertIsArray( $result, 'An unmatched term filter matches nothing rather than failing.' );
		$this->assertSame( array(), $result['results'], 'Guard: the contributor\'s own draft is not tagged, so nothing matches.' );
		$this->assertSame( 0, $result['examined'], 'Guard: no query ran, so nothing was examined.' );
		$this->assertNull( $result['withheld'], 'The page post type was still dropped for permission reasons, so no count is claimed.' );
	}

	/**
	 * Creates a post with the given date, tags and featured image.
	 *
	 * @since 1.6.0
	 *
	 * @param string       $title     The title.
	 * @param string       $date      The post date, `Y-m-d H:i:s`.
	 * @param list<string> $tags      Tag names.
	 * @param bool         $thumbnail Whether to give it a featured image.
	 * @return int The post ID.
	 */
	private function create_listed_post( string $title, string $date, array $tags = array(), bool $thumbnail = false ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => $title,
				'post_date'   => $date,
				'post_status' => 'publish',
			)
		);

		if ( array() !== $tags ) {
			wp_set_post_tags( $post_id, $tags );
		}

		if ( $thumbnail ) {
			$attachment_id = self::factory()->attachment->create_object(
				'thumb-' . $post_id . '.jpg',
				$post_id,
				array(
					'post_mime_type' => 'image/jpeg',
					'post_type'      => 'attachment',
				)
			);
			set_post_thumbnail( $post_id, $attachment_id );
		}

		return $post_id;
	}

	/**
	 * Without a search term, the newest posts come back first.
	 *
	 * @since 1.6.0
	 */
	public function test_without_a_search_term_lists_newest_first(): void {
		$ids = array();

		for ( $i = 1; $i <= 12; $i++ ) {
			$ids[] = $this->create_listed_post( 'Listed post ' . $i, sprintf( '2024-01-%02d 10:00:00', $i ) );
		}

		$this->login_as( 'editor' );

		$result = $this->execute( array() );

		$this->assertIsArray( $result, 'Listing without a term should succeed.' );
		$this->assertSame( array_slice( array_reverse( $ids ), 0, 10 ), $this->result_ids( $result ), 'Ten posts come back, newest first.' );
		$this->assertSame( 12, $result['total'] );
		$this->assertSame( 10, $result['examined'] );
		$this->assertSame( 0, $result['withheld'] );
	}

	/**
	 * A search still ranks by relevance by default, and can be ordered by date instead.
	 *
	 * @since 1.6.0
	 */
	public function test_search_orders_by_relevance_unless_asked_for_date(): void {
		$in_title = $this->create_listed_post( 'Zebrafish care', '2023-01-01 10:00:00' );
		$in_body  = self::factory()->post->create(
			array(
				'post_title'   => 'A newer post',
				'post_content' => 'It mentions zebrafish once.',
				'post_date'    => '2024-06-01 10:00:00',
				'post_status'  => 'publish',
			)
		);

		$this->login_as( 'editor' );

		$this->assertSame( array( $in_title, $in_body ), $this->result_ids( $this->execute( array( 'search' => 'zebrafish' ) ) ), 'A title match ranks first.' );
		$this->assertSame(
			array( $in_body, $in_title ),
			$this->result_ids(
				$this->execute(
					array(
						'search'  => 'zebrafish',
						'orderby' => 'date',
					)
				)
			),
			'Ordered by date, the newer post comes first.'
		);
	}

	/**
	 * A tag, a date range and the featured-image filter narrow the list together.
	 *
	 * @since 1.6.0
	 */
	public function test_filters_by_term_date_range_and_featured_image(): void {
		$expected = 0;

		foreach ( array( 'updates', 'other' ) as $tag ) {
			foreach ( array( '2023', '2024' ) as $year ) {
				foreach ( array( true, false ) as $thumbnail ) {
					$post_id = $this->create_listed_post( "{$tag} {$year} " . ( $thumbnail ? 'with' : 'without' ), "{$year}-05-01 10:00:00", array( $tag ), $thumbnail );

					if ( 'updates' !== $tag || '2023' !== $year || $thumbnail ) {
						continue;
					}

					$expected = $post_id;
				}
			}
		}

		$this->login_as( 'editor' );

		$result = $this->execute(
			array(
				'tax'                => array(
					'taxonomy' => 'post_tag',
					'terms'    => array( 'updates' ),
				),
				'date_after'         => '2023-01-01',
				'date_before'        => '2023-12-31',
				'has_featured_image' => false,
			)
		);

		$this->assertSame( array( $expected ), $this->result_ids( $result ), 'Only the 2023 "updates" post without a featured image matches.' );

		$with_image = $this->execute(
			array(
				'tax'                => array(
					'taxonomy' => 'post_tag',
					'terms'    => array( 'Updates' ),
				),
				'date_after'         => '2023-01-01',
				'date_before'        => '2023-12-31',
				'has_featured_image' => true,
			)
		);

		$this->assertCount( 1, $this->result_ids( $with_image ), 'A term can also be named by its name, and the image filter flips.' );
		$this->assertNotContains( $expected, $this->result_ids( $with_image ) );
	}

	/**
	 * The date range includes both of its end days.
	 *
	 * @since 1.6.0
	 */
	public function test_date_range_includes_both_end_days(): void {
		$first = $this->create_listed_post( 'First day', '2023-03-01 00:00:00' );
		$last  = $this->create_listed_post( 'Last day', '2023-03-31 23:59:00' );
		$this->create_listed_post( 'After', '2023-04-01 00:00:00' );

		$this->login_as( 'editor' );

		$result = $this->execute(
			array(
				'date_after'  => '2023-03-01',
				'date_before' => '2023-03-31',
			)
		);

		$this->assertSame( array( $last, $first ), $this->result_ids( $result ) );
	}

	/**
	 * Each row says which terms it carries and whether it has a featured image.
	 *
	 * @since 1.6.0
	 */
	public function test_rows_carry_terms_and_featured_image(): void {
		$post_id = $this->create_listed_post( 'Tagged', '2024-02-01 10:00:00', array( 'updates', 'roadmap' ), true );
		$news    = self::factory()->category->create( array( 'name' => 'News' ) );
		wp_set_post_categories( $post_id, array( $news ) );

		$this->login_as( 'editor' );

		$row = $this->find_row( $this->execute( array() ), $post_id );

		$this->assertNotNull( $row );
		$this->assertTrue( $row['has_featured_image'] );
		$this->assertSame( array( 'News' ), $row['terms']['category'] );
		$this->assertEqualsCanonicalizing( array( 'updates', 'roadmap' ), $row['terms']['post_tag'] );
	}

	/**
	 * A term that names nothing matches nothing, rather than dropping the filter.
	 *
	 * @since 1.6.0
	 */
	public function test_unknown_term_matches_no_posts(): void {
		$this->create_listed_post( 'Untagged', '2024-02-01 10:00:00' );

		$this->login_as( 'editor' );

		$result = $this->execute(
			array(
				'tax' => array(
					'taxonomy' => 'post_tag',
					'terms'    => array( 'no-such-tag' ),
				),
			)
		);

		$this->assertSame( array(), $this->result_ids( $result ), 'An unknown term must not widen the list to every post.' );
		$this->assertSame( 0, $result['total'] );
	}

	/**
	 * An unknown or private taxonomy is a validation error, not every post.
	 *
	 * @since 1.6.0
	 */
	public function test_unknown_or_private_taxonomy_is_a_validation_error(): void {
		$this->create_listed_post( 'Any post', '2024-02-01 10:00:00' );

		$this->login_as( 'editor' );

		foreach ( array( 'no_such_taxonomy', 'nav_menu' ) as $taxonomy ) {
			$result = $this->execute(
				array(
					'tax' => array(
						'taxonomy' => $taxonomy,
						'terms'    => array( 'anything' ),
					),
				)
			);

			$this->assertWPError( $result, $taxonomy . ' must be refused.' );
			$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		}
	}

	/**
	 * Data provider for taxonomy filters the execute callback must refuse.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{mixed}> Test cases.
	 */
	public function data_invalid_tax_filters(): array {
		return array(
			'unknown taxonomy' => array(
				array(
					'taxonomy' => 'no_such_taxonomy',
					'terms'    => array( 'anything' ),
				),
			),
			'not an object'    => array( 'post_tag' ),
		);
	}

	/**
	 * Refuses an unknown or malformed taxonomy filter when called without schema validation.
	 *
	 * A malformed filter must not become no filter, which would widen the list to every post.
	 *
	 * @since 1.6.0
	 *
	 * @dataProvider data_invalid_tax_filters
	 *
	 * @param mixed $tax The taxonomy filter.
	 */
	public function test_execute_callback_refuses_an_invalid_tax_filter_without_schema_validation( $tax ): void {
		$this->create_listed_post( 'Any post', '2024-02-01 10:00:00' );

		$this->login_as( 'editor' );

		$result = ( new Search_Content() )->execute_search_content( array( 'tax' => $tax ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ai_search_content_invalid_taxonomy', $result->get_error_code() );
	}

	/**
	 * A date with the right shape that is not a real day is refused, not read as 1970.
	 *
	 * @since 1.6.0
	 */
	public function test_an_impossible_date_is_refused(): void {
		$this->create_listed_post( 'Any post', '2024-02-01 10:00:00' );

		$this->login_as( 'editor' );

		foreach ( array( 'date_after', 'date_before' ) as $bound ) {
			$result = $this->execute( array( $bound => '2026-02-31' ) );

			$this->assertWPError( $result, $bound . ' of 31 February must be refused.' );
			$this->assertSame( 'ai_search_content_invalid_date', $result->get_error_code() );
		}
	}

	/**
	 * A term from a private taxonomy never reaches a row.
	 *
	 * @since 1.6.0
	 */
	public function test_private_taxonomy_terms_stay_off_rows(): void {
		register_taxonomy(
			'wpai_internal',
			'post',
			array(
				'public'             => false,
				'publicly_queryable' => false,
			)
		);

		try {
			$post_id = $this->create_listed_post( 'Labelled', '2024-02-01 10:00:00', array( 'roadmap' ) );
			wp_set_object_terms( $post_id, array( 'secret-label' ), 'wpai_internal' );

			$this->login_as( 'editor' );

			$row = $this->find_row( $this->execute( array() ), $post_id );

			$this->assertNotNull( $row );
			$this->assertSame( array( 'roadmap' ), $row['terms']['post_tag'], 'Guard: public terms are reported.' );
			$this->assertArrayNotHasKey( 'wpai_internal', $row['terms'], 'A private taxonomy must not be reported.' );
		} finally {
			unregister_taxonomy( 'wpai_internal' );
		}
	}

	/**
	 * A featured image ID of 0 counts as no image, in the filter and on the row alike.
	 *
	 * @since 1.6.0
	 */
	public function test_a_zero_thumbnail_id_counts_as_no_featured_image(): void {
		$post_id = $this->create_listed_post( 'Zero thumbnail', '2024-02-01 10:00:00' );
		update_post_meta( $post_id, '_thumbnail_id', '0' );

		$this->login_as( 'editor' );

		$without = $this->execute( array( 'has_featured_image' => false ) );
		$with    = $this->execute( array( 'has_featured_image' => true ) );

		$this->assertContains( $post_id, $this->result_ids( $without ), 'It matches "without a featured image".' );
		$this->assertNotContains( $post_id, $this->result_ids( $with ), 'It does not match "with a featured image".' );
		$this->assertFalse( $this->find_row( $without, $post_id )['has_featured_image'], 'The row agrees with the filter.' );
	}

	/**
	 * Denies `read_post` for the one post a test marked as unreadable.
	 *
	 * @since 1.6.0
	 *
	 * @param array<int, string> $caps    The mapped primitive capabilities.
	 * @param string             $cap     The capability being mapped.
	 * @param int                $user_id The user ID.
	 * @param array<int, mixed>  $args    The capability arguments.
	 * @return array<int, string> The mapped capabilities.
	 */
	public function deny_read_for_denied_post( array $caps, string $cap, int $user_id, array $args ): array {
		unset( $user_id );

		if ( 'read_post' !== $cap || 0 === $this->denied_post_id ) {
			return $caps;
		}

		if ( ! isset( $args[0] ) || (int) $args[0] !== $this->denied_post_id ) {
			return $caps;
		}

		return array( 'do_not_allow' );
	}

	/**
	 * Media types and their taxonomies are excluded from content search.
	 *
	 * @since x.x.x
	 */
	public function test_search_excludes_attachments(): void {
		Workspace_Tools::with_exposed_attachments(
			function (): void {
				register_taxonomy( 'wpai_media_tag', 'attachment', array( 'public' => true ) );

				try {
					$this->login_as( 'administrator' );
					$result = $this->execute( array( 'post_type' => array( 'attachment' ) ) );

					$this->assertWPError( $result );
					$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
					$this->assertNotContains( 'wpai_media_tag', Search_Filters::viewable_taxonomies() );
				} finally {
					unregister_taxonomy( 'wpai_media_tag' );
				}
			}
		);
	}
}
