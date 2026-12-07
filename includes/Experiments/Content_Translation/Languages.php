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
	 *
	 * @return string The default target language code.
	 */
	public static function get_default_target_language(): string {
		return self::DEFAULT_TARGET_LANGUAGE;
	}

	/**
	 * Returns the supported languages for AI content translation.
	 *
	 * @since 1.3.0
	 * @since x.x.x Appends custom languages; defaults win on a code clash.
	 *
	 * @return array<string, string> Supported languages.
	 */
	public static function get_supported_languages(): array {
		$defaults = self::get_default_languages();

		// array_replace() rather than array_merge(), which would renumber numeric-string codes.
		return array_replace( $defaults, array_diff_key( self::get_custom_languages(), $defaults ) );
	}

	/**
	 * Returns the built-in and filtered languages, which users cannot edit.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, string> Default languages.
	 */
	public static function get_default_languages(): array {
		$languages = array(
			'ar'    => __( 'Arabic', 'ai' ),
			'bn'    => __( 'Bengali', 'ai' ),
			'zh-cn' => __( 'Chinese (Simplified)', 'ai' ),
			'zh-tw' => __( 'Chinese (Traditional)', 'ai' ),
			'nl-nl' => __( 'Dutch', 'ai' ),
			'en-gb' => __( 'English (UK)', 'ai' ),
			'en-us' => __( 'English (US)', 'ai' ),
			'fr-fr' => __( 'French', 'ai' ),
			'de-de' => __( 'German', 'ai' ),
			'hi'    => __( 'Hindi', 'ai' ),
			'id'    => __( 'Indonesian', 'ai' ),
			'it-it' => __( 'Italian', 'ai' ),
			'ja'    => __( 'Japanese', 'ai' ),
			'ko'    => __( 'Korean', 'ai' ),
			'pl-pl' => __( 'Polish', 'ai' ),
			'pt-br' => __( 'Portuguese (Brazil)', 'ai' ),
			'pt-pt' => __( 'Portuguese (Portugal)', 'ai' ),
			'ru-ru' => __( 'Russian', 'ai' ),
			'es-es' => __( 'Spanish', 'ai' ),
			'sv-se' => __( 'Swedish', 'ai' ),
			'tr-tr' => __( 'Turkish', 'ai' ),
			'uk'    => __( 'Ukrainian', 'ai' ),
			'vi'    => __( 'Vietnamese', 'ai' ),
		);

		/**
		 * Filters supported target languages for AI content translation.
		 *
		 * Codes are normalized with `sanitize_key()` and entries with a
		 * non-string or empty label are discarded.
		 *
		 * @since 1.3.0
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
	 * Returns the user-added languages stored in the experiment's settings.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, string> Custom languages.
	 */
	public static function get_custom_languages(): array {
		$stored    = get_option( Content_Translation::get_field_option_name( 'custom_languages' ), array() );
		$languages = array();

		if ( ! is_array( $stored ) ) {
			return $languages;
		}

		foreach ( $stored as $language ) {
			if ( ! is_string( $language['code'] ?? null ) || ! is_string( $language['name'] ?? null ) ) {
				continue;
			}

			$languages[ $language['code'] ] = $language['name'];
		}

		return $languages;
	}

	/**
	 * Returns the supported languages for AI content translation in a format suitable for JavaScript.
	 *
	 * @since 1.3.0
	 *
	 * @return list<array{code: string, name: string}> Supported languages for JavaScript.
	 */
	public static function get_supported_languages_for_js(): array {
		$languages = array();

		/*
		 * Built with a loop rather than array_map() over array_keys(): PHP casts
		 * numeric-string array keys to integers, which would fail a typed
		 * string parameter under strict_types.
		 */
		foreach ( self::get_supported_languages() as $code => $name ) {
			$languages[] = array(
				'code' => (string) $code,
				'name' => $name,
			);
		}

		return $languages;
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
