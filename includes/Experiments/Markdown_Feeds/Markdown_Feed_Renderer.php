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
		$blocks      = array_values( $this->get_header_sections() );

		while ( have_posts() ) {
			the_post();
			$post = get_post();

			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$blocks[] = $this->render_item( $post, $use_excerpt );
		}

		wp_reset_postdata();

		$blocks = array_filter(
			$blocks,
			static function ( string $block ): bool {
				return '' !== $block;
			}
		);

		return implode( "\n\n", $blocks ) . "\n";
	}

	/**
	 * Builds the named Markdown sections for the feed header.
	 *
	 * Archive feeds name the archive in the heading. Every section can be
	 * changed, removed, or reordered through the filter.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, string> Named Markdown sections.
	 */
	private function get_header_sections(): array {
		global $wp_query;

		$site_name = $this->converter->decode_entities( (string) get_bloginfo( 'name' ) );
		$title     = $site_name;

		if ( is_archive() ) {
			$archive_title = trim(
				$this->converter->decode_entities( wp_strip_all_tags( (string) get_the_archive_title(), true ) )
			);

			if ( '' !== $archive_title ) {
				$title = $this->converter->escape_markdown(
					sprintf(
						/* translators: 1: Archive title. 2: Site name. */
						__( '%1$s — %2$s', 'ai' ),
						$archive_title,
						$site_name
					)
				);
			}
		}

		$sections = array(
			'title'       => '# ' . $title,
			'description' => $this->converter->decode_entities( (string) get_bloginfo( 'description' ) ),
			'site'        => '- ' . sprintf(
				/* translators: %s: site home URL. */
				__( 'Site: %s', 'ai' ),
				home_url( '/' )
			),
		);

		/**
		 * Filters the Markdown sections for the feed header.
		 *
		 * Each entry is a named block of Markdown; blocks are joined with
		 * blank lines in array order, before the feed items. Add, remove,
		 * or reorder entries to customize the output.
		 *
		 * @since x.x.x
		 *
		 * @param array<string, string> $sections Named Markdown sections.
		 * @param \WP_Query             $query    Current feed query.
		 */
		$sections = apply_filters( 'wpai_markdown_feed_header_sections', $sections, $wp_query );

		$sections = array_filter(
			array_map( 'strval', $sections ),
			static function ( string $section ): bool {
				return '' !== $section;
			}
		);

		return $sections;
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
