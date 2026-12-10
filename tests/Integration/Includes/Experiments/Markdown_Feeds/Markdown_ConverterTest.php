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
	 * @var \WordPress\AI\Experiments\Markdown_Feeds\Markdown_Converter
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
	 * Tests that inline and block HTML converts to the expected Markdown syntax.
	 */
	public function test_converts_inline_and_block_html(): void {
		$this->assertStringContainsString( '## Section Title', $this->converter->convert( '<h2>Section Title</h2>' ), 'Headings convert to ATX headings.' );

		// Bold and emphasis syntax verified against upstream spec fixtures.
		$markdown = $this->converter->convert( '<p>The <em>dog</em> did it, I <strong>swear</strong>!</p>' );
		$this->assertStringContainsString( '_dog_', $markdown, 'Emphasis converts to underscores.' );
		$this->assertStringContainsString( '**swear**', $markdown, 'Bold converts to double asterisks.' );

		$this->assertStringContainsString(
			'[the docs](https://example.com/page)',
			$this->converter->convert( '<p>See <a href="https://example.com/page">the docs</a> now.</p>' ),
			'Links convert to inline Markdown links.'
		);

		$this->assertStringContainsString(
			'https://example.com/about/',
			$this->converter->convert( '<p><a href="/about/">About</a></p>', 'https://example.com/blog/my-post/' ),
			'Relative link URLs resolve against the base URL.'
		);

		$lines = array_map( 'trim', explode( "\n", $this->converter->convert( '<ul><li>Eggs</li><li>Milk</li><li>Bread</li></ul>' ) ) );
		$this->assertNotEmpty( preg_grep( '/Eggs$/', $lines ), 'First list item lands on its own line.' );
		$this->assertNotEmpty( preg_grep( '/Milk$/', $lines ), 'Second list item lands on its own line.' );
		$this->assertNotEmpty( preg_grep( '/Bread$/', $lines ), 'Third list item lands on its own line.' );

		$this->assertStringContainsString(
			"echo 'hi';",
			$this->converter->convert( "<pre><code class=\"language-php\">echo 'hi';</code></pre>" ),
			'Code blocks survive conversion.'
		);
	}

	/**
	 * Tests that empty input produces empty output, and that malformed HTML falls back to stripped text.
	 *
	 * The renderer aborts on incomplete HTML and returns '', so the converter must fall back to stripped text.
	 */
	public function test_empty_and_malformed_input(): void {
		$this->assertSame( '', $this->converter->convert( '' ), 'Empty input returns an empty string.' );
		$this->assertSame( '', $this->converter->convert( "   \n  " ), 'Whitespace-only input returns an empty string.' );

		$markdown = $this->converter->convert( '<p>Hello world</p><div class="unterminated' );

		$this->assertNotSame( '', $markdown, 'Malformed HTML does not produce empty output.' );
		$this->assertStringContainsString( 'Hello world', $markdown, 'Malformed HTML keeps its text.' );
		$this->assertStringNotContainsString( '<p>', $markdown, 'Malformed HTML is stripped of tags.' );
	}

	/**
	 * Tests that HTML entities decode to their characters in the site's charset.
	 */
	public function test_decodes_entities(): void {
		$this->assertSame(
			"Tom & Jerry\u{2019}s \u{201C}best\u{201D} day\u{2026}",
			$this->converter->decode_entities( 'Tom &amp; Jerry&#8217;s &#8220;best&#8221; day&hellip;' ),
			'Entities in plain text decode to their characters.'
		);

		$original_charset = get_option( 'blog_charset' );

		update_option( 'blog_charset', 'ISO-8859-1' );

		try {
			$this->assertSame(
				"Caf\xE9 & cr\xE8me",
				$this->converter->decode_entities( 'Caf&eacute; &amp; cr&egrave;me' ),
				'Entities decode to the site charset.'
			);
		} finally {
			update_option( 'blog_charset', $original_charset );
		}
	}
}
