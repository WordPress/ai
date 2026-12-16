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
	 * Tests that the constructor stores valid database versions (empty for new
	 * installs, release and prerelease versions) and throws for versions that
	 * are not greater than 0.0.0.
	 *
	 * The constructor only validates and stores its argument, so the cases run
	 * in one test.
	 *
	 * @since 1.4.0
	 */
	public function test_constructor_validates_db_version(): void {
		$property = ( new ReflectionClass( Abstract_Upgrade::class ) )->getProperty( 'db_version' );
		$property->setAccessible( true );

		$valid = array(
			'empty version for new installs' => '',
			'release'                        => '1.2.3',
			'prerelease version'             => '1.0.0-beta1',
		);

		foreach ( $valid as $label => $db_version ) {
			$upgrade = new Testable_Abstract_Upgrade( $db_version );

			$this->assertSame( $db_version, $property->getValue( $upgrade ), "The database version should be stored for case: {$label}." );
		}

		$invalid = array(
			'zero version'     => '0.0.0',
			'negative version' => '-1.0.0',
		);

		foreach ( $invalid as $label => $db_version ) {
			$thrown = null;
			try {
				new Testable_Abstract_Upgrade( $db_version );
			} catch ( InvalidArgumentException $e ) {
				$thrown = $e;
			}

			$this->assertInstanceOf( InvalidArgumentException::class, $thrown, "Expected an InvalidArgumentException for case: {$label}." );
			$this->assertSame( 'Invalid database version provided for upgrade.', $thrown->getMessage(), "Unexpected exception message for case: {$label}." );
		}
	}

	/**
	 * Tests that run() executes the upgrade routine only when the database
	 * version is older than the target (or empty, for the initial upgrade) and
	 * returns true either way, and that it catches an Exception or Error thrown
	 * during the upgrade and returns a WP_Error.
	 *
	 * Each case uses a fresh upgrade instance and no global state, so the cases
	 * run in one test.
	 *
	 * @since 1.4.0
	 */
	public function test_run(): void {
		$versions = array(
			'older version'   => array( '0.9.0', true ),
			'empty version'   => array( '', true ),
			'matching target' => array( '1.0.0', false ),
			'newer version'   => array( '1.1.0', false ),
		);

		foreach ( $versions as $label => $case ) {
			[ $db_version, $expected_upgraded ] = $case;

			$upgrade = new Testable_Abstract_Upgrade( $db_version );

			$this->assertTrue( $upgrade->run(), "run() should return true for case: {$label}." );
			$this->assertSame( $expected_upgraded, $upgrade->upgraded, "Unexpected upgrade state for case: {$label}." );
		}

		$throwables = array(
			'exception' => new Exception( 'Table migration failed.' ),
			'error'     => new Error( 'Fatal error in migration step.' ),
		);

		foreach ( $throwables as $label => $throwable ) {
			$upgrade                     = new Testable_Abstract_Upgrade( '0.5.0' );
			$upgrade->throwable_to_throw = $throwable;

			$result = $upgrade->run();

			$this->assertInstanceOf( WP_Error::class, $result, "run() should return a WP_Error for case: {$label}." );
			$this->assertSame( 'wpai_upgrade_failed', $result->get_error_code(), "Unexpected error code for case: {$label}." );
			$this->assertSame( $throwable->getMessage(), $result->get_error_message(), "Unexpected error message for case: {$label}." );
			$this->assertFalse( $upgrade->upgraded, "The upgrade should not complete for case: {$label}." );
		}
	}
}
