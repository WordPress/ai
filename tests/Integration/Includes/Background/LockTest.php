<?php
/**
 * Tests for the background lock.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Background
 */

namespace WordPress\AI\Tests\Integration\Includes\Background;

use InvalidArgumentException;
use WP_UnitTestCase;
use WordPress\AI\Background\Lock;

/**
 * Lock test case.
 *
 * @since 1.5.0
 *
 * @covers \WordPress\AI\Background\Lock
 */
class LockTest extends WP_UnitTestCase {

	/**
	 * Tests mutual exclusion and release, and that differently named locks do
	 * not block each other.
	 *
	 * @since 1.5.0
	 */
	public function test_only_one_runner_holds_the_lock(): void {
		$first  = new Lock( 'test' );
		$second = new Lock( 'test' );

		$this->assertTrue( $first->acquire() );
		$this->assertFalse( $second->acquire(), 'A second runner must not acquire a held lock.' );

		$first->release();

		$this->assertTrue( $second->acquire(), 'The lock should be acquirable after release.' );
		$second->release();

		$job_1 = new Lock( 'test_job_1' );
		$job_2 = new Lock( 'test_job_2' );

		$this->assertSame( 'wpai_test_job_1_lock', $job_1->get_option_name() );
		$this->assertTrue( $job_1->acquire() );
		$this->assertTrue( $job_2->acquire(), 'Differently named locks are independent.' );
		$this->assertFalse( ( new Lock( 'test_job_1' ) )->acquire() );

		$job_1->release();
		$job_2->release();
	}

	/**
	 * Tests that an abandoned lock is taken over, that the crashed runner's late
	 * release does not free the new holder's lock, and that refreshing after
	 * the takeover fails.
	 *
	 * @since 1.5.0
	 */
	public function test_stale_lock_is_taken_over(): void {
		$crashed = new Lock( 'test' );
		$crashed->acquire( time() - Lock::DEFAULT_TTL - 1 );

		$next = new Lock( 'test' );

		$this->assertTrue( $next->acquire() );
		$this->assertFalse( $crashed->refresh(), 'Refreshing after a takeover fails.' );
		$this->assertFalse( $crashed->is_held() );
		$this->assertTrue( $next->is_held() );

		// The crashed runner's late release must not free the new holder's lock.
		$crashed->release();

		$this->assertFalse( ( new Lock( 'test' ) )->acquire() );
		$next->release();
	}

	/**
	 * Tests that refreshing keeps a long run from looking abandoned, including a
	 * refresh in the same second as acquiring.
	 *
	 * @since 1.5.0
	 */
	public function test_refresh_keeps_the_lock_fresh(): void {
		$lock = new Lock( 'test' );
		$lock->acquire( time() - Lock::DEFAULT_TTL + 5 );

		$this->assertTrue( $lock->refresh() );
		$this->assertFalse( ( new Lock( 'test' ) )->acquire( time() + 10 ), 'A refreshed lock must not look abandoned.' );

		$lock->release();

		$now  = time();
		$lock = new Lock( 'test' );

		$this->assertTrue( $lock->acquire( $now ) );
		$this->assertTrue( $lock->refresh( $now ), 'Refreshing in the same second keeps the lock.' );
		$this->assertTrue( $lock->is_held() );
		$this->assertFalse( ( new Lock( 'test' ) )->acquire( $now ) );

		$lock->release();

		$next = new Lock( 'test' );

		$this->assertTrue( $next->acquire( $now ) );
		$next->release();
	}

	/**
	 * Tests that a custom TTL decides when a lock counts as abandoned.
	 *
	 * @since 1.5.0
	 */
	public function test_custom_ttl(): void {
		$now  = time();
		$lock = new Lock( 'test', 30 );

		$this->assertSame( 30, $lock->get_ttl() );
		$this->assertTrue( $lock->acquire( $now - 31 ) );
		$this->assertFalse( ( new Lock( 'test', 60 ) )->acquire( $now ), 'A longer TTL must still see the lock as held.' );

		$next = new Lock( 'test', 30 );

		$this->assertTrue( $next->acquire( $now ), 'The same TTL must see the lock as abandoned.' );

		$next->release();
	}

	/**
	 * Tests that invalid names and TTLs are rejected.
	 *
	 * The constructor only validates its arguments, so the cases run in one test.
	 *
	 * @since 1.5.0
	 */
	public function test_rejects_invalid_arguments(): void {
		foreach ( $this->invalid_argument_cases() as $label => $case ) {
			[ $name, $ttl ] = $case;

			$thrown = null;
			try {
				new Lock( $name, $ttl );
			} catch ( InvalidArgumentException $e ) {
				$thrown = $e;
			}

			$this->assertInstanceOf( InvalidArgumentException::class, $thrown, "Expected an InvalidArgumentException for case: {$label}." );
		}
	}

	/**
	 * Invalid constructor arguments.
	 *
	 * @since 1.5.0
	 *
	 * @return array<string, array{0: string, 1: int}> Name and TTL.
	 */
	private function invalid_argument_cases(): array {
		return array(
			'empty name'     => array( '', 300 ),
			'uppercase name' => array( 'Test', 300 ),
			'wildcard name'  => array( 'test%', 300 ),
			'long name'      => array( str_repeat( 'a', 171 ), 300 ),
			'zero TTL'       => array( 'test', 0 ),
		);
	}
}
