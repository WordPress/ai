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

		$this->assertFalse( $limits->has_limits() );
		$this->assertTrue( $limits->set_limit( 'plugin:my-plugin', 5000 ) );
		$this->assertSame( 5000, $limits->get_limit( 'plugin:my-plugin' ) );
		$this->assertSame( array( 'plugin:my-plugin' => 5000 ), $limits->get_limits() );

		$this->assertTrue( $limits->set_limit( 'plugin:my-plugin', 0 ) );
		$this->assertSame( 0, $limits->get_limit( 'plugin:my-plugin' ) );
		$this->assertFalse( $limits->has_limits() );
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
}
