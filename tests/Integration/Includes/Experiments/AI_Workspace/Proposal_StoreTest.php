<?php
/**
 * Integration tests for the AI Workspace proposal store.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace;

use ReflectionProperty;
use WP_UnitTestCase;
use WordPress\AI\Abilities\AI_Workspace\Propose_Drafts;
use WordPress\AI\Abilities\AI_Workspace\Propose_Post_Changes;
use WordPress\AI\Abilities\AI_Workspace\Propose_Site_Identity;
use WordPress\AI\Abilities\AI_Workspace\Propose_Template;
use WordPress\AI\Experiments\AI_Workspace\Agent_Audit;
use WordPress\AI\Experiments\AI_Workspace\Draft_Writer;
use WordPress\AI\Experiments\AI_Workspace\Post_Field_Writer;
use WordPress\AI\Experiments\AI_Workspace\Proposal_Store;
use WordPress\AI\Experiments\AI_Workspace\Site_Identity_Writer;
use WordPress\AI\Experiments\AI_Workspace\Template_Writer;
use WordPress\AI\Logging\Logging_Integration;
use WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures\Test_Update_Kind;
use WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures\Workspace_Tools;

/**
 * Proposal_Store test case.
 *
 * @since 1.6.0
 *
 * @covers \WordPress\AI\Experiments\AI_Workspace\Proposal_Store
 */
class Proposal_StoreTest extends WP_UnitTestCase {

	/**
	 * The conversation proposals here belong to.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const CONVERSATION = 'store-conversation';

	/**
	 * The proposing user.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	private int $user_id = 0;

	/**
	 * Manager the logging integration held before the test replaced it.
	 *
	 * @since 1.6.0
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager|null
	 */
	private $original_shared_manager = null;

	/**
	 * Set up test case.
	 *
	 * @since 1.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		// The store reports a dropped kind once per request.
		$reported = new ReflectionProperty( Proposal_Store::class, 'reported_kinds' );
		$reported->setAccessible( true );
		$reported->setValue( null, array() );

		// Storing a proposal records an agent event; nothing here reads the log, so none is written.
		$this->original_shared_manager = Logging_Integration::get_log_manager();
		$this->set_shared_manager( null );

		get_post_type_object( 'post' )->show_in_abilities = true;
		get_post_type_object( 'page' )->show_in_abilities = true;

		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user_id );
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		remove_all_filters( 'wpai_workspace_proposal_kinds' );
		remove_all_filters( 'wpai_workspace_write_proposals_enabled' );
		Test_Update_Kind::unregister_ability();

		foreach ( array( Propose_Drafts::ABILITY, Propose_Template::ABILITY, Propose_Post_Changes::ABILITY, Propose_Site_Identity::ABILITY ) as $ability_name ) {
			if ( ! wp_has_ability( $ability_name ) ) {
				continue;
			}

			wp_unregister_ability( $ability_name );
		}

		$object = get_post_type_object( 'post' );

		if ( $object ) {
			// Unsetting a property WordPress 7.2 declares leaves it uninitialized, so restore the default.
			if ( property_exists( \WP_Post_Type::class, 'show_in_abilities' ) ) {
				$object->show_in_abilities = true;
			} else {
				unset( $object->show_in_abilities );
			}
		}

		wp_set_current_user( 0 );

		$this->set_shared_manager( $this->original_shared_manager );

		parent::tearDown();
	}

	/**
	 * Replaces the manager the logging integration shares.
	 *
	 * @since 1.6.0
	 *
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager|null $manager Manager, or null for a disabled experiment.
	 */
	private function set_shared_manager( ?\WordPress\AI\Logging\AI_Request_Log_Manager $manager ): void {
		$property = new ReflectionProperty( Logging_Integration::class, 'log_manager' );
		$property->setAccessible( true );
		$property->setValue( null, $manager );
	}

