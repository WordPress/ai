<?php
/**
 * Integration tests for the AI Workspace turn context.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace;

use WP_UnitTestCase;
use WordPress\AI\Experiments\AI_Workspace\Conversation_Store;
use WordPress\AI\Experiments\AI_Workspace\Tool_Selector;
use WordPress\AI\Experiments\AI_Workspace\Turn_Context;

/**
 * Turn_Context test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Experiments\AI_Workspace\Turn_Context
 */
class Turn_ContextTest extends WP_UnitTestCase {

	/**
	 * Resets the static context.
	 *
	 * @since x.x.x
	 */
	public function tear_down(): void {
		Turn_Context::leave();
		parent::tear_down();
	}

	/**
	 * Scope is recorded; only unique positive integer IDs are kept.
	 *
	 * @since x.x.x
	 */
	public function test_enter_records_scope_and_ids(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		Turn_Context::enter( 'c1', $user_id, Tool_Selector::SCOPE_GENERAL, array( 3, '7', 3, 0, -5, 'abc' ) );

		$this->assertSame( Tool_Selector::SCOPE_GENERAL, Turn_Context::get_scope() );
		$this->assertSame( array( 3, 7 ), Turn_Context::get_context_post_ids() );
	}

	/**
	 * Only an active general turn is restricted.
	 *
	 * @since x.x.x
	 */
	public function test_is_restricted_only_in_general(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$this->assertFalse( Turn_Context::is_restricted() );

		Turn_Context::enter( 'c1', $user_id );
		$this->assertSame( Tool_Selector::SCOPE_SITE, Turn_Context::get_scope() );
		$this->assertFalse( Turn_Context::is_restricted() );

		Turn_Context::leave();
		Turn_Context::enter( 'c1', $user_id, Tool_Selector::SCOPE_GENERAL );
		$this->assertTrue( Turn_Context::is_restricted() );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertFalse( Turn_Context::is_restricted() );
		$this->assertSame( '', Turn_Context::get_scope() );
		$this->assertSame( array(), Turn_Context::get_context_post_ids() );
	}

	/**
	 * Picks removed by another request are dropped, even with the chat's meta cached here.
	 *
	 * @since x.x.x
	 */
	public function test_context_ids_follow_picks_removed_elsewhere(): void {
		global $wpdb;

		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$store = new Conversation_Store();
		$store->save(
			array(
				'id'                              => 'c1',
				'user_id'                         => $user_id,
				'scope'                           => Tool_Selector::SCOPE_GENERAL,
				Conversation_Store::CONTEXT_POSTS => array( 3, 7 ),
			)
		);

		Turn_Context::enter( 'c1', $user_id, Tool_Selector::SCOPE_GENERAL, array( 3, 7 ) );
		$this->assertSame( array( 3, 7 ), Turn_Context::get_context_post_ids() );

		$chat = get_page_by_path( 'c1', OBJECT, Conversation_Store::POST_TYPE );
		get_post_meta( $chat->ID );

		// Written as another request would, leaving this request's meta cache stale.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulates another request's write.
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => wp_json_encode( array( Conversation_Store::CONTEXT_POSTS => array( 7 ) ) ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			array(
				'post_id'  => $chat->ID,
				'meta_key' => Conversation_Store::STATE_META,
			)
		);

		$this->assertSame( array( 7 ), Turn_Context::get_context_post_ids() );
	}

	/**
	 * Leaving clears scope and IDs.
	 *
	 * @since x.x.x
	 */
	public function test_leave_resets_scope_and_ids(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		Turn_Context::enter( 'c1', $user_id, Tool_Selector::SCOPE_GENERAL, array( 7 ) );
		Turn_Context::leave();

		$this->assertSame( '', Turn_Context::get_scope() );
		$this->assertSame( array(), Turn_Context::get_context_post_ids() );
		$this->assertFalse( Turn_Context::is_restricted() );
	}
}
