<?php
/**
 * Tests for Claim_Labels.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\C2pa_Monitor
 */

declare( strict_types=1 );

namespace WordPress\AI\Tests\Integration\Includes\Experiments\C2pa_Monitor;

use WP_UnitTestCase;
use WordPress\AI\Experiments\C2pa_Monitor\Claim_Labels;

/**
 * Checks the plain-language labels for source types and actions.
 *
 * @since x.x.x
 */
class Claim_LabelsTest extends WP_UnitTestCase {
	/**
	 * Generative AI creation and editing get distinct labels, as does algorithmic enhancement.
	 */
	public function test_source_type_labels_keep_ai_categories_distinct(): void {
		$base = 'http://cv.iptc.org/newscodes/digitalsourcetype/';

		$created  = Claim_Labels::source_type_label( $base . 'trainedAlgorithmicMedia' );
		$edited   = Claim_Labels::source_type_label( $base . 'compositeWithTrainedAlgorithmicMedia' );
		$enhanced = Claim_Labels::source_type_label( $base . 'algorithmicallyEnhanced' );

		$this->assertSame( 'Created with generative AI', $created );
		$this->assertSame( 'Edited with generative AI', $edited );
		$this->assertIsString( $enhanced );
		$this->assertStringNotContainsString( 'generative AI', $enhanced );
	}

	/**
	 * The https form of a source type URI is accepted too.
	 */
	public function test_source_type_accepts_https(): void {
		$this->assertSame(
			Claim_Labels::source_type_label( 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture' ),
			Claim_Labels::source_type_label( 'https://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture' )
		);
	}

	/**
	 * Unknown codes, other vocabularies and bare codes have no label.
	 */
	public function test_unrecognised_source_types_return_null(): void {
		$this->assertNull( Claim_Labels::source_type_label( 'http://cv.iptc.org/newscodes/digitalsourcetype/notACode' ) );
		$this->assertNull( Claim_Labels::source_type_label( 'https://example.com/digitalsourcetype/digitalCapture' ) );
		$this->assertNull( Claim_Labels::source_type_label( 'digitalCapture' ) );
		$this->assertNull( Claim_Labels::source_type_label( '' ) );
	}

	/**
	 * Standard actions are labelled; custom and unknown ones are not.
	 */
	public function test_action_labels(): void {
		$this->assertSame( 'Edited', Claim_Labels::action_label( 'c2pa.edited' ) );
		$this->assertSame( 'Edited metadata', Claim_Labels::action_label( 'c2pa.edited.metadata' ) );
		$this->assertSame( 'Changed in an unspecified way', Claim_Labels::action_label( 'c2pa.unknown' ) );
		$this->assertNull( Claim_Labels::action_label( 'com.example.custom' ) );
		$this->assertNull( Claim_Labels::action_label( 'c2pa.not_an_action' ) );
	}
}
