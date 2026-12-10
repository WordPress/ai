<?php
/**
 * Integration tests for Activation.
 *
 * @package WordPress\AI\Tests\Integration\Admin
 */

namespace WordPress\AI\Tests\Integration\Admin;

use WP_UnitTestCase;
use WordPress\AI\Admin\Activation;
use WordPress\AI\Experiments\Key_Encryption\Key_Encryption;
use WordPress\AI\Onboarding\Onboarding;

/**
 * Activation test case.
 *
 * @covers \WordPress\AI\Admin\Activation
 * @since 0.6.0
 */
class ActivationTest extends WP_UnitTestCase {

	/**
	 * Cleans up options before each test.
	 *
	 * @since 0.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		delete_option( 'wpai_version' );
	}

	/**
	 * Cleans up options after each test.
	 *
	 * @since 0.6.0
	 */
	public function tearDown(): void {
		delete_option( 'wpai_version' );
		delete_option( Key_Encryption::RESUME_MIGRATION_OPTION );
		delete_option( Onboarding::OPTION_WELCOME );

		parent::tearDown();
	}

	/**
	 * Tests that activation_callback() triggers upgrades, flags the current site
	 * for key re-encryption (also when WordPress passes null for
	 * `$network_wide`), and flags the Get started welcome notice except on a
	 * network-wide activation.
	 *
	 * @dataProvider data_activation_args
	 *
	 * @since 0.6.0
	 *
	 * @param array<int, bool|null> $args            Arguments passed to activation_callback().
	 * @param bool                  $expects_welcome Whether the welcome notice should be flagged.
	 */
	public function test_activation_callback( array $args, bool $expects_welcome ) {
		call_user_func_array( array( Activation::class, 'activation_callback' ), $args );

		$this->assertEquals( WPAI_VERSION, get_option( 'wpai_version' ), 'Activation should trigger upgrades.' );
		$this->assertSame( '1', get_option( Key_Encryption::RESUME_MIGRATION_OPTION ), 'Current site should be flagged for key re-encryption.' );

		if ( $expects_welcome ) {
			$this->assertSame( '1', get_option( Onboarding::OPTION_WELCOME ) );
		} else {
			$this->assertFalse( get_option( Onboarding::OPTION_WELCOME ), 'Network-wide activation should not flag the welcome notice.' );
		}
	}

	/**
	 * Data provider for test_activation_callback.
	 *
	 * @return array<string, array{0: array<int, bool|null>, 1: bool}>
	 */
	public function data_activation_args(): array {
		return array(
			'default'           => array( array(), true ),
			'null network_wide' => array( array( null ), true ),
			'network-wide'      => array( array( true ), false ),
		);
	}

	/**
	 * Tests that a network-wide activation flags every site for key
	 * re-encryption, while a single-site activation on multisite flags only the
	 * current site.
	 *
	 * @group ms-required
	 *
	 * @since 1.5.0
	 */
	public function test_multisite_activation_flags_sites() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'This test requires a multisite installation.' );
		}

		$second_blog_id = self::factory()->blog->create();

		Activation::activation_callback( true );

		$this->assertSame( '1', get_option( Key_Encryption::RESUME_MIGRATION_OPTION ), 'Main site should be flagged.' );
		$this->assertSame( '1', get_blog_option( $second_blog_id, Key_Encryption::RESUME_MIGRATION_OPTION ), 'Second site should be flagged.' );

		delete_option( Key_Encryption::RESUME_MIGRATION_OPTION );
		delete_blog_option( $second_blog_id, Key_Encryption::RESUME_MIGRATION_OPTION );

		Activation::activation_callback( false );

		$this->assertSame( '1', get_option( Key_Encryption::RESUME_MIGRATION_OPTION ), 'Current site should be flagged.' );
		$this->assertFalse( get_blog_option( $second_blog_id, Key_Encryption::RESUME_MIGRATION_OPTION ), 'Other sites should not be flagged.' );

		wp_delete_site( get_site( $second_blog_id ) );
	}
}
