<?php
/**
 * Integration tests for the shared content read check.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities\Utilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities\Utilities;

use WP_UnitTestCase;
use WordPress\AI\Abilities\Utilities\Content_Access;

/**
 * Content_Access test case.
 *
 * @covers \WordPress\AI\Abilities\Utilities\Content_Access
 *
 * @since x.x.x
 */
class Content_AccessTest extends WP_UnitTestCase {

	/**
	 * Exposes post and page, and registers a type that is not exposed.
	 *
	 * @since x.x.x
	 */
	public function setUp(): void {
		parent::setUp();

		get_post_type_object( 'post' )->show_in_abilities = true;
		get_post_type_object( 'page' )->show_in_abilities = true;

		register_post_type( 'wpai_hidden', array( 'public' => true ) );
	}

	/**
	 * Restores the post types.
	 *
	 * @since x.x.x
	 */
	public function tearDown(): void {
		unregister_post_type( 'wpai_hidden' );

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
	 * Tests that a published post is readable.
	 *
	 * @since x.x.x
	 */
	public function test_can_read_published_post(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->assertTrue( Content_Access::can_read( get_post( $post_id ) ) );
		$this->assertArrayHasKey( 'post', Content_Access::exposed_post_types() );
	}

	/**
	 * Tests that a type without show_in_abilities is refused.
	 *
	 * @since x.x.x
	 */
	public function test_cannot_read_type_without_show_in_abilities(): void {
		$post_id = self::factory()->post->create( array( 'post_type' => 'wpai_hidden' ) );

		$this->assertFalse( Content_Access::can_read( get_post( $post_id ) ) );
		$this->assertArrayNotHasKey( 'wpai_hidden', Content_Access::exposed_post_types() );
	}

	/**
	 * Tests that a private post needs read_post.
	 *
	 * @since x.x.x
	 */
	public function test_private_post_needs_read_post(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$post    = get_post( $post_id );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( Content_Access::can_read( $post ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( Content_Access::can_read( $post ) );
	}

	/**
	 * Tests that a draft is readable by its author only.
	 *
	 * @since x.x.x
	 */
	public function test_draft_readable_by_author_only(): void {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$other_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post      = get_post(
			self::factory()->post->create(
				array(
					'post_status' => 'draft',
					'post_author' => $author_id,
				)
			)
		);

		wp_set_current_user( $other_id );
		$this->assertFalse( Content_Access::can_read( $post ) );

		wp_set_current_user( $author_id );
		$this->assertTrue( Content_Access::can_read( $post ) );
	}

	/**
	 * Tests that resolve() keeps order and drops missing and unreadable posts.
	 *
	 * @since x.x.x
	 */
	public function test_resolve_keeps_order_drops_missing_and_unreadable(): void {
		$first  = self::factory()->post->create( array( 'post_title' => 'First' ) );
		$second = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Second',
			)
		);
		$hidden = self::factory()->post->create( array( 'post_type' => 'wpai_hidden' ) );

		$result = Content_Access::resolve( array( $second, 999999, $hidden, $first ), 5 );

		$this->assertSame(
			array(
				array(
					'id'     => $second,
					'title'  => 'Second',
					'type'   => 'page',
					'status' => 'publish',
				),
				array(
					'id'     => $first,
					'title'  => 'First',
					'type'   => 'post',
					'status' => 'publish',
				),
			),
			$result['posts']
		);
		$this->assertSame(
			array(
				array(
					'id'     => 999999,
					'reason' => 'not-found',
				),
				array(
					'id'     => $hidden,
					'reason' => 'unavailable',
				),
			),
			$result['dropped']
		);
	}

	/**
	 * Tests that resolve() de-duplicates, drops zeros and truncates.
	 *
	 * @since x.x.x
	 */
	public function test_resolve_dedupes_and_truncates(): void {
		$ids = self::factory()->post->create_many( 6 );

		$result = Content_Access::resolve( array( $ids[0], $ids[0], 0, $ids[1], $ids[2], $ids[3], $ids[4], $ids[5] ), 5 );

		$this->assertSame( array_slice( $ids, 0, 5 ), wp_list_pluck( $result['posts'], 'id' ) );
		$this->assertSame( array(), $result['dropped'] );
	}

	/**
	 * Tests that titles are flattened to one line.
	 *
	 * @since x.x.x
	 */
	public function test_flatten_title_single_line(): void {
		$this->assertSame( 'A B', Content_Access::flatten_title( "A\n\nB" ) );
		$this->assertSame( 201, mb_strlen( Content_Access::flatten_title( str_repeat( 'a', 300 ) ) ) );
	}
}
