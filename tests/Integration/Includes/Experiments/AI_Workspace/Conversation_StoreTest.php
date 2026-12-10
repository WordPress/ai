<?php
/**
 * Integration tests for AI Workspace chat storage.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace;

use WP_UnitTestCase;
use WordPress\AI\Experiments\AI_Workspace\Conversation_Store;

/**
 * Conversation_Store test case.
 *
 * @since 1.6.0
 *
 * @covers \WordPress\AI\Experiments\AI_Workspace\Conversation_Store
 */
class Conversation_StoreTest extends WP_UnitTestCase {

	/**
	 * Shared user IDs keyed by role.
	 *
	 * @since 1.6.0
	 *
	 * @var array<string, int>
	 */
	private static $user_ids = array();

	/**
	 * Creates the shared users.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_UnitTest_Factory $factory The unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$user_ids = array(
			'owner'  => $factory->user->create( array( 'role' => 'administrator' ) ),
			'peer'   => $factory->user->create( array( 'role' => 'administrator' ) ),
			// Unlike an editor, an author lacks unfiltered_html on single site too, so kses filters the title.
			'author' => $factory->user->create( array( 'role' => 'author' ) ),
		);
	}

	/**
	 * Set up test case.
	 *
	 * @since 1.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		Conversation_Store::register_post_type();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Unregisters the chat post type and archived status, as when the experiment is off.
	 *
	 * @since 1.6.0
	 */
	private function unregister_chat_types(): void {
		unregister_post_type( Conversation_Store::POST_TYPE );
		unset( $GLOBALS['wp_post_statuses'][ Conversation_Store::STATUS_ARCHIVED ] );
	}

	/**
	 * Saves a chat for a user and returns its conversation.
	 *
	 * @since 1.6.0
	 *
	 * @param int    $user_id The owner.
	 * @param string $prompt  The first message.
	 * @return array<string, mixed> The conversation.
	 */
	private function save_chat( int $user_id, string $prompt = 'Hello there' ): array {
		$store        = new Conversation_Store();
		$conversation = $store->create( $user_id, 'site' );

		$conversation['entries'] = array(
			array(
				'prompt' => $prompt,
				'text'   => 'Hi.',
			),
		);

		$this->assertTrue( $store->save( $conversation ) );

		return $conversation;
	}

	/**
	 * Returns the post a chat is stored as.
	 *
	 * @since 1.6.0
	 *
	 * @param string $conversation_id The conversation ID.
	 * @return \WP_Post|null The post.
	 */
	private function chat_post( string $conversation_id ): ?\WP_Post {
		$posts = get_posts( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- A test fixture lookup.
			array(
				'post_type'   => Conversation_Store::POST_TYPE,
				'post_status' => array( Conversation_Store::STATUS_ACTIVE, Conversation_Store::STATUS_ARCHIVED ),
				'name'        => $conversation_id,
			)
		);

		return $posts[0] ?? null;
	}

	/**
	 * A first save stores one private post owned by the user, named after the first message, and saving
	 * the same conversation again updates that chat and keeps its name.
	 *
	 * @since 1.6.0
	 */
	public function test_first_save_creates_one_chat_and_a_later_save_updates_it(): void {
		$owner        = self::$user_ids['owner'];
		$store        = new Conversation_Store();
		$long         = str_repeat( 'Plan a series about composting at home ', 4 );
		$conversation = $this->save_chat( $owner, $long );

		$post = $this->chat_post( $conversation['id'] );

		$this->assertInstanceOf( \WP_Post::class, $post );
		$this->assertSame( $owner, (int) $post->post_author );
		$this->assertSame( Conversation_Store::STATUS_ACTIVE, $post->post_status );
		$this->assertSame( '', $post->post_content );
		$this->assertLessThanOrEqual( Conversation_Store::AUTO_NAME_LENGTH, mb_strlen( $post->post_title ) );
		$this->assertStringStartsWith( 'Plan a series about composting', $post->post_title );

		$stored = $store->get( $conversation['id'], $owner );

		$this->assertIsArray( $stored );
		$this->assertSame( $post->post_title, $stored['name'] );
		$this->assertFalse( $stored['archived'] );

		$conversation['entries'][] = array( 'prompt' => 'Second question' );
		$store->save( $conversation );

		$posts = get_posts( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- A test fixture lookup.
			array(
				'post_type'   => Conversation_Store::POST_TYPE,
				'post_status' => 'any',
				'author'      => $owner,
			)
		);

		$this->assertCount( 1, $posts, 'A later save updates the same chat.' );
		$this->assertSame( $post->post_title, $posts[0]->post_title, 'A later save keeps the name.' );
		$this->assertCount( 2, $store->get( $conversation['id'], $owner )['entries'] );
	}

