<?php
/**
 * Integration tests for Source_Token_Limits.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_UnitTestCase;
use WordPress\AI\Logging\Source_Token_Limits;

/**
 * Source_Token_Limits test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Logging\Source_Token_Limits
 */
class Source_Token_LimitsTest extends WP_UnitTestCase {

	/**
	 * Set up test case.
	 */
	protected function setUp(): void {
		parent::setUp();

		delete_option( Source_Token_Limits::OPTION );
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		delete_option( Source_Token_Limits::OPTION );
		remove_all_filters( 'wpai_source_token_limits' );

		parent::tearDown();
	}

	/**
	 * Source keys must name a supported type and a slug.
	 *
	 * @dataProvider data_source_keys
	 *
	 * @param string $key      Source key.
	 * @param bool   $expected Whether it is valid.
	 */
	public function test_is_valid_source_key( string $key, bool $expected ): void {
		$this->assertSame( $expected, Source_Token_Limits::is_valid_source_key( $key ) );
	}

	/**
	 * Source keys to validate.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public function data_source_keys(): array {
		return array(
			'plugin'          => array( 'plugin:my-plugin', true ),
			'mu-plugin'       => array( 'mu-plugin:loader', true ),
			'theme'           => array( 'theme:twentytwentyfive', true ),
			'core'            => array( 'core:wordpress', true ),
			'empty'           => array( '', false ),
			'no separator'    => array( 'plugin', false ),
			'unknown type'    => array( 'widget:foo', false ),
			'empty slug'      => array( 'plugin:', false ),
			'whitespace slug' => array( 'plugin:  ', false ),
			'too long'        => array( 'plugin:' . str_repeat( 'a', 200 ), false ),
		);
	}

	/**
	 * Limits can be set, read and cleared.
	 */
	public function test_set_and_clear_limit(): void {
		$limits = new Source_Token_Limits();

		$this->assertSame( array(), $limits->get_limits() );
		$this->assertTrue( $limits->set_limit( 'plugin:my-plugin', 5000 ) );
		$this->assertSame( array( 'plugin:my-plugin' => 5000 ), $limits->get_limits() );

		$this->assertTrue( $limits->set_limit( 'plugin:my-plugin', 0 ) );
		$this->assertSame( array(), $limits->get_limits() );
	}

	/**
	 * Invalid source keys are not saved.
	 */
	public function test_set_limit_rejects_invalid_source(): void {
		$limits = new Source_Token_Limits();

		$this->assertFalse( $limits->set_limit( 'widget:foo', 100 ) );
		$this->assertFalse( get_option( Source_Token_Limits::OPTION ) );
	}

	/**
	 * Bad stored values are dropped when read.
	 */
	public function test_get_limits_sanitizes_stored_values(): void {
		update_option(
			Source_Token_Limits::OPTION,
			array(
				'plugin:good' => '1500',
				'plugin:zero' => 0,
				'plugin:neg'  => -10,
				'plugin:text' => 'lots',
				'bad-key'     => 100,
				5             => 100,
			)
		);

		$this->assertSame( array( 'plugin:good' => 1500 ), ( new Source_Token_Limits() )->get_limits() );
	}

	/**
	 * The `wpai_source_token_limits` filter can add or remove limits.
	 */
	public function test_filter_changes_limits(): void {
		$limits = new Source_Token_Limits();
		$limits->set_limit( 'plugin:stored', 100 );

		add_filter(
			'wpai_source_token_limits',
			static function ( array $value ): array {
				unset( $value['plugin:stored'] );
				$value['theme:filtered'] = 250;
				$value['nope']           = 10;

				return $value;
			}
		);

		$this->assertSame( array( 'theme:filtered' => 250 ), $limits->get_limits() );
	}

	/**
	 * A limit the filter replaces is reported as set in code.
	 */
	public function test_is_set_in_code(): void {
		$limits = new Source_Token_Limits();
		$limits->set_limit( 'plugin:stored', 100 );

		$this->assertFalse( $limits->is_set_in_code( 'plugin:stored', 0 ) );
		$this->assertFalse( $limits->is_set_in_code( 'plugin:other', 500 ) );

		add_filter(
			'wpai_source_token_limits',
			static function ( array $value ): array {
				$value['plugin:filtered'] = 250;
				unset( $value['plugin:removed'] );

				return $value;
			}
		);

		// Removing or changing a limit the filter sets would not take effect.
		$this->assertTrue( $limits->is_set_in_code( 'plugin:filtered', 0 ) );
		$this->assertTrue( $limits->is_set_in_code( 'plugin:filtered', 1000 ) );
		// Nor would setting one the filter removes.
		$this->assertTrue( $limits->is_set_in_code( 'plugin:removed', 1000 ) );
		$this->assertFalse( $limits->is_set_in_code( 'plugin:removed', 0 ) );
		// Sources the filter leaves alone can be changed.
		$this->assertFalse( $limits->is_set_in_code( 'plugin:stored', 0 ) );
		$this->assertFalse( $limits->is_set_in_code( 'plugin:stored', 300 ) );
	}

	/**
	 * Sources whose limit the filter decides are listed.
	 */
	public function test_get_sources_set_in_code(): void {
		$limits = new Source_Token_Limits();
		$limits->set_limit( 'plugin:kept', 100 );
		$limits->set_limit( 'plugin:removed', 100 );

		$this->assertSame( array(), $limits->get_sources_set_in_code() );

		add_filter(
			'wpai_source_token_limits',
			static function ( array $value ): array {
				unset( $value['plugin:removed'] );
				$value['theme:added'] = 250;

				return $value;
			}
		);

		$sources = $limits->get_sources_set_in_code();
		sort( $sources );

		$this->assertSame( array( 'plugin:removed', 'theme:added' ), $sources );
	}

	/**
	 * A limit set in code is listed when the saved limit matches it, but a cap or a default is not.
	 */
	public function test_get_sources_set_in_code_when_saved_limit_matches(): void {
		$limits = new Source_Token_Limits();
		$limits->set_limit( 'plugin:fixed', 100 );
		$limits->set_limit( 'plugin:capped', 100 );
		$limits->set_limit( 'plugin:defaulted', 100 );

		add_filter(
			'wpai_source_token_limits',
			static function ( array $value ): array {
				$value['plugin:fixed'] = 100;

				if ( isset( $value['plugin:capped'] ) ) {
					$value['plugin:capped'] = min( 100, $value['plugin:capped'] );
				}

				return $value + array( 'plugin:defaulted' => 100 );
			}
		);

		$this->assertSame( array( 'plugin:fixed' ), $limits->get_sources_set_in_code() );
	}
}
