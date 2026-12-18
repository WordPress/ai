<?php
/**
 * Integration tests for the AI Workspace proposal confirmation routes.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace;

use ReflectionProperty;
use WP_REST_Request;
use WP_UnitTestCase;
use WP_User;
use WordPress\AI\Experiments\AI_Workspace\Agent_Audit;
use WordPress\AI\Experiments\AI_Workspace\Conversation_Store;
use WordPress\AI\Experiments\AI_Workspace\Draft_Writer;
use WordPress\AI\Experiments\AI_Workspace\Post_Field_Writer;
use WordPress\AI\Experiments\AI_Workspace\Proposal_Store;
use WordPress\AI\Experiments\AI_Workspace\REST\Proposal_Controller;
use WordPress\AI\Experiments\AI_Workspace\Tool_Selector;
use WordPress\AI\Experiments\AI_Workspace\Turn_Context;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\AI_Request_Log_Schema;
use WordPress\AI\Logging\Logging_Integration;
use WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures\Test_Update_Kind;

/**
 * Proposal_Controller test case.
 *
 * @since 1.6.0
 *
 * @covers \WordPress\AI\Experiments\AI_Workspace\REST\Proposal_Controller
 * @covers \WordPress\AI\Experiments\AI_Workspace\Draft_Writer
 * @covers \WordPress\AI\Experiments\AI_Workspace\Proposal_Writer
 * @covers \WordPress\AI\Experiments\AI_Workspace\Proposal_Store
 * @covers \WordPress\AI\Experiments\AI_Workspace\Agent_Audit
 */
class Proposal_ControllerTest extends WP_UnitTestCase {

	/**
	 * The conversation every proposal in these tests belongs to.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const CONVERSATION = 'conversation-under-test';

	/**
	 * Shared user IDs keyed by label.
	 *
	 * @since 1.6.0
	 *
	 * @var array<string, int>
	 */
	private static $user_ids = array();

	/**
	 * Manager the logging integration held before the test replaced it.
	 *
	 * @since 1.6.0
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager|null
	 */
	private $original_shared_manager = null;