	/**
	 * Appending an entry keeps messages and state another writer saved after it was read, and appending to
	 * another user's chat writes nothing.
	 *
	 * @since 1.6.0
	 */
	public function test_append_entry_keeps_what_another_writer_saved_and_refuses_another_user(): void {
		$owner        = self::$user_ids['owner'];
		$store        = new Conversation_Store();
		$conversation = $this->save_chat( $owner );

		$this->assertFalse( $store->append_entry( $conversation['id'], self::$user_ids['peer'], array( 'status' => 'dismissed' ) ), 'Appending to another user\'s chat is refused.' );
		$this->assertCount( 1, $store->get( $conversation['id'], $owner )['entries'], 'A refused append writes nothing.' );

		// Another writer saves a turn after the dismissal read the chat.
		$newer                                       = $store->get( $conversation['id'], $owner );
		$newer['messages']                           = array( array( 'role' => 'user' ) );
		$newer['entries'][]                          = array( 'prompt' => 'A newer turn' );
		$newer[ Conversation_Store::FOLLOW_UP_OWED ] = true;
		$this->assertTrue( $store->save( $newer ) );

		$this->assertTrue( $store->append_entry( $conversation['id'], $owner, array( 'status' => 'dismissed' ) ) );

		$stored = $store->get( $conversation['id'], $owner );

		$this->assertSame( array( array( 'role' => 'user' ) ), $stored['messages'] );
		$this->assertTrue( $stored[ Conversation_Store::FOLLOW_UP_OWED ] );
		$this->assertSame( array( 'Hello there', 'A newer turn', null ), array_map( static fn( $entry ) => $entry['prompt'] ?? null, $stored['entries'] ) );
	}

	/**
	 * Another user's save cannot take over a chat by reusing its ID, and another administrator holds no
	 * capability over it, even when the check is handed the post object or the type's primitive caps.
	 *
	 * @since 1.6.0
	 */
	public function test_a_chat_belongs_to_its_owner_only(): void {
		$store        = new Conversation_Store();
		$owner        = self::$user_ids['owner'];
		$peer         = self::$user_ids['peer'];
		$conversation = $this->save_chat( $owner );
		$post         = $this->chat_post( $conversation['id'] );
		$post_id      = $post->ID;

		$stolen             = $conversation;
		$stolen['user_id']  = $peer;
		$stolen['messages'] = array( array( 'role' => 'user' ) );

		$this->assertFalse( $store->save( $stolen ), 'Another user\'s save must not write over the chat.' );
		$this->assertNull( $store->get( $conversation['id'], $peer ) );
		$this->assertSame( array(), $store->get( $conversation['id'], $owner )['messages'] );

		$this->assertTrue( user_can( $owner, 'read_post', $post_id ) );
		$this->assertTrue( user_can( $owner, 'edit_post', $post_id ) );
		$this->assertTrue( user_can( $owner, 'delete_post', $post_id ) );

		$this->assertFalse( user_can( $peer, 'read_post', $post_id ), 'Another administrator must not read the chat.' );
		$this->assertFalse( user_can( $peer, 'edit_post', $post_id ), 'Another administrator must not edit the chat.' );
		$this->assertFalse( user_can( $peer, 'delete_post', $post_id ), 'Another administrator must not delete the chat.' );

		// A user holding the type's primitive capability, as a super admin would.
		$peer_user = get_user_by( 'id', $peer );
		$peer_user->add_cap( 'edit_wpai_chat' );
		$peer_user->add_cap( 'read_wpai_chat' );

		$this->assertFalse( user_can( $peer_user, 'edit_post', $post ), 'A check given the post object is still owner-only.' );
		$this->assertFalse( user_can( $peer_user, 'read_post', $post ), 'A check given the post object is still owner-only.' );
		$this->assertTrue( user_can( $owner, 'edit_post', $post ) );
	}