	/**
	 * Stores a test-kind proposal with two items.
	 *
	 * @since 1.6.0
	 *
	 * @param \WordPress\AI\Experiments\AI_Workspace\Proposal_Store $store The store.
	 * @return array<string, mixed> The proposal.
	 */
	private function store_test_proposal( Proposal_Store $store ): array {
		$proposal = $store->create(
			$this->user_id,
			self::CONVERSATION,
			array( array( 'value' => 'First' ), array( 'value' => 'Second' ) ),
			Test_Update_Kind::KIND
		);

		$this->assertIsArray( $proposal );

		return $proposal;
	}

	/**
	 * Returns one valid draft item.
	 *
	 * @since 1.6.0
	 *
	 * @return list<array<string, string>> The items.
	 */
	private function draft_items(): array {
		return array(
			array(
				'post_type' => 'post',
				'status'    => 'draft',
				'title'     => 'T',
				'content'   => 'Body',
			),
		);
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
		return Proposal_Store::LOCK_PREFIX . md5( $this->user_id . '|' . $proposal_id );
	}

	/**
	 * A filter that returns something other than kinds cannot break the store.
	 *
	 * @since 1.6.0
	 */
	public function test_a_malformed_kinds_filter_is_ignored_item_by_item(): void {
		add_filter(
			'wpai_workspace_proposal_kinds',
			static function ( $kinds ) {
				$kinds[] = 'not a kind';

				return $kinds;
			}
		);

		$this->assertSame( array( Draft_Writer::KIND, Template_Writer::KIND, Post_Field_Writer::KIND, Site_Identity_Writer::KIND ), array_keys( ( new Proposal_Store() )->kinds() ) );

		add_filter( 'wpai_workspace_proposal_kinds', '__return_false' );

		$this->assertSame( array(), ( new Proposal_Store() )->kinds() );
	}

	/**
	 * A kind whose ability is destructive is dropped, with a notice.
	 *
	 * @since x.x.x
	 */
	public function test_kind_with_destructive_ability_is_dropped(): void {
		$this->setExpectedIncorrectUsage( 'wpai_workspace_proposal_kinds' );

		( new Test_Update_Kind() )->add_to_stores();
		Test_Update_Kind::register_ability(
			array(
				'readonly'    => false,
				'destructive' => true,
				'open_world'  => false,
			)
		);

		$this->assertArrayNotHasKey( Test_Update_Kind::KIND, ( new Proposal_Store() )->kinds() );
		$this->assertNotContains( Test_Update_Kind::ABILITY, ( new Proposal_Store() )->proposal_abilities() );
	}

	/**
	 * A kind whose ability is open-world is dropped, with a notice.
	 *
	 * @since x.x.x
	 */
	public function test_kind_with_open_world_ability_is_dropped(): void {
		$this->setExpectedIncorrectUsage( 'wpai_workspace_proposal_kinds' );

		( new Test_Update_Kind() )->add_to_stores();
		Test_Update_Kind::register_ability(
			array(
				'readonly'    => false,
				'destructive' => false,
				'open_world'  => true,
			)
		);

		$this->assertArrayNotHasKey( Test_Update_Kind::KIND, ( new Proposal_Store() )->kinds() );
	}

	/**
	 * A kind whose ability does not declare both safe annotations is dropped, with a notice.
	 *
	 * @since x.x.x
	 *
	 * @dataProvider data_unannotated_abilities
	 *
	 * @param array<string, bool> $annotations The ability annotations.
	 */
	public function test_kind_with_missing_annotations_is_dropped( array $annotations ): void {
		$this->setExpectedIncorrectUsage( 'wpai_workspace_proposal_kinds' );

		( new Test_Update_Kind() )->add_to_stores();
		Test_Update_Kind::register_ability( $annotations );

		$this->assertArrayNotHasKey( Test_Update_Kind::KIND, ( new Proposal_Store() )->kinds() );
	}

