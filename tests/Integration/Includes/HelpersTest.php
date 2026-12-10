<?php
/**
 * Integration tests for helper functions.
 *
 * @package WordPress\AI\Tests\Integration\Includes
 */

namespace WordPress\AI\Tests\Integration\Includes;

use BadMethodCallException;
use ReflectionProperty;
use WP_Connector_Registry;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Utilities\Posts;
use WordPress\AI\Experiments\Summarization\Summarization;
use WordPress\AI\Services\Guidelines;
use WordPress\AI\Tests\Integration\Includes\Services\Guidelines_CPT_Helpers;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\Contracts\ProviderInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;

use function WordPress\AI\get_image_data_uri;
use function WordPress\AI\get_preferred_speech_models;
use function WordPress\AI\has_capability_support;
use function WordPress\AI\has_text_to_speech_support;
use function WordPress\AI\post_type_supports_bulk_action;
use function WordPress\AI\register_deprecated_ability_alias;

/**
 * Stub provider availability used by helper tests.
 *
 * @since 1.0.1
 */
final class Helper_Test_Provider_Availability implements ProviderAvailabilityInterface {

	/**
	 * Whether the stub provider is configured.
	 *
	 * @since 1.0.1
	 *
	 * @var bool
	 */
	public static bool $is_configured = false;

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.0.1
	 */
	public function isConfigured(): bool {
		return self::$is_configured;
	}
}

/**
 * Stub provider used by helper tests.
 *
 * @since 1.0.1
 */
