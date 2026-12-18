<?php
/**
 * Tests for the orphan sweeper.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings\Sync
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings\Sync;

use WP_UnitTestCase;
use WordPress\AI\Embeddings\Embedding_Record;
use WordPress\AI\Embeddings\Embedding_Repository;
use WordPress\AI\Embeddings\Sync\Consumer_Registry;
use WordPress\AI\Embeddings\Sync\Embedding_Target;
use WordPress\AI\Embeddings\Sync\Orphan_Sweeper;
use WordPress\AI\Embeddings\Sync\Post_Source;
use WordPress\AI\Embeddings\Sync\Term_Source;

/**
 * Orphan_Sweeper test case.
 *
 * @since 1.5.0
 *
 * @covers \WordPress\AI\Embeddings\Sync\Orphan_Sweeper
 */
class Orphan_SweeperTest extends WP_UnitTestCase {

	use Sync_Tables_Trait;

	private const PROVIDER = 'openai';
	private const MODEL    = 'text-embedding-3-small';
	private const OTHER    = 'other-model';

	/**
	 * Repository.
	 *
	 * @var \WordPress\AI\Embeddings\Embedding_Repository
	 */
	private Embedding_Repository $repository;

	/**
	 * Sweeper under test.
	 *
	 * @var \WordPress\AI\Embeddings\Sync\Orphan_Sweeper
	 */
	private Orphan_Sweeper $sweeper;

	/**
	 * Target covering post `post`.
	 *
	 * @var \WordPress\AI\Embeddings\Sync\Embedding_Target
	 */
	private Embedding_Target $target;

	/**
	 * Creates the tables once for the class.
	 *
	 * @since 1.5.0
	 */
	public static function wpSetUpBeforeClass(): void {
		self::create_sync_tables();
	}

	/**
	 * Drops the tables after the class.
	 *
	 * @since 1.5.0
	 */
	public static function wpTearDownAfterClass(): void {
		self::drop_sync_tables();
	}

	/**
	 * Set up test case.
	 *
	 * @since 1.5.0
	 */
	protected function setUp(): void {
		parent::setUp();

		$registry = new Consumer_Registry();
		$registry->register(
			'test',
			array(
				'provider' => self::PROVIDER,
				'model'    => self::MODEL,
				'objects'  => array( 'post' => array( 'post' ) ),
			)
		);

		$this->repository = new Embedding_Repository();
		$this->target     = $registry->get_target_for_consumer( 'test' );
		$this->sweeper    = new Orphan_Sweeper(
			array(
				'post' => new Post_Source(),
				'term' => new Term_Source(),
			),
			$this->repository,
			$registry
		);
	}

	/**
	 * Stores a one-chunk vector for an object.
	 *
	 * @since 1.5.0
	 *
	 * @param int    $id      Object ID.
	 * @param string $model   Optional. Model. Default the target's model.
	 * @param string $type    Optional. Object type. Default 'post'.
	 * @param string $subtype Optional. Object subtype. Default 'post'.
	 */
	private function seed( int $id, string $model = self::MODEL, string $type = 'post', string $subtype = 'post' ): void {
		$this->repository->save( new Embedding_Record( $type, $id, self::PROVIDER, $model, array( 0.1, 0.2, 0.3 ), 0, 'hash', 0, $subtype ) );
	}

	/**
	 * Tests which vectors a sweep removes.
	 *
	 * A covered, indexable object keeps its vectors. A non-indexable object of a covered subtype loses
	 * them for every model. A missing object, or an object of a subtype no target covers (whatever its
	 * status), loses only this target's vectors: without a covering target, other models' rows are left
	 * to their own targets' sweeps.
	 *
	 * @since 1.5.0
	 */
	public function test_sweep_removes_orphans(): void {
		$post_id = self::factory()->post->create();
		$this->seed( $post_id );

		$draft_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->seed( $draft_id );
		$this->seed( $draft_id, self::OTHER );

		$pages = array();
		foreach ( array( 'publish', 'draft' ) as $status ) {
			$page_id = self::factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_status' => $status,
				)
			);
			$this->seed( $page_id, self::MODEL, 'post', 'page' );
			$this->seed( $page_id, self::OTHER, 'post', 'page' );

			$pages[ $status ] = $page_id;
		}

		$missing_id = 999999;
		$this->seed( $missing_id );
		$this->seed( $missing_id, self::OTHER );

		$page = $this->sweeper->sweep( $this->target, 'post', 0, 10 );

		$this->assertSame( 4, $page['removed'], 'The draft, the missing object and both uncovered pages are removed.' );
		$this->assertSame( 5, $page['checked'], 'Every stored object is checked.' );
		$this->assertSame( $missing_id, $page['last_id'], 'The page ends at the highest stored ID.' );

		$this->assertCount( 1, $this->repository->get( 'post', $post_id, self::PROVIDER, self::MODEL ), 'A covered, indexable object keeps its vectors.' );

		$this->assertSame( array(), $this->repository->get( 'post', $draft_id, self::PROVIDER, self::MODEL ), 'A covered draft loses this model.' );
		$this->assertSame( array(), $this->repository->get( 'post', $draft_id, self::PROVIDER, self::OTHER ), 'A covered draft loses every model.' );

		$this->assertSame( array(), $this->repository->get( 'post', $missing_id, self::PROVIDER, self::MODEL ), 'A missing object loses this model.' );
		$this->assertCount( 1, $this->repository->get( 'post', $missing_id, self::PROVIDER, self::OTHER ), 'A missing object keeps other models.' );

		foreach ( $pages as $status => $page_id ) {
			$this->assertSame( array(), $this->repository->get( 'post', $page_id, self::PROVIDER, self::MODEL ), "An uncovered {$status} page loses this model." );
			$this->assertCount( 1, $this->repository->get( 'post', $page_id, self::PROVIDER, self::OTHER ), "An uncovered {$status} page keeps other models." );
		}
	}

	/**
	 * Tests that a draft kept indexable by the filter keeps its vectors.
	 *
	 * @since 1.5.0
	 */
	public function test_sweep_keeps_draft_made_indexable_by_filter(): void {
		$draft_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->seed( $draft_id );
		add_filter( 'wpai_embedding_sync_is_indexable', '__return_true' );

		$page = $this->sweeper->sweep( $this->target, 'post', 0, 10 );

		$this->assertSame( 0, $page['removed'] );
		$this->assertCount( 1, $this->repository->get( 'post', $draft_id, self::PROVIDER, self::MODEL ) );
	}

	/**
	 * Tests that the sweep pages through stored objects by cursor.
	 *
	 * @since 1.5.0
	 */
	public function test_sweep_pages_by_cursor(): void {
		$ids = self::factory()->post->create_many( 3 );
		sort( $ids );

		foreach ( $ids as $id ) {
			$this->seed( $id );
		}

		$cursor = min( $ids ) - 1;
		$first  = $this->sweeper->sweep( $this->target, 'post', $cursor, 2 );

		$this->assertSame( $ids[1], $first['last_id'] );
		$this->assertSame( 2, $first['checked'] );

		$second = $this->sweeper->sweep( $this->target, 'post', $first['last_id'], 2 );

		$this->assertSame( $ids[2], $second['last_id'] );
		$this->assertSame( 1, $second['checked'] );

		$this->assertSame(
			array(
				'last_id' => null,
				'checked' => 0,
				'removed' => 0,
			),
			$this->sweeper->sweep( $this->target, 'post', $second['last_id'], 2 )
		);
	}
}
