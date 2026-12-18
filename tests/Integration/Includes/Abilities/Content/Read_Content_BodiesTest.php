<?php
/**
 * Integration tests for the ai/read-content-bodies Ability provided by the plugin.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities\Content
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities\Content;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Content\Read_Content_Bodies;
use WordPress\AI\Experiments\AI_Workspace\Conversation_Store;
use WordPress\AI\Experiments\AI_Workspace\Tool_Selector;
use WordPress\AI\Experiments\AI_Workspace\Turn_Context;
use WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures\Workspace_Tools;

/**
 * Read_Content_Bodies ability test case.
 *
 * @since 1.6.0
 *
 * @covers \WordPress\AI\Abilities\Content\Read_Content_Bodies
 */
class Read_Content_BodiesTest extends WP_UnitTestCase {

	/**
	 * The registered ability name.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const ABILITY = 'ai/read-content-bodies';

	/**
	 * Shared user IDs keyed by role or fixture name.
	 *
	 * @since 1.6.0
	 *
	 * @var array<string, int>
	 */
	private static $user_ids = array();

	/**
	 * Creates the shared users for the read ability tests.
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
		Turn_Context::leave();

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
	 * Registers the plugin's ai/read-content-bodies ability inside a faked init action.
	 *
	 * @since 1.6.0
	 */
	private function register_ability(): void {
		global $wp_current_filter;

		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			Workspace_Tools::register( new Read_Content_Bodies() );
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
		$this->assertArrayHasKey( 'posts', $result, 'The result should carry a posts list.' );

		return array_map(
			static function ( array $item ): int {
				return (int) $item['id'];
			},
			$result['posts']
		);
	}

	/**
	 * Finds a returned post row by post ID.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $result  The ability result.
	 * @param int   $post_id The post ID to look for.
	 * @return array<string, mixed>|null The row, or null when absent.
	 */
	private function find_row( $result, int $post_id ): ?array {
		if ( ! is_array( $result ) || ! isset( $result['posts'] ) || ! is_array( $result['posts'] ) ) {
			return null;
		}

		foreach ( $result['posts'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && (int) $row['id'] === $post_id ) {
				return $row;
			}
		}

		return null;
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

		$this->assertFalse( wp_has_ability( self::ABILITY ), 'The read ability should not register without any exposed post types.' );
	}

	/**
	 * A request for six posts is refused by the schema.
	 *
	 * @since 1.6.0
	 */
	public function test_request_for_six_posts_is_refused(): void {
		$this->login_as( 'editor' );

		$ids = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$ids[] = self::factory()->post->create(
				array(
					'post_title'   => 'Zebrafish over cap ' . $i,
					'post_content' => 'Body ' . $i,
					'post_status'  => 'publish',
				)
			);
		}

		$result = $this->execute( array( 'ids' => $ids ) );

