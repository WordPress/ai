<?php
/**
 * Integration tests for the Markdown_Feed_Renderer class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Markdown_Feeds
 */

namespace WordPress\AI\Tests\Integration\Experiments\Markdown_Feeds;

use WP_Query;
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
	 * Tests that the main feed heading is the site name and names no archive.
	 */
	public function test_main_feed_heading_is_site_name(): void {
		update_option( 'blogname', 'Example Site' );
		self::factory()->post->create( array( 'post_title' => 'Main Feed Post' ) );

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringStartsWith( "# Example Site\n", $markdown );
		$this->assertStringNotContainsString( '— Example Site', $markdown );
		$this->assertStringContainsString( '## Main Feed Post', $markdown );
	}

	/**
	 * Tests that a category archive feed names the category in the heading.
	 */
	public function test_category_archive_feed_heading_names_the_category(): void {
		update_option( 'blogname', 'Example Site' );
		$category_id = self::factory()->category->create(
			array(
				'name' => 'News',
				'slug' => 'news',
			)
		);
		self::factory()->post->create(
			array(
				'post_title'    => 'News Post',
				'post_category' => array( $category_id ),
			)
		);

		$this->go_to( '/?cat=' . $category_id . '&feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( "# Category: News — Example Site\n", $markdown );
		$this->assertStringContainsString( '## News Post', $markdown );
	}

	/**
	 * Tests that a post type archive feed names the post type in the heading.
	 */
	public function test_post_type_archive_feed_heading_names_the_post_type(): void {
		update_option( 'blogname', 'Example Site' );
		register_post_type(
			'wpai_test_book',
			array(
				'label'       => 'Books',
				'public'      => true,
				'has_archive' => true,
				'rewrite'     => array( 'slug' => 'books' ),
			)
		);

		try {
			self::factory()->post->create(
				array(
					'post_type'  => 'wpai_test_book',
					'post_title' => 'Book Post',
				)
			);

			$this->go_to( '/?post_type=wpai_test_book&feed=markdown' );
			$markdown = ( new Markdown_Feed_Renderer() )->render();
		} finally {
			unregister_post_type( 'wpai_test_book' );
		}

		$this->assertStringContainsString( "# Archives: Books — Example Site\n", $markdown );
		$this->assertStringContainsString( '## Book Post', $markdown );
	}

	/**
	 * Tests that a custom taxonomy archive feed names the term in the heading.
	 */
	public function test_custom_taxonomy_archive_feed_heading_names_the_term(): void {
		update_option( 'blogname', 'Example Site' );
		register_taxonomy(
			'wpai_test_genre',
			'post',
			array(
				'labels' => array(
					'name'          => 'Genres',
					'singular_name' => 'Genre',
				),
				'public' => true,
			)
		);

		try {
			$term_id = self::factory()->term->create(
				array(
					'taxonomy' => 'wpai_test_genre',
					'name'     => 'Sci-Fi',
					'slug'     => 'sci-fi',
				)
			);
			$post_id = self::factory()->post->create( array( 'post_title' => 'Sci-Fi Post' ) );
			wp_set_object_terms( $post_id, array( $term_id ), 'wpai_test_genre' );

			$this->go_to( '/?wpai_test_genre=sci-fi&feed=markdown' );
			$markdown = ( new Markdown_Feed_Renderer() )->render();
		} finally {
			unregister_taxonomy( 'wpai_test_genre' );
		}

		$this->assertStringContainsString( "# Genre: Sci-Fi — Example Site\n", $markdown );
		$this->assertStringContainsString( '## Sci-Fi Post', $markdown );
	}

	/**
	 * Tests that an author archive feed names the author in the heading.
	 */
	public function test_author_archive_feed_heading_names_the_author(): void {
		update_option( 'blogname', 'Example Site' );
		$user_id = self::factory()->user->create( array( 'display_name' => 'Jane Doe' ) );
		self::factory()->post->create(
			array(
				'post_title'  => 'Jane Post',
				'post_author' => $user_id,
			)
		);

		$this->go_to( '/?author=' . $user_id . '&feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( "# Author: Jane Doe — Example Site\n", $markdown );
		$this->assertStringContainsString( '## Jane Post', $markdown );
	}

	/**
	 * Tests that a date archive feed names the date in the heading.
	 */
	public function test_date_archive_feed_heading_names_the_date(): void {
		update_option( 'blogname', 'Example Site' );
		self::factory()->post->create(
			array(
				'post_title' => 'Dated Post',
				'post_date'  => '2025-05-06 10:00:00',
			)
		);

		$this->go_to( '/?year=2025&feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( "# Year: 2025 — Example Site\n", $markdown );
		$this->assertStringContainsString( '## Dated Post', $markdown );
	}

	/**
	 * Tests that an empty archive feed still names the archive in the heading.
	 */
	public function test_empty_archive_feed_heading_names_the_archive(): void {
		update_option( 'blogname', 'Example Site' );
		$category_id = self::factory()->category->create(
			array(
				'name' => 'Empty Cat',
				'slug' => 'empty-cat',
			)
		);

		$this->go_to( '/?cat=' . $category_id . '&feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( "# Category: Empty Cat — Example Site\n", $markdown );
		$this->assertStringNotContainsString( '## ', $markdown );
	}

	/**
	 * Tests that archive heading names with Markdown syntax are escaped.
	 */
	public function test_archive_heading_escapes_markdown_and_decodes_entities(): void {
		update_option( 'blogname', 'Example Site' );
		$category_id = self::factory()->category->create(
			array(
				'name' => '*Sale* & [50%] #1',
				'slug' => 'sale',
			)
		);

		$this->go_to( '/?cat=' . $category_id . '&feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( "# Category: \*Sale\* & \[50%\] \#1 — Example Site\n", $markdown );
		$this->assertStringNotContainsString( '&#', $markdown );
	}

	/**
	 * Tests that header sections are filterable without changing feed items.
	 */
	public function test_header_sections_are_filterable(): void {
		update_option( 'blogname', 'Example Site' );
		self::factory()->post->create( array( 'post_title' => 'Filtered Header Post' ) );

		$received_query = null;
		add_filter(
			'wpai_markdown_feed_header_sections',
			static function ( array $sections, $query ) use ( &$received_query ): array {
				$received_query = $query;
				unset( $sections['description'] );
				$sections['custom'] = 'HEADER MARKER';
				return $sections;
			},
			10,
			2
		);

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertInstanceOf( WP_Query::class, $received_query );
		$this->assertTrue( $received_query->is_feed );
		$this->assertStringContainsString(
			"# Example Site\n\n- Site: " . home_url( '/' ) . "\n\nHEADER MARKER\n\n## Filtered Header Post",
			$markdown
		);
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
}
