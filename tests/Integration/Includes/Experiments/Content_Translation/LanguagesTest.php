<?php
/**
 * Integration tests for the Content Translation Languages class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments
 */

namespace WordPress\AI\Tests\Integration\Experiments\Content_Translation;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Content_Translation\Languages;

/**
 * Languages test case.
 *
 * @since 1.3.0
 */
class LanguagesTest extends WP_UnitTestCase {

	/**
	 * Tear down test case.
	 *
	 * @since 1.3.0
	 */
	public function tearDown(): void {
		remove_all_filters( 'wpai_content_translation_languages' );
		parent::tearDown();
	}

	/**
	 * Test the default language helpers: get_default_target_language() returns a supported code,
	 * get_supported_languages() returns a non-empty map of strings, get_codes() returns its keys,
	 * get_supported_languages_for_js() returns a list of code/name pairs, and get_language_name()
	 * resolves supported codes and returns null for unsupported ones.
	 *
	 * @since 1.3.0
	 */
	public function test_default_language_helpers(): void {
		$default = Languages::get_default_target_language();

		$this->assertSame( 'en-us', $default, 'Default target language should be en-us' );
		$this->assertContains(
			$default,
			Languages::get_codes(),
			'Default target language should be present in the supported codes'
		);

		$languages = Languages::get_supported_languages();

		$this->assertNotEmpty( $languages, 'Supported languages should not be empty' );

		foreach ( $languages as $code => $name ) {
			$this->assertIsString( $code, 'Every language code should be a string' );
			$this->assertIsString( $name, 'Every language name should be a string' );
			$this->assertNotSame( '', $code, 'Language codes should not be empty' );
			$this->assertNotSame( '', $name, 'Language names should not be empty' );
		}

		$this->assertSame(
			array_keys( $languages ),
			Languages::get_codes(),
			'Codes should match the supported language keys'
		);

		$for_js = Languages::get_supported_languages_for_js();

		$this->assertCount(
			count( $languages ),
			$for_js,
			'JS list should contain one entry per supported language'
		);
		$this->assertSame(
			array_keys( $for_js ),
			range( 0, count( $for_js ) - 1 ),
			'JS list should be a sequential list, not a map'
		);

		foreach ( $for_js as $language ) {
			$this->assertSame(
				array( 'code', 'name' ),
				array_keys( $language ),
				'Each JS entry should have exactly a code and a name'
			);
			$this->assertArrayHasKey(
				$language['code'],
				$languages,
				'Each JS entry code should be a supported language code'
			);
			$this->assertSame(
				$languages[ $language['code'] ],
				$language['name'],
				'Each JS entry name should match the supported language name'
			);
		}

		$this->assertSame( 'French', Languages::get_language_name( 'fr-fr' ), 'A supported code resolves to its name.' );
		$this->assertSame( 'Portuguese (Brazil)', Languages::get_language_name( 'pt-br' ), 'A regional code resolves to its name.' );
		$this->assertNull( Languages::get_language_name( 'invalid' ), 'An unsupported code returns null.' );
		$this->assertNull( Languages::get_language_name( '' ), 'An empty code returns null.' );
	}

	/**
	 * Test that the filter can add a language, remove a language, and replace the entire language list.
	 *
	 * @since 1.3.0
	 */
	public function test_filter_can_add_remove_and_replace_languages(): void {
		add_filter(
			'wpai_content_translation_languages',
			static function ( array $languages ): array {
				$languages['eo'] = 'Esperanto';
				unset( $languages['fr-fr'] );

				return $languages;
			}
		);

		$this->assertContains( 'eo', Languages::get_codes(), 'An added code is listed.' );
		$this->assertSame( 'Esperanto', Languages::get_language_name( 'eo' ), 'An added code resolves to its name.' );
		$this->assertContains(
			array(
				'code' => 'eo',
				'name' => 'Esperanto',
			),
			Languages::get_supported_languages_for_js(),
			'An added code is passed to JS.'
		);
		$this->assertNotContains( 'fr-fr', Languages::get_codes(), 'A removed code is not listed.' );
		$this->assertNull( Languages::get_language_name( 'fr-fr' ), 'A removed code does not resolve.' );

		remove_all_filters( 'wpai_content_translation_languages' );
		add_filter(
			'wpai_content_translation_languages',
			static function (): array {
				return array( 'cy' => 'Welsh' );
			}
		);

		$this->assertSame( array( 'cy' ), Languages::get_codes(), 'The list can be replaced.' );
		$this->assertSame(
			array(
				array(
					'code' => 'cy',
					'name' => 'Welsh',
				),
			),
			Languages::get_supported_languages_for_js(),
			'The replaced list is passed to JS.'
		);
	}

	/**
	 * Test that entries added through the filter are sanitized: codes are normalized, unusable entries are
	 * discarded, and numeric codes do not fatal.
	 *
	 * A filter returning non-string labels or an empty code would otherwise
	 * reach the typed helpers and raise a TypeError under strict_types. PHP casts numeric-string array keys
	 * to integers, so the helpers must tolerate integer keys rather than assuming strings.
	 *
	 * @since 1.3.0
	 */
	public function test_filter_entries_are_sanitized(): void {
		add_filter(
			'wpai_content_translation_languages',
			static function ( array $languages ): array {
				$languages['pt_BR!'] = 'Portuguese (Brazil)';
				$languages['nb']     = null;
				$languages['da']     = array( 'Danish' );
				$languages['fi']     = '   ';
				$languages['!!']     = 'Bogus code';
				$languages['123']    = 'Numeric Code Language';

				return $languages;
			}
		);

		$codes = Languages::get_codes();

		$this->assertContains( 'pt_br', $codes, 'Codes should be normalized with sanitize_key()' );
		$this->assertNotContains( 'pt_BR!', $codes, 'Unsanitized codes should not be exposed' );
		$this->assertSame(
			'Portuguese (Brazil)',
			Languages::get_language_name( 'pt_br' ),
			'The sanitized code should resolve to the language name'
		);

		$this->assertNotContains( 'nb', $codes, 'Null labels should be discarded' );
		$this->assertNotContains( 'da', $codes, 'Array labels should be discarded' );
		$this->assertNotContains( 'fi', $codes, 'Blank labels should be discarded' );
		$this->assertNotContains( '', $codes, 'Codes that sanitize to empty should be discarded' );

		// The built-in languages should still be intact.
		$this->assertContains( 'fr-fr', $codes, 'Built-in languages stay intact.' );

		$this->assertContains( '123', $codes, 'Numeric codes should be returned as strings' );

		foreach ( $codes as $code ) {
			$this->assertIsString( $code, 'Every code should be a string' );
		}

		$this->assertContains(
			array(
				'code' => '123',
				'name' => 'Numeric Code Language',
			),
			Languages::get_supported_languages_for_js(),
			'Numeric codes should be stringified for JS'
		);
		$this->assertSame(
			'Numeric Code Language',
			Languages::get_language_name( '123' ),
			'A numeric code resolves to its name.'
		);
	}

	/**
	 * Test that a filter returning a non-array falls back to the defaults.
	 *
	 * @since 1.3.0
	 */
	public function test_filter_returning_non_array_falls_back_to_defaults(): void {
		$defaults = Languages::get_supported_languages();

		add_filter(
			'wpai_content_translation_languages',
			static function () {
				return 'not-an-array';
			}
		);

		$this->assertSame(
			$defaults,
			Languages::get_supported_languages(),
			'An invalid filter return value should leave the defaults intact'
		);
		$this->assertSame( 'French', Languages::get_language_name( 'fr-fr' ) );
	}
}
