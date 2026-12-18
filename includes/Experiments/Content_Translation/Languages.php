<?php
/**
 * Supported languages for AI Content translation.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\Content_Translation;

/**
 * Class providing supported languages for AI content translation.
 *
 * @since 1.3.0
 */
final class Languages {

	/**
	 * The default target language for translation.
	 *
	 * @since 1.3.0
	 *
	 * @var string
	 */
	private const DEFAULT_TARGET_LANGUAGE = 'en-us';

	/**
	 * Returns the default target language for translation.
	 *
	 * @since 1.3.0
	 * @since x.x.x Falls back to the first supported language when English (US) is not supported.
	 *
	 * @return string The default target language code.
	 */
	public static function get_default_target_language(): string {
		$codes = self::get_codes();

		if ( in_array( self::DEFAULT_TARGET_LANGUAGE, $codes, true ) || array() === $codes ) {
			return self::DEFAULT_TARGET_LANGUAGE;
		}

		return $codes[0];
	}

	/**
	 * Returns the supported languages for AI content translation.
	 *
	 * @since 1.3.0
	 * @since x.x.x Uses the languages saved in the experiment's settings, in their saved order.
	 *
	 * @return array<string, string> Supported languages.
	 */
	public static function get_supported_languages(): array {
		$languages = self::get_stored_languages();

		/**
		 * Filters supported target languages for AI content translation.
		 *
		 * Codes are normalized with `sanitize_key()` and entries with a
		 * non-string or empty label are discarded.
		 *
		 * @since 1.3.0
		 * @since x.x.x Receives the languages saved in the experiment's settings, or the defaults.
		 *
		 * @param array<string, string> $languages Supported languages.
		 */
		$filtered = apply_filters( 'wpai_content_translation_languages', $languages );

		// A filter returning a non-array is ignored so the language picker and
		// the ability schema keep working rather than degrading to junk entries.
		if ( ! is_array( $filtered ) ) {
			$filtered = $languages;
		}

		/*
		 * Normalize the filtered list. Codes are sanitized the same way incoming
		 * `target_language` input is, so lookups agree, and entries that are not
		 * usable strings are dropped rather than propagated into the ability
		 * schema and the typed helpers below.
		 */
		$normalized = array();

		foreach ( $filtered as $code => $name ) {
			if ( ! is_string( $name ) || '' === trim( $name ) ) {
				continue;
			}

			$code = sanitize_key( (string) $code );

			if ( '' === $code ) {
				continue;
			}

			$normalized[ $code ] = $name;
		}

		return $normalized;
	}

	/**
	 * Returns the built-in languages: the eight most spoken, used until the list is customized.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, string> Default languages.
	 */
	public static function get_default_languages(): array {
		return array(
			'ar'    => __( 'Arabic', 'ai' ),
			'bn'    => __( 'Bengali', 'ai' ),
			'zh-cn' => __( 'Chinese (Simplified)', 'ai' ),
			'en-us' => __( 'English (US)', 'ai' ),
			'fr'    => __( 'French', 'ai' ),
			'hi'    => __( 'Hindi', 'ai' ),
			'pt-br' => __( 'Portuguese (Brazil)', 'ai' ),
			'es'    => __( 'Spanish', 'ai' ),
		);
	}

	/**
	 * Returns the languages saved in the experiment's settings, or the defaults when none are saved.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, string> Saved languages, in their saved order.
	 */
	public static function get_stored_languages(): array {
		$stored    = get_option( Content_Translation::get_field_option_name( 'languages' ), null );
		$languages = array();

		foreach ( is_array( $stored ) ? $stored : array() as $language ) {
			if ( ! is_string( $language['code'] ?? null ) || ! is_string( $language['name'] ?? null ) ) {
				continue;
			}

			$languages[ $language['code'] ] = $language['name'];
		}

		return array() === $languages ? self::get_default_languages() : $languages;
	}

	/**
	 * Converts a code => name map into a list of `{code, name}` entries.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, string> $languages Languages keyed by code.
	 * @return list<array{code: string, name: string}> Languages as a list.
	 */
	public static function to_list( array $languages ): array {
		$list = array();

		/*
		 * Built with a loop rather than array_map() over array_keys(): PHP casts
		 * numeric-string array keys to integers, which would fail a typed
		 * string parameter under strict_types.
		 */
		foreach ( $languages as $code => $name ) {
			$list[] = array(
				'code' => (string) $code,
				'name' => $name,
			);
		}

		return $list;
	}

	/**
	 * Returns the supported languages for AI content translation in a format suitable for JavaScript.
	 *
	 * @since 1.3.0
	 *
	 * @return list<array{code: string, name: string}> Supported languages for JavaScript.
	 */
	public static function get_supported_languages_for_js(): array {
		return self::to_list( self::get_supported_languages() );
	}

	/**
	 * Returns the name of a language given its code.
	 *
	 * @since 1.3.0
	 *
	 * @param string $language_code The language code.
	 * @return string|null The name of the language, or null if not found.
	 */
	public static function get_language_name( string $language_code ): ?string {
		$languages = self::get_supported_languages();

		if ( array_key_exists( $language_code, $languages ) ) {
			return (string) $languages[ $language_code ];
		}

		return null;
	}

	/**
	 * Returns the language codes of supported languages.
	 *
	 * @since 1.3.0
	 *
	 * @return list<string> Array of supported language codes.
	 */
	public static function get_codes(): array {
		// Cast to string because PHP stores numeric-string array keys as integers.
		return array_map( 'strval', array_keys( self::get_supported_languages() ) );
	}
}
