<?php
/**
 * Markdown feed renderer.
 *
 * @since 1.4.0
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\Markdown_Feeds;

use WP_Post;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the current feed query as a Markdown document.
 *
 * @since 1.4.0
 */
class Markdown_Feed_Renderer {

	/**
	 * HTML to Markdown converter.
	 *
	 * @var \WordPress\AI\Experiments\Markdown_Feeds\Markdown_Converter
	 */
	private $converter;

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param \WordPress\AI\Experiments\Markdown_Feeds\Markdown_Converter|null $converter Optional converter instance, for testing.
	 */
	public function __construct( ?Markdown_Converter $converter = null ) {
		$this->converter = $converter ?? new Markdown_Converter();
	}

	/**
	 * Renders the current main query as a Markdown feed document.
	 *
	 * @since 1.4.0
	 *
	 * @return string Markdown document.
	 */
	public function render(): string {
		$use_excerpt = (bool) get_option( 'rss_use_excerpt' );

		$blocks = array(
			'# ' . $this->converter->decode_entities( (string) get_bloginfo( 'name' ) ),
		);

		$description = $this->converter->decode_entities( (string) get_bloginfo( 'description' ) );
		if ( '' !== $description ) {
			$blocks[] = $description;
		}

		$blocks[] = '- ' . sprintf(
			/* translators: %s: site home URL. */
			__( 'Site: %s', 'ai' ),
			home_url( '/' )
		);

		while ( have_posts() ) {
			the_post();
			$post = get_post();

			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$blocks[] = $this->render_item( $post, $use_excerpt );
		}

		wp_reset_postdata();

		$blocks[] = $this->render_pagination();

		$blocks = array_filter(
			$blocks,
			static function ( string $block ): bool {
				return '' !== $block;
			}
		);

		return implode( "\n\n", $blocks ) . "\n";
	}

	/**
	 * Returns the URLs of the feed pages before and after the current one.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, string> URLs keyed by link relation, `prev` and `next`. A missing page has no entry.
	 */
	public function get_pagination_urls(): array {
		global $wp_query;

		// Core does not page comment feeds: every page would list the same comments.
		if ( is_comment_feed() ) {
			return array();
		}

		$current = max( 1, (int) get_query_var( 'paged' ) );
		$total   = (int) $wp_query->max_num_pages;

		// The total is 0 when it was not counted, or when the requested page has no posts.
		if ( $current > $total ) {
			return array();
		}

		$pages = array();
		if ( $current > 1 ) {
			$pages['prev'] = $current - 1;
		}
		if ( $current < $total ) {
			$pages['next'] = $current + 1;
		}

		// Feed rewrite rules have no /page/N/ form, so get_pagenum_link() would return URLs that do not work.
		return array_map(
			static function ( int $page ): string {
				return sanitize_url( add_query_arg( 'paged', $page, get_self_link() ) );
			},
			$pages
		);
	}

	/**
	 * Renders the links to the previous and next feed pages.
	 *
	 * @since x.x.x
	 *
	 * @return string Markdown block, or an empty string when there are no other pages to link to.
	 */
	private function render_pagination(): string {
		$urls  = $this->get_pagination_urls();
		$links = array();

		// Angle brackets keep URLs that contain parentheses intact.
		if ( isset( $urls['prev'] ) ) {
			$links[] = sprintf( '- [%s](<%s>)', __( 'Previous page', 'ai' ), $urls['prev'] );
		}
		if ( isset( $urls['next'] ) ) {
			$links[] = sprintf( '- [%s](<%s>)', __( 'Next page', 'ai' ), $urls['next'] );
		}

		if ( empty( $links ) ) {
			return '';
		}

		// The rule separates the links from the content of the last item.
		return "---\n\n" . implode( "\n", $links );
	}

	/**
	 * Renders one post as a Markdown feed item.
	 *
	 * @since 1.4.0
	 *
	 * @param \WP_Post $post        Post to render (must be the current loop post).
	 * @param bool     $use_excerpt Whether to render the excerpt instead of full content.
	 * @return string Markdown block for this item.
	 */
	private function render_item( WP_Post $post, bool $use_excerpt ): string {
		$permalink = (string) get_permalink( $post );

		if ( $use_excerpt ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
			$excerpt          = (string) apply_filters( 'the_excerpt_rss', get_the_excerpt( $post ) );
			$content_markdown = trim( $this->converter->decode_entities( wp_strip_all_tags( $excerpt, true ) ) );
		} else {
			$content_html     = (string) get_the_content_feed( Markdown_Feeds::FEED_NAME );
			$content_markdown = $this->converter->convert( $content_html, $permalink );
		}

		$meta_lines = array(
			'- ' . sprintf(
				/* translators: %s: post permalink URL. */
				__( 'Link: %s', 'ai' ),
				$permalink
			),
			'- ' . sprintf(
				/* translators: %s: post publish date. */
				__( 'Published: %s', 'ai' ),
				(string) get_the_date( 'c', $post )
			),
		);

		$author_name = trim( (string) get_the_author_meta( 'display_name', (int) $post->post_author ) );
		if ( '' !== $author_name ) {
			$meta_lines[] = '- ' . sprintf(
				/* translators: %s: post author display name. */
				__( 'Author: %s', 'ai' ),
				$this->converter->escape_markdown( $this->converter->decode_entities( $author_name ) )
			);
		}

		$sections = array(
			'title'   => '## ' . $this->converter->decode_entities( get_the_title( $post ) ),
			'meta'    => implode( "\n", $meta_lines ),
			'content' => $content_markdown,
		);

		/**
		 * Filters the Markdown sections for a single feed item.
		 *
		 * Each entry is a named block of Markdown; blocks are joined with
		 * blank lines in array order. Add, remove, or reorder entries to
		 * customize the output (e.g. inject custom fields).
		 *
		 * @since 1.4.0
		 *
		 * @param array<string, string> $sections Named Markdown sections.
		 * @param \WP_Post               $post     Post being rendered.
		 */
		$sections = apply_filters( 'wpai_markdown_feed_item_sections', $sections, $post );

		$sections = array_filter(
			array_map( 'strval', $sections ),
			static function ( string $section ): bool {
				return '' !== $section;
			}
		);

		return implode( "\n\n", $sections );
	}
}