	/**
	 * An archived chat survives the scheduled trash cleanup, and restoring it lists it again.
	 *
	 * @since 1.6.0
	 */
	public function test_archived_chat_survives_scheduled_delete_and_can_be_restored(): void {
		$owner        = self::$user_ids['owner'];
		$store        = new Conversation_Store();
		$conversation = $this->save_chat( $owner );

		$this->assertTrue( $store->set_archived( $conversation['id'], $owner, true ) );
		$this->assertSame( array(), $store->list_for_user( $owner, false, 1, 20 )['items'] );

		wp_scheduled_delete();

		$this->assertIsArray( $store->get( $conversation['id'], $owner ) );
		$this->assertSame( array( $conversation['id'] ), wp_list_pluck( $store->list_for_user( $owner, true, 1, 20 )['items'], 'id' ) );

		$this->assertTrue( $store->set_archived( $conversation['id'], $owner, false ) );
		$this->assertSame( array( $conversation['id'] ), wp_list_pluck( $store->list_for_user( $owner, false, 1, 20 )['items'], 'id' ) );
	}

	/**
	 * Removing a user's chats stops when a chat cannot be deleted, rather than looping; and deleting a user
	 * deletes their chats, archived ones included, before their content is reassigned.
	 *
	 * With the archived status unregistered, a query by status would miss the archived chat.
	 *
	 * @since 1.6.0
	 */
	public function test_deleting_a_user_deletes_their_chats_before_reassignment(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$stuck = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$this->save_chat( $stuck, 'Undeletable' );

		add_filter( 'pre_delete_post', '__return_false' );

		// A regression loops forever here rather than failing an assertion.
		Conversation_Store::delete_user_chats( $stuck );

		remove_filter( 'pre_delete_post', '__return_false' );

		$this->assertSame( 1, ( new Conversation_Store() )->list_for_user( $stuck, false, 1, 20 )['total'], 'Cleanup stops at a chat that cannot be deleted.' );

		Conversation_Store::delete_user_chats( $stuck );

		$leaving  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$heir     = self::$user_ids['peer'];
		$post     = self::factory()->post->create( array( 'post_author' => $leaving ) );
		$archived = $this->save_chat( $leaving, 'Put away' );

		$this->save_chat( $leaving, 'Still open' );

		$this->assertTrue( ( new Conversation_Store() )->set_archived( $archived['id'], $leaving, true ) );

		$this->unregister_chat_types();

		if ( is_multisite() ) {
			remove_user_from_blog( $leaving, get_current_blog_id(), $heir );
		} else {
			wp_delete_user( $leaving, $heir );
		}

		global $wpdb;
		$left = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Counting fixtures in any status.
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", Conversation_Store::POST_TYPE )
		);