	/**
	 * Annotation sets missing one or both safe flags.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, array{0: array<string, bool>}>
	 */
	public function data_unannotated_abilities(): array {
		return array(
			'no annotations'      => array( array() ),
			'only readonly'       => array( array( 'readonly' => false ) ),
			'destructive omitted' => array( array( 'open_world' => false ) ),
			'open_world omitted'  => array( array( 'destructive' => false ) ),
		);
	}

	/**
	 * A kind whose ability is not registered yet is kept.
	 *
	 * @since x.x.x
	 */
	public function test_kind_with_unregistered_ability_is_kept(): void {
		( new Test_Update_Kind() )->add_to_stores();

		$this->assertArrayHasKey( Test_Update_Kind::KIND, ( new Proposal_Store() )->kinds() );
	}

	/**
	 * The built-in kinds pass the annotation gate once their abilities are registered.
	 *
	 * @since x.x.x
	 */
	public function test_built_in_kinds_all_pass(): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			foreach ( array( new Propose_Drafts(), new Propose_Template(), new Propose_Post_Changes(), new Propose_Site_Identity() ) as $ability ) {
				if ( wp_has_ability( $ability::ABILITY ) ) {
					continue;
				}

				Workspace_Tools::register( $ability );
			}
		} finally {
			array_pop( $wp_current_filter );
		}

		$this->assertSame(
			array( Draft_Writer::KIND, Template_Writer::KIND, Post_Field_Writer::KIND, Site_Identity_Writer::KIND ),
			array_keys( ( new Proposal_Store() )->kinds() )
		);
	}

	/**
	 * Turning write proposals off leaves the update kinds out, and only them (R8).
	 *
	 * @since 1.6.0
	 */
	public function test_write_gate_leaves_update_kinds_out(): void {
		( new Test_Update_Kind() )->add_to_stores();
		add_filter( 'wpai_workspace_write_proposals_enabled', '__return_false' );

		$store = new Proposal_Store();

		$this->assertSame( array( Draft_Writer::KIND, Template_Writer::KIND ), array_keys( $store->kinds() ) );
		$this->assertNotContains( Test_Update_Kind::ABILITY, $store->proposal_abilities() );

		$refused = $store->create( $this->user_id, self::CONVERSATION, array( array( 'value' => 'x' ) ), Test_Update_Kind::KIND );

		$this->assertWPError( $refused );
		$this->assertSame( 'workspace_proposal_invalid_kind', $refused->get_error_code() );

		remove_all_filters( 'wpai_workspace_proposal_kinds' );
		( new Test_Update_Kind( false ) )->add_to_stores();

		$this->assertArrayHasKey( Test_Update_Kind::KIND, ( new Proposal_Store() )->kinds(), 'The gate never removes a kind that only creates things.' );
	}

	/**
	 * The client's copy of the proposal abilities matches the server's list.
	 *
	 * @since 1.6.0
	 */
	public function test_client_proposal_abilities_match_the_server(): void {
		$source = file_get_contents( dirname( __DIR__, 5 ) . '/src/experiments/ai-workspace/utils/proposal.ts' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local source file.

		$this->assertIsString( $source );
		$this->assertSame( 1, preg_match( '/export const PROPOSAL_ABILITIES = \[(.*?)\];/s', $source, $match ), 'The client list must still be declared as a literal.' );

		preg_match_all( "/'([^']+)'/", $match[1], $names );

		$this->assertSame( ( new Proposal_Store() )->proposal_abilities(), $names[1] );
	}

	/**
	 * An expired proposal is still found within the grace, and `get()` still refuses it.
	 *
	 * @since 1.6.0
	 */
	public function test_expired_proposal_is_found_within_the_grace(): void {
		$store    = new Proposal_Store();
		$proposal = $store->create( $this->user_id, self::CONVERSATION, $this->draft_items() );

		$proposal['expires'] = time() - 1;
		$store->save( $proposal );

		$found = $store->find( $proposal['id'], $this->user_id );

		$this->assertIsArray( $found );
		$this->assertTrue( $store->is_expired( $found ) );
		$this->assertNull( $store->get( $proposal['id'], $this->user_id ) );
		$this->assertNull( $store->find( $proposal['id'], $this->user_id ), 'Reading it through get() deletes it.' );
	}

	/**
	 * A proposal still executing after the lock window reads as failed, with its partial results.
	 *
	 * @since 1.6.0
	 */
	public function test_executing_past_the_window_reads_as_failed(): void {
		( new Test_Update_Kind() )->add_to_stores();

		$store    = new Proposal_Store();
		$proposal = $this->store_test_proposal( $store );

		$proposal['status']          = 'executing';
		$proposal['executing_since'] = time() - Proposal_Store::LOCK_TTL - 1;
		$proposal['results']         = array(
			array(
				'key'     => $proposal['items'][0]['key'],
				'outcome' => 'updated',
			),
		);
		$store->save( $proposal );

		$events = array();

		add_action(
			Agent_Audit::ACTION,
			static function ( string $operation, string $status, array $context ) use ( &$events ): void {
				$events[] = array( $operation, $status, $context['error_code'] ?? '' );
			},
			10,
			3
		);

		$found = $store->find( $proposal['id'], $this->user_id );

		$this->assertSame( 'failed', $found['status'] );
		$this->assertCount( 1, $found['results'] );
		$this->assertSame( 'failed', $store->get( $proposal['id'], $this->user_id )['status'] );
		$this->assertSame(
			array( array( 'proposal_failed', 'error', 'workspace_proposal_interrupted' ) ),
			$events,
			'The interruption is recorded once, by the first read past the window.'
		);
	}

	/**
	 * A proposal executing inside the window is still executing.
	 *
	 * @since 1.6.0
	 */
	public function test_executing_inside_the_window_stays_executing(): void {
		$store    = new Proposal_Store();
		$proposal = $store->create( $this->user_id, self::CONVERSATION, $this->draft_items() );

		$proposal['status']          = 'executing';
		$proposal['executing_since'] = time() - 10;
		$store->save( $proposal );

		$this->assertSame( 'executing', $store->find( $proposal['id'], $this->user_id )['status'] );
	}

	/**
	 * Only one claim on a proposal succeeds until it is released.
	 *
	 * @since 1.6.0
	 */
	public function test_claim_is_exclusive_until_released(): void {
		$store = new Proposal_Store();

		$this->assertTrue( $store->claim( 'proposal-a', $this->user_id ) );
		$this->assertFalse( $store->claim( 'proposal-a', $this->user_id ), 'A second claim must fail while the first holds.' );
		$this->assertTrue( $store->claim( 'proposal-b', $this->user_id ), 'Claims are per proposal.' );

		$store->release( 'proposal-a', $this->user_id );

		$this->assertFalse( get_option( $this->lock_name( 'proposal-a' ) ) );
		$this->assertTrue( $store->claim( 'proposal-a', $this->user_id ) );
	}

	/**
	 * A lock row another request inserted, unseen by this request's options cache, still blocks the claim.
	 */
	public function test_a_lock_row_written_outside_the_cache_blocks_the_claim(): void {
		global $wpdb;

		$store = new Proposal_Store();

		// Prime the cache with a miss, as a request that checked before the other one inserted would have.
		$this->assertFalse( get_option( $this->lock_name( 'proposal-a' ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulates the concurrent request's insert.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", $this->lock_name( 'proposal-a' ), 'running:' . time() ) );

		$this->assertFalse( $store->claim( 'proposal-a', $this->user_id ), 'An existing lock row must win whatever the cache says.' );
	}

	/**
	 * A claim older than the window is released, so a crash cannot hold it forever.
	 *
	 * @since 1.6.0
	 */
	public function test_a_stale_claim_is_released(): void {
		add_option( $this->lock_name( 'proposal-a' ), 'running:' . ( time() - Proposal_Store::LOCK_TTL - MINUTE_IN_SECONDS ), '', false );

		$this->assertTrue( ( new Proposal_Store() )->claim( 'proposal-a', $this->user_id ) );
	}

	/**
	 * A stale lock another request replaced after this one read it is left alone.
	 *
	 * @since 1.6.0
	 */
	public function test_a_stale_lock_replaced_before_the_delete_is_not_deleted(): void {
		global $wpdb;

		$name = $this->lock_name( 'proposal-a' );

		// A few seconds old, so it cannot be mistaken for a lock this request inserts.
		$fresh = 'running:' . ( time() - 5 );

		add_option( $name, 'running:' . ( time() - Proposal_Store::LOCK_TTL - MINUTE_IN_SECONDS ), '', false );

		$replaced = false;

		// Just before this request's delete runs, another request takes the lock.
		$replace = static function ( $query ) use ( &$replaced, $name, $fresh, $wpdb ) {
			if ( $replaced || ! is_string( $query ) || 0 !== stripos( ltrim( $query ), 'DELETE' ) || false === strpos( $query, $name ) ) {
				return $query;
			}

			$replaced = true;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulates the concurrent request's fresh lock.
			$wpdb->update( $wpdb->options, array( 'option_value' => $fresh ), array( 'option_name' => $name ) );

			return $query;
		};

		add_filter( 'query', $replace );

		try {
			$claimed = ( new Proposal_Store() )->claim( 'proposal-a', $this->user_id );
		} finally {
			remove_filter( 'query', $replace );
		}

		$this->assertTrue( $replaced, 'The stale lock should have been deleted by a query naming it.' );
		$this->assertFalse( $claimed, 'The other request holds the proposal now.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The lock row is read past the options cache.
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		$this->assertSame( $fresh, $held, 'The other request\'s fresh lock survives.' );
	}

	/**
	 * An edit goes back through the kind, keeping its key and its snapshot (R4, KTD4).
	 *
	 * @since 1.6.0
	 */
	public function test_edits_are_renormalized_keeping_key_and_snapshot(): void {
		( new Test_Update_Kind() )->add_to_stores();

		$store    = new Proposal_Store();
		$proposal = $this->store_test_proposal( $store );
		$key      = $proposal['items'][1]['key'];

		$edited = $store->apply_edits(
			$proposal,
			array(
				$key => array( 'value' => '  Edited  ' ),
			)
		);

		$this->assertIsArray( $edited );
		$this->assertSame( $proposal['items'][0], $edited['items'][0], 'An item without an edit is untouched.' );
		$this->assertSame( $key, $edited['items'][1]['key'] );
		$this->assertSame( 'Edited', $edited['items'][1]['value'], 'The edit is sanitized by the kind.' );
		$this->assertSame( Test_Update_Kind::SNAPSHOT, $edited['items'][1][ Test_Update_Kind::SNAPSHOT_FIELD ], 'The snapshot is the one taken at propose time.' );
	}

	/**
	 * Returns edits that are not just a new value.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{0: mixed}> The malformed edits.
	 */
	public function data_malformed_edits(): array {
		return array(
			'forged key'          => array(
				array(
					'key'   => 'forged-key',
					'value' => 'Edited',
				),
			),
			'forged snapshot'     => array(
				array(
					Test_Update_Kind::SNAPSHOT_FIELD => 'forged snapshot',
					'value'                          => 'Edited',
				),
			),
			'not a set of fields' => array( 'just a string' ),
		);
	}

	/**
	 * An edit that names anything but the value, or is not a set of fields, is refused (R4).
	 *
	 * @dataProvider data_malformed_edits
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $fields The edit for one item.
	 */
	public function test_a_malformed_edit_is_refused( $fields ): void {
		( new Test_Update_Kind() )->add_to_stores();

		$store    = new Proposal_Store();
		$proposal = $this->store_test_proposal( $store );

		$edited = $store->apply_edits( $proposal, array( $proposal['items'][1]['key'] => $fields ) );

		$this->assertWPError( $edited );
		$this->assertSame( 'workspace_proposal_invalid_edit', $edited->get_error_code() );
	}
}
