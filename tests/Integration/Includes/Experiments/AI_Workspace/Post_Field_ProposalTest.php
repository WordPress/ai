<?php
/**
 * Integration tests for AI Workspace post-field proposals.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace;

use ReflectionProperty;
use WP_REST_Request;
use WP_UnitTestCase;
use WordPress\AI\Abilities\AI_Workspace\Propose_Post_Changes;
use WordPress\AI\Abilities\Content\Read_Content_Bodies;
use WordPress\AI\Experiments\AI_Workspace\Agent_Audit;
use WordPress\AI\Experiments\AI_Workspace\Conversation_Store;
use WordPress\AI\Experiments\AI_Workspace\Post_Field_Writer;
use WordPress\AI\Experiments\AI_Workspace\Proposal_Kind;
use WordPress\AI\Experiments\AI_Workspace\Proposal_Store;
use WordPress\AI\Experiments\AI_Workspace\REST\Proposal_Controller;
use WordPress\AI\Experiments\AI_Workspace\Turn_Context;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\Logging_Integration;
use WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures\Workspace_Tools;

/**
 * Post-field proposal test case.
 *
 * @since 1.6.0
 *
 * @covers \WordPress\AI\Experiments\AI_Workspace\Post_Field_Writer
 * @covers \WordPress\AI\Abilities\AI_Workspace\Propose_Post_Changes
 * @covers \WordPress\AI\Experiments\AI_Workspace\Proposal_Store
 * @covers \WordPress\AI\Experiments\AI_Workspace\REST\Proposal_Controller
 */
class Post_Field_ProposalTest extends WP_UnitTestCase {

