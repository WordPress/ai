<?php
/**
 * Integration tests for the Markdown_Converter class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Markdown_Feeds
 */

namespace WordPress\AI\Tests\Integration\Experiments\Markdown_Feeds;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Markdown_Feeds\Markdown_Converter;

/**
 * Markdown_Converter test case.
 *
 * @since 1.4.0
 */
class Markdown_ConverterTest extends WP_UnitTestCase {

	/**
	 * Converter under test.
	 *
	 * @var Markdown_Converter
	 */
	private $converter;

	/**
	 * Sets up the converter.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->converter = new Markdown_Converter();
	}

	/**
	 * Tests that headings convert to ATX markdown headings.
	 */
	public function test_converts_headings(): void {
		$markdown = $this->converter->convert( '<h2>Section Title</h2>' );

		$this->assertStringContainsString( '## Section Title', $markdown );
	}

	/**
	 * Tests bold and emphasis conversion (syntax verified against upstream spec fixtures).
	 */
	public function test_converts_bold_and_emphasis(): void {
		$markdown = $this->converter->convert( '<p>The <em>dog</em> did it, I <strong>swear</strong>!</p>' );

		$this->assertStringContainsString( '_dog_', $markdown );
		$this->assertStringContainsString( '**swear**', $markdown );
	}

	/**
	 * Tests link conversion to inline markdown links.
	 */
	public function test_converts_links(): void {
		$markdown = $this->converter->convert( '<p>See <a href="https://example.com/page">the docs</a> now.</p>' );

		$this->assertStringContainsString( '[the docs](https://example.com/page)', $markdown );
	}

	/**
	 * Tests that relative link URLs resolve against the base URL.
	 */
	public function test_resolves_relative_urls_against_base_url(): void {
		$markdown = $this->converter->convert(
			'<p><a href="/about/">About</a></p>',
			'https://example.com/blog/my-post/'
		);

		$this->assertStringContainsString( 'https://example.com/about/', $markdown );
	}

	/**
	 * Tests how relative links treat the base URL's query and fragment: the base query is kept only for
	 * fragment-only links, and the base fragment is never kept.
	 *
	 * @dataProvider data_relative_urls_resolve_base_query_and_fragment
	 *
	 * @param string $base_url Base URL.
	 * @param string $href     Link URL.
	 * @param string $expected Expected Markdown link.
	 */
	public function test_relative_urls_resolve_base_query_and_fragment( string $base_url, string $href, string $expected ): void {
		$markdown = $this->converter->convert(
			'<p><a href="' . $href . '">Link</a></p>',
			$base_url
		);

		$this->assertStringContainsString( $expected, $markdown );
	}

	/**
	 * Data provider for test_relative_urls_resolve_base_query_and_fragment().
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public function data_relative_urls_resolve_base_query_and_fragment(): array {
		return array(
			'root path'                => array( 'https://example.com/?p=5', '/', '[Link](https://example.com/)' ),
			'absolute path'            => array( 'https://example.com/?p=5', '/about/', '[Link](https://example.com/about/)' ),
			'relative path'            => array( 'https://example.com/?p=5', 'about/', '[Link](https://example.com/about/)' ),
			'relative path, deep base' => array( 'https://example.com/blog/post/?x=1', 'other/', '[Link](https://example.com/blog/post/other/)' ),
			'query only'               => array( 'https://example.com/?p=5', '?page_id=7', '[Link](https://example.com/?page_id=7)' ),
			'path with query'          => array( 'https://example.com/?p=5', '/?page_id=7', '[Link](https://example.com/?page_id=7)' ),
			'fragment only'            => array( 'https://example.com/?p=5', '#section', '[Link](https://example.com/?p=5#section)' ),
			'path, base fragment'      => array( 'https://example.com/post/#comment-3', '/about/', '[Link](https://example.com/about/)' ),
			'query, base fragment'     => array( 'https://example.com/post/#comment-3', '?x=1', '[Link](https://example.com/post/?x=1)' ),
			'fragment, base fragment'  => array( 'https://example.com/post/#comment-3', '#reply', '[Link](https://example.com/post/#reply)' ),
			'fragment, base both'      => array( 'https://example.com/?p=5#c', '#reply', '[Link](https://example.com/?p=5#reply)' ),
			'query, base both'         => array( 'https://example.com/?p=5#c', '?x=1', '[Link](https://example.com/?x=1)' ),
		);
	}

	/**
	 * Tests that list items each land on their own line.
	 */
	public function test_converts_unordered_lists(): void {
		$markdown = $this->converter->convert( '<ul><li>Eggs</li><li>Milk</li><li>Bread</li></ul>' );
		$lines    = array_map( 'trim', explode( "\n", $markdown ) );

		$this->assertNotEmpty( preg_grep( '/Eggs$/', $lines ) );
		$this->assertNotEmpty( preg_grep( '/Milk$/', $lines ) );
		$this->assertNotEmpty( preg_grep( '/Bread$/', $lines ) );
	}

	/**
	 * Tests that code blocks survive conversion.
	 */
	public function test_converts_code_blocks(): void {
		$markdown = $this->converter->convert( "<pre><code class=\"language-php\">echo 'hi';</code></pre>" );

		$this->assertStringContainsString( "echo 'hi';", $markdown );
	}

	/**
	 * Tests that empty input produces empty output.
	 */
	public function test_empty_input_returns_empty_string(): void {
		$this->assertSame( '', $this->converter->convert( '' ) );
		$this->assertSame( '', $this->converter->convert( "   \n  " ) );
	}

	/**
	 * Tests the fallback path: the renderer aborts on incomplete HTML and
	 * returns '', so the converter must fall back to stripped text.
	 */
	public function test_malformed_html_falls_back_to_stripped_text(): void {
		$markdown = $this->converter->convert( '<p>Hello world</p><div class="unterminated' );

		$this->assertNotSame( '', $markdown );
		$this->assertStringContainsString( 'Hello world', $markdown );
		$this->assertStringNotContainsString( '<p>', $markdown );
	}

	/**
	 * Tests that HTML entities in plain text decode to their characters.
	 */
	public function test_decodes_entities_in_plain_text(): void {
		$this->assertSame(
			"Tom & Jerry\u{2019}s \u{201C}best\u{201D} day\u{2026}",
			$this->converter->decode_entities( 'Tom &amp; Jerry&#8217;s &#8220;best&#8221; day&hellip;' )
		);
	}

	/**
	 * Tests that entities are decoded to the site's charset.
	 */
	public function test_decodes_entities_to_the_site_charset(): void {
		$original_charset = get_option( 'blog_charset' );

		update_option( 'blog_charset', 'ISO-8859-1' );

		try {
			$this->assertSame(
				"Caf\xE9 & cr\xE8me",
				$this->converter->decode_entities( 'Caf&eacute; &amp; cr&egrave;me' )
			);
		} finally {
			update_option( 'blog_charset', $original_charset );
		}
	}
}
