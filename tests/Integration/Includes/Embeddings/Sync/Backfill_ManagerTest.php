<?php
/**
 * Tests for backfill state.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings\Sync
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings\Sync;

use WP_UnitTestCase;
use WordPress\AI\Embeddings\Sync\Backfill_Manager;
use WordPress\AI\Embeddings\Sync\Embedding_Target;

/**
 * Backfill_Manager test case.
 *
 * @since 1.5.0
 *
 * @covers \WordPress\AI\Embeddings\Sync\Backfill_Manager
 */
class Backfill_ManagerTest extends WP_UnitTestCase {

	/**
	 * Target used by every test.
	 *
	 * @var \WordPress\AI\Embeddings\Sync\Embedding_Target
	 */
	private Embedding_Target $target;

	/**
	 * Set up test case.
	 *
	 * @since 1.5.0
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->target = new Embedding_Target(
			'openai',
			'text-embedding-3-small',
			null,
			array(
				'post' => array( 'post' ),
				'term' => array( 'post_tag' ),
			)
		);
	}

	/**
	 * Tests start, progress through types to completion, resume after cancel, restart after complete, and reset.
	 *
	 * @since 1.5.0
	 */
	public function test_lifecycle(): void {
		$manager = new Backfill_Manager();
		$key     = $this->target->get_key();

		$state = $manager->start( $this->target );

		$this->assertSame( Backfill_Manager::STATUS_RUNNING, $state['status'], 'Start creates running state.' );
		$this->assertTrue( $manager->is_running( $key ), 'Started backfill is running.' );
		$this->assertSame(
			array(
				'object_type' => 'post',
				'cursor'      => 0,
			),
			$manager->get_position( $key, $this->target ),
			'Starts at the first type.'
		);

		$manager->advance( $key, 'post', 10, array( 'embedded' => 2 ) );
		$manager->start( $this->target );

		$this->assertSame( 10, $manager->get_position( $key, $this->target )['cursor'], 'Starting again is idempotent.' );

		$manager->reset( $key );

		// Progress through types to completion.
		$manager->start( $this->target );
		$manager->advance(
			$key,
			'post',
			42,
			array(
				'embedded' => 3,
				'skipped'  => 1,
				'failed'   => 1,
			)
		);
		$manager->finish_type( $key, 'post' );
		$manager->finish_type( $key, 'post' );

		$this->assertSame( array( 'post' ), $manager->get( $key )['done_types'], 'Finishing a type twice records it once.' );

		$this->assertSame(
			array(
				'object_type' => 'term',
				'cursor'      => 0,
			),
			$manager->get_position( $key, $this->target ),
			'Moves on to the next type.'
		);

		$manager->finish_type( $key, 'term' );

		$this->assertNull( $manager->get_position( $key, $this->target ), 'No position once every type is done.' );

		$manager->complete( $key, $this->target );
		$state = $manager->get( $key );

		$this->assertSame( Backfill_Manager::STATUS_COMPLETE, $state['status'], 'Completed status.' );
		$this->assertSame( 5, $state['processed'], 'Processed counter sums every outcome.' );
		$this->assertSame( 3, $state['embedded'], 'Embedded counter.' );

		$manager->reset( $key );

		// Resume after cancel, restart after complete, reset.
		$manager->start( $this->target );
		$manager->advance( $key, 'post', 7, array() );
		$manager->cancel( $key );
		$manager->start( $this->target );

		$this->assertSame( 7, $manager->get_position( $key, $this->target )['cursor'], 'A cancelled backfill resumes.' );

		$manager->complete( $key, $this->target );
		$manager->start( $this->target );

		$this->assertSame( 0, $manager->get_position( $key, $this->target )['cursor'], 'A complete backfill restarts.' );

		$manager->reset( $key );

		$this->assertNull( $manager->get( $key ), 'Reset removes the state.' );
	}

	/**
	 * Tests that state written by another request wins: a fresh read after a cached miss, and a cancel never overwritten by the worker.
	 *
	 * @since 1.5.0
	 */
	public function test_state_written_by_another_request_wins(): void {
		global $wpdb;

		$manager = new Backfill_Manager();
		$key     = $this->target->get_key();

		// Prime the notoptions cache with a miss.
		$this->assertNull( $manager->get( $key ), 'No state yet.' );

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Simulates a write from another request.
			$wpdb->options,
			array(
				'option_name'  => Backfill_Manager::OPTION_PREFIX . $key,
				'option_value' => maybe_serialize( array( 'status' => Backfill_Manager::STATUS_RUNNING ) ),
				'autoload'     => 'off',
			)
		);

