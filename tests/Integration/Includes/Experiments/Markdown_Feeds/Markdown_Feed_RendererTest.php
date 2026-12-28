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
	 * Tests that the feed document contains the site header and every queried post.
	 */
	public function test_renders_site_header_and_items(): void {
		self::factory()->post->create(
			array(
				'post_title'   => 'First Feed Post',
				'post_content' => '<p>First <strong>content</strong>.</p>',
			)
		);
		self::factory()->post->create( array( 'post_title' => 'Second Feed Post' ) );

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( '# ' . get_bloginfo( 'name' ), $markdown );
		$this->assertStringContainsString( '## First Feed Post', $markdown );
		$this->assertStringContainsString( '## Second Feed Post', $markdown );
		$this->assertStringContainsString( '**content**', $markdown );
	}

	/**
	 * Tests that the site's "feed shows excerpt" setting is respected.
	 */
	public function test_respects_rss_use_excerpt_option(): void {
		self::factory()->post->create(
			array(
				'post_title'   => 'Excerpted Post',
				'post_content' => '<p>Full body that should not appear.</p>',
				'post_excerpt' => 'Short excerpt only.',
			)
		);
		update_option( 'rss_use_excerpt', '1' );

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( 'Short excerpt only.', $markdown );
		$this->assertStringNotContainsString( 'Full body that should not appear.', $markdown );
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

	/**
	 * Tests that the site description and item titles are plain text, not HTML entities.
	 */
	public function test_header_and_titles_have_no_html_entities(): void {
		update_option( 'blogdescription', 'Tips & Tricks' );
		self::factory()->post->create( array( 'post_title' => 'It\'s a "quoted" title' ) );

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( "\nTips & Tricks\n", $markdown );
		$this->assertStringContainsString( "## It\u{2019}s a \u{201C}quoted\u{201D} title", $markdown );
		$this->assertStringNotContainsString( '&amp;', $markdown );
		$this->assertStringNotContainsString( '&#', $markdown );
	}

	/**
	 * Tests that excerpts are plain text, not HTML entities.
	 */
	public function test_excerpts_have_no_html_entities(): void {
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

		$this->assertStringContainsString( "It\u{2019}s Tom & Jerry.", $markdown );
		$this->assertStringNotContainsString( '&amp;', $markdown );
		$this->assertStringNotContainsString( '&#', $markdown );
	}

	/**
	 * Tests that the author line is omitted when a feed item post has no author.
	 */
	public function test_omits_author_meta_when_post_has_no_author(): void {
		self::factory()->post->create(
			array(
				'post_title'  => 'Authorless Feed Post',
				'post_author' => 0,
				'post_status' => 'publish',
			)
		);

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( '## Authorless Feed Post', $markdown );
		$this->assertStringNotContainsString( 'Author:', $markdown );
	}

	/**
	 * Tests that feed item author display name decodes HTML entities and escapes Markdown syntax.
	 */
	public function test_author_meta_escapes_markdown_and_decodes_entities(): void {
		$user_id = self::factory()->user->create( array( 'display_name' => 'Bob &amp; *Alice*' ) );
		self::factory()->post->create(
			array(
				'post_title'  => 'Special Feed Author Post',
				'post_author' => $user_id,
				'post_status' => 'publish',
			)
		);

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( '- Author: Bob & \\*Alice\\*', $markdown );
	}

	/**
	 * Tests that each feed page links to the pages next to it.
	 *
	 * @dataProvider data_pagination
	 *
	 * @param string                $query    Query string added to the feed URL.
	 * @param array<string, string> $expected Expected query string of each linked page, keyed by link relation.
	 */
	public function test_pagination_links_to_adjacent_pages( string $query, array $expected ): void {
		update_option( 'posts_per_rss', 2 );
		self::factory()->post->create_many( 5 );

		$this->go_to( '/?feed=markdown' . $query );
		$renderer = new Markdown_Feed_Renderer();
		$markdown = $renderer->render();

		$urls = array_map(
			static function ( string $expected_query ): string {
				return home_url( '/?feed=markdown' . $expected_query );
			},
			$expected
		);
		$this->assertSame( $urls, $renderer->get_pagination_urls() );

		$labels = array(
			'prev' => 'Previous page',
			'next' => 'Next page',
		);
		foreach ( $labels as $rel => $label ) {
			if ( isset( $urls[ $rel ] ) ) {
				$this->assertStringContainsString( "- [{$label}](<{$urls[ $rel ]}>)\n", $markdown );
			} else {
				$this->assertStringNotContainsString( $label, $markdown );
			}
		}
	}

	/**
	 * Data provider for feed pages and the pages they link to.
	 *
	 * @return array<string, array{0: string, 1: array<string, string>}>
	 */
	public function data_pagination(): array {
		return array(
			'first page'               => array( '', array( 'next' => '&paged=2' ) ),
			'middle page'              => array(
				'&paged=2',
				array(
					'prev' => '&paged=1',
					'next' => '&paged=3',
				),
			),
			'last page'                => array( '&paged=3', array( 'prev' => '&paged=2' ) ),
			'past the last page'       => array( '&paged=4', array() ),
			'other arguments are kept' => array( '&ref=a%26b', array( 'next' => '&ref=a%26b&paged=2' ) ),
		);
	}

	/**
	 * Tests that an archive feed is paged by its own posts and keeps its URL.
	 */
	public function test_pagination_of_archive_feed(): void {
		update_option( 'posts_per_rss', 2 );
		$category_id = self::factory()->category->create();
		self::factory()->post->create_many( 3, array( 'post_category' => array( $category_id ) ) );
		self::factory()->post->create_many( 4 );
		$url = '/?cat=' . $category_id . '&feed=markdown';

		$this->go_to( $url );
		$this->assertSame(
			array( 'next' => home_url( $url . '&paged=2' ) ),
			( new Markdown_Feed_Renderer() )->get_pagination_urls()
		);

		$this->go_to( $url . '&paged=2' );
		$this->assertSame(
			array( 'prev' => home_url( $url . '&paged=1' ) ),
			( new Markdown_Feed_Renderer() )->get_pagination_urls()
		);
	}

	/**
	 * Tests that no pages are linked when the query did not count them.
	 */
	public function test_no_pagination_without_page_count(): void {
		update_option( 'posts_per_rss', 2 );
		self::factory()->post->create_many( 3 );
		add_action(
			'pre_get_posts',
			static function ( \WP_Query $query ): void {
				$query->set( 'no_found_rows', true );
			}
		);

		$this->go_to( '/?feed=markdown' );
		$renderer = new Markdown_Feed_Renderer();

		$this->assertSame( array(), $renderer->get_pagination_urls() );
		$this->assertStringNotContainsString( 'Next page', $renderer->render() );
	}
}
