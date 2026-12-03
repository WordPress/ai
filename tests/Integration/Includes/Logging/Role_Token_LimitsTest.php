<?php
/**
 * Integration tests for Role_Token_Limits.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_UnitTestCase;
use WordPress\AI\Logging\Role_Token_Limits;

/**
 * Role_Token_Limits test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Logging\Role_Token_Limits
 * @covers \WordPress\AI\Logging\Token_Limits
 */
class Role_Token_LimitsTest extends WP_UnitTestCase {

	/**
	 * Store under test.
	 *
	 * @var \WordPress\AI\Logging\Role_Token_Limits
	 */
	private Role_Token_Limits $limits;

	/**
	 * Set up test case.
	 */
	protected function setUp(): void {
		parent::setUp();

		delete_option( Role_Token_Limits::OPTION );
		$this->limits = new Role_Token_Limits();
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		delete_option( Role_Token_Limits::OPTION );
		remove_all_filters( 'wpai_role_token_limits' );
		remove_all_filters( 'wpai_user_token_limit' );

		parent::tearDown();
	}

	/**
	 * Only existing roles can have a limit.
	 */
	public function test_only_existing_roles_are_valid(): void {
		$this->assertTrue( $this->limits->is_valid_key( 'author' ) );
		$this->assertFalse( $this->limits->is_valid_key( 'not-a-role' ) );
		$this->assertFalse( $this->limits->is_valid_key( '' ) );

		$this->assertTrue( $this->limits->set_limit( 'author', 5000 ) );
		$this->assertFalse( $this->limits->set_limit( 'not-a-role', 5000 ) );
		$this->assertSame( array( 'author' => 5000 ), $this->limits->get_limits() );
	}

	/**
	 * Setting 0 removes a limit.
	 */
	public function test_zero_removes_limit(): void {
		$this->limits->set_limit( 'author', 5000 );
		$this->limits->set_limit( 'author', 0 );

		$this->assertFalse( $this->limits->has_limits() );
	}

	/**
	 * Stored limits for deleted roles or with bad values are ignored.
	 */
	public function test_sanitizes_stored_limits(): void {
		update_option(
			Role_Token_Limits::OPTION,
			array(
				'editor'     => '2000',
				'author'     => -5,
				'not-a-role' => 10,
			)
		);

		$this->assertSame( array( 'editor' => 2000 ), $this->limits->get_limits() );
	}

	/**
	 * A user gets their role's limit.
	 */
	public function test_user_gets_role_limit(): void {
		$this->limits->set_limit( 'author', 5000 );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		$this->assertSame( 5000, $this->limits->get_user_limit( $author ) );
		$this->assertSame( 0, $this->limits->get_user_limit( $editor ), 'Roles without a limit are unlimited.' );
		$this->assertSame( 0, $this->limits->get_user_limit( 0 ), 'Logged-out requests are unlimited.' );
	}

	/**
	 * A user with several roles gets the highest limit, or none if one role has none.
	 */
	public function test_user_with_several_roles(): void {
		$this->limits->set_limit( 'author', 5000 );
		$this->limits->set_limit( 'contributor', 1000 );

		$user = new \WP_User( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$user->add_role( 'author' );

		$this->assertSame( 5000, $this->limits->get_user_limit( $user->ID ) );

		$user->add_role( 'editor' );

		$this->assertSame( 0, $this->limits->get_user_limit( $user->ID ) );
	}

	/**
	 * Both filters can change limits.
	 */
	public function test_filters(): void {
		add_filter(
			'wpai_role_token_limits',
			static function ( array $limits ): array {
				$limits['editor'] = 3000;

				return $limits;
			}
		);

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );

		$this->assertSame( 3000, $this->limits->get_user_limit( $editor ) );

		add_filter(
			'wpai_user_token_limit',
			static function ( int $limit, int $user_id ) use ( $editor ): int {
				return $user_id === $editor ? 9000 : $limit;
			},
			10,
			2
		);

		$this->assertSame( 9000, $this->limits->get_user_limit( $editor ) );
	}
}
