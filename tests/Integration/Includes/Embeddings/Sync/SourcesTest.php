<?php
/**
 * Tests for the post and term sources.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings\Sync
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings\Sync;

use WP_UnitTestCase;
use WordPress\AI\Embeddings\Sync\Post_Source;
use WordPress\AI\Embeddings\Sync\Term_Source;

/**
 * Post_Source and Term_Source test case.
 *
 * @since 1.5.0
 *
 * @covers \WordPress\AI\Embeddings\Sync\Post_Source
 * @covers \WordPress\AI\Embeddings\Sync\Term_Source
 */
class SourcesTest extends WP_UnitTestCase {

	/**
	 * Tests post indexability across statuses, passwords and the filter.
	 *
	 * @since 1.5.0
	 */
	public function test_post_indexability(): void {
		$source    = new Post_Source();
		$published = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$draft     = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$protected = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);

		$this->assertTrue( $source->is_indexable( $published ) );
		$this->assertFalse( $source->is_indexable( $draft ) );
		$this->assertFalse( $source->is_indexable( $protected ) );
		$this->assertFalse( $source->is_indexable( 999999 ) );

		add_filter( 'wpai_embedding_sync_indexable_post_statuses', static fn(): array => array( 'publish', 'draft' ) );
		$this->assertTrue( $source->is_indexable( $draft ) );

		add_filter( 'wpai_embedding_sync_is_indexable', '__return_false' );
		$this->assertFalse( $source->is_indexable( $published ) );
	}

	/**
	 * Tests the post text: title and normalized content, build_text() parity with get_text(), override content and the text filter.
	 *
	 * @since 1.5.0
	 */
	public function test_post_text(): void {
		$source  = new Post_Source();
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Tom &amp; Jerry',
				'post_content' => '<!-- wp:paragraph --><p>Cat <strong>and</strong> mouse.</p><!-- /wp:paragraph -->',
			)
		);

		$this->assertSame( "Tom & Jerry\n\nCat and mouse.", $source->get_text( $post_id ), 'Title and normalized content.' );

		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Hello',
				'post_content' => '<p>World</p>',
			)
		);
		$post    = get_post( $post_id );

		$this->assertSame( "Hello\n\nWorld", $source->build_text( $post ), 'build_text() for a saved post.' );
		$this->assertSame( $source->get_text( $post_id ), $source->build_text( $post ), 'build_text() matches get_text().' );
		$this->assertSame( "Hello\n\nDraft", $source->build_text( $post, '<p>Draft</p>' ), 'build_text() uses override content.' );

		add_filter( 'wpai_embedding_sync_post_text', static fn( string $text ): string => $text . '!' );

		$this->assertSame( "Hello\n\nWorld!", $source->get_text( $post_id ), 'get_text() runs the text filter.' );
		$this->assertSame( "Hello\n\nDraft!", $source->build_text( $post, '<p>Draft</p>' ), 'build_text() runs the text filter on override content.' );
	}

	/**
	 * Tests keyset paging over indexable posts of the given types, and indexable counts per post type.
	 *
	 * @since 1.5.0
	 */
	public function test_post_ids_after_and_count_indexable(): void {
		$source = new Post_Source();
		$before = $source->count_indexable( array( 'post', 'page' ) );
		$a      = self::factory()->post->create();
		$page   = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$b      = self::factory()->post->create();
		self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$c = self::factory()->post->create();

		// Cursor just below this test's first post, so fixtures left by other classes cannot interfere.
		$cursor = $a - 1;

		$this->assertSame( array( $a, $b ), $source->get_ids_after( $cursor, array( 'post' ), 2 ), 'First page of posts.' );
		$this->assertSame( array( $c ), $source->get_ids_after( $b, array( 'post' ), 2 ), 'Next page skips the draft.' );
		$this->assertSame( array( $a, $page, $b, $c ), $source->get_ids_after( $cursor, array( 'post', 'page' ), 10 ), 'Several types in ID order.' );
		$this->assertSame( array(), $source->get_ids_after( $cursor, array(), 10 ), 'No types, no IDs.' );

		$after = $source->count_indexable( array( 'post', 'page' ) );

		$this->assertSame( 3, $after['post'] - $before['post'], 'Published posts are counted, the draft is not.' );
		$this->assertSame( 1, $after['page'] - $before['page'], 'Pages are counted per type.' );
	}

	/**
	 * Tests the term source end to end.
	 *
	 * @since 1.5.0
	 */
	public function test_term_source(): void {
		$source = new Term_Source();
		$tag    = self::factory()->tag->create(
			array(
				'name'        => 'Cats',
				'description' => '<p>Feline friends</p>',
			)
		);
		$cat    = self::factory()->category->create( array( 'name' => 'News' ) );

		$this->assertSame( 'post_tag', $source->get_subtype( $tag ) );
		$this->assertNull( $source->get_subtype( 999999 ) );
		$this->assertTrue( $source->is_indexable( $tag ) );
		$this->assertSame( "Cats\n\nFeline friends", $source->get_text( $tag ) );
		$this->assertSame( array( $tag ), $source->get_ids_after( $tag - 1, array( 'post_tag' ), 10 ) );
		$this->assertContains( $cat, $source->get_ids_after( $cat - 1, array( 'category' ), 10 ) );
		$this->assertGreaterThanOrEqual( 1, $source->count_indexable( array( 'post_tag' ) )['post_tag'] );
		$this->assertTrue( $source->subtype_exists( 'post_tag' ) );
		$this->assertFalse( $source->subtype_exists( 'nope' ) );
	}
}
