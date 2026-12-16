<?php
/**
 * Integration tests for the Markdown_Feed_Renderer class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Markdown_Feeds
 */

namespace WordPress\AI\Tests\Integration\Experiments\Markdown_Feeds;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Markdown_Feeds\Markdown_Feed_Renderer;

/**
 * Markdown_Feed_Renderer test case.
 *
 * @since 1.4.0
 */
class Markdown_Feed_RendererTest extends WP_UnitTestCase {

	/**
	 * Tests that the feed document contains the site header and every queried post, as plain text,
	 * with author lines escaped and omitted for authorless posts.
	 */
	public function test_renders_site_header_items_and_author_meta(): void {
		update_option( 'blogdescription', 'Tips & Tricks' );
		$user_id = self::factory()->user->create( array( 'display_name' => 'Bob &amp; *Alice*' ) );
		self::factory()->post->create(
			array(
				'post_title'   => 'First Feed Post',
				'post_content' => '<p>First <strong>content</strong>.</p>',
				'post_author'  => $user_id,
			)
		);
		self::factory()->post->create( array( 'post_title' => 'It\'s a "quoted" title' ) );
		self::factory()->post->create(
			array(
				'post_title'  => 'Authorless Feed Post',
				'post_author' => 0,
				'post_status' => 'publish',
			)
		);

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( '# ' . get_bloginfo( 'name' ), $markdown, 'The site name is the document heading.' );
		$this->assertStringContainsString( "\nTips & Tricks\n", $markdown, 'The site description is plain text.' );
		$this->assertStringContainsString( '## First Feed Post', $markdown, 'The first post is listed.' );
		$this->assertStringContainsString( '**content**', $markdown, 'Post content is converted to Markdown.' );
		$this->assertStringContainsString( "## It\u{2019}s a \u{201C}quoted\u{201D} title", $markdown, 'Item titles are plain text.' );
		$this->assertStringNotContainsString( '&amp;', $markdown, 'No encoded ampersands remain.' );
		$this->assertStringNotContainsString( '&#', $markdown, 'No numeric entities remain.' );
		$this->assertStringContainsString( '- Author: Bob & \\*Alice\\*', $markdown, 'Author names decode entities and escape Markdown.' );
		$this->assertSame( 1, substr_count( $markdown, 'Author:' ), 'Only the post with an author gets an author line.' );
		$this->assertStringContainsString( '## Authorless Feed Post', $markdown, 'The authorless post is listed.' );
	}

	/**
	 * Tests that the site's "feed shows excerpt" setting is respected, and that excerpts are plain text.
	 */
	public function test_respects_rss_use_excerpt_option(): void {
		self::factory()->post->create(
			array(
				'post_title'   => 'Excerpted Post',
				'post_content' => '<p>Full body that should not appear.</p>',
				'post_excerpt' => 'Short excerpt only.',
			)
		);
		self::factory()->post->create(
			array(
				'post_title'   => 'Excerpt Entities Post',
				'post_content' => '<p>It\'s Tom &amp; Jerry.</p>',
				'post_excerpt' => '',
			)
		);
		update_option( 'rss_use_excerpt', '1' );

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( 'Short excerpt only.', $markdown, 'The manual excerpt is shown.' );
		$this->assertStringNotContainsString( 'Full body that should not appear.', $markdown, 'The full body is not shown.' );
		$this->assertStringContainsString( "It\u{2019}s Tom & Jerry.", $markdown, 'Generated excerpts are plain text.' );
		$this->assertStringNotContainsString( '&amp;', $markdown, 'No encoded ampersands remain.' );
		$this->assertStringNotContainsString( '&#', $markdown, 'No numeric entities remain.' );
	}

	/**
	 * Tests that per-item sections are filterable.
	 */
	public function test_item_sections_are_filterable(): void {
		self::factory()->post->create( array( 'post_title' => 'Filtered Post' ) );

		add_filter(
			'wpai_markdown_feed_item_sections',
			static function ( array $sections ): array {
				$sections['custom'] = 'FEED ITEM MARKER';
				return $sections;
			}
		);

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( 'FEED ITEM MARKER', $markdown );
	}

	/**
	 * Tests that a category feed context only renders that category's posts.
	 */
	public function test_category_feed_scopes_items(): void {
		$category_id = self::factory()->category->create( array( 'slug' => 'md-cat' ) );
		self::factory()->post->create(
			array(
				'post_title'    => 'In Category Post',
				'post_category' => array( $category_id ),
			)
		);
		self::factory()->post->create( array( 'post_title' => 'Out Of Category Post' ) );

		$this->go_to( '/?cat=' . $category_id . '&feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( '## In Category Post', $markdown );
		$this->assertStringNotContainsString( '## Out Of Category Post', $markdown );
	}
}
