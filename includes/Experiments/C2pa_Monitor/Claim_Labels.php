<?php
/**
 * Plain-language labels for decoded C2PA claim values.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\C2pa_Monitor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps IPTC digital source types, standard C2PA actions and CAWG identity
 * values to short labels.
 *
 * Labels describe what a file's credentials claim, never a verdict on the
 * file. Unknown values return null so callers can show the raw value.
 *
 * @since x.x.x
 */
final class Claim_Labels {
	/**
	 * Prefix of IPTC digital source type URIs, without the scheme.
	 *
	 * @var string
	 */
	private const SOURCE_TYPE_PREFIX = '//cv.iptc.org/newscodes/digitalsourcetype/';

	/**
	 * Returns the label for an IPTC digital source type URI.
	 *
	 * Accepts the `http` form the vocabulary defines and the `https` form some tools write.
	 *
	 * @since x.x.x
	 *
	 * @param string $uri Digital source type URI.
	 * @return string|null Translated label, or null when the value is not recognised.
	 */
	public static function source_type_label( string $uri ): ?string {
		foreach ( array( 'http:', 'https:' ) as $scheme ) {
			$prefix = $scheme . self::SOURCE_TYPE_PREFIX;
			if ( 0 === strpos( $uri, $prefix ) ) {
				return self::source_type_labels()[ substr( $uri, strlen( $prefix ) ) ] ?? null;
			}
		}

		return null;
	}

	/**
	 * Returns the label for a C2PA action, e.g. `c2pa.edited`.
	 *
	 * @since x.x.x
	 *
	 * @param string $action Action name.
	 * @return string|null Translated label, or null when the action is not a standard one.
	 */
	public static function action_label( string $action ): ?string {
		return self::action_labels()[ $action ] ?? null;
	}

	/**
	 * Returns the label for a CAWG named actor role, e.g. `cawg.creator`.
	 *
	 * @since x.x.x
	 *
	 * @param string $role Role name.
	 * @return string|null Translated label, or null when the role is not a CAWG one.
	 */
	public static function role_label( string $role ): ?string {
		$labels = array(
			'cawg.creator'     => __( 'Creator', 'ai' ),
			'cawg.contributor' => __( 'Contributor', 'ai' ),
			'cawg.editor'      => __( 'Editor', 'ai' ),
			'cawg.producer'    => __( 'Producer', 'ai' ),
			'cawg.publisher'   => __( 'Publisher', 'ai' ),
			'cawg.sponsor'     => __( 'Sponsor', 'ai' ),
			'cawg.translator'  => __( 'Translator', 'ai' ),
		);

		return $labels[ $role ] ?? null;
	}

	/**
	 * Returns the label for a CAWG verified identity type, e.g. `cawg.social_media`.
	 *
	 * @since x.x.x
	 *
	 * @param string $type Verified identity type.
	 * @return string|null Translated label, or null when the type is not a CAWG one.
	 */
	public static function identity_type_label( string $type ): ?string {
		$labels = array(
			'cawg.document_verification'     => __( 'Identity document', 'ai' ),
			'cawg.affiliation'               => __( 'Affiliation', 'ai' ),
			'cawg.social_media'              => __( 'Social media account', 'ai' ),
			'cawg.web_site'                  => __( 'Website', 'ai' ),
			'cawg.crypto_wallet'             => __( 'Crypto wallet', 'ai' ),
			'cawg.email'                     => __( 'Email address', 'ai' ),
			'cawg.dns_record'                => __( 'Domain name', 'ai' ),
			'cawg.federated_login'           => __( 'Sign-in account', 'ai' ),
			'cawg.uri_file_verification'     => __( 'Website', 'ai' ),
			'cawg.uri_meta_tag_verification' => __( 'Website', 'ai' ),
		);

		return $labels[ $type ] ?? null;
	}

	/**
	 * Labels keyed by IPTC digital source type code.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, string>
	 */
	private static function source_type_labels(): array {
		return array(
			'trainedAlgorithmicMedia'              => __( 'Created with generative AI', 'ai' ),
			'compositeWithTrainedAlgorithmicMedia' => __( 'Edited with generative AI', 'ai' ),
			'algorithmicallyEnhanced'              => __( 'Algorithmically enhanced (for example, noise reduction or sharpening)', 'ai' ),
			'algorithmicMedia'                     => __( 'Created by an algorithm, without generative AI', 'ai' ),
			'digitalCapture'                       => __( 'Captured with a digital camera or recorder', 'ai' ),
			'computationalCapture'                 => __( 'Captured with computational processing (for example, a phone camera combining several exposures)', 'ai' ),
			'negativeFilm'                         => __( 'Scanned from negative film', 'ai' ),
			'positiveFilm'                         => __( 'Scanned from positive film or slides', 'ai' ),
			'print'                                => __( 'Scanned from a print', 'ai' ),
			'humanEdits'                           => __( 'Edited by a person', 'ai' ),
			'minorHumanEdits'                      => __( 'Lightly edited by a person', 'ai' ),
			'composite'                            => __( 'A composite of several elements', 'ai' ),
			'compositeCapture'                     => __( 'A composite of captured elements', 'ai' ),
			'compositeSynthetic'                   => __( 'A composite that includes synthetic elements', 'ai' ),
			'digitalCreation'                      => __( 'Made digitally by a person (for example, drawn or modelled in software)', 'ai' ),
			'dataDrivenMedia'                      => __( 'Generated from data (for example, a chart)', 'ai' ),
			'screenCapture'                        => __( 'A screen capture', 'ai' ),
			'virtualRecording'                     => __( 'A recording of a virtual scene (for example, a video game)', 'ai' ),
		);
	}

	/**
	 * Labels keyed by standard C2PA action name.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, string>
	 */
	private static function action_labels(): array {
		return array(
			'c2pa.created'           => __( 'Created', 'ai' ),
			'c2pa.opened'            => __( 'Opened an existing file', 'ai' ),
			'c2pa.placed'            => __( 'Placed another file into it', 'ai' ),
			'c2pa.edited'            => __( 'Edited', 'ai' ),
			'c2pa.edited.metadata'   => __( 'Edited metadata', 'ai' ),
			'c2pa.cropped'           => __( 'Cropped', 'ai' ),
			'c2pa.resized'           => __( 'Resized', 'ai' ),
			'c2pa.orientation'       => __( 'Rotated or flipped', 'ai' ),
			'c2pa.color_adjustments' => __( 'Adjusted color or tone', 'ai' ),
			'c2pa.filtered'          => __( 'Applied a filter', 'ai' ),
			'c2pa.drawing'           => __( 'Drew on it', 'ai' ),
			'c2pa.removed'           => __( 'Removed something from it', 'ai' ),
			'c2pa.redacted'          => __( 'Redacted part of it', 'ai' ),
			'c2pa.watermarked'       => __( 'Added a watermark', 'ai' ),
			'c2pa.converted'         => __( 'Converted to another format', 'ai' ),
			'c2pa.transcoded'        => __( 'Re-encoded', 'ai' ),
			'c2pa.repackaged'        => __( 'Repackaged without re-encoding', 'ai' ),
			'c2pa.translated'        => __( 'Translated', 'ai' ),
			'c2pa.published'         => __( 'Published', 'ai' ),
			'c2pa.unknown'           => __( 'Changed in an unspecified way', 'ai' ),
		);
	}
}