		$this->assertTrue( $manager->is_running( $key ), 'A fresh read sees state created after a cached miss.' );

		$manager->reset( $key );

		$worker = new Backfill_Manager();
		$state  = $worker->start( $this->target );

		$this->assertSame( Backfill_Manager::STATUS_RUNNING, $worker->get( $key )['status'], 'The worker started the backfill.' );

		// Cancel from "another request": write to the database only, leaving this request's cache stale.
		$state['status'] = Backfill_Manager::STATUS_CANCELLED;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Simulates a write from another request.
			$wpdb->options,
			array( 'option_value' => maybe_serialize( $state ) ),
			array( 'option_name' => Backfill_Manager::OPTION_PREFIX . $key )
		);

		$this->assertSame( Backfill_Manager::STATUS_RUNNING, $worker->get( $key )['status'], 'The in-process cache should still hold the running state.' );
		$this->assertFalse( $worker->advance( $key, 'post', 99, array( 'embedded' => 1 ) ), 'Advance after cancel is refused.' );
		$this->assertSame( Backfill_Manager::STATUS_CANCELLED, $worker->get( $key )['status'], 'The cancel is not overwritten.' );
	}

	/**
	 * Tests widening a type's subtypes: the type is rescanned from the start, a finished type is reopened
	 * while unchanged types are not, a resumed backfill rescans it, and a complete backfill is left alone.
	 *
	 * @since 1.5.0
	 */
	public function test_widened_subtypes_rescan_that_type(): void {
		$manager = new Backfill_Manager();
		$key     = $this->target->get_key();
		$widened = $this->target->with_subtypes( 'post', array( 'page' ) );

		$manager->start( $this->target );
		$manager->advance( $key, 'post', 10, array( 'embedded' => 2 ) );

		$this->assertSame(
			array(
				'object_type' => 'post',
				'cursor'      => 0,
			),
			$manager->get_position( $key, $widened ),
			'Widening resets that type cursor.'
		);
		$this->assertSame( 2, $manager->get( $key )['embedded'], 'Counters are kept.' );

		// Once rescanning under the new subtypes, progress is not reset again.
		$manager->advance( $key, 'post', 5, array() );

		$this->assertSame( 5, $manager->get_position( $key, $widened )['cursor'], 'Progress under the new subtypes is kept.' );

		$manager->reset( $key );

		// A finished type is reopened, unchanged types are not.
		$manager->start( $this->target );
		$manager->advance( $key, 'post', 10, array() );
		$manager->finish_type( $key, 'post' );
		$manager->advance( $key, 'term', 7, array() );

		$this->assertSame(
			array(
				'object_type' => 'term',
				'cursor'      => 7,
			),
			$manager->get_position( $key, $this->target ),
			'Unchanged subtypes: the term scan carries on.'
		);

		$this->assertSame(
			array(
				'object_type' => 'post',
				'cursor'      => 0,
			),
			$manager->get_position( $key, $widened ),
			'The finished post type is reopened.'
		);
		$this->assertSame( array(), $manager->get( $key )['done_types'], 'The reopened type is no longer done.' );
		$this->assertSame( 7, $manager->get( $key )['cursors']['term'], 'The unchanged term cursor is kept.' );

		$manager->reset( $key );

		// A cancelled backfill resumed after its subtypes widen rescans the widened type.
		$manager->start( $this->target );
		$manager->advance( $key, 'post', 10, array() );
		$manager->cancel( $key );
		$manager->start( $widened );

		$this->assertSame( 0, $manager->get_position( $key, $widened )['cursor'], 'A resumed backfill rescans the widened type.' );

		$manager->reset( $key );

		// A complete backfill is left alone.
		$manager->start( $this->target );
		$manager->finish_type( $key, 'post' );
		$manager->finish_type( $key, 'term' );
		$manager->complete( $key, $this->target );

		$this->assertNull( $manager->get_position( $key, $widened ), 'A complete backfill is not reopened.' );
		$this->assertSame( Backfill_Manager::STATUS_COMPLETE, $manager->get( $key )['status'], 'It stays complete.' );
	}

	/**
	 * Tests the sweep: it walks types in order then finishes, ignores progress once cancelled, and restarts
	 * when covered subtypes change or a type is dropped.
	 *
	 * @since 1.5.0
	 */
	public function test_sweep(): void {
		$manager = new Backfill_Manager();
		$key     = $this->target->get_key();
		$types   = array( 'post', 'term' );
		$start   = array(
			'object_type' => 'post',
			'cursor'      => 0,
		);

		$manager->start( $this->target );

		$this->assertSame( $start, $manager->get_sweep_position( $key, $types ), 'The sweep starts at the first type.' );
		$this->assertTrue( $manager->advance_sweep( $key, 'post', 7, 2 ), 'Sweep progress is recorded.' );
		$this->assertSame(
			array(
				'object_type' => 'post',
				'cursor'      => 7,
			),
			$manager->get_sweep_position( $key, $types ),
			'The sweep cursor advances.'
		);
		$this->assertSame( 2, $manager->get( $key )['removed'], 'Removed counter.' );

		$manager->finish_sweep_type( $key, 'post' );
		$manager->finish_sweep_type( $key, 'post' );

		$this->assertSame( array( 'post' ), $manager->get( $key )['swept_types'], 'Finishing a sweep type twice records it once.' );
		$this->assertSame(
			array(
				'object_type' => 'term',
				'cursor'      => 0,
			),
			$manager->get_sweep_position( $key, $types ),
			'The sweep moves on to the next type.'
		);

		$manager->finish_sweep_type( $key, 'term' );

		$this->assertNull( $manager->get_sweep_position( $key, $types ), 'The sweep finishes.' );

		$manager->reset( $key );

		// Progress after cancel is ignored.
		$manager->start( $this->target );
		$manager->cancel( $key );

		$this->assertFalse( $manager->advance_sweep( $key, 'post', 7, 2 ), 'Sweep progress after cancel is refused.' );
		$manager->finish_sweep_type( $key, 'post' );

		$state = $manager->get( $key );

		$this->assertSame( array(), $state['sweep_cursors'], 'No sweep cursor recorded after cancel.' );
		$this->assertSame( array(), $state['swept_types'], 'No swept type recorded after cancel.' );
		$this->assertSame( 0, $state['removed'], 'No removals recorded after cancel.' );

		$manager->reset( $key );

		// A subtype change restarts the sweep.
		$manager->start( $this->target );
		$manager->advance_sweep( $key, 'post', 7, 1 );
		$manager->finish_sweep_type( $key, 'post' );
		$manager->advance_sweep( $key, 'term', 3, 0 );

		$manager->get_position( $key, $this->target->with_subtypes( 'post', array( 'page' ) ) );

		$this->assertSame( $start, $manager->get_sweep_position( $key, $types ), 'A subtype change restarts the sweep.' );
		$this->assertSame( array(), $manager->get( $key )['swept_types'], 'Swept types are cleared.' );
		$this->assertSame( 1, $manager->get( $key )['removed'], 'Counters are kept.' );

		$manager->reset( $key );

		// A type the target no longer covers resets the sweep and drops its stored subtypes.
		$manager->start( $this->target );
		$manager->finish_type( $key, 'post' );
		$manager->finish_type( $key, 'term' );
		$manager->advance_sweep( $key, 'post', 9, 0 );
		$manager->finish_sweep_type( $key, 'post' );

		$posts_only = new Embedding_Target( 'openai', 'text-embedding-3-small', null, array( 'post' => array( 'post' ) ) );

		$this->assertNull( $manager->get_position( $key, $posts_only ), 'Nothing left to embed.' );

		$state = $manager->get( $key );

		$this->assertSame( array( 'post' => array( 'post' ) ), $state['subtypes'], 'The dropped type subtypes are removed.' );
		$this->assertSame( array(), $state['swept_types'], 'A dropped type clears swept types.' );
		$this->assertSame( $start, $manager->get_sweep_position( $key, $types ), 'A dropped type restarts the sweep.' );
	}

	/**
	 * Tests that the read-only embedding-pass check applies a subtype change without saving it.
	 *
	 * @since 1.5.0
	 */
	public function test_is_embedding_pass_done_reconciles_in_memory_only(): void {
		$manager = new Backfill_Manager();
		$key     = $this->target->get_key();

		$this->assertFalse( $manager->is_embedding_pass_done( $key, $this->target ), 'No state means no pass to be done.' );

		$manager->start( $this->target );

		$this->assertFalse( $manager->is_embedding_pass_done( $key, $this->target ) );

		$manager->finish_type( $key, 'post' );
		$manager->finish_type( $key, 'term' );
		$manager->finish_sweep_type( $key, 'post' );

		$this->assertTrue( $manager->is_embedding_pass_done( $key, $this->target ) );

		$before  = $manager->get( $key );
		$widened = $this->target->with_subtypes( 'post', array( 'page' ) );

		$this->assertFalse( $manager->is_embedding_pass_done( $key, $widened ) );
		$this->assertSame( $before, $manager->get( $key ), 'Nothing is saved.' );
	}
}
