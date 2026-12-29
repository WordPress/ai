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
	 * Tests that the main feed heading is just the site name.
	 */
	public function test_main_feed_heading_is_site_name_only(): void {
		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringStartsWith( '# ' . get_bloginfo( 'name' ) . "\n", $markdown );
	}

	/**
	 * Tests that category, author and date archives identify their context.
	 */
	public function test_archive_feeds_include_context_in_heading(): void {
		$site        = get_bloginfo( 'name' );
		$category_id = self::factory()->category->create( array( 'name' => 'News' ) );
		$user_id     = self::factory()->user->create( array( 'display_name' => 'Jane Writer' ) );
		self::factory()->post->create(
			array(
				'post_category' => array( $category_id ),
				'post_author'   => $user_id,
				'post_date'     => '2024-05-10 10:00:00',
			)
		);

		$this->go_to( '/?cat=' . $category_id . '&feed=markdown' );
		$this->assertStringContainsString( '# Category: News — ' . $site, ( new Markdown_Feed_Renderer() )->render() );

		$this->go_to( '/?author=' . $user_id . '&feed=markdown' );
		$this->assertStringContainsString( 'Jane Writer — ' . $site, ( new Markdown_Feed_Renderer() )->render() );

		$this->go_to( '/?year=2024&monthnum=5&feed=markdown' );
		$this->assertStringContainsString( 'Month: May 2024 — ' . $site, ( new Markdown_Feed_Renderer() )->render() );
	}

	/**
	 * Tests that post type and custom taxonomy archives identify their context.
	 */
	public function test_post_type_and_taxonomy_archives_include_context(): void {
		$site = get_bloginfo( 'name' );

		register_post_type(
			'md_job',
			array(
				'public'      => true,
				'has_archive' => true,
				'labels'      => array(
					'name'          => 'Jobs',
					'singular_name' => 'Job',
				),
			)
		);
		register_taxonomy(
			'md_skill',
			'md_job',
			array(
				'public' => true,
				'labels' => array(
					'name'          => 'Skills',
					'singular_name' => 'Skill',
				),
			)
		);
		$term = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'md_skill',
				'name'     => 'PHP',
			)
		);

		$this->go_to( '/?post_type=md_job&feed=markdown' );
		$this->assertStringContainsString( 'Jobs — ' . $site, ( new Markdown_Feed_Renderer() )->render() );

		$this->go_to( '/?md_skill=' . $term->slug . '&feed=markdown' );
		$this->assertStringContainsString( '# Skill: PHP — ' . $site, ( new Markdown_Feed_Renderer() )->render() );

		unregister_taxonomy( 'md_skill' );
		unregister_post_type( 'md_job' );
	}

	/**
	 * Tests that a singular document keeps the plain site heading.
	 */
	public function test_singular_document_heading_unchanged(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Solo' ) );

		$this->go_to( '/?p=' . $post_id . '&feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringStartsWith( '# ' . get_bloginfo( 'name' ) . "\n", $markdown );
	}

	/**
	 * Tests that an empty archive feed still shows its context, escaped.
	 */
	public function test_empty_archive_feed_keeps_context_and_escapes_markdown(): void {
		$category_id = self::factory()->category->create( array( 'name' => '*Bold* [x]' ) );

		$this->go_to( '/?cat=' . $category_id . '&feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( '# Category: \*Bold\* \[x\] — ', $markdown );
		$this->assertStringNotContainsString( '## ', $markdown );
	}

	/**
	 * Tests that header sections are filterable without affecting items.
	 */
	public function test_header_sections_are_filterable(): void {
		self::factory()->post->create( array( 'post_title' => 'Kept Item' ) );

		add_filter(
			'wpai_markdown_feed_header_sections',
			static function ( array $header ): array {
				$header['description'] = 'HEADER MARKER';
				unset( $header['site'] );
				return $header;
			}
		);

		$this->go_to( '/?feed=markdown' );
		$markdown = ( new Markdown_Feed_Renderer() )->render();

		$this->assertStringContainsString( "\nHEADER MARKER\n", $markdown );
		$this->assertStringNotContainsString( '- Site: ', $markdown );
		$this->assertStringContainsString( '## Kept Item', $markdown );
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