	/**
	 * Creates the shared users.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_UnitTest_Factory $factory The unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$user_ids = array(
			'owner'   => $factory->user->create( array( 'role' => 'administrator' ) ),
			'peer'    => $factory->user->create( array( 'role' => 'administrator' ) ),
			'author'  => $factory->user->create( array( 'role' => 'author' ) ),
			'limited' => $factory->user->create( array( 'role' => 'author' ) ),
		);

		/*
		 * An approver who reaches the workspace but does not hold
		 * `unfiltered_html`, so the same body can be exercised against both sides
		 * of the capability core keys its own kses pass on.
		 */
		$limited = new WP_User( self::$user_ids['limited'] );
		$limited->add_cap( 'manage_options' );
	}

	/**
	 * Set up test case.
	 *
	 * @since 1.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		get_post_type_object( 'post' )->show_in_abilities = true;
		get_post_type_object( 'page' )->show_in_abilities = true;

		$this->original_shared_manager = Logging_Integration::get_log_manager();
		$this->set_shared_manager( null );

		$this->fresh_rest_server();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		remove_all_filters( 'wp_insert_post_empty_content' );
		remove_all_filters( 'wpai_workspace_proposal_kinds' );
		remove_all_filters( 'wpai_workspace_write_proposals_enabled' );

		$this->set_shared_manager( $this->original_shared_manager );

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

		delete_option( 'wpai_request_logs_schema_version' );
		wp_clear_scheduled_hook( 'wpai_request_logs_cleanup' );

		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Replaces the REST server so routes from an earlier test cannot answer.
	 *
	 * @since 1.6.0
	 */
	private function fresh_rest_server(): void {
		global $wp_rest_server;

		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Rebuilding the REST server between dispatches.

		rest_get_server();

		( new Proposal_Controller() )->register_routes();
	}

	/**
	 * Replaces the manager the logging integration shares.
	 *
	 * @since 1.6.0
	 *
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager|null $manager Manager, or null for a disabled experiment.
	 */
	private function set_shared_manager( ?AI_Request_Log_Manager $manager ): void {
		$property = new ReflectionProperty( Logging_Integration::class, 'log_manager' );
		$property->setAccessible( true );
		$property->setValue( null, $manager );
	}

	/**
	 * Boots the request log table and shares a fresh manager with the integration.
	 *
	 * @since 1.6.0
	 */
	private function boot_logging(): void {
		delete_option( 'wpai_request_logs_schema_version' );

		$manager = new AI_Request_Log_Manager();
		$manager->init();

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( "DELETE FROM {$table} WHERE 1=1" ); // phpcs:ignore

		$this->set_shared_manager( $manager );
	}

	/**
	 * Returns the write log rows written so far.
	 *
	 * @since 1.6.0
	 *
	 * @return list<array<string, mixed>> The rows, oldest first.
	 */
	private function write_log_rows(): array {
		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;

		$rows = $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare( "SELECT * FROM {$table} WHERE operation = %s ORDER BY id ASC", Draft_Writer::LOG_OPERATION ), // phpcs:ignore
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Logs in as one of the shared users.
	 *
	 * @since 1.6.0
	 *
	 * @param string $label The user label.
	 * @return int The user ID.
	 */
	private function login_as( string $label ): int {
		$user_id = self::$user_ids[ $label ];
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Stores a proposal owned by the current user.
	 *
	 * @since 1.6.0
	 *
	 * @param int                       $count           How many items the proposal carries.
	 * @param string                    $conversation_id The owning conversation.
	 * @param list<string>|null         $titles          Optional explicit titles.
	 * @param string                    $status          The status every item asks for.
	 * @return array<string, mixed> The stored proposal.
	 */
	private function store_proposal( int $count, string $conversation_id = self::CONVERSATION, ?array $titles = null, string $status = 'draft' ): array {
		$items = array();

		for ( $index = 0; $index < $count; $index++ ) {
			$items[] = array(
				'post_type' => 'post',
				'status'    => $status,
				'title'     => null === $titles ? 'Proposed draft ' . ( $index + 1 ) : $titles[ $index ],
				'content'   => 'Body ' . ( $index + 1 ),
			);
		}

		$proposal = ( new Proposal_Store() )->create( get_current_user_id(), $conversation_id, $items );

		$this->assertIsArray( $proposal, 'The fixture proposal should store cleanly.' );

		return $proposal;
	}

	/**
	 * Returns every item key of a proposal.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $proposal The proposal.
	 * @return list<string> The item keys.
	 */
	private function keys( array $proposal ): array {
		return array_map(
			static function ( array $item ): string {
				return (string) $item['key'];
			},
			$proposal['items']
		);
	}

	/**
	 * Dispatches an execute request for a proposal.
	 *
	 * @since 1.6.0
	 *
	 * @param string       $proposal_id     The proposal ID.
	 * @param list<string> $selected        The approved item keys.
	 * @param string       $conversation_id The conversation the request claims.
	 * @param array|null   $edits           Optional. Edited fields keyed by item key.
	 * @return \WP_REST_Response The response.
	 */
	private function execute( string $proposal_id, array $selected, string $conversation_id = self::CONVERSATION, ?array $edits = null ) {
		$this->ensure_conversation();

		$body = array(
			'conversation_id' => $conversation_id,
			'selected'        => $selected,
		);

		if ( null !== $edits ) {
			$body['edits'] = $edits;
		}

		$request = new WP_REST_Request( 'POST', '/ai/v1/workspace/proposals/' . $proposal_id . '/execute' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Stores the current user's chat the proposals belong to, unless it is there.
	 *
	 * @since 1.6.0
	 */
	private function ensure_conversation(): void {
		$user_id       = get_current_user_id();
		$conversations = new Conversation_Store();

		if ( $user_id <= 0 || null !== $conversations->get( self::CONVERSATION, $user_id ) ) {
			return;
		}

		$conversation       = $conversations->create( $user_id, 'site' );
		$conversation['id'] = self::CONVERSATION;
		$conversations->save( $conversation );
	}

	/**
	 * Counts the posts carrying a proposal idempotency token.
	 *
	 * @since 1.6.0
	 *
	 * @return int The number of posts written by the proposal flow.
	 */
	private function written_post_count(): int {
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- Counts rows in a test; caching is irrelevant.
		$posts = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'posts_per_page' => 100,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_key'       => Draft_Writer::IDEMPOTENCY_META,
				'meta_compare'   => 'EXISTS',
			)
		);

		return count( $posts );
	}

	/**
	 * Counts posts carrying a proposal idempotency token, trash included.
	 *
	 * @since 1.6.0
	 *
	 * @return int The number of posts written by the proposal flow.
	 */
	private function token_post_count(): int {
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- Counts rows in a test; caching is irrelevant.
		$posts = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => array_keys( get_post_stati() ),
				'posts_per_page' => 100,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_key'       => Draft_Writer::IDEMPOTENCY_META,
				'meta_compare'   => 'EXISTS',
			)
		);

		return count( $posts );
	}

	/**
	 * Backslashes in a draft, such as escaped block attribute JSON, are written exactly as approved.
	 *
	 * @since 1.6.0
	 */
	public function test_a_draft_with_backslashes_survives_the_write(): void {
		$this->login_as( 'owner' );

		$title    = 'C:\\Users\\wapuu';
		$content  = '<!-- wp:paragraph {"className":"a\\u002d\\u002db"} --><p>Match \\d+</p><!-- /wp:paragraph -->';
		$proposal = ( new Proposal_Store() )->create(
			get_current_user_id(),
			self::CONVERSATION,
			array(
				array(
					'post_type' => 'post',
					'status'    => 'draft',
					'title'     => $title,
					'content'   => $content,
				),
			)
		);

		$this->assertIsArray( $proposal );
		$this->assertSame( 1, $this->execute( $proposal['id'], $this->keys( $proposal ) )->get_data()['created'] );

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- Reads one row in a test; caching is irrelevant.
		$posts = get_posts(
			array(
				'post_type'   => 'post',
				'post_status' => 'any',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_key'    => Draft_Writer::IDEMPOTENCY_META,
			)
		);

		$this->assertCount( 1, $posts );
		$this->assertSame( $title, $posts[0]->post_title );
		$this->assertSame( $content, $posts[0]->post_content );
	}

	/**
	 * A draft title with markup is refused, even for an administrator.
	 *
	 * @since 1.6.0
	 */
	public function test_a_draft_title_with_markup_is_refused(): void {
		$this->login_as( 'owner' );

		$result = ( new Proposal_Store() )->create(
			get_current_user_id(),
			self::CONVERSATION,
			array(
				array(
					'post_type' => 'post',
					'status'    => 'draft',
					'title'     => 'Hi<img src="x" onerror="alert(1)">',
					'content'   => 'Body',
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'workspace_proposal_title_markup', $result->get_error_code() );
	}

	/**
	 * A partially failed batch creates only the items that succeeded, and reports each outcome to the model.
	 *
	 * @since 1.6.0
	 */
	public function test_partial_failure_creates_only_the_successful_items(): void {
		$user_id = $this->login_as( 'owner' );

		add_filter(
			'wp_insert_post_empty_content',
			static function ( $maybe_empty, $postarr ) {
				if ( is_array( $postarr ) && isset( $postarr['post_title'] ) && false !== strpos( (string) $postarr['post_title'], 'FAIL' ) ) {
					return true;
				}

				return $maybe_empty;
			},
			10,
			2
		);

		$proposal = $this->store_proposal(
			5,
			self::CONVERSATION,
			array( 'Good one', 'FAIL two', 'Good three', 'FAIL four', 'Good five' )
		);

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );
		$data     = $response->get_data();

		$this->assertSame( 3, $data['created'], 'Only the three writable items may be created.' );
		$this->assertSame( 2, $data['failed'] );
		$this->assertSame( 3, $this->written_post_count() );

		$outcomes = array();

		foreach ( $data['items'] as $item ) {
			$outcomes[ $item['title'] ] = $item['outcome'];
		}

		$this->assertSame( 'created', $outcomes['Good one'] );
		$this->assertSame( 'failed', $outcomes['FAIL two'] );
		$this->assertSame( 'created', $outcomes['Good three'] );
		$this->assertSame( 'failed', $outcomes['FAIL four'] );
		$this->assertSame( 'created', $outcomes['Good five'] );

		$stored = ( new Conversation_Store() )->get( self::CONVERSATION, $user_id );

		$this->assertIsArray( $stored );

		$encoded = (string) wp_json_encode( $stored['messages'] );

		$this->assertStringContainsString( 'wp_write_result', $encoded, 'The model must be told what the write actually did.' );
		$this->assertStringContainsString( 'FAIL two', $encoded );
	}

	/**
	 * Puts an executed proposal back to pending, as a replay of its write would find it.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 */
	private function replay_as_pending( string $proposal_id ): void {
		$store  = new Proposal_Store();
		$stored = $store->get( $proposal_id, get_current_user_id() );

		$this->assertIsArray( $stored );

		$stored['status']  = 'pending';
		$stored['results'] = array();
		$store->save( $stored );
	}

	/**
	 * Re-executing the same proposal creates no duplicates.
	 *
	 * @since 1.6.0
	 */
	public function test_re_executing_the_same_proposal_creates_no_duplicates(): void {
		$this->login_as( 'owner' );

		$proposal = $this->store_proposal( 3 );
		$keys     = $this->keys( $proposal );

		$first = $this->execute( $proposal['id'], $keys );
		$this->assertSame( 3, $first->get_data()['created'] );

		$this->replay_as_pending( $proposal['id'] );

		$second = $this->execute( $proposal['id'], $keys );
		$data   = $second->get_data();

		$this->assertSame( 0, $data['created'], 'A repeat execution must create nothing.' );
		$this->assertSame( 3, $data['duplicate'] );
		$this->assertSame( 3, $this->written_post_count(), 'Exactly three posts may exist after two executions.' );
	}

	/**
	 * Trashing a created draft does not let a replay write it again.
	 *
	 * @since 1.6.0
	 */
	public function test_re_executing_after_trashing_the_created_post_creates_no_duplicates(): void {
		$this->login_as( 'owner' );

		$proposal = $this->store_proposal( 1 );
		$keys     = $this->keys( $proposal );

		$first = $this->execute( $proposal['id'], $keys );

		$this->assertSame( 1, $first->get_data()['created'] );

		$created_id = (int) $first->get_data()['items'][0]['post_id'];

		$this->assertNotSame( 0, $created_id );
		$this->assertNotFalse( wp_trash_post( $created_id ) );
		$this->assertSame( 'trash', get_post_status( $created_id ) );

		$this->replay_as_pending( $proposal['id'] );

		$second = $this->execute( $proposal['id'], $keys );
		$data   = $second->get_data();

		$this->assertSame( 0, $data['created'], 'A trashed post still counts as already written.' );
		$this->assertSame( 1, $data['duplicate'] );
		$this->assertSame(
			1,
			$this->token_post_count(),
			'The trashed post must remain the only post carrying the token.'
		);
	}

	/**
	 * Stores the conversation the fixture proposals belong to.
	 *
	 * @since 1.6.0
	 *
	 * @param int $user_id The owner.
	 * @return \WordPress\AI\Experiments\AI_Workspace\Conversation_Store The store holding it.
	 */
	private function store_conversation( int $user_id ): Conversation_Store {
		$conversations      = new Conversation_Store();
		$conversation       = $conversations->create( $user_id, 'site' );
		$conversation['id'] = self::CONVERSATION;
		$conversations->save( $conversation );

		return $conversations;
	}

	/**
	 * Executing a proposal owes the conversation one follow-up.
	 *
	 * @since 1.6.0
	 */
	public function test_executing_owes_the_conversation_a_follow_up(): void {
		$user_id       = $this->login_as( 'owner' );
		$conversations = $this->store_conversation( $user_id );

		$proposal = $this->store_proposal( 1 );
		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['follow_up'], 'The client is told it may ask for the follow-up.' );

		$stored = $conversations->get( self::CONVERSATION, $user_id );
		$this->assertIsArray( $stored );
		$this->assertTrue( $stored[ Conversation_Store::FOLLOW_UP_OWED ] );
	}

	/**
	 * With the chat deleted, the approval is refused and nothing is written (R7).
	 *
	 * @since 1.6.0
	 */
	public function test_approving_after_the_chat_was_deleted_is_refused(): void {
		$user_id = $this->login_as( 'owner' );

		$proposal = $this->store_proposal( 1 );

		$this->ensure_conversation();
		( new Conversation_Store() )->delete( self::CONVERSATION, $user_id );

		$events = $this->capture_agent_events();

		$request = new WP_REST_Request( 'POST', '/ai/v1/workspace/proposals/' . $proposal['id'] . '/execute' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'conversation_id' => self::CONVERSATION,
					'selected'        => $this->keys( $proposal ),
				)
			)
		);

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 410, $response->get_status() );
		$this->assertSame( 'workspace_proposal_chat_deleted', $response->get_data()['code'] );
		$this->assertSame( 0, $this->written_post_count() );
		$this->assertNull( ( new Proposal_Store() )->get( $proposal['id'], $user_id ), 'A proposal of a deleted chat is dropped.' );

		$this->assertSame( array( 'proposal_refused' ), array_column( $events->getArrayCopy(), 'operation' ), 'The refusal is recorded once.' );
		$this->assertSame( 'denied', $events[0]['status'] );
		$this->assertSame( 'workspace_proposal_chat_deleted', $events[0]['context']['error_code'] );
		$this->assertSame( 'workspace_proposal_chat_deleted', $events[0]['context']['denial_reason'] );
	}

	/**
	 * Discarding writes nothing, deletes the proposal, releases its lock, and is reported to the model.
	 *
	 * @since 1.6.0
	 */
	public function test_discarding_is_reported_to_the_model(): void {
		$user_id       = $this->login_as( 'owner' );
		$conversations = $this->store_conversation( $user_id );

		$proposal = $this->store_proposal( 2, self::CONVERSATION, array( 'First idea', 'Second idea' ) );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/ai/v1/workspace/proposals/' . $proposal['id'] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['follow_up'] );
		$this->assertSame( self::CONVERSATION, $response->get_data()['conversation_id'] );

		$stored = $conversations->get( self::CONVERSATION, $user_id );
		$this->assertIsArray( $stored );
		$this->assertTrue( $stored[ Conversation_Store::FOLLOW_UP_OWED ] );

		$encoded = (string) wp_json_encode( end( $stored['messages'] ) );

		$this->assertStringContainsString( 'wp_proposal_discarded', $encoded, 'The model must be told the proposal was discarded.' );
		$this->assertStringContainsString( 'First idea', $encoded );
		$this->assertSame( 0, $this->written_post_count() );
		$this->assertNull( ( new Proposal_Store() )->find( $proposal['id'], $user_id, true ), 'A discarded proposal is deleted.' );
		$this->assertFalse( get_option( $this->lock_name( $proposal['id'] ) ), 'The discard releases the lock it took.' );

		$after = $this->execute( $proposal['id'], $this->keys( $proposal ) );

		$this->assertSame( 404, $after->get_status(), 'A declined proposal must no longer be executable.' );
		$this->assertSame( 0, $this->written_post_count() );
	}

	/**
	 * With the conversation gone, a discard still succeeds and offers no follow-up.
	 *
	 * @since 1.6.0
	 */
	public function test_discarding_without_the_conversation_offers_no_follow_up(): void {
		$this->login_as( 'owner' );

		$proposal = $this->store_proposal( 1 );
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/ai/v1/workspace/proposals/' . $proposal['id'] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['follow_up'] );
	}

	/**
	 * Only the selected items of a proposal are written.
	 *
	 * @since 1.6.0
	 */
	public function test_deselected_items_are_not_written(): void {
		$this->login_as( 'owner' );

		$proposal = $this->store_proposal( 4 );
		$keys     = $this->keys( $proposal );

		$response = $this->execute( $proposal['id'], array( $keys[0], $keys[2] ) );
		$data     = $response->get_data();

		$this->assertSame( 2, $data['created'] );
		$this->assertSame( 2, $data['deselected'] );
		$this->assertSame( 2, $this->written_post_count() );
	}

	/**
	 * A second user with equal capability cannot execute another user's proposal.
	 *
	 * @since 1.6.0
	 */
	public function test_a_peer_cannot_execute_another_users_proposal(): void {
		$this->login_as( 'owner' );
		$proposal = $this->store_proposal( 2 );

		$this->login_as( 'peer' );

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );

		$this->assertSame( 404, $response->get_status(), 'A proposal belongs to the user who made it.' );
		$this->assertSame( 0, $this->written_post_count() );

		$read = rest_get_server()->dispatch(
			new WP_REST_Request( 'GET', '/ai/v1/workspace/proposals/' . $proposal['id'] )
		);

		$this->assertSame( 404, $read->get_status(), 'A peer must not be able to read the proposal either.' );
	}

	/**
	 * A proposal executed against a different conversation is refused.
	 *
	 * @since 1.6.0
	 */
	public function test_conversation_mismatch_is_refused(): void {
		$this->login_as( 'owner' );

		$proposal = $this->store_proposal( 2 );

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ), 'a-different-conversation' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 0, $this->written_post_count() );
	}

	/**
	 * A capability revoked between proposal and execution is refused at write time.
	 *
	 * @since 1.6.0
	 */
	public function test_capability_revoked_after_proposal_is_refused_at_write_time(): void {
		$user_id = $this->login_as( 'owner' );

		$proposal = $this->store_proposal( 2 );

		$user = wp_get_current_user();
		$this->assertSame( $user_id, (int) $user->ID );
		$user->add_cap( 'edit_posts', false );
		$user->add_cap( 'publish_posts', false );

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );
		$data     = $response->get_data();

		$user->remove_cap( 'edit_posts' );
		$user->remove_cap( 'publish_posts' );

		$this->assertSame( 0, $data['created'], 'A user who lost the capability must write nothing.' );
		$this->assertSame( 2, $data['denied'] );
		$this->assertSame( 0, $this->written_post_count() );
	}

	/**
	 * A request naming an item the proposal does not hold is refused.
	 *
	 * @since 1.6.0
	 */
	public function test_unknown_item_key_is_refused(): void {
		$this->login_as( 'owner' );

		$proposal = $this->store_proposal( 2 );

		$response = $this->execute( $proposal['id'], array( 'not-an-item-key' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 0, $this->written_post_count() );
	}

	/**
	 * Every write attempt produces one log row in the shared shape.
	 *
	 * @since 1.6.0
	 */
	public function test_every_write_attempt_produces_a_log_row(): void {
		$this->login_as( 'owner' );
		$this->boot_logging();

		add_filter(
			'wp_insert_post_empty_content',
			static function ( $maybe_empty, $postarr ) {
				if ( is_array( $postarr ) && isset( $postarr['post_title'] ) && false !== strpos( (string) $postarr['post_title'], 'FAIL' ) ) {
					return true;
				}

				return $maybe_empty;
			},
			10,
			2
		);

		$proposal = $this->store_proposal( 3, self::CONVERSATION, array( 'Good one', 'FAIL two', 'Good three' ) );
		$keys     = $this->keys( $proposal );

		// The third item is deselected, so it is never attempted and never logged.
		$this->execute( $proposal['id'], array( $keys[0], $keys[1] ) );

		$rows = $this->write_log_rows();

		$this->assertCount( 2, $rows, 'One row per write attempt, and none for an item that was never attempted.' );

		$statuses = array_column( $rows, 'status' );
		sort( $statuses );

		$this->assertSame( array( 'error', 'success' ), $statuses );

		$context = json_decode( (string) $rows[0]['context'], true );

		$this->assertSame( 'ai-workspace', $context['surface'] );
		$this->assertSame( self::CONVERSATION, $context['conversation_id'] );
		$this->assertSame( $proposal['id'], $context['proposal']['id'] );
		$this->assertSame( Agent_Audit::LOG_TYPE, $rows[0]['type'] );
	}

	/**
	 * A user without the workspace capability is refused before anything is read.
	 *
	 * @since 1.6.0
	 */
	public function test_user_without_the_workspace_capability_is_refused(): void {
		$this->login_as( 'owner' );
		$proposal = $this->store_proposal( 1 );

		$this->login_as( 'author' );

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 0, $this->written_post_count() );
	}

	/**
	 * The publish capability alone, revoked after the proposal, is refused at write time.
	 *
	 * @since 1.6.0
	 */
	public function test_publish_capability_revoked_after_proposal_is_refused_at_write_time(): void {
		$user_id = $this->login_as( 'owner' );

		$proposal = $this->store_proposal( 1, self::CONVERSATION, null, 'publish' );

		$user = wp_get_current_user();
		$this->assertSame( $user_id, (int) $user->ID );

		// Only publish is revoked: the item can still be created, just not published.
		$user->add_cap( 'publish_posts', false );

		$this->assertTrue( current_user_can( 'edit_posts' ), 'The create capability must survive, or the wrong branch is under test.' );

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );
		$data     = $response->get_data();

		$user->remove_cap( 'publish_posts' );

		$this->assertSame( 0, $data['created'], 'A user who lost publish access must write nothing.' );
		$this->assertSame( 1, $data['denied'] );
		$this->assertSame( 'denied', $data['items'][0]['outcome'] );
		$this->assertSame(
			'cannot_publish_posts',
			$data['items'][0]['error_code'],
			'The refusal must come from the publish recheck, not the create check.'
		);
		$this->assertSame( 0, $this->written_post_count() );
	}

	/**
	 * Model-authored markup is stripped for an approver who holds unfiltered_html.
	 *
	 * @since 1.6.0
	 */
	public function test_model_markup_is_sanitized_for_an_approver_with_unfiltered_html(): void {
		/*
		 * Multisite withholds `unfiltered_html` from administrators and grants it
		 * only to super admins. The grant is scoped to this test rather than the
		 * class: a super admin holds every capability regardless of role, which
		 * would quietly defeat the revoked-capability tests above.
		 */
		$is_multisite = is_multisite();

		if ( $is_multisite ) {
			grant_super_admin( self::$user_ids['owner'] );
		}

		try {
			$this->login_as( 'owner' );

			$this->assertTrue(
				current_user_can( 'unfiltered_html' ),
				'This test is only meaningful while the approver holds the capability core keys its kses pass on.'
			);

			$this->assert_dangerous_markup_is_sanitized();
		} finally {
			if ( $is_multisite ) {
				revoke_super_admin( self::$user_ids['owner'] );
			}
		}
	}

	/**
	 * Model-authored markup is stripped for an approver without unfiltered_html.
	 *
	 * @since 1.6.0
	 */
	public function test_model_markup_is_sanitized_for_an_approver_without_unfiltered_html(): void {
		$this->login_as( 'limited' );

		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$this->assertTrue( current_user_can( 'manage_options' ), 'The approver still has to reach the workspace.' );

		$this->assert_dangerous_markup_is_sanitized();
	}

	/**
	 * Proposes hostile markup as the current user and asserts what is shown and written.
	 *
	 * @since 1.6.0
	 */
	private function assert_dangerous_markup_is_sanitized(): void {
		$content = '<!-- wp:paragraph --><p>Hello <strong>there</strong></p><!-- /wp:paragraph --><script>alert(1)</script><p onclick="steal()">z</p>';
		$excerpt = 'Summary<script>alert(2)</script><em onmouseover="steal()">tail</em>';

		$proposal = ( new Proposal_Store() )->create(
			get_current_user_id(),
			self::CONVERSATION,
			array(
				array(
					'post_type' => 'post',
					'status'    => 'draft',
					'title'     => 'A proposal carrying markup',
					'content'   => $content,
					'excerpt'   => $excerpt,
				),
			)
		);

		$this->assertIsArray( $proposal );

		$shown = rest_get_server()->dispatch(
			new WP_REST_Request( 'GET', '/ai/v1/workspace/proposals/' . $proposal['id'] )
		);

		$this->assertSame( 200, $shown->get_status() );

		$shown_item = $shown->get_data()['items'][0];

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );
		$data     = $response->get_data();

		$this->assertSame( 1, $data['created'], 'The item is legitimate; only its markup is not.' );

		$post = get_post( (int) $data['items'][0]['post_id'] );

		$this->assertInstanceOf( 'WP_Post', $post );

		$bodies = array(
			'shown'   => $shown_item['content'],
			'written' => $post->post_content,
		);

		foreach ( $bodies as $label => $body ) {
			$this->assertStringNotContainsString( '<script', $body, "The {$label} body must carry no script element." );
			$this->assertStringNotContainsString( 'onclick', $body, "The {$label} body must carry no event handler." );
			$this->assertStringContainsString( '<!-- wp:paragraph -->', $body, "The {$label} body must keep its block delimiters." );
			$this->assertStringContainsString( '<!-- /wp:paragraph -->', $body, "The {$label} body must keep its block delimiters." );
			$this->assertStringContainsString( '<p>Hello <strong>there</strong></p>', $body, "The {$label} body must keep its legitimate markup." );
		}

		$excerpts = array(
			'shown'   => $shown_item['excerpt'],
			'written' => $post->post_excerpt,
		);

		foreach ( $excerpts as $label => $value ) {
			$this->assertStringNotContainsString( '<script', $value, "The {$label} excerpt must carry no script element." );
			$this->assertStringNotContainsString( 'onmouseover', $value, "The {$label} excerpt must carry no event handler." );
			$this->assertStringContainsString( '<em>tail</em>', $value, "The {$label} excerpt must keep its legitimate markup." );
		}

		$this->assertSame(
			$shown_item['content'],
			$post->post_content,
			'What the confirmation screen showed must be exactly what was written.'
		);
		$this->assertSame( $shown_item['excerpt'], $post->post_excerpt );
	}

	/**
	 * Builds the option name of a proposal's approval lock.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 * @return string The option name.
	 */
	private function lock_name( string $proposal_id ): string {
		return Proposal_Store::LOCK_PREFIX . md5( get_current_user_id() . '|' . $proposal_id );
	}

	/**
	 * Registers the test update kind and stores a two-item proposal of it.
	 *
	 * @since 1.6.0
	 *
	 * @param \WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures\Test_Update_Kind $kind The kind.
	 * @return array<string, mixed> The stored proposal.
	 */
	private function store_update_proposal( Test_Update_Kind $kind ): array {
		$kind->add_to_stores();

		$proposal = ( new Proposal_Store() )->create(
			get_current_user_id(),
			self::CONVERSATION,
			array( array( 'value' => 'First' ), array( 'value' => 'Second' ) ),
			Test_Update_Kind::KIND
		);

		$this->assertIsArray( $proposal );

		return $proposal;
	}

	/**
	 * A second approval of an executed proposal writes nothing and returns the first result (R6).
	 *
	 * @since 1.6.0
	 */
	public function test_approving_an_executed_proposal_again_returns_the_stored_results(): void {
		$user_id  = $this->login_as( 'owner' );
		$proposal = $this->store_proposal( 3 );
		$keys     = $this->keys( $proposal );

		$first = $this->execute( $proposal['id'], array( $keys[0], $keys[1] ) )->get_data();

		$this->assertSame( 2, $first['created'] );
		$this->assertTrue( $first['follow_up'] );

		$messages = ( new Conversation_Store() )->get( self::CONVERSATION, $user_id )['messages'];

		$second = $this->execute( $proposal['id'], $keys );

		$this->assertSame( 200, $second->get_status() );

		$data = $second->get_data();

		$this->assertSame( 2, $data['created'] );
		$this->assertSame( 1, $data['deselected'] );
		$this->assertSame( 0, $data['duplicate'], 'Nothing is attempted again, so nothing is a duplicate.' );
		$this->assertSame( $first['items'], $data['items'] );
		$this->assertFalse( $data['follow_up'], 'The outcome was already reported once.' );
		$this->assertSame( 2, $this->written_post_count() );
		$this->assertSame( $messages, ( new Conversation_Store() )->get( self::CONVERSATION, $user_id )['messages'], 'The model is not told twice.' );
	}

	/**
	 * While another request holds the lock, an approval writes nothing (R6).
	 *
	 * @since 1.6.0
	 */
	public function test_approval_while_another_request_holds_the_lock_writes_nothing(): void {
		$this->login_as( 'owner' );
		$proposal = $this->store_proposal( 2 );

		add_option( $this->lock_name( $proposal['id'] ), 'running:' . time(), '', false );

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $data['created'] );
		$this->assertSame( array(), $data['items'], 'Nothing has been written yet, so there is nothing to report.' );
		$this->assertFalse( $data['follow_up'] );
		$this->assertSame( 0, $this->written_post_count() );
		$this->assertSame( 'pending', ( new Proposal_Store() )->get( $proposal['id'], get_current_user_id() )['status'] );
	}

	/**
	 * A write that dies on its second item keeps the first result, then reads as failed.
	 *
	 * @since 1.6.0
	 */
	public function test_an_interrupted_write_keeps_partial_results_and_reads_as_failed(): void {
		$user_id = $this->login_as( 'owner' );

		$kind     = new Test_Update_Kind();
		$proposal = $this->store_update_proposal( $kind );
		$keys     = $this->keys( $proposal );
		$store    = new Proposal_Store();

		$first_result = array(
			'key'           => $keys[0],
			'title'         => 'Test value',
			'post_type'     => '',
			'status'        => '',
			'outcome'       => 'updated',
			'post_id'       => 0,
			'edit_link'     => '',
			'error_code'    => '',
			'error_message' => '',
		);

		$proposal['status']          = 'executing';
		$proposal['executing_since'] = time();
		$proposal['results']         = array( $first_result );
		$store->save( $proposal );
		$this->assertTrue( $store->claim( $proposal['id'], $user_id ) );

		// Inside the window the interrupted request still holds the lock.
		$retry = $this->execute( $proposal['id'], $keys )->get_data();

		$this->assertSame( 1, $retry['updated'], 'The stored partial result is returned.' );
		$this->assertSame( array(), $kind->written, 'Nothing more is written.' );

		$stored                    = $store->find( $proposal['id'], $user_id );
		$stored['executing_since'] = time() - Proposal_Store::LOCK_TTL - 1;
		$store->save( $stored );

		$this->assertSame( 'failed', $store->find( $proposal['id'], $user_id )['status'] );

		$presented = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/ai/v1/workspace/proposals/' . $proposal['id'] ) )->get_data();

		$this->assertSame( 'failed', $presented['status'] );
		$this->assertSame( 1, $presented['results']['updated'], 'The card of a failed proposal shows its partial results.' );
		$this->assertCount( 1, $presented['results']['items'] );

		delete_option( $this->lock_name( $proposal['id'] ) );

		$after = $this->execute( $proposal['id'], $keys );

		$this->assertSame( 200, $after->get_status() );
		$this->assertSame( 1, $after->get_data()['updated'] );
		$this->assertSame( array(), $kind->written, 'A failed proposal cannot be approved again.' );
		$this->assertSame( 'failed', $store->find( $proposal['id'], $user_id )['status'] );
	}

	/**
	 * A writer that throws part way leaves the proposal failed, with what it wrote, and tells the model.
	 *
	 * @since 1.6.0
	 */
	public function test_a_writer_that_throws_part_way_leaves_the_proposal_failed(): void {
		$user_id = $this->login_as( 'owner' );

		$kind           = new Test_Update_Kind();
		$kind->throw_on = 2;
		$proposal       = $this->store_update_proposal( $kind );
		$keys           = $this->keys( $proposal );
		$events         = $this->capture_agent_events();

		$response = $this->execute( $proposal['id'], $keys );
		$data     = $response->get_data();

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'workspace_proposal_write_failed', $data['code'] );
		$this->assertSame( array( 'proposal_failed' ), array_column( $events->getArrayCopy(), 'operation' ), 'The failure is recorded once.' );
		$this->assertSame( 'workspace_proposal_write_failed', $events[0]['context']['error_code'] );
		$this->assertSame( 1, $data['data']['results']['updated'], 'The error carries what was written before the write stopped.' );
		$this->assertSame( $keys[0], $data['data']['results']['items'][0]['key'] );
		$this->assertTrue( $data['data']['results']['follow_up'], 'The partial outcome was reported, so a follow-up is owed.' );
		$this->assertSame( 'failed', $data['data']['proposal']['status'] );

		$store  = new Proposal_Store();
		$stored = $store->find( $proposal['id'], $user_id, true );

		$this->assertSame( 'failed', $stored['status'] );
		$this->assertArrayNotHasKey( 'executing_since', $stored );
		$this->assertCount( 1, $stored['results'], 'The first item\'s result was saved as it was written.' );
		$this->assertFalse( get_option( $this->lock_name( $proposal['id'] ) ), 'The lock is released.' );

		$reported = (string) wp_json_encode( end( ( new Conversation_Store() )->get( self::CONVERSATION, $user_id )['messages'] ) );

		$this->assertStringContainsString( 'wp_write_result', $reported, 'The model is told what was written.' );
		$this->assertStringContainsString( '\"updated\":1', $reported );

		$kind->throw_on = 0;

		$again = $this->execute( $proposal['id'], $keys );

		$this->assertSame( 200, $again->get_status() );
		$this->assertSame( 1, $again->get_data()['updated'], 'A second approval gets the stored outcome.' );
		$this->assertFalse( $again->get_data()['follow_up'] );
		$this->assertSame( array( $keys[0] ), array_keys( $kind->written ), 'Nothing more is written.' );
	}

	/**
	 * A proposal that is still being written cannot be discarded.
	 *
	 * @since 1.6.0
	 */
	public function test_an_executing_proposal_cannot_be_discarded(): void {
		$this->login_as( 'owner' );
		$proposal = $this->store_proposal( 1 );

		$proposal['status']          = 'executing';
		$proposal['executing_since'] = time();
		( new Proposal_Store() )->save( $proposal );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/ai/v1/workspace/proposals/' . $proposal['id'] ) );

		$this->assertSame( 409, $response->get_status() );
	}

	/**
	 * A discard while an approval holds the lock deletes nothing and is refused.
	 *
	 * @since 1.6.0
	 */
	public function test_discarding_while_an_approval_holds_the_lock_is_refused(): void {
		$user_id       = $this->login_as( 'owner' );
		$conversations = $this->store_conversation( $user_id );
		$proposal      = $this->store_proposal( 1 );
		$store         = new Proposal_Store();

		$this->assertTrue( $store->claim( $proposal['id'], $user_id ) );

		$before = $conversations->get( self::CONVERSATION, $user_id );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/ai/v1/workspace/proposals/' . $proposal['id'] ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertIsArray( $store->find( $proposal['id'], $user_id, true ), 'The proposal is still stored.' );
		$this->assertSame( $before['messages'], $conversations->get( self::CONVERSATION, $user_id )['messages'], 'No discard is reported.' );
		$this->assertNotFalse( get_option( $this->lock_name( $proposal['id'] ) ), 'The approval keeps its lock.' );
	}

	/**
	 * A discard sent after an approval finished is refused, and leaves the outcome stored.
	 *
	 * @since 1.6.0
	 */
	public function test_discarding_after_an_approval_finished_is_refused(): void {
		$user_id  = $this->login_as( 'owner' );
		$proposal = $this->store_proposal( 1 );

		$this->execute( $proposal['id'], $this->keys( $proposal ) );

		$conversations = new Conversation_Store();
		$before        = $conversations->get( self::CONVERSATION, $user_id );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/ai/v1/workspace/proposals/' . $proposal['id'] ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 1, $this->written_post_count() );
		$this->assertSame( 'executed', ( new Proposal_Store() )->find( $proposal['id'], $user_id, true )['status'] );
		$this->assertSame( $before['messages'], $conversations->get( self::CONVERSATION, $user_id )['messages'], 'No discard is reported for a proposal that wrote.' );
		$this->assertFalse( get_option( $this->lock_name( $proposal['id'] ) ), 'The lock is released after the approval, and the discard takes none.' );
	}

	/**
	 * Reading an approved proposal back, even after its expiry, returns what was written, not a fresh card.
	 *
	 * @since 1.6.0
	 */
	public function test_an_executed_proposal_read_after_expiry_shows_its_outcome(): void {
		$user_id  = $this->login_as( 'owner' );
		$proposal = $this->store_proposal( 2 );
		$keys     = $this->keys( $proposal );

		$before = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/ai/v1/workspace/proposals/' . $proposal['id'] ) )->get_data();

		$this->assertArrayNotHasKey( 'results', $before, 'A pending proposal has nothing written to report.' );

		$first = $this->execute( $proposal['id'], array( $keys[0] ) )->get_data();

		$store             = new Proposal_Store();
		$stored            = $store->find( $proposal['id'], $user_id, true );
		$stored['expires'] = time() - 1;
		$store->save( $stored );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/ai/v1/workspace/proposals/' . $proposal['id'] ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'executed', $data['status'] );
		$this->assertSame( $first['items'], $data['results']['items'] );
		$this->assertSame( 1, $data['results']['created'] );
		$this->assertSame( 1, $data['results']['deselected'] );
		$this->assertFalse( $data['results']['follow_up'], 'Reading the outcome owes no follow-up.' );
		$this->assertIsArray( $store->find( $proposal['id'], $user_id, true ), 'The outcome stays stored until its transient lapses.' );
	}

	/**
	 * Approving with nothing selected names no kind of write.
	 *
	 * @since 1.6.0
	 */
	public function test_approving_with_nothing_selected_is_refused_for_any_kind(): void {
		$this->login_as( 'owner' );

		$proposal = $this->store_update_proposal( new Test_Update_Kind() );
		$response = $this->execute( $proposal['id'], array() );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'workspace_proposal_nothing_selected', $response->get_data()['code'] );
		$this->assertSame( 'Select at least one item.', $response->get_data()['message'] );
	}

	/**
	 * Approving after the expiry, inside the grace, says it expired and drops the proposal.
	 *
	 * @since 1.6.0
	 */
	public function test_approving_after_expiry_within_the_grace_returns_an_expiry_error(): void {
		$user_id  = $this->login_as( 'owner' );
		$store    = new Proposal_Store();
		$proposal = $this->store_proposal( 1 );

		$proposal['expires'] = time() - 1;
		$store->save( $proposal );

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );

		$this->assertSame( 410, $response->get_status() );
		$this->assertSame( 'workspace_proposal_expired', $response->get_data()['code'] );
		$this->assertSame( 0, $this->written_post_count() );
		$this->assertFalse( get_transient( Proposal_Store::TRANSIENT_PREFIX . md5( $user_id . '|' . $proposal['id'] ) ), 'The expired proposal is deleted.' );
	}

	/**
	 * Drafts take no edits, so an edit for a draft item is refused and nothing is written.
	 *
	 * @since 1.6.0
	 */
	public function test_edits_for_a_draft_item_are_rejected(): void {
		$this->login_as( 'owner' );
		$proposal = $this->store_proposal( 1 );
		$keys     = $this->keys( $proposal );

		$response = $this->execute( $proposal['id'], $keys, self::CONVERSATION, array( $keys[0] => array( 'title' => 'Changed' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'workspace_proposal_edits_not_accepted', $response->get_data()['code'] );
		$this->assertSame( 0, $this->written_post_count() );
	}

	/**
	 * An edit for a key the proposal does not carry is refused.
	 *
	 * @since 1.6.0
	 */
	public function test_an_edit_for_an_item_not_in_the_proposal_is_rejected(): void {
		$this->login_as( 'owner' );

		$kind     = new Test_Update_Kind();
		$proposal = $this->store_update_proposal( $kind );

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ), self::CONVERSATION, array( 'not-in-the-proposal' => array( 'value' => 'x' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'workspace_proposal_unknown_item', $response->get_data()['code'] );
		$this->assertSame( array(), $kind->written );
	}

	/**
	 * An edit the kind refuses writes nothing and leaves the proposal approvable.
	 *
	 * @since 1.6.0
	 */
	public function test_an_invalid_edit_writes_nothing(): void {
		$user_id = $this->login_as( 'owner' );

		$kind     = new Test_Update_Kind();
		$proposal = $this->store_update_proposal( $kind );
		$keys     = $this->keys( $proposal );

		$response = $this->execute( $proposal['id'], $keys, self::CONVERSATION, array( $keys[1] => array( 'value' => '' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'test_update_empty', $response->get_data()['code'] );
		$this->assertSame( $keys[1], $response->get_data()['data']['item_key'], 'The error names the edited item, so the card can show it beside the field.' );
		$this->assertSame( 400, $response->get_data()['data']['status'] );
		$this->assertSame( array(), $kind->written );

		$stored = ( new Proposal_Store() )->get( $proposal['id'], $user_id );

		$this->assertSame( 'pending', $stored['status'] );
		$this->assertSame( 'Second', $stored['items'][1]['value'] );
		$this->assertFalse( get_option( $this->lock_name( $proposal['id'] ) ), 'A refused edit takes no lock.' );
	}

	/**
	 * With write proposals turned off, a stored update proposal cannot be approved (R8).
	 *
	 * @since 1.6.0
	 */
	public function test_a_proposal_of_a_gated_off_kind_cannot_be_approved(): void {
		$this->login_as( 'owner' );

		$kind     = new Test_Update_Kind();
		$proposal = $this->store_update_proposal( $kind );

		add_filter( 'wpai_workspace_write_proposals_enabled', '__return_false' );

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'workspace_proposal_invalid_kind', $response->get_data()['code'] );
		$this->assertSame( array(), $kind->written );
	}

	/**
	 * Records every agent event the audit hook fires from here on.
	 *
	 * @since 1.6.0
	 *
	 * @return \ArrayObject<int, array{operation: string, status: string, context: array<string, mixed>, error: string}> The events, in order.
	 */
	private function capture_agent_events(): \ArrayObject {
		$events = new \ArrayObject();

		add_action(
			Agent_Audit::ACTION,
			static function ( string $operation, string $status, array $context, string $error ) use ( $events ): void {
				$events[] = array(
					'operation' => $operation,
					'status'    => $status,
					'context'   => $context,
					'error'     => $error,
				);
			},
			10,
			4
		);

		return $events;
	}

	/**
	 * Returns the agent log rows written so far.
	 *
	 * @since 1.6.0
	 *
	 * @return list<array<string, mixed>> The rows, oldest first.
	 */
	private function agent_log_rows(): array {
		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;

		$rows = $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare( "SELECT * FROM {$table} WHERE type = %s ORDER BY id ASC", Agent_Audit::LOG_TYPE ), // phpcs:ignore
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Dispatches a discard request for a proposal.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 * @return \WP_REST_Response The response.
	 */
	private function decline( string $proposal_id ) {
		return rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/ai/v1/workspace/proposals/' . $proposal_id ) );
	}

	/**
	 * Proposing, discarding, editing and approving each record one event, in order (R14).
	 *
	 * @since 1.6.0
	 */
	public function test_each_proposal_event_is_recorded_once_in_order(): void {
		$user_id = $this->login_as( 'owner' );
		$this->boot_logging();
		$events = $this->capture_agent_events();

		$kind    = new Test_Update_Kind();
		$update  = $this->store_update_proposal( $kind );
		$drafts  = $this->store_proposal( 1 );
		$updates = $this->keys( $update );

		$this->assertSame( 200, $this->decline( $drafts['id'] )->get_status() );
		$this->assertSame( 200, $this->execute( $update['id'], $updates, self::CONVERSATION, array( $updates[0] => array( 'value' => 'Edited' ) ) )->get_status() );

		$expected = array(
			array( 'proposal_created', 'success', $update['id'] ),
			array( 'proposal_created', 'success', $drafts['id'] ),
			array( 'proposal_declined', 'success', $drafts['id'] ),
			array( 'proposal_edited', 'success', $update['id'] ),
		);

		$summarize = static function ( string $operation, string $status, array $context ): array {
			return array( $operation, $status, $context['proposal']['id'] );
		};

		$fired = array();
		foreach ( $events as $event ) {
			$fired[] = $summarize( $event['operation'], $event['status'], $event['context'] );
		}

		$this->assertSame( $expected, $fired, 'The hook fires once per event, in order.' );

		$logged = array();
		foreach ( $this->agent_log_rows() as $row ) {
			$this->assertSame( (string) $user_id, (string) $row['user_id'] );
			$logged[] = $summarize( $row['operation'], $row['status'], json_decode( (string) $row['context'], true ) );
		}

		$this->assertSame( $expected, $logged, 'Each event writes one row of the agent type.' );

		$this->assertSame( Test_Update_Kind::KIND, $events[0]['context']['proposal']['kind'] );
		$this->assertSame( $updates, $events[0]['context']['proposal']['items'] );
		$this->assertSame( array( $updates[0] ), $events[3]['context']['proposal']['edited'] );
		$this->assertSame( self::CONVERSATION, $events[2]['context']['conversation_id'] );
		$this->assertSame( 'ai-workspace', $events[2]['context']['surface'] );
		$this->assertStringNotContainsString( 'Edited', (string) wp_json_encode( $events[3] ), 'An edited value is not logged.' );
		$this->assertStringNotContainsString( 'First', (string) wp_json_encode( $events[0] ), 'A proposed value is not logged.' );
	}

	/**
	 * An expired proposal records one `expired` event when it is next read, and none after.
	 *
	 * @since 1.6.0
	 */
	public function test_an_expired_proposal_is_recorded_once(): void {
		$this->login_as( 'owner' );
		$store    = new Proposal_Store();
		$proposal = $this->store_proposal( 1 );

		$proposal['expires'] = time() - 1;
		$store->save( $proposal );

		$events = $this->capture_agent_events();

		$first  = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/ai/v1/workspace/proposals/' . $proposal['id'] ) );
		$second = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/ai/v1/workspace/proposals/' . $proposal['id'] ) );

		$this->assertSame( 410, $first->get_status() );
		$this->assertSame( 'workspace_proposal_expired', $first->get_data()['code'] );
		$this->assertSame( 404, $second->get_status() );
		$this->assertCount( 1, $events );
		$this->assertSame( 'proposal_expired', $events[0]['operation'] );
		$this->assertSame( 'timeout', $events[0]['status'] );
		$this->assertSame( 'workspace_proposal_expired', $events[0]['context']['error_code'] );
		$this->assertSame( $proposal['id'], $events[0]['context']['proposal']['id'] );
	}

	/**
	 * Stores a title change for a post, proposed inside a turn of the given scope.
	 *
	 * @since x.x.x
	 *
	 * @param int    $post_id The post to change.
	 * @param string $scope   The turn scope, or an empty string for no turn.
	 * @return array<string, mixed> The stored proposal.
	 */
	private function store_title_change( int $post_id, string $scope ): array {
		$user_id = get_current_user_id();

		if ( '' !== $scope ) {
			Turn_Context::enter( self::CONVERSATION, $user_id, $scope, array( $post_id ) );
		}

		try {
			$proposal = ( new Proposal_Store() )->create(
				$user_id,
				self::CONVERSATION,
				array(
					array(
						'post_id' => $post_id,
						'field'   => 'title',
						'value'   => 'New title',
					),
				),
				Post_Field_Writer::KIND
			);
		} finally {
			Turn_Context::leave();
		}

		$this->assertIsArray( $proposal, 'The fixture change should store cleanly.' );

		return $proposal;
	}

	/**
	 * Stores the current user's chat in the given scope with the given posts picked.
	 *
	 * @since x.x.x
	 *
	 * @param string    $scope The chat scope.
	 * @param list<int> $picks The picked post IDs.
	 * @return \WordPress\AI\Experiments\AI_Workspace\Conversation_Store The store holding it.
	 */
	private function store_scoped_conversation( string $scope, array $picks ): Conversation_Store {
		$user_id            = get_current_user_id();
		$conversations      = new Conversation_Store();
		$conversation       = $conversations->create( $user_id, $scope );
		$conversation['id'] = self::CONVERSATION;
		$conversations->save( $conversation );
		$conversations->set_context( self::CONVERSATION, $user_id, $picks );

		return $conversations;
	}

	/**
	 * Creates a draft owned by the shared owner.
	 *
	 * @since x.x.x
	 *
	 * @return int The post ID.
	 */
	private function make_draft(): int {
		return self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Old title',
				'post_author' => self::$user_ids['owner'],
			)
		);
	}

	/**
	 * A proposal records the scope of the turn it was made in, and none outside a turn.
	 *
	 * @since x.x.x
	 */
	public function test_proposal_records_turn_scope(): void {
		$user_id = $this->login_as( 'owner' );
		$post_id = $this->make_draft();
		$store   = new Proposal_Store();

		$general = $this->store_title_change( $post_id, Tool_Selector::SCOPE_GENERAL );
		$site    = $this->store_title_change( $post_id, Tool_Selector::SCOPE_SITE );
		$none    = $this->store_title_change( $post_id, '' );

		$this->assertSame( Tool_Selector::SCOPE_GENERAL, $store->get( $general['id'], $user_id )['scope'] );
		$this->assertSame( Tool_Selector::SCOPE_SITE, $store->get( $site['id'], $user_id )['scope'] );
		$this->assertArrayNotHasKey( 'scope', $store->get( $none['id'], $user_id ) );
	}

	/**
	 * A General Knowledge change is applied while its post is still picked in the chat.
	 *
	 * @since x.x.x
	 */
	public function test_general_proposal_applies_while_picked(): void {
		$this->login_as( 'owner' );
		$post_id = $this->make_draft();
		$this->store_scoped_conversation( Tool_Selector::SCOPE_GENERAL, array( $post_id ) );

		$proposal = $this->store_title_change( $post_id, Tool_Selector::SCOPE_GENERAL );
		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'New title', get_post( $post_id )->post_title );
		$this->assertNotEmpty( wp_get_post_revisions( $post_id ), 'The write keeps a revision.' );
	}

	/**
	 * A General Knowledge change is refused once its post was removed from the chat.
	 *
	 * @since x.x.x
	 */
	public function test_general_proposal_refused_after_chip_removed(): void {
		$user_id       = $this->login_as( 'owner' );
		$post_id       = $this->make_draft();
		$conversations = $this->store_scoped_conversation( Tool_Selector::SCOPE_GENERAL, array( $post_id ) );

		$proposal = $this->store_title_change( $post_id, Tool_Selector::SCOPE_GENERAL );

		$conversations->set_context( self::CONVERSATION, $user_id, array() );

		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'workspace_post_not_in_context', $response->get_data()['code'] );
		$this->assertSame( 'This post was removed from the chat, so the change was not made.', $response->get_data()['message'] );
		$this->assertSame( 'Old title', get_post( $post_id )->post_title, 'Nothing was written.' );
		$this->assertSame( 'pending', ( new Proposal_Store() )->find( $proposal['id'], $user_id, true )['status'], 'The proposal stays pending.' );
		$this->assertFalse( get_option( $this->lock_name( $proposal['id'] ) ), 'No claim was left behind.' );
	}

	/**
	 * A General Knowledge item that names no post is refused, as no pick covers it.
	 *
	 * @since x.x.x
	 */
	public function test_general_proposal_refuses_item_without_post(): void {
		$user_id = $this->login_as( 'owner' );
		$this->store_scoped_conversation( Tool_Selector::SCOPE_GENERAL, array( $this->make_draft() ) );

		Turn_Context::enter( self::CONVERSATION, $user_id, Tool_Selector::SCOPE_GENERAL );

		try {
			$proposal = $this->store_proposal( 1 );
		} finally {
			Turn_Context::leave();
		}

		$before   = $this->written_post_count();
		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'workspace_post_not_in_context', $response->get_data()['code'] );
		$this->assertSame( $before, $this->written_post_count(), 'Nothing was written.' );
	}

	/**
	 * A Site Context change is applied whatever the chat has picked.
	 *
	 * @since x.x.x
	 */
	public function test_site_proposal_ignores_picks(): void {
		$this->login_as( 'owner' );
		$post_id = $this->make_draft();
		$this->store_scoped_conversation( Tool_Selector::SCOPE_SITE, array() );

		$proposal = $this->store_title_change( $post_id, Tool_Selector::SCOPE_SITE );
		$response = $this->execute( $proposal['id'], $this->keys( $proposal ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'New title', get_post( $post_id )->post_title );
	}
}