	/**
	 * The conversation every proposal in these tests belongs to.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const CONVERSATION = 'post-field-conversation';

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
			'owner' => $factory->user->create( array( 'role' => 'administrator' ) ),
			'other' => $factory->user->create( array( 'role' => 'editor' ) ),
		);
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

		// Writes are logged; with no log table in these tests, nothing is shared to log to.
		$this->original_shared_manager = Logging_Integration::get_log_manager();
		$this->set_shared_manager( null );

		global $wp_rest_server, $wp_current_filter;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Rebuilding the REST server between dispatches.
		rest_get_server();
		( new Proposal_Controller() )->register_routes();

		if ( ! wp_has_ability_category( 'content' ) ) {
			$wp_current_filter[] = 'wp_abilities_api_categories_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
			try {
				( new Propose_Post_Changes() )->register_category();
			} finally {
				array_pop( $wp_current_filter );
			}
		}

		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			Workspace_Tools::register( new Propose_Post_Changes() );
			Workspace_Tools::register( new Read_Content_Bodies() );
		} finally {
			array_pop( $wp_current_filter );
		}

		wp_set_current_user( self::$user_ids['owner'] );
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		Turn_Context::leave();

		$this->set_shared_manager( $this->original_shared_manager );

		foreach ( array( Propose_Post_Changes::ABILITY, 'ai/read-content-bodies' ) as $ability ) {
			if ( ! wp_has_ability( $ability ) ) {
				continue;
			}

			wp_unregister_ability( $ability );
		}

		wp_set_current_user( 0 );

		parent::tearDown();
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
	 * Creates a post owned by the test owner.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $args Optional. Post arguments. Default empty array.
	 * @return int The post ID.
	 */
	private function make_post( array $args = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_status'  => 'draft',
					'post_title'   => 'Old title',
					'post_excerpt' => 'Old excerpt',
					'post_content' => '<!-- wp:paragraph --><p>Old content.</p><!-- /wp:paragraph -->',
					'post_author'  => self::$user_ids['owner'],
				),
				$args
			)
		);
	}

	/**
	 * Calls the propose ability inside a workspace turn.
	 *
	 * @since 1.6.0
	 *
	 * @param list<array<string, mixed>> $items The proposed items.
	 * @return mixed The ability result.
	 */
	private function propose( array $items ) {
		Turn_Context::enter( self::CONVERSATION, get_current_user_id() );

		try {
			return wp_get_ability( Propose_Post_Changes::ABILITY )->execute( array( 'items' => $items ) );
		} finally {
			Turn_Context::leave();
		}
	}

	/**
	 * Proposes changes and returns the stored proposal.
	 *
	 * @since 1.6.0
	 *
	 * @param list<array<string, mixed>> $items The proposed items.
	 * @return array<string, mixed> The stored proposal.
	 */
	private function store_changes( array $items ): array {
		$result = $this->propose( $items );

		$this->assertIsArray( $result, 'The fixture changes should be proposed cleanly.' );

		$proposal = ( new Proposal_Store() )->get( $result['proposal_id'], get_current_user_id() );

		$this->assertIsArray( $proposal );

		return $proposal;
	}

	/**
	 * Dispatches a GET for a proposal.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 * @return array<string, mixed> The response data.
	 */
	private function present( string $proposal_id ): array {
		return rest_get_server()->dispatch(
			new WP_REST_Request( 'GET', '/ai/v1/workspace/proposals/' . $proposal_id )
		)->get_data();
	}

	/**
	 * Dispatches an execute request for every item of a proposal.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed>      $proposal The proposal.
	 * @param array<string, mixed>|null $edits    Optional. Edits keyed by item key. Default none.
	 * @return \WP_REST_Response The response.
	 */
	private function execute( array $proposal, ?array $edits = null ) {
		// An approval is refused once its chat is gone, so store the chat first.
		$conversations = new Conversation_Store();

		if ( null === $conversations->get( self::CONVERSATION, get_current_user_id() ) ) {
			$conversation       = $conversations->create( get_current_user_id(), 'site' );
			$conversation['id'] = self::CONVERSATION;
			$conversations->save( $conversation );
		}

		$body = array(
			'conversation_id' => self::CONVERSATION,
			'selected'        => array_column( $proposal['items'], 'key' ),
		);

		if ( null !== $edits ) {
			$body['edits'] = $edits;
		}

		$request = new WP_REST_Request( 'POST', '/ai/v1/workspace/proposals/' . $proposal['id'] . '/execute' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Returns the write result last reported to the model in the test conversation.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, mixed> The `wp_write_result` envelope.
	 */
	private function reported_result(): array {
		$conversation = ( new Conversation_Store() )->get( self::CONVERSATION, get_current_user_id() );

		$this->assertIsArray( $conversation );

		$last    = end( $conversation['messages'] );
		$decoded = json_decode( $last['parts'][0]['text'], true );

		$this->assertIsArray( $decoded );
		$this->assertArrayHasKey( 'wp_write_result', $decoded );

		return $decoded['wp_write_result'];
	}

	/**
	 * Writes a post column directly, past every save filter.
	 *
	 * @since 1.6.0
	 *
	 * @param int    $post_id The post ID.
	 * @param string $column  The column.
	 * @param string $value   The raw value.
	 */
	private function set_raw( int $post_id, string $column, string $value ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( $column => $value ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Setting a raw value past the save filters.
		clean_post_cache( $post_id );
	}

	/**
	 * Approved changes are written and reported in full: a title on a draft, a title on a published post
	 * whose card says it is live (a draft's does not), two fields of one post without the first making the
	 * second stale, a person's edit in place of the model's value, and a title with a backslash.
	 *
	 * @since 1.6.0
	 */
	public function test_approved_changes_are_written_and_reported(): void {
		$post_id  = $this->make_post();
		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => '  New title  ',
				),
			)
		);

		$this->assertSame( hash( 'sha256', 'Old title' ), $proposal['items'][0][ Proposal_Kind::SNAPSHOT_FIELD ], 'The item carries a hash of the title it was proposed against.' );

		$draft_presented = $this->present( $proposal['id'] );

		$this->assertFalse( $draft_presented['items'][0]['live'], 'A draft is not live.' );

		$response = $this->execute( $proposal );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $data['updated'] );
		$this->assertSame( 'updated', $data['items'][0]['outcome'] );
		$this->assertSame( 'New title', $data['items'][0]['value'] );
		$this->assertSame( $post_id, $data['items'][0]['post_id'] );

		$post = get_post( $post_id );
		$this->assertSame( 'New title', $post->post_title );
		$this->assertSame( 'draft', $post->post_status, 'The status never changes.' );
		$this->assertSame( (string) self::$user_ids['owner'], $post->post_author, 'The author never changes.' );
		$this->assertSame( 'post', $post->post_type, 'The type never changes.' );

		$reported = $this->reported_result();
		$this->assertSame( Post_Field_Writer::LOG_OPERATION, $reported['operation'] );
		$this->assertSame( 1, $reported['updated'] );
		$this->assertSame( 'title', $reported['items'][0]['field'] );
		$this->assertSame( 'New title', $reported['items'][0]['value'], 'The model is told the title it wrote, in full.' );

		$post_id  = $this->make_post( array( 'post_status' => 'publish' ) );
		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => 'Live title',
				),
			)
		);

		$presented = $this->present( $proposal['id'] );

		$this->assertSame( Post_Field_Writer::KIND, $presented['kind'] );

		$item = $presented['items'][0];

		$this->assertTrue( $item['live'], 'A published post is live.' );
		$this->assertSame( 'publish', $item['status'] );
		$this->assertSame( 'Old title', $item['current'] );
		$this->assertSame( 'Old title', $item['title'] );
		$this->assertSame( 'Live title', $item['value'] );
		$this->assertSame( 'title', $item['field'] );
		$this->assertSame( 'post', $item['post_type'] );
		$this->assertSame( $post_id, $item['post_id'] );
		$this->assertArrayNotHasKey( Proposal_Kind::SNAPSHOT_FIELD, $item, 'The snapshot stays on the server.' );

		$this->assertSame( 1, $this->execute( $proposal )->get_data()['updated'] );
		$this->assertSame( 'Live title', get_post( $post_id )->post_title );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		$post_id  = $this->make_post();
		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => 'Both title',
				),
				array(
					'post_id' => $post_id,
					'field'   => 'excerpt',
					'value'   => 'Both excerpt',
				),
			)
		);

		$data = $this->execute( $proposal )->get_data();

		$this->assertSame( 2, $data['updated'], 'Two fields of one post both write.' );
		$this->assertSame( 0, $data['stale'], 'The first write does not make the second stale.' );

		$post = get_post( $post_id );
		$this->assertSame( 'Both title', $post->post_title );
		$this->assertSame( 'Both excerpt', $post->post_excerpt );

		$reported = $this->reported_result();
		$this->assertSame( 'Both excerpt', $reported['items'][1]['value'], 'The model is told the excerpt it wrote, in full.' );

		$post_id  = $this->make_post();
		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => 'Model title',
				),
			)
		);
		$key      = $proposal['items'][0]['key'];

		$data = $this->execute( $proposal, array( $key => array( 'value' => 'Person title' ) ) )->get_data();

		$this->assertSame( 1, $data['updated'] );
		$this->assertSame( 'Person title', $data['items'][0]['value'], 'A valid edit is what gets written.' );
		$this->assertSame( 'Person title', get_post( $post_id )->post_title );
		$this->assertSame( 'Person title', $this->reported_result()['items'][0]['value'], 'A valid edit is what gets reported.' );

		$post_id  = $this->make_post();
		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => 'C:\\Users\\wapuu',
				),
			)
		);

		$this->assertSame( 1, $this->execute( $proposal )->get_data()['updated'] );
		$this->assertSame( 'C:\\Users\\wapuu', get_post( $post_id )->post_title, 'A title with a backslash is written exactly as approved.' );
	}

	/**
	 * A change that cannot apply is reported and the post left alone: an excerpt already at the new value is
	 * unchanged; a title someone changed after the proposal is stale, even when the model supplied a
	 * snapshot of its own; a post another user is editing is locked; and a user who lost `edit_post` before
	 * approval is denied.
	 *
	 * @since 1.6.0
	 */
	public function test_changes_that_cannot_apply_are_reported_and_left_alone(): void {
		$post_id = $this->make_post( array( 'post_excerpt' => 'Same excerpt' ) );
		$this->set_raw( $post_id, 'post_modified', '2020-01-01 00:00:00' );
		$this->set_raw( $post_id, 'post_modified_gmt', '2020-01-01 00:00:00' );

		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'excerpt',
					'value'   => 'Same excerpt',
				),
			)
		);

		$data = $this->execute( $proposal )->get_data();

		$this->assertSame( 1, $data['unchanged'] );
		$this->assertSame( 0, $data['updated'] );
		$this->assertSame( '2020-01-01 00:00:00', get_post( $post_id )->post_modified, 'Nothing was written.' );

		$post_id  = $this->make_post();
		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => 'Agent title',
				),
			)
		);

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Someone else title',
			)
		);

		$data = $this->execute( $proposal )->get_data();

		$this->assertSame( 1, $data['stale'] );
		$this->assertSame( 'stale', $data['items'][0]['outcome'] );
		$this->assertSame( 'Someone else title', get_post( $post_id )->post_title, 'A title changed since the proposal survives.' );

		$post_id  = $this->make_post();
		$proposal = $this->store_changes(
			array(
				array(
					'post_id'                     => $post_id,
					'field'                       => 'title',
					'value'                       => 'New title',
					Proposal_Kind::SNAPSHOT_FIELD => hash( 'sha256', 'Something else' ),
				),
			)
		);

		$this->assertSame( hash( 'sha256', 'Old title' ), $proposal['items'][0][ Proposal_Kind::SNAPSHOT_FIELD ], 'A model-supplied snapshot is ignored; the stored one is the server\'s.' );

		// Someone changes the title before approval; the server's snapshot catches it.
		$this->set_raw( $post_id, 'post_title', 'Something else' );

		$data = $this->execute( $proposal )->get_data();

		$this->assertSame( 0, $data['updated'] );
		$this->assertSame( 1, $data['stale'] );
		$this->assertSame( 'Something else', get_post( $post_id )->post_title );

		$post_id  = $this->make_post();
		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => 'Locked title',
				),
			)
		);

		update_post_meta( $post_id, '_edit_lock', time() . ':' . self::$user_ids['other'] );

		$data = $this->execute( $proposal )->get_data();

		$this->assertSame( 1, $data['locked'] );
		$this->assertSame( 'Old title', get_post( $post_id )->post_title, 'A post another user is editing is left alone.' );

		$post_id  = $this->make_post();
		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => 'Denied title',
				),
			)
		);

		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $user_id, $args ) use ( $post_id ) {
				unset( $user_id );

				return 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === $post_id ? array( 'do_not_allow' ) : $caps;
			},
			10,
			4
		);

		$data = $this->execute( $proposal )->get_data();

		$this->assertSame( 1, $data['denied'] );
		$this->assertSame( 'Old title', get_post( $post_id )->post_title, 'A user who lost edit_post before approval is denied.' );
	}

	/**
	 * Proposing refuses a title with markup or over the cap, the same field of one post twice, a trashed
	 * post, a revision, a missing post, a field the post type or the writer does not support, a post the
	 * person cannot edit, a call outside a turn, and a caller without `edit_posts`.
	 *
	 * @since 1.6.0
	 */
	public function test_proposing_refuses_invalid_items_and_callers(): void {
		$post_id = $this->make_post();

		foreach ( array( 'Hi <script>alert(1)</script>', '<img src="x" onerror="alert(1)">Hi', '<b>Bold</b>' ) as $title ) {
			$result = $this->propose(
				array(
					array(
						'post_id' => $post_id,
						'field'   => 'title',
						'value'   => $title,
					),
				)
			);

			$this->assertWPError( $result, $title );
			$this->assertSame( 'workspace_proposal_title_markup', $result->get_error_code(), $title );
		}

		$this->assertSame( 'Old title', get_post( $post_id )->post_title );

		$result = $this->propose(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => str_repeat( 'a', Post_Field_Writer::TITLE_MAX_LENGTH + 1 ),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'workspace_post_change_title_too_long', $result->get_error_code(), 'A title over the length cap is refused.' );

		$other  = $this->make_post();
		$result = $this->propose(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => 'First',
				),
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => 'Second',
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'workspace_post_change_duplicate_field', $result->get_error_code(), 'The same field of the same post may be proposed only once.' );
		$this->assertSame( 400, $result->get_error_data()['status'] );

		// One field each of two posts, and two fields of one post, are fine.
		$this->assertIsArray(
			$this->propose(
				array(
					array(
						'post_id' => $post_id,
						'field'   => 'title',
						'value'   => 'First',
					),
					array(
						'post_id' => $other,
						'field'   => 'title',
						'value'   => 'Second',
					),
					array(
						'post_id' => $post_id,
						'field'   => 'excerpt',
						'value'   => 'Third',
					),
				)
			)
		);

		$trashed = $this->make_post();
		wp_trash_post( $trashed );

		$page = $this->make_post( array( 'post_type' => 'page' ) );

		$revisioned = $this->make_post();
		wp_update_post(
			array(
				'ID'         => $revisioned,
				'post_title' => 'Revised',
			)
		);
		$revisions = wp_get_post_revisions( $revisioned );
		$revision  = (int) array_key_first( $revisions );

		$this->assertGreaterThan( 0, $revision, 'The fixture should have a revision.' );

		$cases = array(
			'workspace_post_change_trashed'           => array( $trashed, 'title' ),
			'workspace_post_change_unsupported_field' => array( $page, 'excerpt' ),
			'workspace_post_change_invalid_post'      => array( $revision, 'title' ),
			'workspace_post_change_not_found'         => array( 999999, 'title' ),
		);

		foreach ( $cases as $code => $case ) {
			$result = $this->propose(
				array(
					array(
						'post_id' => $case[0],
						'field'   => $case[1],
						'value'   => 'Changed',
					),
				)
			);

			$this->assertWPError( $result, $code );
			$this->assertSame( $code, $result->get_error_code() );
		}

		// The writer refuses other fields too, not just the tool's schema.
		$invalid_field = ( new Post_Field_Writer() )->normalize_item(
			array(
				'post_id' => $page,
				'field'   => 'slug',
				'value'   => 'changed',
			)
		);

		$this->assertWPError( $invalid_field );
		$this->assertSame( 'workspace_post_change_invalid_field', $invalid_field->get_error_code() );

		$result = wp_get_ability( Propose_Post_Changes::ABILITY )->execute(
			array(
				'items' => array(
					array(
						'post_id' => $post_id,
						'field'   => 'title',
						'value'   => 'Outside',
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'workspace_context_required', $result->get_error_code(), 'Proposing needs a workspace turn.' );

		$uneditable = $this->make_post();

		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $user_id, $args ) use ( $uneditable ) {
				unset( $user_id );

				return 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === $uneditable ? array( 'do_not_allow' ) : $caps;
			},
			10,
			4
		);

		$result = $this->propose(
			array(
				array(
					'post_id' => $uneditable,
					'field'   => 'title',
					'value'   => 'Nope',
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'workspace_post_change_denied', $result->get_error_code(), 'A post the person cannot edit is refused at propose time.' );

		$items = array(
			array(
				'post_id' => $post_id,
				'field'   => 'title',
				'value'   => 'Refused',
			),
		);

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );

			$result = $this->propose( $items );

			$this->assertWPError( $result );
			$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), 'A logged-out visitor or a user without edit_posts is refused inside a turn.' );
		}
	}

	/**
	 * Script in proposed content is stripped when it is stored, for an administrator too, and content is not
	 * repeated back to the model; a content update records the post, the field and the outcome, never the
	 * content (R14).
	 *
	 * @since 1.6.0
	 */
	public function test_content_is_stripped_of_script_and_never_recorded(): void {
		$post_id = $this->make_post( array( 'post_content' => '<!-- wp:paragraph --><p>Private old body.</p><!-- /wp:paragraph -->' ) );

		$events = array();
		add_action(
			Agent_Audit::ACTION,
			static function ( string $operation, string $status, array $context ) use ( &$events ): void {
				$events[] = array(
					'operation' => $operation,
					'status'    => $status,
					'context'   => $context,
				);
			},
			10,
			3
		);

		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'content',
					'value'   => '<!-- wp:paragraph --><p>Private new body.</p><!-- /wp:paragraph --><script>alert(1)</script>',
				),
			)
		);

		$this->assertStringNotContainsString( '<script', $proposal['items'][0]['value'] );

		$response = $this->execute( $proposal );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['updated'] );

		$content = get_post( $post_id )->post_content;
		$this->assertStringNotContainsString( '<script', $content );
		$this->assertStringContainsString( '<p>Private new body.</p>', $content );

		$reported = $this->reported_result();
		$this->assertSame( 'content', $reported['items'][0]['field'] );
		$this->assertArrayNotHasKey( 'value', $reported['items'][0], 'Content is not repeated back to the model.' );
		$this->assertSame( mb_strlen( $content ), $reported['items'][0]['length'] );

		$writes = array_values(
			array_filter(
				$events,
				static function ( array $event ): bool {
					return Post_Field_Writer::LOG_OPERATION === $event['operation'];
				}
			)
		);

		$this->assertCount( 1, $writes );
		$this->assertSame( 'success', $writes[0]['status'] );
		$this->assertSame( 'content', $writes[0]['context']['proposal']['field'] );
		$this->assertSame( $post_id, $writes[0]['context']['proposal']['post_id'] );
		$this->assertStringNotContainsString( 'Private', (string) wp_json_encode( $events ), 'No event carries the old or new content.' );
	}

	/**
	 * Proposes a content change for a post holding the given raw content.
	 *
	 * @since 1.6.0
	 *
	 * @param string $content The post's raw content, written past the save filters.
	 * @return mixed The ability result.
	 */
	private function propose_content_for( string $content ) {
		$post_id = $this->make_post();
		$this->set_raw( $post_id, 'post_content', $content );

		return $this->propose(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'content',
					'value'   => '<!-- wp:paragraph --><p>Rewritten.</p><!-- /wp:paragraph -->',
				),
			)
		);
	}

	/**
	 * Content changes are refused for a post whose stored content kses would strip something from (an iframe
	 * among them, while the same post's title and excerpt still change), accepted where kses only
	 * re-serializes, and a blank title or blank content is refused while an empty excerpt is allowed.
	 *
	 * @since 1.6.0
	 */
	public function test_content_changes_follow_what_kses_would_do(): void {
		$post_id = $this->make_post();
		$this->set_raw( $post_id, 'post_content', '<p>Watch:</p><iframe src="https://example.com/embed"></iframe>' );

		$result = $this->propose(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'content',
					'value'   => '<p>Rewritten.</p>',
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'workspace_post_change_unsafe_content', $result->get_error_code(), 'Content holding an iframe is refused.' );

		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'title',
					'value'   => 'Iframe post',
				),
				array(
					'post_id' => $post_id,
					'field'   => 'excerpt',
					'value'   => 'Iframe excerpt',
				),
			)
		);

		$this->assertSame( 2, $this->execute( $proposal )->get_data()['updated'] );
		$this->assertStringContainsString( '<iframe', get_post( $post_id )->post_content, 'The embed survives.' );

		$strips = array(
			'onclick'  => '<!-- wp:paragraph --><p onclick="alert(1)">Click.</p><!-- /wp:paragraph -->',
			'script'   => '<p>Hi</p><script>alert(1)</script>',
			'protocol' => '<p><a href="javascript:alert(1)">Link</a></p>',
			'embed'    => '<p>Watch:</p><embed src="https://example.com/movie.swf">',
			'style'    => '<p style="color: red; behavior: url(x.htc)">Styled.</p>',
		);

		foreach ( $strips as $label => $content ) {
			$result = $this->propose_content_for( $content );

			$this->assertWPError( $result, $label );
			$this->assertSame( 'workspace_post_change_unsafe_content', $result->get_error_code(), $label );
		}

		$reserializes = array(
			'image block'     => '<!-- wp:image {"id":5,"sizeSlug":"large","linkDestination":"none"} -->' . "\n"
				. '<figure class="wp-block-image size-large"><img src="https://example.com/a.jpg?w=1&h=2" alt="A photo" class="wp-image-5"/></figure>' . "\n"
				. '<!-- /wp:image -->',
			'separator block' => '<!-- wp:paragraph --><p>Before &amp; after.</p><!-- /wp:paragraph -->' . "\n\n"
				. '<!-- wp:separator -->' . "\n"
				. '<hr class="wp-block-separator has-alpha-channel-opacity"/>' . "\n"
				. '<!-- /wp:separator -->' . "\n\n"
				. '<!-- wp:group {"style":{"spacing":{"padding":{"top":"var:preset|spacing|50"}}}} --><div class="wp-block-group" style="padding-top:var(--wp--preset--spacing--50); color: #000;"><p>a < b</p></div><!-- /wp:group -->',
		);

		foreach ( $reserializes as $label => $content ) {
			$result = $this->propose_content_for( $content );

			$this->assertIsArray( $result, sprintf( 'A post whose %s kses only re-serializes should accept a content change.', $label ) );
			$this->assertSame( 1, $result['item_count'], $label );
		}

		$post_id = $this->make_post();

		// `<script></script>` is a value kses reduces to nothing.
		$blanks = array(
			array( 'title', '   ' ),
			array( 'content', '   ' ),
			array( 'content', '<script></script>' ),
			array( 'content', " <script></script>\n" ),
		);

		foreach ( $blanks as $case ) {
			$result = $this->propose(
				array(
					array(
						'post_id' => $post_id,
						'field'   => $case[0],
						'value'   => $case[1],
					),
				)
			);

			$this->assertWPError( $result, $case[0] . ': ' . $case[1] );
			$this->assertSame( 'workspace_post_change_empty', $result->get_error_code(), $case[0] . ': ' . $case[1] );
		}

		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $post_id,
					'field'   => 'excerpt',
					'value'   => '',
				),
			)
		);

		$this->assertSame( '', $proposal['items'][0]['value'] );
		$this->assertSame( 1, $this->execute( $proposal )->get_data()['updated'] );
		$this->assertSame( '', get_post( $post_id )->post_excerpt, 'An empty excerpt is allowed.' );
	}

	/**
	 * A post saved by a save hook keeps its own columns while another post's field is written.
	 *
	 * @since 1.6.0
	 */
	public function test_a_post_another_hook_updates_during_the_write_keeps_its_own_columns(): void {
		$target_content = '<p>Watch:</p><iframe src="https://example.com/embed"></iframe>';
		$target_excerpt = 'Excerpt with <iframe src="https://example.com/e"></iframe> inside';

		$target = $this->make_post();
		$this->set_raw( $target, 'post_content', $target_content );
		$this->set_raw( $target, 'post_excerpt', $target_excerpt );

		$other_content = '<!-- wp:paragraph --><p>Other content.</p><!-- /wp:paragraph -->';
		$other         = $this->make_post(
			array(
				'post_title'   => 'Other title',
				'post_excerpt' => 'Other excerpt',
				'post_content' => $other_content,
			)
		);

		$proposal = $this->store_changes(
			array(
				array(
					'post_id' => $target,
					'field'   => 'title',
					'value'   => 'Target renamed',
				),
			)
		);

		$updated = false;
		$touch   = static function ( $post_id ) use ( &$updated, $target, $other ) {
			if ( $updated || $target !== (int) $post_id ) {
				return;
			}

			$updated = true;

			wp_update_post(
				array(
					'ID'         => $other,
					'post_title' => 'Other renamed',
				)
			);
		};

		add_action( 'save_post', $touch );

		// Without `unfiltered_html`, every column goes through kses on save.
		$deny = static function ( $allcaps ) {
			$allcaps['unfiltered_html'] = false;

			return $allcaps;
		};

		add_filter( 'user_has_cap', $deny );
		kses_init_filters();

		try {
			$data = $this->execute( $proposal )->get_data();
		} finally {
			kses_remove_filters();
			remove_filter( 'user_has_cap', $deny );
			remove_action( 'save_post', $touch );
		}

		$this->assertTrue( $updated, 'The save hook should have updated the other post.' );
		$this->assertSame( 1, $data['updated'] );

		$other_post = get_post( $other );
		$this->assertSame( 'Other renamed', $other_post->post_title );
		$this->assertSame( 'Other excerpt', $other_post->post_excerpt, 'The other post keeps its own excerpt.' );
		$this->assertSame( $other_content, $other_post->post_content, 'The other post keeps its own content.' );

		$target_post = get_post( $target );
		$this->assertSame( 'Target renamed', $target_post->post_title );
		$this->assertSame( $target_content, $target_post->post_content, 'The written post\'s content survives byte for byte.' );
		$this->assertSame( $target_excerpt, $target_post->post_excerpt, 'The written post\'s excerpt survives byte for byte.' );
	}

	/**
	 * Reads a post's raw content inside a turn, as the model does before proposing new content.
	 *
	 * @since 1.6.0
	 *
	 * @param int $post_id The post ID.
	 */
	private function read_raw( int $post_id ): void {
		$result = wp_get_ability( 'ai/read-content-bodies' )->execute(
			array(
				'ids' => array( $post_id ),
				'raw' => true,
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'content_raw', $result['posts'][0] );
	}

	/**
	 * Content proposed after the post changed since the model read it is refused; content proposed from an
	 * unchanged read, or with no read this turn, is accepted; and a read from an earlier turn does not carry
	 * over.
	 *
	 * @since 1.6.0
	 */
	public function test_content_is_refused_only_when_the_post_changed_since_it_was_read_this_turn(): void {
		$changed = $this->make_post();

		Turn_Context::enter( self::CONVERSATION, get_current_user_id() );

		try {
			$this->read_raw( $changed );

			// Someone saves the post between the read and the proposal.
			$this->set_raw( $changed, 'post_content', '<!-- wp:paragraph --><p>Edited by a person.</p><!-- /wp:paragraph -->' );

			$result = wp_get_ability( Propose_Post_Changes::ABILITY )->execute(
				array(
					'items' => array(
						array(
							'post_id' => $changed,
							'field'   => 'content',
							'value'   => '<!-- wp:paragraph --><p>Rewritten.</p><!-- /wp:paragraph -->',
						),
					),
				)
			);
		} finally {
			Turn_Context::leave();
		}

		$this->assertWPError( $result );
		$this->assertSame( 'workspace_post_change_content_changed', $result->get_error_code() );

		$read     = $this->make_post();
		$not_read = $this->make_post();

		Turn_Context::enter( self::CONVERSATION, get_current_user_id() );

		try {
			$this->read_raw( $read );

			$result = wp_get_ability( Propose_Post_Changes::ABILITY )->execute(
				array(
					'items' => array(
						array(
							'post_id' => $read,
							'field'   => 'content',
							'value'   => '<!-- wp:paragraph --><p>Rewritten.</p><!-- /wp:paragraph -->',
						),
						array(
							'post_id' => $not_read,
							'field'   => 'content',
							'value'   => '<!-- wp:paragraph --><p>Also rewritten.</p><!-- /wp:paragraph -->',
						),
					),
				)
			);
		} finally {
			Turn_Context::leave();
		}

		$this->assertIsArray( $result, 'A post read this turn and unchanged since, and one not read at all, can both be proposed.' );
		$this->assertSame( 2, $result['item_count'] );

		// A read from an earlier turn does not carry over.
		$this->set_raw( $read, 'post_content', '<!-- wp:paragraph --><p>Edited later.</p><!-- /wp:paragraph -->' );

		$later = $this->propose(
			array(
				array(
					'post_id' => $read,
					'field'   => 'content',
					'value'   => '<!-- wp:paragraph --><p>Rewritten again.</p><!-- /wp:paragraph -->',
				),
			)
		);

		$this->assertIsArray( $later );
	}
}
