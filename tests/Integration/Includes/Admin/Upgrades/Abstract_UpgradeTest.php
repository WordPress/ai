<?php
/**
 * Integration tests for Abstract_Upgrade.
 *
 * @package WordPress\AI\Tests\Integration\Admin\Upgrades
 */

namespace WordPress\AI\Tests\Integration\Admin\Upgrades;

use Error;
use Exception;
use InvalidArgumentException;
use ReflectionClass;
use Throwable;
use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Admin\Upgrades\Abstract_Upgrade;

/**
 * Concrete upgrade implementation for testing Abstract_Upgrade.
 *
 * @since 1.4.0
 */
class Testable_Abstract_Upgrade extends Abstract_Upgrade {

	/**
	 * Target upgrade version.
	 *
	 * @since 1.4.0
	 *
	 * @var string
	 */
	public static string $version = '1.0.0';

	/**
	 * Whether the upgrade routine was executed.
	 *
	 * @since 1.4.0
	 *
	 * @var bool
	 */
	public bool $upgraded = false;

	/**
	 * Optional throwable to throw during upgrade.
	 *
	 * @since 1.4.0
	 *
	 * @var \Throwable|null
	 */
	public ?Throwable $throwable_to_throw = null;

	/**
	 * Performs the upgrade routine.
	 *
	 * @since 1.4.0
	 *
	 * @throws \Throwable Throws when a throwable is set for testing.
	 */
	protected function upgrade(): void {
		if ( null !== $this->throwable_to_throw ) {
			throw $this->throwable_to_throw;
		}

		$this->upgraded = true;
	}
}

/**
 * Abstract_Upgrade test case.
 *
 * @covers \WordPress\AI\Admin\Upgrades\Abstract_Upgrade
 *
 * @since 1.4.0
 */
class Abstract_UpgradeTest extends WP_UnitTestCase {

	/**
	 * Tests constructor with valid database versions.
	 *
	 * @since 1.4.0
	 *
	 * @dataProvider data_valid_db_versions
	 *
	 * @param string $db_version Valid database version.
	 */
	public function test_constructor_accepts_valid_db_versions( string $db_version ): void {
		$upgrade = new Testable_Abstract_Upgrade( $db_version );

		$reflection = new ReflectionClass( Abstract_Upgrade::class );
		$property   = $reflection->getProperty( 'db_version' );
		$property->setAccessible( true );

		$this->assertSame( $db_version, $property->getValue( $upgrade ) );
	}

	/**
	 * Data provider for valid database versions.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, array{string}> Valid database versions.
	 */
	public function data_valid_db_versions(): array {
		return array(
			'empty version for new installs' => array( '' ),
			'standard semver'                => array( '0.5.0' ),
			'major release'                  => array( '1.0.0' ),
			'minor release'                  => array( '1.2.3' ),
			'prerelease version'             => array( '1.0.0-beta1' ),
		);
	}

	/**
	 * Tests constructor throws an exception for invalid database versions.
	 *
	 * @since 1.4.0
	 *
	 * @dataProvider data_invalid_db_versions
	 *
	 * @param string $invalid_version Invalid database version.
	 */
	public function test_constructor_throws_for_invalid_db_version( string $invalid_version ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid database version provided for upgrade.' );

		new Testable_Abstract_Upgrade( $invalid_version );
	}

	/**
	 * Data provider for invalid database versions.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, array{string}> Invalid database versions.
	 */
	public function data_invalid_db_versions(): array {
		return array(
			'zero version'     => array( '0.0.0' ),
			'negative version' => array( '-1.0.0' ),
		);
	}

	/**
	 * Tests that run() executes the upgrade routine only when the database
	 * version is older than the target (or empty, for the initial upgrade), and
	 * returns true either way.
	 *
	 * @since 1.4.0
	 *
	 * @dataProvider data_run_db_versions
	 *
	 * @param string $db_version        Database version.
	 * @param bool   $expected_upgraded Whether the routine should run.
	 */
	public function test_run_executes_upgrade_only_when_db_version_is_older( string $db_version, bool $expected_upgraded ): void {
		$upgrade = new Testable_Abstract_Upgrade( $db_version );

		$result = $upgrade->run();

		$this->assertTrue( $result );
		$this->assertSame( $expected_upgraded, $upgrade->upgraded );
	}

	/**
	 * Data provider for test_run_executes_upgrade_only_when_db_version_is_older.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, array{0: string, 1: bool}> Database version and whether the routine runs.
	 */
	public function data_run_db_versions(): array {
		return array(
			'older version'   => array( '0.9.0', true ),
			'empty version'   => array( '', true ),
			'matching target' => array( '1.0.0', false ),
			'newer version'   => array( '1.1.0', false ),
		);
	}

	/**
	 * Tests that run() catches an Exception or Error thrown during the upgrade
	 * and returns a WP_Error.
	 *
	 * @since 1.4.0
	 *
	 * @dataProvider data_throwables
	 *
	 * @param \Throwable $throwable Throwable raised by the upgrade routine.
	 */
	public function test_run_catches_throwable_and_returns_wp_error( Throwable $throwable ): void {
		$upgrade                     = new Testable_Abstract_Upgrade( '0.5.0' );
		$upgrade->throwable_to_throw = $throwable;

		$result = $upgrade->run();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wpai_upgrade_failed', $result->get_error_code() );
		$this->assertSame( $throwable->getMessage(), $result->get_error_message() );
		$this->assertFalse( $upgrade->upgraded );
	}

	/**
	 * Data provider for test_run_catches_throwable_and_returns_wp_error.
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, array{0: \Throwable}> Throwables.
	 */
	public function data_throwables(): array {
		return array(
			'exception' => array( new Exception( 'Table migration failed.' ) ),
			'error'     => array( new Error( 'Fatal error in migration step.' ) ),
		);
	}
}
