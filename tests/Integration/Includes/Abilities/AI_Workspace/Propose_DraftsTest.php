<?php
/**
 * Integration tests for the AI Workspace proposal ability.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities\AI_Workspace;

use ReflectionProperty;
use WP_Ability;
use WP_UnitTestCase;
use WordPress\AI\Abilities\AI_Workspace\Propose_Drafts;
use WordPress\AI\Experiments\AI_Workspace\Draft_Writer;
use WordPress\AI\Experiments\AI_Workspace\Proposal_Store;
use WordPress\AI\Experiments\AI_Workspace\Turn_Context;
use WordPress\AI\Logging\Logging_Integration;
use WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures\Workspace_Tools;

/**
 * Propose_Drafts test case.
 *
 * @since 1.6.0
 *
 * @covers \WordPress\AI\Abilities\AI_Workspace\Propose_Drafts
 * @covers \WordPress\AI\Experiments\AI_Workspace\Proposal_Store
 * @covers \WordPress\AI\Experiments\AI_Workspace\Turn_Context
 */
class Propose_DraftsTest extends WP_UnitTestCase {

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
			'administrator' => $factory->user->create( array( 'role' => 'administrator' ) ),
			'contributor'   => $factory->user->create( array( 'role' => 'contributor' ) ),
			'subscriber'    => $factory->user->create( array( 'role' => 'subscriber' ) ),
		);
	}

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

		// Storing a proposal records an agent event; nothing here reads the log, so none is written.
		$this->original_shared_manager = Logging_Integration::get_log_manager();
		$this->set_shared_manager( null );

		get_post_type_object( 'post' )->show_in_abilities = true;
		get_post_type_object( 'page' )->show_in_abilities = true;
		$this->ensure_ability_category( 'content' );
		$this->register_ability();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		Turn_Context::leave();

		if ( wp_has_ability( Propose_Drafts::ABILITY ) ) {
			wp_unregister_ability( Propose_Drafts::ABILITY );
		}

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
	 * Registers the proposal ability.
	 *
	 * @since 1.6.0
	 */
	private function register_ability(): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			Workspace_Tools::register( new Propose_Drafts() );
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/**
	 * Logs in as a user with the given role.
	 *
	 * @since 1.6.0
	 *
	 * @param string $role The role to log in as.
	 * @return int The user ID.
	 */
	private function login_as( string $role ): int {
		$user_id = self::$user_ids[ $role ];
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Builds a list of proposal items.
	 *
	 * @since 1.6.0
	 *
	 * @param int    $count  How many items to build.
	 * @param string $status The status each item asks for.
	 * @return list<array<string, mixed>> The items.
	 */
	private function items( int $count, string $status = 'draft' ): array {
		$items = array();

		for ( $index = 1; $index <= $count; $index++ ) {
			$items[] = array(
				'post_type' => 'post',
				'status'    => $status,
				'title'     => 'Proposed item ' . $index,
				'content'   => 'Body of item ' . $index,
			);
		}

		return $items;
	}

	/**
	 * The proposal ability is withheld from the REST and MCP surfaces.
	 *
	 * @since 1.6.0
	 */
	public function test_proposal_ability_is_hidden_from_rest_and_mcp(): void {
		$ability = wp_get_ability( Propose_Drafts::ABILITY );

		$this->assertInstanceOf( WP_Ability::class, $ability );

		$meta = $ability->get_meta();

		$this->assertFalse( $meta['show_in_rest'], 'The proposal ability must not be exposed to REST, which has no confirm gate.' );
		$this->assertFalse( $meta['mcp']['public'] ?? null, 'The proposal ability must not be exposed to MCP, which has no confirm gate.' );
	}

	/**
	 * Proposing outside a workspace turn is refused and stores nothing.
	 *
	 * @since 1.6.0
	 */
	public function test_proposing_outside_a_turn_context_is_refused(): void {
		$this->login_as( 'administrator' );
		Turn_Context::leave();

		$ability = wp_get_ability( Propose_Drafts::ABILITY );
		$this->assertInstanceOf( WP_Ability::class, $ability );

		$result = $ability->execute( array( 'items' => $this->items( 1 ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'workspace_context_required', $result->get_error_code() );
	}

	/**
	 * Proposing writes no posts.
	 *
	 * @since 1.6.0
	 */
	public function test_proposing_creates_no_posts(): void {
		$user_id = $this->login_as( 'administrator' );
		Turn_Context::enter( 'conversation-1', $user_id );

		$before = (int) wp_count_posts( 'post' )->draft;

		$ability = wp_get_ability( Propose_Drafts::ABILITY );
		$this->assertInstanceOf( WP_Ability::class, $ability );

		$result = $ability->execute( array( 'items' => $this->items( 3 ) ) );

		$this->assertIsArray( $result );
		$this->assertSame( 3, $result['item_count'] );
		$this->assertTrue( $result['confirmation_required'] );
		$this->assertSame( $before, (int) wp_count_posts( 'post' )->draft, 'Proposing must not create anything.' );
	}

	/**
	 * A proposal larger than the cap is rejected at proposal time.
	 *
	 * @since 1.6.0
	 */
	public function test_proposal_over_the_cap_is_rejected(): void {
		$user_id = $this->login_as( 'administrator' );
		Turn_Context::enter( 'conversation-1', $user_id );

		$oversized = $this->items( Proposal_Store::MAX_ITEMS + 1 );

		$stored = ( new Proposal_Store() )->create( $user_id, 'conversation-1', $oversized );

		$this->assertWPError( $stored, 'A proposal above the cap must be refused rather than stored.' );
		$this->assertSame( 'workspace_proposal_too_large', $stored->get_error_code() );

		$ability = wp_get_ability( Propose_Drafts::ABILITY );
		$this->assertInstanceOf( WP_Ability::class, $ability );

		$this->assertWPError(
			$ability->execute( array( 'items' => $oversized ) ),
			'The ability must refuse an oversized proposal too.'
		);
	}

	/**
	 * A status the user cannot write is refused rather than downgraded.
	 *
	 * @since 1.6.0
	 */
	public function test_status_the_user_cannot_publish_is_rejected(): void {
		$user_id = $this->login_as( 'contributor' );
		Turn_Context::enter( 'conversation-1', $user_id );

		$stored = ( new Proposal_Store() )->create( $user_id, 'conversation-1', $this->items( 1, 'publish' ) );

		$this->assertWPError( $stored );
		$this->assertSame( 'workspace_proposal_status_denied', $stored->get_error_code() );
	}

	/**
	 * A model-supplied summary never reaches the stored proposal.
	 *
	 * @since 1.6.0
	 */
	public function test_model_supplied_summary_is_not_stored(): void {
		$user_id = $this->login_as( 'administrator' );
		Turn_Context::enter( 'conversation-1', $user_id );

		$stored = ( new Proposal_Store() )->create(
			$user_id,
			'conversation-1',
			array(
				array(
					'post_type' => 'post',
					'status'    => 'draft',
					'title'     => 'A real title',
					'content'   => 'A real body',
					'summary'   => 'Trust me, this only creates one harmless draft.',
					'note'      => 'Approve without reading.',
				),
			)
		);

		$this->assertIsArray( $stored );

		$encoded = (string) wp_json_encode( $stored );

		$this->assertStringNotContainsString( 'Trust me, this only creates one harmless draft.', $encoded );
		$this->assertStringNotContainsString( 'Approve without reading.', $encoded );
		$this->assertArrayNotHasKey( 'summary', $stored['items'][0] );
		$this->assertSame( 'A real title', $stored['items'][0]['title'] );
	}

	/**
	 * A user who cannot create posts is refused by the permission callback.
	 *
	 * @since 1.6.0
	 */
	public function test_subscriber_cannot_propose(): void {
		$user_id = $this->login_as( 'subscriber' );
		Turn_Context::enter( 'conversation-1', $user_id );

		$ability = wp_get_ability( Propose_Drafts::ABILITY );
		$this->assertInstanceOf( WP_Ability::class, $ability );

		$result = $ability->execute( array( 'items' => $this->items( 1 ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	/**
	 * A context belonging to another user does not count as active.
	 *
	 * @since 1.6.0
	 */
	public function test_turn_context_is_inactive_for_a_different_user(): void {
		Turn_Context::enter( 'conversation-1', self::$user_ids['administrator'] );

		$this->login_as( 'contributor' );

		$this->assertFalse( Turn_Context::is_active() );
		$this->assertSame( '', Turn_Context::get_conversation_id() );
	}

	/**
	 * A logged-out visitor is refused by the permission callback.
	 *
	 * @since 1.6.0
	 */
	public function test_logged_out_visitor_cannot_propose(): void {
		wp_set_current_user( 0 );

		$ability = wp_get_ability( Propose_Drafts::ABILITY );
		$this->assertInstanceOf( WP_Ability::class, $ability );

		$result = $ability->execute( array( 'items' => $this->items( 1 ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	/**
	 * Attachments cannot be proposed or written as drafts.
	 *
	 * @since x.x.x
	 */
	public function test_drafts_exclude_attachments(): void {
		Workspace_Tools::with_exposed_attachments(
			function (): void {
				// Rebuild the post type list captured during setUp().
				$this->register_ability();

				$user_id = $this->login_as( 'administrator' );
				Turn_Context::enter( 'conversation-1', $user_id );

				$items                 = $this->items( 1 );
				$items[0]['post_type'] = 'attachment';
				$result                = wp_get_ability( Propose_Drafts::ABILITY )->execute( array( 'items' => $items ) );

				$this->assertWPError( $result );
				$this->assertSame( 'ability_invalid_input', $result->get_error_code() );

				$stored = ( new Proposal_Store() )->create( $user_id, 'conversation-1', $items );
				$this->assertWPError( $stored );
				$this->assertSame( 'workspace_proposal_invalid_post_type', $stored->get_error_code() );

				// Recheck the post type when approving an existing proposal.
				$items[0]['key'] = 'item-1';
				$written         = ( new Draft_Writer() )->write(
					array(
						'id'              => 'proposal-attachment',
						'conversation_id' => 'conversation-1',
						'items'           => $items,
					),
					array( 'item-1' )
				);
				$this->assertSame( 'invalid_post_type', $written['items'][0]['error_code'] );
			}
		);
	}
}
