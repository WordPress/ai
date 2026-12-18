<?php
/**
 * Integration tests for the Posts utility ability data methods.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities\Utilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities\Utilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Utilities\Posts;

/**
 * Posts data-method test case.
 *
 * Exercises the shared `get_post_details()` / `get_post_terms()` methods that
 * back both the abilities and internal context building, independent of ability
 * registration.
 *
 * @covers \WordPress\AI\Abilities\Utilities\Posts
 *
 * @since 1.3.0
 */
class PostsTest extends WP_UnitTestCase {

	/**
	 * Tests get_post_details(): all fields by default, requested fields only, an empty author
	 * when the user is missing, and an error for a missing post.
	 *
	 * @since 1.3.0
	 */
	public function test_get_post_details(): void {
		$user_id = $this->factory->user->create( array( 'display_name' => 'Jane Doe' ) );
		$post_id = $this->factory->post->create(
			array(
				'post_title'   => 'The Title',
				'post_content' => 'The body.',
				'post_name'    => 'the-slug',
				'post_excerpt' => 'The excerpt.',
				'post_author'  => $user_id,
			)
		);

		$details = Posts::get_post_details( $post_id );

		$this->assertSame( 'The body.', $details['content'], 'Content should be returned by default.' );
		$this->assertSame( 'The Title', $details['title'], 'Title should be returned by default.' );
		$this->assertSame( 'the-slug', $details['slug'], 'Slug should be returned by default.' );
		$this->assertSame( 'Jane Doe', $details['author'], 'Author should be returned by default.' );
		$this->assertSame( 'post', $details['type'], 'Type should be returned by default.' );
		$this->assertSame( 'The excerpt.', $details['excerpt'], 'Excerpt should be returned by default.' );

		$this->assertSame( array( 'title' => 'The Title' ), Posts::get_post_details( $post_id, array( 'title' ) ), 'Only the requested fields should be returned.' );

		$orphan_post_id = $this->factory->post->create( array( 'post_author' => 999999 ) );
		$this->assertSame( array( 'author' => '' ), Posts::get_post_details( $orphan_post_id, array( 'author' ) ), 'The author should be empty when the user is missing.' );

		$result = Posts::get_post_details( 999999 );
		$this->assertInstanceOf( WP_Error::class, $result, 'A missing post should return WP_Error.' );
		$this->assertSame( 'post_not_found', $result->get_error_code(), 'A missing post should return post_not_found.' );
	}

	/**
	 * Tests that get_post_terms() returns the assigned terms, optionally filtered by taxonomy.
	 *
	 * @since 1.3.0
	 */
	public function test_get_post_terms_returns_assigned_terms(): void {
		$post_id = $this->factory->post->create();
		$cat_id  = $this->factory->category->create( array( 'name' => 'News' ) );
		wp_set_post_categories( $post_id, array( $cat_id ) );
		wp_set_post_tags( $post_id, array( 'Breaking' ) );

		$terms = Posts::get_post_terms( $post_id );

		$this->assertIsArray( $terms, 'Terms should be an array.' );
		$this->assertContains( 'News', wp_list_pluck( $terms, 'name' ), 'The assigned category should be returned.' );

		$terms      = Posts::get_post_terms( $post_id, 'post_tag' );
		$taxonomies = array_values( array_unique( wp_list_pluck( $terms, 'taxonomy' ) ) );

		$this->assertSame( array( 'post_tag' ), $taxonomies, 'Only terms of the requested taxonomy should be returned.' );
	}

	/**
	 * Tests that get_post_terms() skips taxonomies hidden from REST, and taxonomies not registered for the post type.
	 *
	 * @since 1.3.0
	 */
	public function test_get_post_terms_skips_unavailable_taxonomies(): void {
		register_taxonomy( 'private_tax', 'post', array( 'show_in_rest' => false ) );
		// A REST-enabled taxonomy registered for pages, not posts.
		register_taxonomy( 'page_only_tax', 'page', array( 'show_in_rest' => true ) );

		$post_id = $this->factory->post->create();
		$term    = wp_insert_term( 'Hidden', 'private_tax' );
		wp_set_object_terms( $post_id, array( (int) $term['term_id'] ), 'private_tax' );

		$taxonomies = wp_list_pluck( Posts::get_post_terms( $post_id ), 'taxonomy' );
		// Requesting it for a 'post' skips it: it passes the show_in_rest check but
		// is not associated with the post's post type.
		$page_only_terms = Posts::get_post_terms( $post_id, 'page_only_tax' );

		unregister_taxonomy( 'private_tax' );
		unregister_taxonomy( 'page_only_tax' );

		$this->assertNotContains( 'private_tax', $taxonomies, 'Taxonomies hidden from REST should be skipped.' );
		$this->assertIsArray( $page_only_terms, 'A taxonomy for another post type should return an array.' );
		$this->assertEmpty( $page_only_terms, 'A taxonomy for another post type should be skipped.' );
	}

	/**
	 * Tests that get_post_terms() returns errors for a missing post or unknown taxonomy, and wraps term query errors.
	 *
	 * @since 1.3.0
	 */
	public function test_get_post_terms_returns_errors(): void {
		$result = Posts::get_post_terms( 999999 );
		$this->assertInstanceOf( WP_Error::class, $result, 'A missing post should return WP_Error.' );
		$this->assertSame( 'post_not_found', $result->get_error_code(), 'A missing post should return post_not_found.' );

		$post_id = $this->factory->post->create();

		$result = Posts::get_post_terms( $post_id, 'does_not_exist' );
		$this->assertInstanceOf( WP_Error::class, $result, 'An unknown taxonomy should return WP_Error.' );
		$this->assertSame( 'taxonomy_not_found', $result->get_error_code(), 'An unknown taxonomy should return taxonomy_not_found.' );

		// The return value of wp_get_object_terms() is the value returned by this
		// filter, so use it to simulate a term-query failure.
		$callback = static function () {
			return new WP_Error( 'term_query_failed', 'Simulated failure.' );
		};

		add_filter( 'wp_get_object_terms', $callback );
		$result = Posts::get_post_terms( $post_id );
		remove_filter( 'wp_get_object_terms', $callback );

		$this->assertInstanceOf( WP_Error::class, $result, 'A term query failure should return WP_Error.' );
		$this->assertSame( 'get_terms_error', $result->get_error_code(), 'A term query failure should be wrapped as get_terms_error.' );
	}
}