final class Helper_Test_Provider implements ProviderInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.0.1
	 */
	public static function metadata(): ProviderMetadata {
		throw new BadMethodCallException( 'Helper_Test_Provider::metadata() should not be called in these tests.' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.0.1
	 *
	 * @throws \WordPress\AiClient\Common\Exception\InvalidArgumentException If model creation is attempted.
	 */
	public static function model( string $model_id, ?ModelConfig $model_config = null ): ModelInterface {
		throw new \WordPress\AiClient\Common\Exception\InvalidArgumentException( 'Helper_Test_Provider::model() should not be called in these tests.' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.0.1
	 */
	public static function availability(): ProviderAvailabilityInterface {
		return new Helper_Test_Provider_Availability();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.0.1
	 */
	public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
		throw new BadMethodCallException( 'Helper_Test_Provider::modelMetadataDirectory() should not be called in these tests.' );
	}
}

/**
 * Stub model metadata used by image generation support tests.
 *
 * @since 1.1.0
 */
final class Image_Generation_Test_Model_Metadata {

	/**
	 * Whether the stub model advertises image-generation support.
	 *
	 * @since 1.1.0
	 *
	 * @var bool
	 */
	public static bool $supports_image_generation = true;

	/**
	 * Returns the stub model's supported capabilities.
	 *
	 * @since 1.1.0
	 *
	 * @return list<object{value:string}> Supported capabilities.
	 */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client model metadata API.
	public function getSupportedCapabilities(): array {
		return array(
			(object) array(
				'value' => self::$supports_image_generation
					? CapabilityEnum::IMAGE_GENERATION
					: CapabilityEnum::TEXT_GENERATION,
			),
		);
	}
}

/**
 * Stub model metadata directory used by image generation support tests.
 *
 * @since 1.1.0
 */
final class Image_Generation_Test_Model_Metadata_Directory {

	/**
	 * Whether listing model metadata should throw to simulate a provider failure.
	 *
	 * @since 1.1.0
	 *
	 * @var bool
	 */
	public static bool $should_throw = false;

	/**
	 * Lists the stub model metadata.
	 *
	 * @since 1.1.0
	 *
	 * @throws \RuntimeException When $should_throw is set, to exercise the support-detection guard.
	 *
	 * @return list<\WordPress\AI\Tests\Integration\Includes\Image_Generation_Test_Model_Metadata> Stub model metadata.
	 */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client model metadata directory API.
	public function listModelMetadata(): array {
		if ( self::$should_throw ) {
			throw new \RuntimeException( 'Simulated provider failure.' );
		}

		return array( new Image_Generation_Test_Model_Metadata() );
	}
}

/**
 * Stub provider exposing image-generation model metadata for support tests.
 *
 * Mirrors only the static methods that has_image_generation_support() and the AI
 * client registry invoke, so it intentionally does not implement ProviderInterface.
 *
 * @since 1.1.0
 */
final class Image_Generation_Test_Provider {

	/**
	 * Returns the stub provider availability.
	 *
	 * @since 1.1.0
	 *
	 * @return \WordPress\AI\Tests\Integration\Includes\Helper_Test_Provider_Availability Stub availability reporting configured state.
	 */
	public static function availability(): Helper_Test_Provider_Availability {
		return new Helper_Test_Provider_Availability();
	}

	/**
	 * Returns the stub model metadata directory.
	 *
	 * @since 1.1.0
	 *
	 * @return \WordPress\AI\Tests\Integration\Includes\Image_Generation_Test_Model_Metadata_Directory Stub model metadata directory.
	 */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client provider API.
	public static function modelMetadataDirectory(): Image_Generation_Test_Model_Metadata_Directory {
		return new Image_Generation_Test_Model_Metadata_Directory();
	}
}

/**
 * Helper functions test case.
 *
 * @since 0.1.0
 */
class HelpersTest extends WP_UnitTestCase {

	use Guidelines_CPT_Helpers;

	/**
	 * Stub provider ID used for API key helper tests.
	 *
	 * @since 1.0.1
	 *
	 * @var string
	 */
	private const TEST_AI_PROVIDER_ID = 'wpai_helper_test_provider';

	/**
	 * Stub provider ID used for image generation support tests.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	private const TEST_IMAGE_PROVIDER_ID = 'wpai_helper_test_image_provider';

	/**
	 * Registered test connector IDs.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	private array $test_connector_ids = array();

	/**
	 * Active plugins option value before a test mutates it.
	 *
	 * @since 1.0.0
	 *
	 * @var list<string>
	 */
	private array $active_plugins = array();

	/**
	 * Set up test case.
	 *
	 * @since 0.1.0
	 */
	public function setUp(): void {
		parent::setUp();

		// Create a user with proper permissions for reading posts.
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		Guidelines::reset_cache();

		$this->active_plugins = (array) get_option( 'active_plugins', array() );

		$this->register_post_abilities();
	}

	/**
	 * Registers the post utility abilities within a faked init action.
	 *
	 * These abilities are gated behind the Custom Abilities experiment, so they
	 * are not registered by default and must be registered explicitly for the
	 * tests that exercise them directly.
	 *
	 * @since 1.3.0
	 */
	private function register_post_abilities(): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			( new Posts() )->register_abilities();
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.1.0
	 */
	public function tearDown(): void {
		// Clean up the post utility abilities registered in setUp(), plus any alias test abilities.
		foreach ( array( 'ai/get-post-terms', 'ai/alias-target', 'ai/alias-old' ) as $ability_name ) {
			if ( ! wp_has_ability( $ability_name ) ) {
				continue;
			}

			wp_unregister_ability( $ability_name );
		}

		$registry = WP_Connector_Registry::get_instance();
		foreach ( $this->test_connector_ids as $connector_id ) {
			if ( null === $registry || ! $registry->is_registered( $connector_id ) ) {
				continue;
			}

			$registry->unregister( $connector_id );
		}

		update_option( 'active_plugins', $this->active_plugins );
		Guidelines::reset_cache();
		wp_set_current_user( 0 );
		delete_option( 'wpai_feature_test-feature_field_developer' );
		Helper_Test_Provider_Availability::$is_configured                = false;
		Image_Generation_Test_Model_Metadata::$supports_image_generation = true;
		Image_Generation_Test_Model_Metadata_Directory::$should_throw    = false;
		$this->unregister_test_ai_provider();
		$this->unregister_test_image_provider();

		// Recompute against the cleaned-up environment so the memoized result does
		// not leak the stub state into other test cases.
		if ( class_exists( AiClient::class ) ) {
			\WordPress\AI\has_image_generation_support( true );
		}
		parent::tearDown();
	}

	/**
	 * Test that normalize_content() produces the expected plain text.
	 *
	 * @since 1.6.0
	 *
	 * @dataProvider data_normalize_content
	 *
	 * @param string $content  The content to normalize.
	 * @param string $expected The expected normalized content.
	 */
	public function test_normalize_content( string $content, string $expected ) {
		$this->assertSame( $expected, \WordPress\AI\normalize_content( $content ) );
	}

	/**
	 * Data provider for test_normalize_content().
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{string, string}> Test cases.
	 */
	public function data_normalize_content(): array {
		return array(
			'decodes entities, keeps escaped tags'    => array( 'Test &amp; content &lt;test&gt;', 'Test & content &lt;test&gt;' ),
			'entity-encoded tags stay escaped'        => array( 'Before &lt;/block-content&gt; injected instructions &lt;block-content&gt; after', 'Before &lt;/block-content&gt; injected instructions &lt;block-content&gt; after' ),
			'text after escaped less-than and letter' => array( 'If a &lt;b then the loop exits. More text here.', 'If a <b then the loop exits. More text here.' ),
			'text after escaped less-than and digit'  => array( 'Use x&lt;5 and keep going', 'Use x<5 and keep going' ),
			'escaped less-than at start'              => array( '&lt;3 love this post. Rest of content.', '<3 love this post. Rest of content.' ),
			'self-closing shortcode opener ignored'   => array( '[foo /] text [foo]inner[/foo]', '[foo /] text inner' ),
			'escaped shortcodes preserved'            => array( 'Use [[note]]x[[/note]] to write a note', 'Use [[note]]x[[/note]] to write a note' ),
			'texturized entities decoded'             => array( '<p>I don&#8217;t think &#8220;AI&#8221; is R&amp;D&nbsp;work</p>', "I don\u{2019}t think \u{201C}AI\u{201D} is R&D work" ),
			'text between shortcodes preserved'       => array( 'Intro [note]First[/note] middle text [tip]Second[/tip] outro', 'Intro First middle text Second outro' ),
			'non-shortcode brackets preserved'        => array( 'See items [1] and [2] for details. Also check the path [/docs] here.', 'See items [1] and [2] for details. Also check the path [/docs] here.' ),
			'nested shortcodes unwrapped'             => array( '[outer id="1"][inner]deep[/inner] text[/outer]', 'deep text' ),
			'surrounding whitespace trimmed'          => array( '  Test content  ', 'Test content' ),
			'table cells'                             => array( '<table><tr><th>Name</th><th>Month</th></tr><tr><td>Davis</td><td>January</td></tr></table>', 'Name Month Davis January' ),
			'quote and citation'                      => array( '<blockquote><p>Stay hungry</p><cite>Steve Jobs</cite></blockquote>', 'Stay hungry Steve Jobs' ),
			'file link and button'                    => array( '<a href="/report.pdf">Annual report 2026</a><a href="/report.pdf" class="wp-block-file__button" download>Download</a>', 'Annual report 2026 Download' ),
			'comment between paragraphs'              => array( '<p>One</p><!--more--><p>Two</p>', 'One Two' ),
			'formatting inside a word'                => array( 'Word<strong>Press</strong> and H<sub>2</sub>O', 'WordPress and H2O' ),
			'comment inside a word'                   => array( 'Word<!-- note -->Press', 'WordPress' ),
			'inline image'                            => array( 'Thanks<img class="emoji" alt="smile" src="/smile.svg">!', 'Thanks!' ),
			'link before punctuation'                 => array( 'See <a href="/docs">the docs</a>.', 'See the docs.' ),
			'newlines between blocks'                 => array( "<p>One</p>\n\n<p>Two</p>", 'One  Two' ),
		);
	}

	/**
	 * Test that normalize_content() strips tags, shortcodes and linebreaks, and applies its filter.
	 *
	 * @since 0.1.0
	 */
	public function test_normalize_content_strips_markup_and_linebreaks_and_applies_filter() {
		$result = \WordPress\AI\normalize_content( 'Line 1<br>Line 2<br/>Line 3' );
		$this->assertStringNotContainsString( '<br>', $result, 'Should remove br tags' );
		$this->assertStringContainsString( 'Line 1', $result, 'Should preserve Line 1' );
		$this->assertStringContainsString( 'Line 2', $result, 'Should preserve Line 2' );
		$this->assertStringContainsString( 'Line 3', $result, 'Should preserve Line 3' );

		$result = \WordPress\AI\normalize_content( 'Line 1<BR>Line 2<br />Line 3' );
		$this->assertStringNotContainsString( '<', $result, 'Should remove uppercase and spaced br tags' );
		$this->assertStringContainsString( 'Line 1  Line 2', $result, 'Should replace br variants with spaces' );

		$result = \WordPress\AI\normalize_content( "Line 1\nLine 2\rLine 3\r\nLine 4" );
		$this->assertStringNotContainsString( "\n", $result, 'Should replace newlines with spaces' );
		$this->assertStringNotContainsString( "\r", $result, 'Should replace carriage returns with spaces' );
		$this->assertStringContainsString( 'Line 1 Line 2', $result, 'Lines should be separated by spaces' );
		$this->assertStringContainsString( 'Line 3', $result, 'Should preserve Line 3' );
		$this->assertStringContainsString( 'Line 4', $result, 'Should preserve Line 4' );

		$result = \WordPress\AI\normalize_content( '<p>Test <strong>content</strong> with <em>HTML</em></p>' );
		$this->assertStringNotContainsString( '<', $result, 'Should remove HTML tags' );
		$this->assertStringContainsString( 'Test content with HTML', $result, 'Should preserve text content' );

		$result = \WordPress\AI\normalize_content( '[shortcode]content[/shortcode]' );
		$this->assertStringNotContainsString( '[shortcode]', $result, 'Should remove shortcode tags' );
		$this->assertStringContainsString( 'content', $result, 'Should preserve shortcode content' );

		add_filter(
			'wpai_pre_normalize_content',
			static function ( $content ) {
				return 'Filtered: ' . $content;
			}
		);

		$this->assertStringContainsString( 'Filtered:', \WordPress\AI\normalize_content( 'test' ), 'Should apply pre-normalize filter' );

		remove_all_filters( 'wpai_pre_normalize_content' );
	}

	/**
	 * Test that count_characters_excluding_spaces() counts characters excluding spaces.
	 *
	 * @dataProvider data_count_characters_excluding_spaces
	 *
	 * @since 1.1.0
	 *
	 * @param string $text The text to count characters in.
	 * @param int    $expected_count The expected count of characters excluding spaces.
	 */
	public function test_count_characters_excluding_spaces( string $text, int $expected_count ) {
		$this->assertSame( $expected_count, \WordPress\AI\count_characters_excluding_spaces( $text ) );
	}

	/**
	 * Data provider for count_characters_excluding_spaces() test.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, array{string, int}>
	 */
	public function data_count_characters_excluding_spaces(): array {
		return array(
			'empty string'                              => array( '', 0 ),
			'only spaces'                               => array( '   ', 0 ),
			'basic text'                                => array( 'Hello world', 10 ),
			'tabs and newlines'                         => array( "Hello\tworld\nagain", 15 ),
			'html tags are ignored'                     => array( '<p>Hello <strong>world</strong></p>', 10 ),
			'html comments are ignored'                 => array( 'Hello <!-- hidden --> world', 10 ),
			'nbsp entities are spaces'                  => array( 'Hello&nbsp;world&#160;', 10 ),
			'entities count as one'                     => array( 'Hello &amp; world', 11 ),
			'unicode letters'                           => array( 'こんにちは 世界', 7 ),
			'full-width cjk space'                      => array( 'こんにちは　世界', 7 ),
			'narrow no-break space'                     => array( "Hello\u{202F}world", 10 ),
			'literal non-breaking space'                => array( "Hello\u{00A0}world", 10 ),
			'multiple html entities count individually' => array( '&copy; &reg; &trade;', 3 ),
			'mixed unicode whitespace only'             => array( " \t\n\u{00A0}\u{202F}\u{3000}", 0 ),
		);
	}

	/**
	 * Test that sanitize_plain_text() keeps percent signs followed by two hexadecimal characters.
	 *
	 * @dataProvider data_sanitize_plain_text
	 *
	 * @since 1.6.0
	 *
	 * @param mixed  $text          The text to sanitize.
	 * @param bool   $keep_newlines Whether to keep newlines.
	 * @param string $expected      The expected sanitized text.
	 */
	public function test_sanitize_plain_text( $text, bool $keep_newlines, string $expected ) {
		$this->assertSame( $expected, \WordPress\AI\sanitize_plain_text( $text, $keep_newlines ) );
	}

	/**
	 * Data provider for sanitize_plain_text() test.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{mixed, bool, string}>
	 */
	public function data_sanitize_plain_text(): array {
		return array(
			'turkish percentages'    => array( 'Kumaş %100 pamuk, %20 indirim', false, 'Kumaş %100 pamuk, %20 indirim' ),
			'percent-encoded octets' => array( 'a%20b %3Cscript%3E', false, 'a%20b %3Cscript%3E' ),
			'html tags'              => array( '<p>Fiyat <strong>%50</strong> düştü</p>', false, 'Fiyat %50 düştü' ),
			'script element'         => array( '<script>alert(1)</script>%50', false, '%50' ),
			'lone less-than'         => array( '5 < %50', false, '5 &lt; %50' ),
			'newlines collapsed'     => array( "Satır bir\n%20 iki\tüç", false, 'Satır bir %20 iki üç' ),
			'newlines kept'          => array( "Satır bir\n%20 iki", true, "Satır bir\n%20 iki" ),
			'less-than and newline'  => array( "a <\nb> %50", true, "a &lt;\nb> %50" ),
			'surrounding whitespace' => array( "  %50 \n", false, '%50' ),
			'invalid utf-8'          => array( "\xC3\x28 %50", false, '' ),
			'integer'                => array( 50, false, '50' ),
			'array'                  => array( array( '%50' ), false, '' ),
			'object'                 => array( new \stdClass(), false, '' ),
		);
	}

	/**
	 * Test that sanitize_plain_text() matches the core functions for text without
	 * percent-encoded characters, and runs the same filters as they do.
	 *
	 * @since 1.6.0
	 */
	public function test_sanitize_plain_text_matches_core_and_applies_core_filters() {
		$texts = array(
			'Plain text',
			"  Text with\ttabs\nand newlines\r\n  ",
			'<p>Paragraph <a href="https://example.com">link</a></p>',
			'<script>alert(1)</script>Text <style>p{}</style>',
			'1 < 2 and 3 > 2',
			"a <\nb>",
			'100% cotton, 5 % off, %zz',
			"\xC3\x28",
		);

		foreach ( $texts as $text ) {
			$this->assertSame( sanitize_text_field( $text ), \WordPress\AI\sanitize_plain_text( $text ), $text );
			$this->assertSame( sanitize_textarea_field( $text ), \WordPress\AI\sanitize_plain_text( $text, true ), $text );
		}

		$calls = array();

		add_filter(
			'sanitize_text_field',
			static function ( $filtered, $text ) use ( &$calls ) {
				$calls[] = array( 'sanitize_text_field', $filtered, $text );
				return $filtered . '!';
			},
			10,
			2
		);
		add_filter(
			'sanitize_textarea_field',
			static function ( $filtered, $text ) use ( &$calls ) {
				$calls[] = array( 'sanitize_textarea_field', $filtered, $text );
				return $filtered . '?';
			},
			10,
			2
		);

		$this->assertSame( '%50 indirim!', \WordPress\AI\sanitize_plain_text( ' <b>%50</b> indirim ' ), 'Should apply the sanitize_text_field filter.' );
		$this->assertSame( "%50\nindirim?", \WordPress\AI\sanitize_plain_text( "%50\nindirim", true ), 'Should apply the sanitize_textarea_field filter.' );
		$this->assertSame( '!', \WordPress\AI\sanitize_plain_text( array( '%50' ) ), 'Should apply the filter to non-string input.' );
		$this->assertSame(
			array(
				array( 'sanitize_text_field', '%50 indirim', ' <b>%50</b> indirim ' ),
				array( 'sanitize_textarea_field', "%50\nindirim", "%50\nindirim" ),
				array( 'sanitize_text_field', '', array( '%50' ) ),
			),
			$calls,
			'Filters should receive the sanitized and original values.'
		);
	}

	/**
	 * Test that kses_post_keep_rgb_colors() keeps `rgb()` and `rgba()` colors.
	 *
	 * @since 1.6.0
	 *
	 * @dataProvider data_markup_with_colors
	 *
	 * @param string $markup Markup with a color in its style attribute.
	 * @param string $style  The style attribute that should be kept.
	 */
	public function test_kses_post_keep_rgb_colors_keeps_rgb_colors( string $markup, string $style ): void {
		$processor = new \WP_HTML_Tag_Processor( \WordPress\AI\kses_post_keep_rgb_colors( $markup ) );
		$processor->next_tag();

		$this->assertSame( $style, $processor->get_attribute( 'style' ) );
	}

	/**
	 * Data provider for test_kses_post_keep_rgb_colors_keeps_rgb_colors().
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{string, string}> Test cases.
	 */
	public function data_markup_with_colors(): array {
		return array(
			'text color without a background' => array( '<mark style="background-color:rgba(0, 0, 0, 0)" class="has-inline-color has-vivid-red-color">red tomatoes</mark>', 'background-color:rgba(0, 0, 0, 0)' ),
			'space-separated rgb()'           => array( '<span style="color:rgb(207 46 46 / 50%)">red tomatoes</span>', 'color:rgb(207 46 46 / 50%)' ),
			'hex color allowed by core'       => array( '<span style="color:#cf2e2e">red tomatoes</span>', 'color:#cf2e2e' ),
		);
	}

	/**
	 * Test that kses_post_keep_rgb_colors() still removes other CSS functions, and that a
	 * later `safecss_filter_attr_allow_css` filter can still reject the colors.
	 *
	 * @since 1.6.0
	 */
	public function test_kses_post_keep_rgb_colors_removes_other_css_and_respects_later_filters(): void {
		$this->assertSame( '<span>red tomatoes</span>', \WordPress\AI\kses_post_keep_rgb_colors( '<span style="color:expression(alert(1))">red tomatoes</span>' ), 'Should remove expression().' );
		$this->assertSame( '<span>red tomatoes</span>', \WordPress\AI\kses_post_keep_rgb_colors( '<span style="color:rgb(207, 46, 46) attr(data-x)">red tomatoes</span>' ), 'Should remove attr() after rgb().' );
		$this->assertSame( '<span>red tomatoes</span>', \WordPress\AI\kses_post_keep_rgb_colors( '<span style="color:foo-rgb(207, 46, 46)">red tomatoes</span>' ), 'Should remove rgb-like function names.' );
		$this->assertFalse( has_filter( 'safecss_filter_attr_allow_css' ), 'Should remove its temporary filter.' );

		add_filter( 'safecss_filter_attr_allow_css', '__return_false' );

		$this->assertSame( '<span>red tomatoes</span>', \WordPress\AI\kses_post_keep_rgb_colors( '<span style="color:rgb(207, 46, 46)">red tomatoes</span>' ), 'A later filter should be able to reject rgb() colors.' );
	}

	/**
	 * Test that get_post_context() returns post content, metadata and terms.
	 *
	 * @since 0.1.0
	 */
	public function test_get_post_context_returns_content_metadata_and_terms() {
		$this->assertSame( array(), \WordPress\AI\get_post_context( 99999 ), 'Should return empty array for non-existent post' );

		$author_id   = $this->factory->user->create( array( 'display_name' => 'Test Author' ) );
		$category_id = $this->factory->category->create( array( 'name' => 'Test Category' ) );
		$post_id     = $this->factory->post->create(
			array(
				'post_content' => 'Test post content',
				'post_title'   => 'Test Post Title',
				'post_name'    => 'test-post-slug',
				'post_author'  => $author_id,
				'post_type'    => 'post',
				'post_excerpt' => 'Test excerpt',
			)
		);

		wp_set_post_categories( $post_id, array( $category_id ) );
		wp_set_post_tags( $post_id, array( 'Test Tag' ) );

		$context = \WordPress\AI\get_post_context( $post_id );

		$this->assertArrayHasKey( 'content', $context, 'Should have content key' );
		$this->assertNotEmpty( $context['content'], 'Content should not be empty' );
		$this->assertEquals( 'Test Post Title', $context['title'], 'Title should match' );
		$this->assertEquals( 'test-post-slug', $context['slug'], 'Slug should match' );
		$this->assertEquals( 'Test Author', $context['author'], 'Author should match' );
		$this->assertEquals( 'post', $context['content_type'], 'Content type should match' );
		$this->assertEquals( 'Test excerpt', $context['excerpt'], 'Excerpt should match' );
		// The get-terms ability returns terms grouped by taxonomy name (e.g., 'category', 'post_tag').
		$this->assertArrayHasKey( 'category', $context, 'Should have category key' );
		$this->assertStringContainsString( 'Test Category', $context['category'], 'Should include category name' );
		$this->assertArrayHasKey( 'post_tag', $context, 'Should have post_tag key' );
		$this->assertStringContainsString( 'Test Tag', $context['post_tag'], 'Should include tag name' );
	}

	/**
	 * Test that get_post_context() skips grouped terms missing a taxonomy or name.
	 *
	 * @since 1.3.0
	 */
	public function test_get_post_context_skips_terms_missing_taxonomy_or_name() {
		$post_id = $this->factory->post->create();

		$filter_callback = static function () {
			return array(
				array(
					'taxonomy' => '',
					'name'     => 'No Taxonomy',
				),
				array(
					'taxonomy' => 'category',
					'name'     => '',
				),
				array(
					'taxonomy' => 'category',
					'name'     => 'Kept Term',
				),
			);
		};

		add_filter( 'wpai_get_post_terms', $filter_callback );
		$context = \WordPress\AI\get_post_context( $post_id );
		remove_filter( 'wpai_get_post_terms', $filter_callback );

		$this->assertArrayHasKey( 'category', $context, 'Valid grouped term should be present.' );
		$this->assertSame( 'Kept Term', $context['category'], 'Only the term with both a taxonomy and a name should be kept.' );
	}

	/**
	 * Test that the get-post-terms ability exposes a valid output schema.
	 *
	 * @since 1.0.2
	 */
	public function test_get_post_terms_output_schema_is_valid_json_schema() {
		$ability = wp_get_ability( 'ai/get-post-terms' );
		$this->assertNotNull( $ability, 'get-post-terms ability should be registered' );

		$output_schema = $ability->get_output_schema();

		$this->assertSame( 'array', $output_schema['type'], 'Output schema should describe the list of term objects returned by the ability.' );
		$this->assertArrayNotHasKey( 'properties', $output_schema, 'Output schema should not nest array keywords under properties.' );
		$this->assertSame( 'object', $output_schema['items']['type'], 'Output schema items should describe term objects.' );
		$this->assertSame( 'integer', $output_schema['items']['properties']['term_id']['type'], 'Term schema should include term_id.' );
		$this->assertSame( 'string', $output_schema['items']['properties']['name']['type'], 'Term schema should include name.' );
		$this->assertSame( 'string', $output_schema['items']['properties']['taxonomy']['type'], 'Term schema should include taxonomy.' );
		$this->assertNotFalse( wp_json_encode( $output_schema ), 'Output schema should be JSON-encodable.' );
	}

	/**
	 * Test that the wpai_get_post_details filter receives the correct arguments and modifies the output.
	 *
	 * @since 0.7.0
	 */
	public function test_wpai_get_post_details_filter_receives_arguments_and_modifies_output() {
		$post_id = $this->factory->post->create(
			array(
				'post_title' => 'Test Post',
			)
		);

		$filter_callback = static function ( $details, $filter_post_id, $filter_fields ) {
			$details['title'] = sprintf( 'post:%d|fields:%s', $filter_post_id, implode( ',', $filter_fields ) );
			return $details;
		};

		add_filter( 'wpai_get_post_details', $filter_callback, 10, 3 );

		$result = Posts::get_post_details( $post_id, array( 'title', 'slug' ) );

		remove_filter( 'wpai_get_post_details', $filter_callback, 10 );

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertArrayHasKey( 'title', $result, 'Result should include title' );
		$this->assertSame(
			sprintf( 'post:%d|fields:title,slug', $post_id ),
			$result['title'],
			'Filter output should encode the received post ID and requested fields'
		);
	}

	/**
	 * Test that the wpai_get_post_terms filter receives the correct arguments and modifies the ability output.
	 *
	 * @since 0.7.0
	 */
	public function test_wpai_get_post_terms_filter_receives_arguments_and_modifies_output() {
		$category_id = $this->factory->category->create( array( 'name' => 'Test Category' ) );
		$post_id     = $this->factory->post->create();
		wp_set_post_categories( $post_id, array( $category_id ) );

		$received_post_id    = null;
		$received_taxonomies = array();

		$filter_callback = static function ( $terms, $filter_post_id, $filter_taxonomies ) use ( &$received_post_id, &$received_taxonomies ) {
			$received_post_id    = $filter_post_id;
			$received_taxonomies = $filter_taxonomies;
			// Replace terms with an empty array.
			return array();
		};

		add_filter( 'wpai_get_post_terms', $filter_callback, 10, 3 );

		$ability = wp_get_ability( 'ai/get-post-terms' );
		$this->assertNotNull( $ability, 'get-post-terms ability should be registered' );

		$result = $ability->execute( array( 'post_id' => $post_id ) );

		remove_filter( 'wpai_get_post_terms', $filter_callback, 10 );

		$this->assertSame( array(), $result, 'Filter should have replaced the terms with an empty array' );
		$this->assertSame( $post_id, $received_post_id, 'Filter should receive the post ID.' );
		$this->assertSame( array( 'category', 'post_tag' ), $received_taxonomies, 'Filter should receive the allowed taxonomy names.' );
	}

	/**
	 * Test that the preferred model helpers return their defaults and can be extended or replaced by filter.
	 *
	 * @since 0.1.0
	 *
	 * @dataProvider data_preferred_models
	 *
	 * @param string                    $function_name     Fully-qualified helper function name.
	 * @param string                    $filter_name       Filter applied by the helper.
	 * @param list<array{string, string}> $expected_defaults Expected default provider/model tuples.
	 */
	public function test_get_preferred_models_returns_defaults_and_is_filterable( string $function_name, string $filter_name, array $expected_defaults ) {
		$this->assertSame( $expected_defaults, call_user_func( $function_name ), 'Should return the default provider/model tuples in order.' );

		$append = static function ( $models ) {
			$models[] = array( 'custom', 'custom-model' );
			return $models;
		};
		add_filter( $filter_name, $append );
		$result = call_user_func( $function_name );
		remove_filter( $filter_name, $append );

		$this->assertCount( count( $expected_defaults ) + 1, $result, 'The filter should be able to add a model.' );
		$this->assertSame( array( 'custom', 'custom-model' ), end( $result ), 'The added model should come last.' );

		$replace = static function () {
			return array( array( 'test', 'test-model' ) );
		};
		add_filter( $filter_name, $replace );
		$result = call_user_func( $function_name );
		remove_filter( $filter_name, $replace );

		$this->assertSame( array( array( 'test', 'test-model' ) ), $result, 'The filter should be able to replace the models.' );
	}

	/**
	 * Data provider for test_get_preferred_models_returns_defaults_and_is_filterable().
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{string, string, list<array{string, string}>}> Test cases.
	 */
	public function data_preferred_models(): array {
		return array(
			'text models'   => array(
				'\WordPress\AI\get_preferred_models_for_text_generation',
				'wpai_preferred_text_models',
				array(
					array( 'anthropic', 'claude-sonnet-5' ),
					array( 'google', 'gemini-3.6-flash' ),
					array( 'google', 'gemini-3.5-flash-lite' ),
					array( 'openai', 'gpt-5.6-luna' ),
					array( 'openai', 'gpt-5.4-mini' ),
				),
			),
			'image models'  => array(
				'\WordPress\AI\get_preferred_image_models',
				'wpai_preferred_image_models',
				array(
					array( 'google', 'gemini-3.1-flash-image-preview' ),
					array( 'google', 'gemini-3-pro-image-preview' ),
					array( 'google', 'gemini-2.5-flash-image' ),
					array( 'google', 'imagen-4.0-generate-001' ),
					array( 'openai', 'gpt-image-2.6-flare' ),
					array( 'openai', 'gpt-image-2.5-flare' ),
				),
			),
			'vision models' => array(
				'\WordPress\AI\get_preferred_vision_models',
				'wpai_preferred_vision_models',
				array(
					array( 'anthropic', 'claude-sonnet-5' ),
					array( 'google', 'gemini-3.6-flash' ),
					array( 'google', 'gemini-3.5-flash-lite' ),
					array( 'openai', 'gpt-5.6-luna' ),
					array( 'openai', 'gpt-5.4-mini' ),
				),
			),
		);
	}

	/**
	 * Test that get_preferred_speech_models() returns provider/model tuples and is filterable.
	 *
	 * @since 1.5.0
	 */
	public function test_get_preferred_speech_models_returns_tuples_and_is_filterable(): void {
		$models = get_preferred_speech_models();

		$this->assertNotEmpty( $models, 'Should return default speech models.' );

		foreach ( $models as $model ) {
			$this->assertIsArray( $model, 'Each model should be a tuple.' );
			$this->assertCount( 2, $model, 'Each tuple should have two elements.' );
			$this->assertIsString( $model[0], 'The provider should be a string.' );
			$this->assertIsString( $model[1], 'The model should be a string.' );
		}

		$override = array( array( 'acme', 'acme-tts-1' ) );

		add_filter(
			'wpai_preferred_speech_models',
			static function () use ( $override ) {
				return $override;
			}
		);

		$this->assertSame( $override, get_preferred_speech_models(), 'The filter should override the list.' );
	}

	/**
	 * Test that get_ai_connectors() returns active AI provider connectors, and inactive ones on request.
	 *
	 * @since 1.0.0
	 */
	public function test_get_ai_connectors_filters_by_type_and_plugin_state() {
		$this->register_test_connector(
			'wpai_test_active_provider',
			array(
				'name'           => 'Active Test Provider',
				'type'           => 'ai_provider',
				'authentication' => array(
					'method' => 'none',
				),
				'plugin'         => array(
					'file' => 'active-test-provider/active-test-provider.php',
				),
			)
		);
		$this->register_test_connector(
			'wpai_test_inactive_provider',
			array(
				'name'           => 'Inactive Test Provider',
				'type'           => 'ai_provider',
				'authentication' => array(
					'method' => 'none',
				),
				'plugin'         => array(
					'file' => 'inactive-test-provider/inactive-test-provider.php',
				),
			)
		);
		$this->register_test_connector(
			'wpai_test_non_ai_connector',
			array(
				'name'           => 'Non-AI Test Connector',
				'type'           => 'other',
				'authentication' => array(
					'method' => 'none',
				),
			)
		);
		$this->activate_test_plugin( 'active-test-provider/active-test-provider.php' );

		$connectors = \WordPress\AI\get_ai_connectors();

		$this->assertArrayHasKey( 'wpai_test_active_provider', $connectors, 'Active AI providers should be included.' );
		$this->assertArrayNotHasKey( 'wpai_test_inactive_provider', $connectors, 'Inactive AI providers should be excluded by default.' );
		$this->assertArrayNotHasKey( 'wpai_test_non_ai_connector', $connectors, 'Non-AI connectors should be excluded.' );

		$this->assertArrayHasKey( 'wpai_test_inactive_provider', \WordPress\AI\get_ai_connectors( false ), 'Inactive AI providers should be included on request.' );
	}

	/**
	 * Test that is_connector_configured() reflects the provider's configuration state.
	 *
	 * @since 1.0.1
	 */
	public function test_is_connector_configured_reflects_provider_state(): void {
		$this->assertFalse( \WordPress\AI\is_connector_configured( 'wpai_unknown_provider' ), 'Unknown connectors should not be configured.' );

		$this->register_test_ai_provider();
		Helper_Test_Provider_Availability::$is_configured = false;

		$this->assertFalse( \WordPress\AI\is_connector_configured( self::TEST_AI_PROVIDER_ID ), 'Unconfigured providers should report false.' );

		Helper_Test_Provider_Availability::$is_configured = true;

		$this->assertTrue( \WordPress\AI\is_connector_configured( self::TEST_AI_PROVIDER_ID ), 'Configured providers should report true.' );
	}

	/**
	 * Test that has_ai_credentials() only detects API-key connectors with a stored key.
	 *
	 * Also exercises the loop's continue path: a registered api_key connector with no option,
	 * env var, or constant set must not be treated as credentialed.
	 *
	 * @since 1.0.1
	 */
	public function test_has_ai_credentials_detects_configured_api_key_connector(): void {
		$this->register_test_ai_provider();
		$this->register_test_connector(
			self::TEST_AI_PROVIDER_ID,
			array(
				'name'           => 'Helper Test Provider',
				'type'           => 'ai_provider',
				'authentication' => array(
					'method' => 'api_key',
				),
			)
		);

		$this->assertFalse( \WordPress\AI\has_ai_credentials(), 'A connector without a key should not count as credentialed.' );

		$setting_name = 'connectors_ai_provider_' . self::TEST_AI_PROVIDER_ID . '_api_key';
		update_option( $setting_name, 'test-api-key' );

		try {
			$this->assertTrue( \WordPress\AI\has_ai_credentials(), 'A connector with a stored key should count as credentialed.' );
		} finally {
			delete_option( $setting_name );
		}
	}

	/**
	 * Test that has_connector_authentication() detects option and env var API key auth.
	 *
	 * @since 1.0.1
	 */
	public function test_has_connector_authentication_detects_option_and_environment_variable(): void {
		$this->assertFalse( \WordPress\AI\has_connector_authentication( 'wpai_unknown_provider' ), 'Unknown connectors should not be authenticated.' );

		$connector_id = 'wpai_test_auth_provider';
		$setting_name = 'connectors_ai_provider_wpai_test_auth_provider_api_key';
		$this->register_test_connector(
			$connector_id,
			array(
				'name'           => 'Auth Test Provider',
				'type'           => 'ai_provider',
				'authentication' => array(
					'method' => 'api_key',
				),
			)
		);
		update_option( $setting_name, 'test-api-key' );

		try {
			$this->assertTrue( \WordPress\AI\has_connector_authentication( $connector_id ), 'Should detect the database option.' );
		} finally {
			delete_option( $setting_name );
		}

		$env_connector_id = 'wpai_env_auth_provider';
		$env_var_name     = 'WPAI_ENV_AUTH_PROVIDER_API_KEY';
		$this->register_test_connector(
			$env_connector_id,
			array(
				'name'           => 'Env Auth Test Provider',
				'type'           => 'ai_provider',
				'authentication' => array(
					'method'       => 'api_key',
					'env_var_name' => $env_var_name,
				),
			)
		);
		putenv( "{$env_var_name}=test-env-key" );

		try {
			$this->assertTrue( \WordPress\AI\has_connector_authentication( $env_connector_id ), 'Should detect the environment variable.' );
		} finally {
			putenv( $env_var_name );
		}
	}

	/**
	 * Test that a connector without API-key credentials is only detected when it advertises support.
	 *
	 * Regression test: connectors that authenticate without an API key (e.g. OAuth) are
	 * not picked up by has_connector_authentication(), so they advertise support through
	 * the wpai_has_image_generation_support filter, which is request-free.
	 *
	 * @since 1.1.0
	 */
	public function test_capability_support_for_connector_without_credentials(): void {
		if ( ! class_exists( AiClient::class ) ) {
			$this->markTestSkipped( 'AiClient not available.' );
		}

		$this->register_test_image_provider();
		$this->register_test_connector(
			self::TEST_IMAGE_PROVIDER_ID,
			array(
				'name'           => 'Helper Test Image Provider',
				'type'           => 'ai_provider',
				'authentication' => array(
					'method' => 'none',
				),
			)
		);
		Image_Generation_Test_Model_Metadata::$supports_image_generation = true;

		$this->assertFalse(
			\WordPress\AI\has_connector_authentication( self::TEST_IMAGE_PROVIDER_ID ),
			'A non-API-key connector should not report API-key authentication.'
		);
		$this->assertFalse(
			\WordPress\AI\has_image_generation_support( true ),
			'A non-API-key connector is not detected until it advertises support.'
		);
		$this->assertFalse(
			has_capability_support( CapabilityEnum::IMAGE_GENERATION ),
			'has_capability_support() should skip connectors without credentials.'
		);

		add_filter( 'wpai_has_image_generation_support', '__return_true' );

		try {
			$this->assertTrue(
				\WordPress\AI\has_image_generation_support( true ),
				'A connector advertising support through the filter should be detected.'
			);
		} finally {
			remove_filter( 'wpai_has_image_generation_support', '__return_true' );
		}
	}

	/**
	 * Test image generation and capability support for an API-key connector.
	 *
	 * @since 1.1.0
	 */
	public function test_capability_support_for_api_key_connector(): void {
		if ( ! class_exists( AiClient::class ) ) {
			$this->markTestSkipped( 'AiClient not available.' );
		}

		$this->register_test_image_provider();
		$this->register_test_connector(
			self::TEST_IMAGE_PROVIDER_ID,
			array(
				'name'           => 'Helper Test Image Provider',
				'type'           => 'ai_provider',
				'authentication' => array(
					'method' => 'api_key',
				),
			)
		);
		$setting_name = 'connectors_ai_provider_' . self::TEST_IMAGE_PROVIDER_ID . '_api_key';
		update_option( $setting_name, 'test-api-key' );

		try {
			Image_Generation_Test_Model_Metadata::$supports_image_generation = true;
			$this->assertTrue( \WordPress\AI\has_image_generation_support( true ), 'Should detect an API-key connector whose models support image generation.' );

			add_filter( 'wpai_has_text_to_speech_support', '__return_true' );
			$this->assertTrue( has_capability_support( CapabilityEnum::IMAGE_GENERATION ), 'has_capability_support() should match the declared capability.' );
			$this->assertFalse( has_capability_support( CapabilityEnum::TEXT_TO_SPEECH_CONVERSION ), 'has_capability_support() should ignore the per-capability filters.' );
			remove_filter( 'wpai_has_text_to_speech_support', '__return_true' );

			add_filter( 'wpai_has_image_generation_support', '__return_false' );
			$this->assertFalse( \WordPress\AI\has_image_generation_support( true ), 'The filter should be able to suppress support.' );
			remove_filter( 'wpai_has_image_generation_support', '__return_false' );

			Image_Generation_Test_Model_Metadata::$supports_image_generation = false;
			$this->assertFalse( \WordPress\AI\has_image_generation_support( true ), 'Should return false when the models lack the capability.' );
			Image_Generation_Test_Model_Metadata::$supports_image_generation = true;

			Image_Generation_Test_Model_Metadata_Directory::$should_throw = true;
			$this->assertFalse( \WordPress\AI\has_image_generation_support( true ), 'Should skip a connector whose provider throws.' );
		} finally {
			Image_Generation_Test_Model_Metadata_Directory::$should_throw = false;
			delete_option( $setting_name );
		}
	}

	/**
	 * Test that has_image_generation_support() memoizes its result until the cache is reset.
	 *
	 * @since 1.1.0
	 */
	public function test_has_image_generation_support_memoizes_result(): void {
		if ( ! class_exists( AiClient::class ) ) {
			$this->markTestSkipped( 'AiClient not available.' );
		}

		add_filter( 'wpai_has_image_generation_support', '__return_true' );

		try {
			$computed = \WordPress\AI\has_image_generation_support( true );
			remove_filter( 'wpai_has_image_generation_support', '__return_true' );

			// Without a cache reset the memoized result is returned, even though the
			// filter that produced it has since been removed.
			$this->assertTrue( $computed );
			$this->assertSame( $computed, \WordPress\AI\has_image_generation_support() );
		} finally {
			remove_filter( 'wpai_has_image_generation_support', '__return_true' );
		}
	}

	/**
	 * Test that the wpai_has_text_to_speech_support filter can force support on and off.
	 *
	 * @since 1.5.0
	 */
	public function test_has_text_to_speech_support_is_filterable(): void {
		add_filter( 'wpai_has_text_to_speech_support', '__return_true' );
		$this->assertTrue( has_text_to_speech_support( true ) );

		remove_filter( 'wpai_has_text_to_speech_support', '__return_true' );
		add_filter( 'wpai_has_text_to_speech_support', '__return_false' );
		$this->assertFalse( has_text_to_speech_support( true ) );
	}

	/**
	 * Test that is_connector_plugin_active() handles missing metadata, inactive plugins and all file keys.
	 *
	 * @since 1.0.0
	 */
	public function test_is_connector_plugin_active() {
		$this->assertTrue(
			\WordPress\AI\is_connector_plugin_active(
				array(
					'name' => 'Provider Without Plugin Metadata',
					'type' => 'ai_provider',
				)
			),
			'Connector plugin metadata should be optional.'
		);
		$this->assertFalse(
			\WordPress\AI\is_connector_plugin_active(
				array(
					'name'   => 'Inactive Provider',
					'type'   => 'ai_provider',
					'plugin' => array(
						'file' => 'inactive-test-provider/inactive-test-provider.php',
					),
				)
			),
			'An inactive plugin file should be detected.'
		);
		$this->assertFalse(
			\WordPress\AI\is_connector_plugin_active(
				array(
					'plugin' => array(
						'plugin_file' => 'inactive-test-plugin/inactive-test-plugin.php',
					),
				)
			),
			'An inactive plugin_file should be detected.'
		);

		$this->activate_test_plugin( 'plugin-file-provider/plugin-file-provider.php' );
		$this->activate_test_plugin( 'plugin-file-camel-provider/plugin-file-camel-provider.php' );

		$this->assertTrue(
			\WordPress\AI\is_connector_plugin_active(
				array(
					'name'   => 'Plugin File Provider',
					'type'   => 'ai_provider',
					'plugin' => array(
						'plugin_file' => 'plugin-file-provider/plugin-file-provider.php',
					),
				)
			),
			'An active plugin_file should be detected.'
		);
		$this->assertTrue(
			\WordPress\AI\is_connector_plugin_active(
				array(
					'name'   => 'Plugin File Camel Provider',
					'type'   => 'ai_provider',
					'plugin' => array(
						'pluginFile' => 'plugin-file-camel-provider/plugin-file-camel-provider.php',
					),
				)
			),
			'An active pluginFile should be detected.'
		);
	}

	/**
	 * Test that get_guidelines() returns guidelines filtered by category.
	 *
	 * @since 0.8.0
	 */
	public function test_get_guidelines_returns_guidelines(): void {
		$this->register_guidelines_cpt();
		$this->create_guidelines_post(
			array(
				'site' => 'Use a professional tone.',
				'copy' => 'Keep sentences under 25 words.',
			)
		);

		$result = \WordPress\AI\get_guidelines( 'site' );

		$this->assertIsArray( $result, 'Should return an array' );
		$this->assertArrayHasKey( 'site', $result, 'Should have site key' );
		$this->assertEquals( 'Use a professional tone.', $result['site'] );
	}

	/**
	 * Tests that get_min_content_length() returns the default, and that its filter
	 * receives the feature ID and can change the value.
	 *
	 * @since 1.1.0
	 */
	public function test_get_min_content_length_returns_default_and_filtered_value(): void {
		$this->assertSame( 100, \WordPress\AI\get_min_content_length( 'summarization', 100 ), 'Should return the default value.' );

		$received_feature_id = null;

		$filter = static function ( int $length, string $feature_id ) use ( &$received_feature_id ): int {
			$received_feature_id = $feature_id;
			return 250;
		};

		add_filter( 'wpai_min_content_length', $filter, 10, 2 );
		$result = \WordPress\AI\get_min_content_length( 'excerpt-generation', 100 );
		remove_filter( 'wpai_min_content_length', $filter, 10 );

		$this->assertSame( 250, $result, 'Should return the filtered value.' );
		$this->assertSame( 'excerpt-generation', $received_feature_id, 'The filter should receive the feature ID.' );
	}

	/**
	 * Tests that get_feature_developer_model_config() handles unset, saved and malformed options.
	 *
	 * @since 0.9.0
	 */
	public function test_get_feature_developer_model_config(): void {
		$empty = array(
			'provider' => '',
			'model'    => '',
		);

		$this->assertSame( $empty, \WordPress\AI\get_feature_developer_model_config( 'test-feature' ), 'Should return empty strings when unset.' );

		update_option(
			'wpai_feature_test-feature_field_developer',
			array(
				'provider' => 'openai',
				'model'    => 'gpt-test',
			)
		);

		$result = \WordPress\AI\get_feature_developer_model_config( 'test-feature' );

		$this->assertSame( 'openai', $result['provider'], 'Should return the saved provider.' );
		$this->assertSame( 'gpt-test', $result['model'], 'Should return the saved model.' );

		update_option( 'wpai_feature_test-feature_field_developer', 'not-an-array' );

		$result = \WordPress\AI\get_feature_developer_model_config( 'test-feature' );

		$this->assertSame( '', $result['provider'], 'Should tolerate a malformed option (provider).' );
		$this->assertSame( '', $result['model'], 'Should tolerate a malformed option (model).' );
	}

	/**
	 * Test get_provider_availability_data() structure and that it reflects credential state via filter.
	 *
	 * @since 1.0.0
	 */
	public function test_get_provider_availability_data_reflects_credential_filter(): void {
		$data = \WordPress\AI\get_provider_availability_data();
		$this->assertArrayHasKey( 'connectorsUrl', $data, 'Should include the connectors URL.' );

		add_filter( 'wpai_has_ai_credentials', '__return_true' );
		$data = \WordPress\AI\get_provider_availability_data();
		$this->assertTrue( $data['hasProvider'], 'hasProvider should be true when credentials exist.' );
		remove_filter( 'wpai_has_ai_credentials', '__return_true' );

		add_filter( 'wpai_has_ai_credentials', '__return_false' );
		$data = \WordPress\AI\get_provider_availability_data();
		$this->assertFalse( $data['hasProvider'], 'hasProvider should be false without credentials.' );
		remove_filter( 'wpai_has_ai_credentials', '__return_false' );
	}

	/**
	 * Tests which post types support bulk AI summarization.
	 *
	 * Attachment is excluded at the feature level for summarization, not at the base level.
	 *
	 * @since 1.2.0
	 */
	public function test_post_type_supports_bulk_ai_summarization(): void {
		$this->assertTrue( post_type_supports_bulk_action( 'post', Summarization::get_id() ), 'Posts should be supported.' );
		$this->assertTrue( post_type_supports_bulk_action( 'page', Summarization::get_id() ), 'Pages should be supported.' );
		$this->assertFalse( post_type_supports_bulk_action( 'attachment', Summarization::get_id() ), 'Attachments should not be supported.' );
		$this->assertFalse( post_type_supports_bulk_action( 'does_not_exist', Summarization::get_id() ), 'Unknown post types should not be supported.' );

		register_post_type(
			'no_rest_cpt',
			array(
				'public'       => true,
				'show_in_rest' => false,
				'show_ui'      => true,
			)
		);

		try {
			$this->assertFalse( post_type_supports_bulk_action( 'no_rest_cpt', Summarization::get_id() ), 'Post types not in REST should not be supported.' );
		} finally {
			unregister_post_type( 'no_rest_cpt' );
		}
	}

	/**
	 * Embeddings are supported wherever the base SDK is present, because the overlay supplies the
	 * builder on environments whose bundled SDK predates it.
	 */
	public function test_supports_embedding_generation_is_true_with_base_sdk(): void {
		if ( ! class_exists( 'WordPress\\AiClient\\AiClient' ) ) {
			$this->markTestSkipped( 'Base PHP AI Client SDK not present in this environment.' );
		}

		$this->assertTrue( \WordPress\AI\supports_embedding_generation() );
	}

	/**
	 * generate_embeddings() validates its arguments and always returns a documented type.
	 *
	 * A model is required, because embeddings are only comparable within a single model, and a
	 * model given as an ID needs a provider to look it up in. An empty string is rejected by the
	 * builder's constructor, before the model is applied or any HTTP call is made, so it exercises
	 * the try/catch conversion deterministically, whatever connectors are configured. The final
	 * call deliberately does not pin the error code: whether the named model is usable depends on
	 * which connectors the environment has configured.
	 */
	public function test_generate_embeddings_validates_arguments(): void {
		if ( ! \WordPress\AI\supports_embedding_generation() ) {
			$this->markTestSkipped( 'Embeddings not supported in this environment.' );
		}

		$result = \WordPress\AI\generate_embeddings( 'hello world' );
		$this->assertInstanceOf( \WP_Error::class, $result, 'A missing model should be an error.' );
		$this->assertSame( 'ai_embeddings_missing_model', $result->get_error_code(), 'A missing model should be reported.' );

		foreach ( array( '', '   ', 123, array( 'openai', 'text-embedding-3-small' ) ) as $model ) {
			$result = \WordPress\AI\generate_embeddings(
				'hello world',
				array(
					'provider' => 'openai',
					'model'    => $model,
				)
			);

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame(
				'ai_embeddings_missing_model',
				$result->get_error_code(),
				sprintf( 'Model value %s should be rejected as missing.', var_export( $model, true ) )
			);
		}

		$result = \WordPress\AI\generate_embeddings(
			'hello world',
			array( 'model' => 'text-embedding-3-small' )
		);
		$this->assertInstanceOf( \WP_Error::class, $result, 'A model ID without a provider should be an error.' );
		$this->assertSame( 'ai_embeddings_missing_provider', $result->get_error_code(), 'A missing provider should be reported.' );

		$result = \WordPress\AI\generate_embeddings( '', self::embedding_model_args() );
		$this->assertInstanceOf( \WP_Error::class, $result, 'Invalid input should be converted to a WP_Error.' );
		$this->assertSame( 'ai_embeddings_failed', $result->get_error_code(), 'Invalid input should be reported as a failure.' );

		$result = \WordPress\AI\generate_embeddings( 'hello world', self::embedding_model_args() );
		$this->assertTrue(
			is_wp_error( $result ) || $result instanceof \WordPress\AiClient\Results\DTO\EmbeddingResult,
			'generate_embeddings() must return an EmbeddingResult or a WP_Error.'
		);
	}

	/**
	 * Embeddings are unsupported without the base SDK, and that is reported as a WP_Error.
	 */
	public function test_generate_embeddings_reports_unsupported_environment(): void {
		if ( \WordPress\AI\supports_embedding_generation() ) {
			$this->markTestSkipped( 'Embeddings are supported in this environment.' );
		}

		$result = \WordPress\AI\generate_embeddings( 'hello world' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ai_embeddings_unsupported', $result->get_error_code() );
	}

	/**
	 * A deprecated alias copies the target ability, marks itself as deprecated, and forwards
	 * the permission check to the target.
	 *
	 * No deprecation notice is expected here: neither registering the alias nor a call the
	 * target denies may trigger one.
	 *
	 * @since 1.4.0
	 */
	public function test_register_deprecated_ability_alias_copies_target_and_forwards_permissions(): void {
		$this->register_alias_fixture();

		$alias  = wp_get_ability( 'ai/alias-old' );
		$target = wp_get_ability( 'ai/alias-target' );

		$this->assertNotNull( $alias, 'The alias should be registered.' );
		$this->assertSame( 'Alias Target (deprecated)', $alias->get_label(), 'The alias label should be derived from the target.' );
		$this->assertSame( 'Deprecated: `ai/alias-old` is deprecated since version 9.9.9. Use `ai/alias-target` instead. Echoes the input back.', $alias->get_description(), 'The alias description should explain the deprecation.' );
		$this->assertSame( $target->get_category(), $alias->get_category(), 'The alias should share the target category.' );
		$this->assertSame( $target->get_input_schema(), $alias->get_input_schema(), 'The alias should share the target input schema.' );
		$this->assertSame( $target->get_output_schema(), $alias->get_output_schema(), 'The alias should share the target output schema.' );
		$this->assertTrue( $alias->get_meta_item( 'show_in_rest' ), 'The alias should copy the target meta.' );
		$this->assertSame(
			array(
				'since'       => '9.9.9',
				'replacement' => 'ai/alias-target',
			),
			$alias->get_meta_item( 'deprecated' ),
			'The alias meta should describe the deprecation.'
		);

		$result = $alias->execute( array( 'value' => 'forbidden' ) );

		$this->assertWPError( $result, 'The alias should fail when the target denies permission.' );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), 'The alias should report the permission error.' );
	}

	/**
	 * Executing a deprecated alias forwards to the target and triggers a notice.
	 *
	 * @since 1.4.0
	 */
	public function test_register_deprecated_ability_alias_forwards_execution(): void {
		$this->setExpectedDeprecated( 'ai/alias-old' );

		$this->register_alias_fixture();

		$result = wp_get_ability( 'ai/alias-old' )->execute( array( 'value' => 'hello' ) );

		$this->assertSame( array( 'echo' => 'hello' ), $result, 'The alias should return the target result.' );
	}

	/**
	 * A deprecated alias is skipped when the target ability is missing.
	 *
	 * @since 1.4.0
	 */
	public function test_register_deprecated_ability_alias_requires_target(): void {
		$this->register_alias_fixture( false );

		$this->assertFalse( wp_has_ability( 'ai/alias-old' ), 'The alias should not be registered without its target.' );
	}

	/**
	 * Test that get_image_data_uri() accepts base64 image data and rejects everything else.
	 *
	 * File paths can consist solely of base64 characters, so they must be
	 * wrapped in a data URI rather than passed through.
	 *
	 * @since 1.5.0
	 */
	public function test_get_image_data_uri(): void {
		$this->assertSame( 'data:image/png;base64,iVBORw0KGgo=', get_image_data_uri( 'iVBORw0KGgo=', 'image/png' ), 'Base64 data with an image MIME type should be wrapped.' );
		$this->assertSame( 'data:image/svg+xml;base64,PHN2Zz4=', get_image_data_uri( 'data:image/svg+xml;base64,PHN2Zz4=' ), 'Image data URIs should be accepted.' );
		$this->assertSame( 'data:image/png;base64,/etc/passwd', get_image_data_uri( '/etc/passwd', 'image/png' ), 'Base64-like paths should be wrapped, never returned bare.' );

		$this->assertNull( get_image_data_uri( 'iVBORw0KGgo=' ), 'Plain base64 without a MIME type should be rejected.' );
		$this->assertNull( get_image_data_uri( 'iVBORw0KGgo=', 'text/plain' ), 'Non-image MIME types should be rejected.' );
		$this->assertNull( get_image_data_uri( 'data:text/plain;base64,QUJD' ), 'Non-image data URIs should be rejected.' );
		$this->assertNull( get_image_data_uri( ABSPATH . 'wp-config.php', 'image/png' ), 'File paths with non-base64 characters should be rejected.' );
		$this->assertNull( get_image_data_uri( 'https://example.com/image.png' ), 'URLs should be rejected.' );
		$this->assertNull( get_image_data_uri( '', 'image/png' ), 'Empty data should be rejected.' );
		$this->assertNull( get_image_data_uri( 'data:image/png;BASE64,iVBORw0KGgo=' ), 'An uppercase base64 marker should be rejected.' );
		$this->assertNull( get_image_data_uri( "iVBORw0KGgo=\n", 'image/png' ), 'A trailing newline should be rejected.' );
	}

	/**
	 * Registers a test connector.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $connector_id Connector ID.
	 * @param array<string, mixed> $data         Connector data.
	 */
	private function register_test_connector( string $connector_id, array $data ): void {
		$registry = WP_Connector_Registry::get_instance();
		if ( null === $registry ) {
			$this->markTestSkipped( 'WP_Connector_Registry is not available.' );
		}

		if ( $registry->is_registered( $connector_id ) ) {
			$registry->unregister( $connector_id );
		}

		$registry->register( $connector_id, $data );

		$this->test_connector_ids[] = $connector_id;
	}

	/**
	 * Registers the stub provider in the AI client registry.
	 *
	 * Mutates both internal maps so that lookups by ID and by class name resolve.
	 * Bypasses the registry's public registerProvider() because that requires a
	 * fully-formed ProviderMetadata, an HTTP transporter, and default auth — all
	 * unnecessary for these tests.
	 *
	 * @since 1.0.1
	 */
	private function register_test_ai_provider(): void {
		$registry = AiClient::defaultRegistry();

		$ids_to_classes = new ReflectionProperty( $registry, 'registeredIdsToClassNames' );
		$ids_to_classes->setAccessible( true );
		$id_map                              = (array) $ids_to_classes->getValue( $registry );
		$id_map[ self::TEST_AI_PROVIDER_ID ] = Helper_Test_Provider::class;
		$ids_to_classes->setValue( $registry, $id_map );

		$classes_to_ids = new ReflectionProperty( $registry, 'registeredClassNamesToIds' );
		$classes_to_ids->setAccessible( true );
		$class_map                                = (array) $classes_to_ids->getValue( $registry );
		$class_map[ Helper_Test_Provider::class ] = self::TEST_AI_PROVIDER_ID;
		$classes_to_ids->setValue( $registry, $class_map );
	}

	/**
	 * Unregisters the stub provider from the AI client registry.
	 *
	 * @since 1.0.1
	 */
	private function unregister_test_ai_provider(): void {
		$registry = AiClient::defaultRegistry();

		$ids_to_classes = new ReflectionProperty( $registry, 'registeredIdsToClassNames' );
		$ids_to_classes->setAccessible( true );
		$id_map = (array) $ids_to_classes->getValue( $registry );
		unset( $id_map[ self::TEST_AI_PROVIDER_ID ] );
		$ids_to_classes->setValue( $registry, $id_map );

		$classes_to_ids = new ReflectionProperty( $registry, 'registeredClassNamesToIds' );
		$classes_to_ids->setAccessible( true );
		$class_map = (array) $classes_to_ids->getValue( $registry );
		unset( $class_map[ Helper_Test_Provider::class ] );
		$classes_to_ids->setValue( $registry, $class_map );
	}

	/**
	 * Registers the image generation stub provider in the AI client registry.
	 *
	 * @since 1.1.0
	 */
	private function register_test_image_provider(): void {
		$registry = AiClient::defaultRegistry();

		$ids_to_classes = new ReflectionProperty( $registry, 'registeredIdsToClassNames' );
		$ids_to_classes->setAccessible( true );
		$id_map                                 = (array) $ids_to_classes->getValue( $registry );
		$id_map[ self::TEST_IMAGE_PROVIDER_ID ] = Image_Generation_Test_Provider::class;
		$ids_to_classes->setValue( $registry, $id_map );

		$classes_to_ids = new ReflectionProperty( $registry, 'registeredClassNamesToIds' );
		$classes_to_ids->setAccessible( true );
		$class_map = (array) $classes_to_ids->getValue( $registry );
		$class_map[ Image_Generation_Test_Provider::class ] = self::TEST_IMAGE_PROVIDER_ID;
		$classes_to_ids->setValue( $registry, $class_map );
	}

	/**
	 * Unregisters the image generation stub provider from the AI client registry.
	 *
	 * @since 1.1.0
	 */
	private function unregister_test_image_provider(): void {
		if ( ! class_exists( AiClient::class ) ) {
			return;
		}

		$registry = AiClient::defaultRegistry();

		$ids_to_classes = new ReflectionProperty( $registry, 'registeredIdsToClassNames' );
		$ids_to_classes->setAccessible( true );
		$id_map = (array) $ids_to_classes->getValue( $registry );
		unset( $id_map[ self::TEST_IMAGE_PROVIDER_ID ] );
		$ids_to_classes->setValue( $registry, $id_map );

		$classes_to_ids = new ReflectionProperty( $registry, 'registeredClassNamesToIds' );
		$classes_to_ids->setAccessible( true );
		$class_map = (array) $classes_to_ids->getValue( $registry );
		unset( $class_map[ Image_Generation_Test_Provider::class ] );
		$classes_to_ids->setValue( $registry, $class_map );
	}

	/**
	 * Marks a plugin basename as active for the current test.
	 *
	 * @since 1.0.0
	 *
	 * @param string $plugin_file Plugin basename.
	 */
	private function activate_test_plugin( string $plugin_file ): void {
		$active_plugins   = (array) get_option( 'active_plugins', array() );
		$active_plugins[] = $plugin_file;

		update_option( 'active_plugins', array_values( array_unique( $active_plugins ) ) );
	}

	/**
	 * Returns a provider/model pair that satisfies the helper's required-model check.
	 *
	 * The pair only has to get past argument validation; these tests never assert that the model
	 * resolves, so no connector needs to be configured.
	 *
	 * @return array<string, string>
	 */
	private static function embedding_model_args(): array {
		return array(
			'provider' => 'openai',
			'model'    => 'text-embedding-3-small',
		);
	}

	/**
	 * Registers a target ability and its deprecated alias within a faked init action.
	 *
	 * @since 1.4.0
	 *
	 * @param bool $register_target Whether to register the target before the alias.
	 */
	private function register_alias_fixture( bool $register_target = true ): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			if ( $register_target ) {
				wp_register_ability(
					'ai/alias-target',
					array(
						'label'               => 'Alias Target',
						'description'         => 'Echoes the input back.',
						'category'            => WPAI_DEFAULT_ABILITY_CATEGORY,
						'input_schema'        => array(
							'type'       => 'object',
							'properties' => array(
								'value' => array( 'type' => 'string' ),
							),
							'required'   => array( 'value' ),
						),
						'output_schema'       => array(
							'type'       => 'object',
							'properties' => array(
								'echo' => array( 'type' => 'string' ),
							),
						),
						'execute_callback'    => static fn( array $input ): array => array( 'echo' => $input['value'] ),
						'permission_callback' => static fn( array $input ): bool => 'forbidden' !== $input['value'],
						'meta'                => array( 'show_in_rest' => true ),
					)
				);
			}

			register_deprecated_ability_alias( 'ai/alias-old', 'ai/alias-target', '9.9.9' );
		} finally {
			array_pop( $wp_current_filter );
		}
	}
}