		$this->assertInstanceOf( WP_Error::class, $result, 'A request for six posts should be rejected.' );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code(), 'A request above the cap is an input error.' );
	}

	/**
	 * The execute callback clamps to five posts even when schema validation is bypassed.
	 *
	 * @since 1.6.0
	 */
	public function test_execute_callback_clamps_to_five_without_schema_validation(): void {
		$this->login_as( 'editor' );

		$ids = array();
		for ( $i = 0; $i < 12; $i++ ) {
			$ids[] = self::factory()->post->create(
				array(
					'post_title'   => 'Zebrafish unclamped ' . $i,
					'post_content' => 'Body ' . $i,
					'post_status'  => 'publish',
				)
			);
		}

		$this->register_ability();

		$result = ( new Read_Content_Bodies() )->execute_read_content_bodies( array( 'ids' => $ids ) );

		$this->assertCount( 5, $result['posts'], 'The callback should clamp the request to five posts.' );
	}

	/**
	 * A logged-out invocation is denied before any post is loaded.
	 *
	 * @since 1.6.0
	 */
	public function test_logged_out_request_returns_permission_error(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Zebrafish public',
				'post_content' => 'A published body.',
				'post_status'  => 'publish',
			)
		);

		wp_set_current_user( 0 );

		$result = $this->execute( array( 'ids' => array( $post_id ) ) );

		$this->assertInstanceOf( WP_Error::class, $result, 'Logged-out users should receive an error.' );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), 'Logged-out users should receive a permission error.' );
	}

	/**
	 * A readable post comes back with its full body as plain text.
	 *
	 * @since 1.6.0
	 */
	public function test_returns_the_full_body_of_a_readable_post(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Zebrafish readable',
				'post_content' => "<p>First paragraph sentinel.</p>\n<p>Second paragraph sentinel.</p>",
				'post_status'  => 'publish',
			)
		);

		$this->login_as( 'editor' );

		$result = $this->execute( array( 'ids' => array( $post_id ) ) );
		$row    = $this->find_row( $result, $post_id );

		$this->assertNotNull( $row, 'A readable post should be returned.' );
		$this->assertSame( 'Zebrafish readable', $row['title'] );
		$this->assertStringContainsString( 'First paragraph sentinel.', $row['content'], 'The whole body should be returned, not an excerpt.' );
		$this->assertStringContainsString( 'Second paragraph sentinel.', $row['content'], 'The whole body should be returned, not an excerpt.' );
		$this->assertFalse( $row['content_protected'], 'An unprotected post is not reported as protected.' );
		$this->assertSame( array(), $result['unavailable'], 'Nothing was withheld.' );
	}

	/**
	 * An unknown or unreadable ID is reported as unavailable rather than as an error.
	 *
	 * The two match so a caller cannot probe for posts they may not read.
	 *
	 * @since 1.6.0
	 */
	public function test_unknown_id_is_reported_as_unavailable(): void {
		$this->login_as( 'editor' );

		$result = $this->execute( array( 'ids' => array( 99999999 ) ) );

		$this->assertIsArray( $result, 'An unknown ID should not be an error.' );
		$this->assertSame( array(), $result['posts'], 'An unknown ID returns no post.' );
		$this->assertSame( array( 99999999 ), $result['unavailable'], 'The unreturned ID should be reported.' );
	}

	/**
	 * Another author's private body is never returned to a user who cannot read it.
	 *
	 * @since 1.6.0
	 */
	public function test_private_body_of_another_author_is_withheld_from_author(): void {
		$secret     = 'Zebrafish private body sentinel.';
		$private_id = self::factory()->post->create(
			array(
				'post_author'  => self::$user_ids['author_secondary'],
				'post_title'   => 'Zebrafish private',
				'post_content' => $secret,
				'post_status'  => 'private',
			)
		);

		$this->login_as( 'author' );

		$result = $this->execute( array( 'ids' => array( $private_id ) ) );

		$this->assertNotContains( $private_id, $this->result_ids( $result ), "An author must not receive another author's private body." );
		$this->assertSame( array( $private_id ), $result['unavailable'] );
		$this->assertStringNotContainsString(
			$secret,
			(string) wp_json_encode( $result ),
			'The private body must not appear anywhere in the ability output.'
		);

		$this->login_as( 'editor' );

		$editor_result = $this->execute( array( 'ids' => array( $private_id ) ) );
		$editor_row    = $this->find_row( $editor_result, $private_id );

		$this->assertNotNull( $editor_row, 'An editor should receive the private post.' );
		$this->assertStringContainsString( $secret, $editor_row['content'] );
	}

	/**
	 * Another author's draft body is withheld from a contributor and a subscriber.
	 *
	 * @since 1.6.0
	 */
	public function test_draft_body_of_another_author_is_withheld_from_lower_roles(): void {
		$secret   = 'Zebrafish draft body sentinel.';
		$draft_id = self::factory()->post->create(
			array(
				'post_author'  => self::$user_ids['author_secondary'],
				'post_title'   => 'Zebrafish draft',
				'post_content' => $secret,
				'post_status'  => 'draft',
			)
		);

		foreach ( array( 'subscriber', 'contributor', 'author' ) as $role ) {
			$this->login_as( $role );

			$result = $this->execute( array( 'ids' => array( $draft_id ) ) );

			$this->assertSame( array(), $result['posts'], sprintf( 'A %s must not receive another author\'s draft body.', $role ) );
			$this->assertStringNotContainsString(
				$secret,
				(string) wp_json_encode( $result ),
				sprintf( 'The draft body must not appear anywhere in the output for a %s.', $role )
			);
		}

		$this->login_as( 'editor' );

		$editor_row = $this->find_row( $this->execute( array( 'ids' => array( $draft_id ) ) ), $draft_id );

		$this->assertNotNull( $editor_row, 'An editor should receive the draft.' );
		$this->assertStringContainsString( $secret, $editor_row['content'] );
	}

	/**
	 * A contributor still receives their own draft body.
	 *
	 * @since 1.6.0
	 */
	public function test_contributor_receives_their_own_draft_body(): void {
		$contributor_id = self::$user_ids['contributor'];

		$own_id = self::factory()->post->create(
			array(
				'post_author'  => $contributor_id,
				'post_title'   => 'Zebrafish mine',
				'post_content' => 'My own draft body.',
				'post_status'  => 'draft',
			)
		);

		$this->login_as( 'contributor' );

		$row = $this->find_row( $this->execute( array( 'ids' => array( $own_id ) ) ), $own_id );

		$this->assertNotNull( $row, 'A contributor should receive their own draft.' );
		$this->assertStringContainsString( 'My own draft body.', $row['content'] );
	}

	/**
	 * A password-protected body is withheld from a user lacking access and returned to an editor of it.
	 *
	 * @since 1.6.0
	 */
	public function test_password_protected_body_is_withheld_without_edit_access(): void {
		$secret       = 'Hidden zebrafish body.';
		$protected_id = self::factory()->post->create(
			array(
				'post_author'   => self::$user_ids['administrator'],
				'post_title'    => 'Zebrafish protected',
				'post_content'  => $secret,
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);

		foreach ( array( 'subscriber', 'contributor', 'author' ) as $role ) {
			$this->login_as( $role );

			$result = $this->execute( array( 'ids' => array( $protected_id ) ) );
			$row    = $this->find_row( $result, $protected_id );

			$this->assertNotNull( $row, 'A published password-protected post is still listed.' );
			$this->assertSame( '', $row['content'], sprintf( 'The protected body must be withheld from a %s.', $role ) );
			$this->assertTrue( $row['content_protected'], 'The row should say the body is password protected.' );
			$this->assertStringNotContainsString(
				$secret,
				(string) wp_json_encode( $result ),
				sprintf( 'The protected body must not appear anywhere in the output for a %s.', $role )
			);
		}

		$this->login_as( 'editor' );

		$editor_row = $this->find_row( $this->execute( array( 'ids' => array( $protected_id ) ) ), $protected_id );

		$this->assertNotNull( $editor_row, 'An editor should still see the post.' );
		$this->assertStringContainsString( $secret, $editor_row['content'], 'A user who can edit the protected post receives its body.' );
		$this->assertTrue( $editor_row['content_protected'], 'The row still reports that the post is password protected.' );
	}

	/**
	 * Posts of a post type not exposed to abilities are never returned.
	 *
	 * @since 1.6.0
	 */
	public function test_unexposed_post_types_are_never_read(): void {
		register_post_type(
			'wpai_read_cpt',
			array(
				'public'   => true,
				'supports' => array( 'title', 'editor', 'excerpt' ),
			)
		);

		try {
			$hidden_id = self::factory()->post->create(
				array(
					'post_type'    => 'wpai_read_cpt',
					'post_title'   => 'Zebrafish hidden type',
					'post_content' => 'Hidden type body sentinel.',
					'post_status'  => 'publish',
				)
			);

			$this->login_as( 'administrator' );

			$result = $this->execute( array( 'ids' => array( $hidden_id ) ) );

			$this->assertSame( array(), $result['posts'], 'Unexposed post types must not be read.' );
			$this->assertStringNotContainsString( 'Hidden type body sentinel.', (string) wp_json_encode( $result ) );
		} finally {
			unregister_post_type( 'wpai_read_cpt' );
		}
	}

	/**
	 * A mixed request returns only the readable posts and reports the rest.
	 *
	 * @since 1.6.0
	 */
	public function test_mixed_request_returns_only_readable_posts(): void {
		$readable_id = self::factory()->post->create(
			array(
				'post_title'   => 'Zebrafish readable mixed',
				'post_content' => 'Readable body.',
				'post_status'  => 'publish',
			)
		);

		$unreadable_id = self::factory()->post->create(
			array(
				'post_author'  => self::$user_ids['author_secondary'],
				'post_title'   => 'Zebrafish unreadable mixed',
				'post_content' => 'Unreadable body sentinel.',
				'post_status'  => 'draft',
			)
		);

		$this->login_as( 'contributor' );

		$result = $this->execute( array( 'ids' => array( $readable_id, $unreadable_id ) ) );

		$this->assertSame( array( $readable_id ), $this->result_ids( $result ) );
		$this->assertSame( array( $unreadable_id ), $result['unavailable'] );
		$this->assertStringNotContainsString( 'Unreadable body sentinel.', (string) wp_json_encode( $result ) );
	}

	/**
	 * A user who can edit a post receives its editor URL, and one who cannot does not.
	 *
	 * @since 1.6.0
	 */
	public function test_edit_link_tracks_edit_capability(): void {
		$author_id = $this->login_as( 'author' );

		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Editlinkable body subject',
				'post_content' => 'A body.',
				'post_status'  => 'publish',
				'post_author'  => $author_id,
			)
		);

		$row = $this->find_row( $this->execute( array( 'ids' => array( $post_id ) ) ), $post_id );

		$this->assertNotNull( $row );
		$this->assertNotSame( '', $row['edit_link'], 'A post the user can edit should carry an editor URL.' );

		$this->login_as( 'contributor' );

		$contributor_row = $this->find_row( $this->execute( array( 'ids' => array( $post_id ) ) ), $post_id );

		$this->assertNotNull( $contributor_row, 'A published post should be readable by a contributor.' );
		$this->assertSame( '', $contributor_row['edit_link'], 'A post the user cannot edit must carry no editor URL.' );
	}

	/**
	 * With `raw`, a user who can edit a post also receives its stored markup, unchanged.
	 *
	 * @since 1.6.0
	 */
	public function test_raw_returns_stored_markup_to_an_editor_of_the_post(): void {
		$author_id = $this->login_as( 'author' );
		$markup    = '<!-- wp:image {"id":5} --><figure class="wp-block-image"><img src="https://example.com/a.jpg" alt=""/></figure><!-- /wp:image -->' . "\n\n" . '<!-- wp:paragraph --><p>Raw body.</p><!-- /wp:paragraph -->';

		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Raw markup subject',
				'post_content' => $markup,
				'post_status'  => 'publish',
				'post_author'  => $author_id,
			)
		);

		$row = $this->find_row(
			$this->execute(
				array(
					'ids' => array( $post_id ),
					'raw' => true,
				)
			),
			$post_id
		);

		$this->assertNotNull( $row );
		$this->assertArrayHasKey( 'content_raw', $row );
		$this->assertSame( get_post( $post_id )->post_content, $row['content_raw'], 'The markup is returned exactly as stored.' );
		$this->assertStringContainsString( '<!-- wp:image', $row['content_raw'] );
		$this->assertSame( 'Raw body.', $row['content'], 'The plain-text body is unchanged.' );
	}

	/**
	 * With `raw`, a user who can only read a post receives no stored markup for it.
	 *
	 * @since 1.6.0
	 */
	public function test_raw_is_withheld_from_a_user_who_can_only_read_the_post(): void {
		$author_id = $this->login_as( 'author' );

		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Read-only raw subject',
				'post_content' => '<!-- wp:paragraph --><p>Not yours.</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
				'post_author'  => $author_id,
			)
		);

		foreach ( array( 'contributor', 'subscriber', 'author_secondary' ) as $role ) {
			$this->login_as( $role );

			$row = $this->find_row(
				$this->execute(
					array(
						'ids' => array( $post_id ),
						'raw' => true,
					)
				),
				$post_id
			);

			$this->assertNotNull( $row, $role . ' can read the published post.' );
			$this->assertArrayNotHasKey( 'content_raw', $row, $role . ' cannot edit the post, so gets no markup.' );
			$this->assertSame( 'Not yours.', $row['content'], $role . ' still gets the text.' );
		}
	}

	/**
	 * Without `raw`, or with it false, no stored markup is returned, even to an editor.
	 *
	 * @since 1.6.0
	 */
	public function test_raw_is_off_by_default(): void {
		$this->login_as( 'administrator' );

		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Default raw subject',
				'post_content' => '<!-- wp:paragraph --><p>Default body.</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
			)
		);

		foreach ( array(
			array( 'ids' => array( $post_id ) ),
			array(
				'ids' => array( $post_id ),
				'raw' => false,
			),
		) as $input ) {
			$row = $this->find_row( $this->execute( $input ), $post_id );

			$this->assertNotNull( $row );
			$this->assertArrayNotHasKey( 'content_raw', $row );
			$this->assertSame( 'Default body.', $row['content'] );
		}
	}

	/**
	 * In a General Knowledge turn only picked posts are read; others are reported as not in context.
	 *
	 * @since x.x.x
	 */
	public function test_general_turn_reads_only_picked_posts(): void {
		$picked   = self::factory()->post->create(
			array(
				'post_title'   => 'Picked post',
				'post_content' => 'Picked body sentinel.',
				'post_status'  => 'publish',
			)
		);
		$unpicked = self::factory()->post->create(
			array(
				'post_title'   => 'Unpicked post',
				'post_content' => 'Unpicked body sentinel.',
				'post_status'  => 'publish',
			)
		);

		$user_id = $this->login_as( 'editor' );
		Turn_Context::enter( 'read-general', $user_id, Tool_Selector::SCOPE_GENERAL, array( $picked ) );

		$result = $this->execute( array( 'ids' => array( $picked, $unpicked ) ) );

		$this->assertSame( array( $picked ), $this->result_ids( $result ) );
		$this->assertSame( array( $unpicked ), $result['not_in_context'] );
		$this->assertSame( array(), $result['unavailable'] );
		$this->assertStringNotContainsString( 'Unpicked body sentinel.', (string) wp_json_encode( $result ) );
		$this->assertStringNotContainsString( 'Unpicked post', (string) wp_json_encode( $result ) );
	}

	/**
	 * A post removed from the saved chat mid-turn is no longer read.
	 *
	 * @since x.x.x
	 */
	public function test_general_turn_stops_reading_a_post_removed_mid_turn(): void {
		$picked  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$user_id = $this->login_as( 'editor' );
		$store   = new Conversation_Store();

		$store->save(
			array(
				'id'                              => 'read-removed',
				'user_id'                         => $user_id,
				'scope'                           => Tool_Selector::SCOPE_GENERAL,
				Conversation_Store::CONTEXT_POSTS => array( $picked ),
			)
		);
		Turn_Context::enter( 'read-removed', $user_id, Tool_Selector::SCOPE_GENERAL, array( $picked ) );

		$this->assertSame( array( $picked ), $this->result_ids( $this->execute( array( 'ids' => array( $picked ) ) ) ) );

		$store->set_context( 'read-removed', $user_id, array() );
		$result = $this->execute( array( 'ids' => array( $picked ) ) );

		$this->assertSame( array(), $this->result_ids( $result ) );
		$this->assertSame( array( $picked ), $result['not_in_context'] );
	}

	/**
	 * In a Site Context turn any readable post is read, picked or not.
	 *
	 * @since x.x.x
	 */
	public function test_site_turn_reads_unpicked_posts(): void {
		$first  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$second = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$user_id = $this->login_as( 'editor' );
		Turn_Context::enter( 'read-site', $user_id, Tool_Selector::SCOPE_SITE, array() );

		$result = $this->execute( array( 'ids' => array( $first, $second ) ) );

		$this->assertSame( array( $first, $second ), $this->result_ids( $result ) );
		$this->assertSame( array(), $result['unavailable'] );
		$this->assertArrayNotHasKey( 'not_in_context', $result );
	}

	/**
	 * An attachment cannot be read by ID even when its parent is readable.
	 *
	 * @since x.x.x
	 */
	public function test_read_excludes_attachments(): void {
		Workspace_Tools::with_exposed_attachments(
			function (): void {
				$this->login_as( 'administrator' );
				$parent_id     = self::factory()->post->create();
				$attachment_id = self::factory()->attachment->create_object( 'example.jpg', $parent_id );
				$result        = $this->execute( array( 'ids' => array( $attachment_id ) ) );

				$this->assertSame( array(), $result['posts'] );
				$this->assertSame( array( $attachment_id ), $result['unavailable'] );
			}
		);
	}
}