		$this->assertSame( $heir, (int) get_post( $post )->post_author, 'Ordinary content should still be reassigned.' );
		$this->assertSame( 0, $left, 'Both chats, the archived one included, must be deleted rather than reassigned.' );
	}

	/**
	 * A chat deleted while a turn is using it is not written back by the turn, and a transcript JSON cannot
	 * hold leaves the stored chat as it was.
	 *
	 * @since 1.6.0
	 */
	public function test_a_failed_save_leaves_the_stored_chat(): void {
		$owner = self::$user_ids['owner'];
		$store = new Conversation_Store();
		$kept  = $this->save_chat( $owner, 'Keep me' );

		$broken                         = $store->get( $kept['id'], $owner );
		$broken['messages']             = array( array( 'value' => INF ) );
		$broken['entries'][0]['prompt'] = 'Changed';

		$this->assertFalse( $store->save( $broken ), 'An unencodable transcript is not saved.' );
		$this->assertSame( 'Keep me', $store->get( $kept['id'], $owner )['entries'][0]['prompt'], 'The stored transcript is kept.' );

		$saved = $this->save_chat( $owner );

		// The copy a turn holds, read back before the deletion lands.
		$in_use = $store->get( $saved['id'], $owner );
		$this->assertIsArray( $in_use );

		$store->delete( $saved['id'], $owner );

		$in_use['entries'][] = array(
			'prompt' => 'Another question',
			'text'   => 'Another answer.',
		);

		$this->assertFalse( $store->save( $in_use ), 'Saving a chat that was deleted must fail.' );
		$this->assertNull( $store->get( $saved['id'], $owner ), 'The deleted chat must not come back.' );
	}

	/**
	 * A WXR export of everything contains no chat.
	 *
	 * @since 1.6.0
	 */
	public function test_export_contains_no_chats(): void {
		require_once ABSPATH . 'wp-admin/includes/export.php';

		$conversation = $this->save_chat( self::$user_ids['owner'], 'A private question' );

		// Swallow only the headers-already-sent warning from the export's download headers.
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Swallowing the headers-already-sent warning only.
			static function ( int $errno, string $errstr ): bool {
				return E_WARNING === $errno && false !== strpos( $errstr, 'headers already sent' );
			}
		);

		ob_start();

		try {
			export_wp( array( 'content' => 'all' ) );
		} finally {
			$xml = (string) ob_get_clean();
			restore_error_handler();
		}

		$this->assertStringContainsString( '<rss', $xml );
		$this->assertStringNotContainsString( Conversation_Store::POST_TYPE, $xml );
		$this->assertStringNotContainsString( $conversation['id'], $xml );
	}

	/**
	 * Quotes, backslashes, newlines and markup in a transcript survive the meta slashing round trip, and a
	 * name with markup and an ampersand is stored as plain text, unescaped, for a user without unfiltered_html.
	 *
	 * @since 1.6.0
	 */
	public function test_transcript_and_name_round_trip_unchanged(): void {
		$owner = self::$user_ids['owner'];
		$text  = "She said \"don't\" — then <script>alert('x')</script>\nand a \\backslash & <b>bold</b>.";
		$store = new Conversation_Store();

		$conversation             = $store->create( $owner, 'site' );
		$conversation['messages'] = array(
			array(
				'role'  => 'user',
				'parts' => array(
					array(
						'type' => 'text',
						'text' => $text,
					),
				),
			),
		);
		$conversation['entries']  = array(
			array(
				'prompt' => $text,
				'text'   => $text,
			),
		);

		$this->assertTrue( $store->save( $conversation ) );

		$stored = $store->get( $conversation['id'], $owner );

		$this->assertSame( $conversation['messages'], $stored['messages'], 'Messages survive the meta slashing round trip.' );
		$this->assertSame( $conversation['entries'], $stored['entries'], 'Entries survive the meta slashing round trip.' );

		$author = self::$user_ids['author'];
		wp_set_current_user( $author );
		kses_init();

		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$this->assertNotFalse( has_filter( 'title_save_pre', 'wp_filter_kses' ), 'Kses must filter the title for this test to mean anything.' );

		$chat = $this->save_chat( $author );

		$this->assertTrue( $store->rename( $chat['id'], $author, 'Tom & Jerry\'s "plan"' ) );
		$this->assertTrue( $store->save( $store->get( $chat['id'], $author ) ) );

		$this->assertSame( 'Tom & Jerry\'s "plan"', $store->get( $chat['id'], $author )['name'], 'The name is stored as plain text, unescaped.' );
	}
}
