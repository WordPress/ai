<?php
/**
 * Tests for the database-backed embedding repository.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings;

use WP_UnitTestCase;
use WordPress\AI\Embeddings\Embedding_Record;
use WordPress\AI\Embeddings\Embedding_Repository;
use WordPress\AI\Embeddings\Embedding_Schema;
use WordPress\AI\Embeddings\Vector_Codec;

/**
 * Embedding_Repository test case.
 *
 * @since 1.4.0
 *
 * @covers \WordPress\AI\Embeddings\Embedding_Repository
 */
class Embedding_RepositoryTest extends WP_UnitTestCase {

	private const PROVIDER = 'ollama';
	private const MODEL    = 'nomic-embed-text:latest';

	/**
	 * Repository under test.
	 *
	 * @var \WordPress\AI\Embeddings\Embedding_Repository
	 */
	private Embedding_Repository $repository;

	/**
	 * Schema instance.
	 *
	 * @var \WordPress\AI\Embeddings\Embedding_Schema
	 */
	private Embedding_Schema $schema;

	/**
	 * Set up test case.
	 *
	 * @since 1.4.0
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->schema = new Embedding_Schema();

		$this->reset_storage();

		$this->repository = new Embedding_Repository( $this->schema );
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.4.0
	 */
	protected function tearDown(): void {
		$this->reset_storage();

		parent::tearDown();
	}

	/**
	 * Removes every trace of the storage layer's own state.
	 *
	 * These tests need real DDL, and `CREATE TABLE` / `DROP TABLE` force an implicit commit on both
	 * MySQL and MariaDB — which ends the transaction `WP_UnitTestCase` opened, so anything written
	 * before the DDL is committed for real and will not roll back. Isolation therefore has to be
	 * explicit rather than inherited: this runs before and after every test, and anything that
	 * mutates state mid-test is responsible for restoring it.
	 *
	 * @since 1.4.0
	 */
	private function reset_storage(): void {
		$this->schema->drop_table();
		delete_option( Embedding_Schema::SCHEMA_VERSION_OPTION );
	}

	/**
	 * Builds a record with sensible defaults.
	 *
	 * @since 1.4.0
	 *
	 * @param int             $object_id   Object ID.
	 * @param list<int|float> $vector      Optional. Vector. Default a 3-component vector.
	 * @param string          $model       Optional. Model ID. Default the test model.
	 * @param int             $chunk_index Optional. Chunk index. Default 0.
	 * @param string          $hash        Optional. Content hash. Default empty.
	 * @param string          $object_type Optional. Object type. Default `post`.
	 * @param string          $provider    Optional. Provider ID. Default the test provider.
	 * @return \WordPress\AI\Embeddings\Embedding_Record The record.
	 */
	private function make_record(
		int $object_id,
		array $vector = array( 0.1, 0.2, 0.3 ),
		string $model = self::MODEL,
		int $chunk_index = 0,
		string $hash = '',
		string $object_type = 'post',
		string $provider = self::PROVIDER
	): Embedding_Record {
		return new Embedding_Record( $object_type, $object_id, $provider, $model, $vector, $chunk_index, $hash );
	}

	/**
	 * Returns the stored coarse code of a row.
	 *
	 * @since 1.4.0
	 *
	 * @param int $id Row ID.
	 * @return string The raw coarse code.
	 */
	private function coarse_for( int $id ): string {
		global $wpdb;

		$table = $this->schema->get_table_name();

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT embedding_coarse FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Tests that reads on a site that never stored an embedding do not create the table, and the first write does.
	 *
	 * @since 1.4.0
	 */
	public function test_reads_do_not_create_table_and_first_write_does(): void {
		$this->assertSame( array(), $this->repository->get( 'post', 1, self::PROVIDER, self::MODEL ) );
		$this->assertNull( $this->repository->get_by_id( 1 ) );
		$this->assertNull( $this->repository->get_content_hash( 'post', 1, self::PROVIDER, self::MODEL ) );
		$this->assertSame( array(), $this->repository->get_object_ids( 'post', self::PROVIDER, self::MODEL, 10 ) );
		$this->assertSame( 0, $this->repository->count_objects( 'post', self::PROVIDER, self::MODEL ) );
		$this->assertSame( array(), iterator_to_array( $this->repository->iterate( self::PROVIDER, self::MODEL ), false ) );
		$this->assertSame( 0, $this->repository->delete_for_object( 'post', 1 ) );
		$this->assertSame( 0, $this->repository->delete_for_model( self::PROVIDER, self::MODEL ) );
		$this->assertSame( array(), $this->repository->get_indexed_hashes( 'post', array( 1 ), self::PROVIDER, self::MODEL ) );
		$this->assertSame( array(), $this->repository->count_objects_by_subtype( 'post', self::PROVIDER, self::MODEL ) );

		$this->assertFalse( $this->schema->table_exists(), 'Reads must not create the table.' );

		$this->repository->save( $this->make_record( 1 ) );

		$this->assertTrue( $this->schema->table_exists(), 'The first write creates the table.' );
	}

	/**
	 * Tests that vectors round-trip, with a coarse code stored alongside each one.
	 *
	 * Populating the coarse code on write is the point: deriving it later would mean reading and
	 * rewriting every row. A `VARBINARY` column silently truncates an over-long value under a
	 * non-strict SQL mode, and a truncated code scores as a valid but wrong distance, so the round
	 * trip has to be exact. The column must stay a `VARBINARY` so a first-pass scan that reads only
	 * it never follows an off-page pointer.
	 *
	 * @since 1.4.0
	 */
	public function test_save_round_trips_vectors_and_coarse_codes(): void {
		global $wpdb;

		$vector = array( 0.123456, -0.654321, 1.0, 0.0 );
		$saved  = $this->repository->save( $this->make_record( 5, $vector, self::MODEL, 0, 'hash-5' ) );

		$this->assertGreaterThan( 0, $saved->get_id() );

		$records = $this->repository->get( 'post', 5, self::PROVIDER, self::MODEL );

		$this->assertCount( 1, $records );
		$record = $records[0];

		$this->assertSame( $saved->get_id(), $record->get_id() );
		$this->assertSame( 'post', $record->get_object_type() );
		$this->assertSame( 5, $record->get_object_id() );
		$this->assertSame( self::PROVIDER, $record->get_provider() );
		$this->assertSame( self::MODEL, $record->get_model() );
		$this->assertSame( 4, $record->get_dimensions() );
		$this->assertSame( 'hash-5', $record->get_content_hash() );
		$this->assertEqualsWithDelta( $vector, $record->get_vector(), 1.0e-6 );

		$by_id = $this->repository->get_by_id( $saved->get_id() );
		$this->assertNotNull( $by_id );
		$this->assertSame( 5, $by_id->get_object_id() );

		// A coarse code is stored alongside the vector.
		$vector = array( 0.5, -0.5, 2.0, -2.0, 0.0, -0.1, -9.0, 0.001 );
		$coarse = $this->coarse_for( $this->repository->save( $this->make_record( 1, $vector ) )->get_id() );

		$this->assertSame( bin2hex( Vector_Codec::pack_coarse( $vector ) ), bin2hex( $coarse ), 'The coarse code is stored on save.' );
		$this->assertSame( 1, strlen( $coarse ), 'Eight components pack into a single byte.' );

		// A large, realistic vector round-trips, and so does its coarse code.
		$vector = array();
		for ( $i = 0; $i < 3072; $i++ ) {
			$vector[] = sin( $i ) / 10;
		}

		$saved   = $this->repository->save( $this->make_record( 2, $vector, 'gemini-embedding-001', 0, '', 'post', 'google' ) );
		$records = $this->repository->get( 'post', 2, 'google', 'gemini-embedding-001' );

		$this->assertCount( 1, $records );
		$this->assertSame( 3072, $records[0]->get_dimensions() );
		$this->assertEqualsWithDelta( $vector, $records[0]->get_vector(), 1.0e-6 );

		$coarse = $this->coarse_for( $saved->get_id() );

		$this->assertSame( 384, strlen( $coarse ), '3072 components pack into 384 bytes.' );
		$this->assertSame( bin2hex( Vector_Codec::pack_coarse( $vector ) ), bin2hex( $coarse ) );
		$this->assertSame( 0, Vector_Codec::hamming( $coarse, Vector_Codec::pack_coarse( $vector ) ) );

		$table  = $this->schema->get_table_name();
		$column = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'embedding_coarse'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertSame( 'varbinary(512)', strtolower( (string) $column['Type'] ), 'The coarse column stays inline in the clustered index.' );
		$this->assertSame( 'YES', (string) $column['Null'], 'Rows written before the coarse path existed have no code.' );
	}

	/**
	 * Tests that saving again for the same object, model and chunk replaces the row in place.
	 *
	 * An object's subtype is mutable — a post converted to a page, a term moved between
	 * taxonomies — and the read side does not take a subtype argument, so a subtype change (or a
	 * subtype first supplied on a later save) must replace the row rather than insert a second one.
	 * `generate_embeddings()` accepts a dimensions argument, so one model can also produce vectors of
	 * two lengths on the same site; the newer vector has to win outright. The unique key compares
	 * under the table's case-insensitive collation, so a batch read-back has to match the same way.
	 *
	 * @since 1.4.0
	 */
	public function test_save_upserts_by_object_model_and_chunk(): void {
		global $wpdb;

		$first  = $this->repository->save( $this->make_record( 3, array( 0.1, 0.1 ), self::MODEL, 0, 'old' ) );
		$second = $this->repository->save( $this->make_record( 3, array( 0.9, 0.9 ), self::MODEL, 0, 'new' ) );

		$this->assertSame( $first->get_id(), $second->get_id(), 'The row is replaced in place.' );

		$records = $this->repository->get( 'post', 3, self::PROVIDER, self::MODEL );
		$this->assertCount( 1, $records );
		$this->assertEqualsWithDelta( array( 0.9, 0.9 ), $records[0]->get_vector(), 1.0e-6 );
		$this->assertSame( 'new', $records[0]->get_content_hash() );

		$table = $this->schema->get_table_name();
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Subtype changes.
		$first  = $this->repository->save(
			new Embedding_Record( 'post', 7, self::PROVIDER, self::MODEL, array( 0.1, 0.1 ), 0, 'old', 0, 'post' )
		);
		$second = $this->repository->save(
			new Embedding_Record( 'post', 7, self::PROVIDER, self::MODEL, array( 0.9, 0.9 ), 0, 'new', 0, 'page' )
		);

		$this->assertSame( $first->get_id(), $second->get_id(), 'A subtype change replaces the row.' );

		$records = $this->repository->get( 'post', 7, self::PROVIDER, self::MODEL );

		$this->assertCount( 1, $records );
		$this->assertSame( 'page', $records[0]->get_object_subtype(), 'The stored subtype should follow the object.' );
		$this->assertSame( 'new', $this->repository->get_content_hash( 'post', 7, self::PROVIDER, self::MODEL ) );

		// A subtype supplied on a later save.
		$before = $this->repository->count_objects( 'post', self::PROVIDER, self::MODEL );

		$this->repository->save( $this->make_record( 8, array( 0.2, 0.2 ) ) );
		$this->repository->save(
			new Embedding_Record( 'post', 8, self::PROVIDER, self::MODEL, array( 0.4, 0.4 ), 0, '', 0, 'post' )
		);

		$records = $this->repository->get( 'post', 8, self::PROVIDER, self::MODEL );

		$this->assertCount( 1, $records, 'Adding a subtype later keeps a single row.' );
		$this->assertSame( 'post', $records[0]->get_object_subtype() );
		$this->assertSame( $before + 1, $this->repository->count_objects( 'post', self::PROVIDER, self::MODEL ) );

		// Dimensions change.
		$this->repository->save( $this->make_record( 9, array( 0.1, 0.2, 0.3 ) ) );
		$this->repository->save( $this->make_record( 9, array( 0.4, 0.5 ) ) );

		$records = $this->repository->get( 'post', 9, self::PROVIDER, self::MODEL );

		$this->assertCount( 1, $records, 'A dimension change replaces the row.' );
		$this->assertSame( 2, $records[0]->get_dimensions() );
		$this->assertEqualsWithDelta( array( 0.4, 0.5 ), $records[0]->get_vector(), 1.0e-6 );

		// Re-indexing refreshes the coarse code rather than leaving the old one.
		$this->repository->save( $this->make_record( 10, array( 1.0, 1.0, 1.0, 1.0 ) ) );
		$saved = $this->repository->save( $this->make_record( 10, array( -1.0, -1.0, -1.0, -1.0 ) ) );

		$this->assertSame( bin2hex( Vector_Codec::pack_coarse( array( -1.0, -1.0, -1.0, -1.0 ) ) ), bin2hex( $this->coarse_for( $saved->get_id() ) ), 'The coarse code is refreshed on re-index.' );

		// A batch matching a stored row only up to letter case still reads back its row ID.
		$original = $this->repository->save( $this->make_record( 1, array( 0.1, 0.2, 0.3 ), 'Mixed-Case-Model', 0, 'old', 'post', 'Ollama' ) );

		$saved = $this->repository->save_many(
			array( $this->make_record( 1, array( 0.4, 0.5, 0.6 ), 'mixed-case-model', 0, 'new', 'post', 'ollama' ) )
		);

		$this->assertCount( 1, $saved );
		$this->assertSame( $original->get_id(), $saved[0]->get_id(), 'A case-only difference reads back the existing row ID.' );
	}

	/**
	 * Tests that rows are kept apart by model, provider, object type and chunk.
	 *
	 * Registry-qualified model IDs routinely run past 64 characters and differ only in a trailing
	 * quantization tag. If the unique key indexed a prefix of `model`, two such models would collide
	 * on one row and reading back the first would silently return the second model's vector.
	 *
	 * @since 1.4.0
	 */
	public function test_rows_are_isolated_by_model_provider_type_and_chunk(): void {
		$this->repository->save( $this->make_record( 1, array( 0.1, 0.2 ), 'nomic-embed-text:latest' ) );
		$this->repository->save( $this->make_record( 1, array( 0.5, 0.6, 0.7 ), 'mxbai-embed-large:latest' ) );
		$this->repository->save( $this->make_record( 1, array( 0.9 ), 'gemini-embedding-001', 0, '', 'post', 'google' ) );

		$nomic  = $this->repository->get( 'post', 1, self::PROVIDER, 'nomic-embed-text:latest' );
		$mxbai  = $this->repository->get( 'post', 1, self::PROVIDER, 'mxbai-embed-large:latest' );
		$gemini = $this->repository->get( 'post', 1, 'google', 'gemini-embedding-001' );

		$this->assertCount( 1, $nomic );
		$this->assertSame( 2, $nomic[0]->get_dimensions() );
		$this->assertCount( 1, $mxbai );
		$this->assertSame( 3, $mxbai[0]->get_dimensions() );
		$this->assertCount( 1, $gemini );
		$this->assertSame( 1, $gemini[0]->get_dimensions() );

		$this->assertSame( array(), $this->repository->get( 'post', 1, 'google', 'nomic-embed-text:latest' ), 'Same model ID under a different provider is a different model.' );

		$this->assertSame( 1, $this->repository->count_objects( 'post', self::PROVIDER, 'nomic-embed-text:latest' ) );
		$this->assertSame( 0, $this->repository->count_objects( 'post', self::PROVIDER, 'gemini-embedding-001' ) );

		$this->repository->delete_for_object( 'post', 1 );

		// Chunks are stored separately and returned in order.
		$this->repository->save_many(
			array(
				$this->make_record( 8, array( 0.3 ), self::MODEL, 2 ),
				$this->make_record( 8, array( 0.1 ), self::MODEL, 0 ),
				$this->make_record( 8, array( 0.2 ), self::MODEL, 1 ),
			)
		);

		$records = $this->repository->get( 'post', 8, self::PROVIDER, self::MODEL );

		$this->assertSame( array( 0, 1, 2 ), array_map( static fn( Embedding_Record $r ): int => $r->get_chunk_index(), $records ), 'Chunks come back in order.' );
		$this->assertSame( 1, $this->repository->count_objects( 'post', self::PROVIDER, self::MODEL ), 'Chunks count as one object.' );

		// Object types.
		$this->repository->save( $this->make_record( 1, array( 0.1 ), self::MODEL, 0, '', 'post' ) );
		$this->repository->save( $this->make_record( 1, array( 0.2 ), self::MODEL, 0, '', 'term' ) );

		$this->assertCount( 1, $this->repository->get( 'post', 1, self::PROVIDER, self::MODEL ) );
		$this->assertCount( 1, $this->repository->get( 'term', 1, self::PROVIDER, self::MODEL ) );
		$this->assertSame( array( 1 ), $this->repository->get_object_ids( 'term', self::PROVIDER, self::MODEL, 10 ) );

		// Models sharing a long ID prefix.
		$model_a = 'hf.co/sentence-transformers/paraphrase-multilingual-mpnet-base-v2:Q4_K_M';
		$model_b = 'hf.co/sentence-transformers/paraphrase-multilingual-mpnet-base-v2:Q8_0';

		$this->assertSame( substr( $model_a, 0, 64 ), substr( $model_b, 0, 64 ), 'The fixtures must share a 64-character prefix.' );

		$this->repository->save( $this->make_record( 1, array( 0.1, 0.1 ), $model_a, 0, 'hash-a' ) );
		$this->repository->save( $this->make_record( 1, array( 0.9, 0.9 ), $model_b, 0, 'hash-b' ) );

		$records_a = $this->repository->get( 'post', 1, self::PROVIDER, $model_a );
		$records_b = $this->repository->get( 'post', 1, self::PROVIDER, $model_b );

		$this->assertCount( 1, $records_a );
		$this->assertCount( 1, $records_b );
		$this->assertSame( $model_a, $records_a[0]->get_model() );
		$this->assertSame( $model_b, $records_b[0]->get_model() );
		$this->assertEqualsWithDelta( array( 0.1, 0.1 ), $records_a[0]->get_vector(), 1.0e-6 );
		$this->assertEqualsWithDelta( array( 0.9, 0.9 ), $records_b[0]->get_vector(), 1.0e-6 );
	}

	/**
	 * Tests the single and batch content hash lookups, scoped to the object type and model.
	 *
	 * @since 1.5.0
	 */
	public function test_content_hash_lookups(): void {
		$this->repository->save( $this->make_record( 1, array( 0.1, 0.2, 0.3 ), self::MODEL, 0, 'hash-1' ) );
		$this->repository->save( $this->make_record( 1, array( 0.1, 0.2, 0.3 ), self::MODEL, 1, 'hash-1' ) );
		$this->repository->save( $this->make_record( 2, array( 0.1, 0.2, 0.3 ), self::MODEL, 0, 'hash-2' ) );
		$this->repository->save( $this->make_record( 3, array( 0.1, 0.2, 0.3 ), 'other-model', 0, 'hash-3' ) );
		$this->repository->save( $this->make_record( 4, array( 0.1, 0.2, 0.3 ), self::MODEL, 0, 'hash-4', 'term' ) );

		$this->assertSame( 'hash-2', $this->repository->get_content_hash( 'post', 2, self::PROVIDER, self::MODEL ) );
		$this->assertNull( $this->repository->get_content_hash( 'post', 99, self::PROVIDER, self::MODEL ), 'Unknown object.' );
		$this->assertNull( $this->repository->get_content_hash( 'post', 2, 'google', self::MODEL ), 'Other provider.' );

		$hashes = $this->repository->get_indexed_hashes( 'post', array( 1, 2, 3, 4, 99 ), self::PROVIDER, self::MODEL );

		ksort( $hashes );

		$this->assertSame(
			array(
				1 => 'hash-1',
				2 => 'hash-2',
			),
			$hashes,
			'The batch probe returns stored hashes keyed by object, for this type and model only.'
		);
	}

	/**
	 * Tests coverage counts per subtype.
	 *
	 * @since 1.5.0
	 */
	public function test_count_objects_by_subtype_counts_objects_not_chunks(): void {
		$this->repository->save( new Embedding_Record( 'post', 1, self::PROVIDER, self::MODEL, array( 0.1 ), 0, '', 0, 'post' ) );
		$this->repository->save( new Embedding_Record( 'post', 1, self::PROVIDER, self::MODEL, array( 0.1 ), 1, '', 0, 'post' ) );
		$this->repository->save( new Embedding_Record( 'post', 2, self::PROVIDER, self::MODEL, array( 0.1 ), 0, '', 0, 'post' ) );
		$this->repository->save( new Embedding_Record( 'post', 3, self::PROVIDER, self::MODEL, array( 0.1 ), 0, '', 0, 'page' ) );
		$this->repository->save( new Embedding_Record( 'post', 4, self::PROVIDER, 'other-model', array( 0.1 ), 0, '', 0, 'page' ) );

		$counts = $this->repository->count_objects_by_subtype( 'post', self::PROVIDER, self::MODEL );

		ksort( $counts );

		$this->assertSame(
			array(
				'page' => 1,
				'post' => 2,
			),
			$counts
		);
	}

	/**
	 * Tests the bounded, newest-first object ID lookup and the keyset page of chunk-zero IDs.
	 *
	 * @since 1.5.0
	 */
	public function test_get_object_ids_pages_one_model(): void {
		foreach ( array( 10, 30, 20, 40 ) as $id ) {
			$this->repository->save( $this->make_record( $id ) );
			$this->repository->save( $this->make_record( $id, array( 0.1, 0.2, 0.3 ), self::MODEL, 1 ) );
		}
		$this->repository->save( $this->make_record( 50, array( 0.1 ), 'other-model' ) );
		$this->repository->save( $this->make_record( 60, array( 0.1, 0.2, 0.3 ), self::MODEL, 0, '', 'term' ) );

		$this->assertSame( array( 40, 30, 20, 10 ), $this->repository->get_object_ids( 'post', self::PROVIDER, self::MODEL, 10 ), 'Newest first, one per object.' );
		$this->assertSame( array( 40, 30 ), $this->repository->get_object_ids( 'post', self::PROVIDER, self::MODEL, 2 ), 'Bounded by the limit.' );
		$this->assertSame( array( 20, 10 ), $this->repository->get_object_ids( 'post', self::PROVIDER, self::MODEL, 2, 2 ), 'Offset.' );
		$this->assertSame( array(), $this->repository->get_object_ids( 'post', self::PROVIDER, self::MODEL, 0 ), 'Zero limit.' );
		$this->assertSame( 4, $this->repository->count_objects( 'post', self::PROVIDER, self::MODEL ) );

		$this->assertSame( array( 10, 20 ), $this->repository->get_object_ids_after( 'post', self::PROVIDER, self::MODEL, 0, 2 ), 'First keyset page.' );
		$this->assertSame( array( 30, 40 ), $this->repository->get_object_ids_after( 'post', self::PROVIDER, self::MODEL, 20, 2 ), 'Next keyset page.' );
		$this->assertSame( array(), $this->repository->get_object_ids_after( 'post', self::PROVIDER, self::MODEL, 40, 2 ), 'Exhausted keyset.' );
	}

	/**
	 * Tests that iteration yields every record for a model across batches, skipping corrupt rows.
	 *
	 * A row whose bytes no longer match its dimensions is skipped rather than fatal.
	 *
	 * @since 1.4.0
	 */
	public function test_iterate_yields_all_records_in_batches_and_skips_corrupt_rows(): void {
		global $wpdb;

		$ids = array();
		for ( $i = 1; $i <= 7; $i++ ) {
			$ids[ $i ] = $this->repository->save( $this->make_record( $i, array( $i / 10 ) ) )->get_id();
		}
		$this->repository->save( $this->make_record( 99, array( 0.5 ), 'other-model' ) );
		$this->repository->save( $this->make_record( 100, array( 0.5 ), self::MODEL, 0, '', 'term' ) );

		$all = iterator_to_array( $this->repository->iterate( self::PROVIDER, self::MODEL, null, 3 ), false );
		$this->assertCount( 8, $all );
		$this->assertSame( range( 1, 7 ), array_map( static fn( Embedding_Record $r ): int => $r->get_object_id(), array_slice( $all, 0, 7 ) ) );

		$posts = iterator_to_array( $this->repository->iterate( self::PROVIDER, self::MODEL, 'post', 3 ), false );
		$this->assertCount( 7, $posts, 'Iteration can be scoped to an object type.' );

		$other = iterator_to_array( $this->repository->iterate( self::PROVIDER, 'other-model' ), false );
		$this->assertCount( 1, $other );
		$this->assertSame( 99, $other[0]->get_object_id() );

		$wpdb->update( $this->schema->get_table_name(), array( 'dimensions' => 5 ), array( 'id' => $ids[1] ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$this->assertNull( $this->repository->get_by_id( $ids[1] ), 'A corrupt row reads as missing.' );
		$this->assertCount( 7, iterator_to_array( $this->repository->iterate( self::PROVIDER, self::MODEL ), false ), 'A corrupt row is skipped by iteration.' );
	}

	/**
	 * Tests that iterate() raises rather than reporting a clean finish when a batch fails.
	 *
	 * A failed query cannot be told apart from an exhausted result set by return value, so the
	 * scan used to end early and complete normally — a caller rebuilding an index over the whole
	 * corpus would believe it had seen every vector.
	 *
	 * @since 1.4.0
	 */
	public function test_iterate_throws_when_a_batch_cannot_be_read(): void {
		global $wpdb;

		$this->repository->save( $this->make_record( 1 ) );
		$this->repository->save( $this->make_record( 2 ) );

		$suppress = $wpdb->suppress_errors( true );
		$thrown   = null;
		$seen     = 0;

		try {
			// Dropping the table mid-scan makes the next batch query fail, which is the shape of the
			// real hazard: a deadlock, lock-wait timeout or dropped connection part-way through.
			foreach ( $this->repository->iterate( self::PROVIDER, self::MODEL, null, 1 ) as $record ) {
				++$seen;

				if ( 1 !== $seen ) {
					continue;
				}

				$this->schema->drop_table();
			}
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		} finally {
			// Leave the table and the error state as the next test expects to find them.
			$wpdb->suppress_errors( $suppress );
			$wpdb->last_error = '';
			$this->schema->maybe_upgrade_table();
		}

		$this->assertInstanceOf(
			\RuntimeException::class,
			$thrown,
			'iterate() must not complete normally when a batch cannot be read.'
		);
		$this->assertStringContainsString( 'Failed to read embedding records while iterating', $thrown->getMessage() );
		$this->assertSame( 1, $seen, 'Only the records read before the failure should have been yielded.' );
	}

	/**
	 * Tests that iterate_coarse() is scoped to one model, object type and subtype list, and pages across batches.
	 *
	 * @since 1.6.0
	 */
	public function test_iterate_coarse_filters_and_pages(): void {
		$tag_a      = array( 0.5, -0.5, 0.25, -0.25 );
		$tag_a2     = array( -0.5, 0.5, 0.25, 0.25 );
		$category_a = array( 0.1, 0.2, 0.3, 0.4 );

		$this->repository->save( new Embedding_Record( 'term', 1, self::PROVIDER, self::MODEL, $tag_a, 0, '', 0, 'post_tag' ) );
		$this->repository->save( new Embedding_Record( 'term', 2, self::PROVIDER, self::MODEL, $tag_a2, 0, '', 0, 'post_tag' ) );
		$this->repository->save( new Embedding_Record( 'term', 3, self::PROVIDER, self::MODEL, $category_a, 0, '', 0, 'category' ) );
		$this->repository->save( new Embedding_Record( 'term', 4, self::PROVIDER, 'other-model', $tag_a, 0, '', 0, 'post_tag' ) );
		$this->repository->save( new Embedding_Record( 'post', 5, self::PROVIDER, self::MODEL, $tag_a, 0, '', 0, 'post' ) );

		$rows = iterator_to_array( $this->repository->iterate_coarse( self::PROVIDER, self::MODEL, 'term', array( 'post_tag' ) ), false );

		$this->assertCount( 2, $rows );
		$this->assertSame( array( 1, 2 ), array_column( $rows, 'object_id' ) );
		$this->assertSame( Vector_Codec::pack_coarse( $tag_a ), $rows[0]['coarse'] );
		$this->assertSame( Vector_Codec::pack_coarse( $tag_a2 ), $rows[1]['coarse'] );

		$this->assertSame( array(), iterator_to_array( $this->repository->iterate_coarse( self::PROVIDER, self::MODEL, 'term', array() ), false ), 'No subtypes, no rows.' );

		$this->repository->delete_for_model( self::PROVIDER, self::MODEL );

		for ( $i = 1; $i <= 7; $i++ ) {
			$this->repository->save( new Embedding_Record( 'term', $i, self::PROVIDER, self::MODEL, array( 0.1 * $i, -0.2, 0.3, 0.4 ), 0, '', 0, 'post_tag' ) );
		}

		$rows = iterator_to_array( $this->repository->iterate_coarse( self::PROVIDER, self::MODEL, 'term', array( 'post_tag' ), 3 ), false );

		$this->assertCount( 7, $rows, 'Paging across batches drops no rows.' );
		$this->assertCount( 7, array_unique( array_column( $rows, 'id' ) ), 'Paging across batches repeats no rows.' );
	}

	/**
	 * Tests deleting an object's vectors, optionally scoped to a model, and every vector of a model.
	 *
	 * @since 1.4.0
	 */
	public function test_delete_for_object_and_model(): void {
		$this->repository->save( $this->make_record( 1, array( 0.1 ), 'model-a' ) );
		$this->repository->save( $this->make_record( 1, array( 0.2 ), 'model-a', 1 ) );
		$this->repository->save( $this->make_record( 1, array( 0.3 ), 'model-b' ) );
		$this->repository->save( $this->make_record( 2, array( 0.4 ), 'model-a' ) );

		$this->assertSame( 2, $this->repository->delete_for_object( 'post', 1, self::PROVIDER, 'model-a' ), 'Model-scoped delete counts both chunks.' );
		$this->assertCount( 0, $this->repository->get( 'post', 1, self::PROVIDER, 'model-a' ) );
		$this->assertCount( 1, $this->repository->get( 'post', 1, self::PROVIDER, 'model-b' ) );

		$this->assertSame( 1, $this->repository->delete_for_object( 'post', 1 ), 'Unscoped delete removes the remaining model.' );
		$this->assertCount( 0, $this->repository->get( 'post', 1, self::PROVIDER, 'model-b' ) );
		$this->assertCount( 1, $this->repository->get( 'post', 2, self::PROVIDER, 'model-a' ), 'Other objects are untouched.' );

		$this->repository->save( $this->make_record( 3, array( 0.2 ), 'model-a' ) );
		$this->repository->save( $this->make_record( 4, array( 0.3 ), 'model-b' ) );

		$this->assertSame( 2, $this->repository->delete_for_model( self::PROVIDER, 'model-a' ) );
		$this->assertSame( 0, $this->repository->count_objects( 'post', self::PROVIDER, 'model-a' ) );
		$this->assertSame( 1, $this->repository->count_objects( 'post', self::PROVIDER, 'model-b' ) );
	}

	/**
	 * Tests that save_many() validates the whole batch first, then returns aligned records with real row IDs.
	 *
	 * Silently skipping bad entries returned a list shorter than the input with no signal, so a
	 * caller pairing `$records[$i]` with `$saved[$i]` read back the wrong row IDs.
	 *
	 * @since 1.4.0
	 */
	public function test_save_many(): void {
		try {
			$this->repository->save_many(
				array(
					$this->make_record( 1 ),
					'not a record',
					$this->make_record( 2 ),
				)
			);
			$this->fail( 'Expected an InvalidArgumentException for the invalid entry.' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertStringContainsString( 'index 1', $e->getMessage() );
		}

		// The batch is validated before anything is written, so the valid entries must not persist.
		$this->assertSame( array(), $this->repository->get( 'post', 1, self::PROVIDER, self::MODEL ) );
		$this->assertSame( array(), $this->repository->get( 'post', 2, self::PROVIDER, self::MODEL ) );

		// A batch larger than one statement keeps positional alignment and real row IDs.
		$records = array();

		for ( $i = 1; $i <= 250; $i++ ) {
			$records[] = $this->make_record( $i );
		}

		$saved = $this->repository->save_many( $records );

		$this->assertCount( 250, $saved );

		$ids = array();

		foreach ( $saved as $i => $record ) {
			$this->assertSame( $i + 1, $record->get_object_id(), "Record at position {$i} is out of alignment." );
			$this->assertGreaterThan( 0, $record->get_id() );

			$ids[] = $record->get_id();
		}

		$this->assertCount( 250, array_unique( $ids ), 'Every saved record must carry its own row ID.' );

		$by_id = $this->repository->get_by_id( $saved[249]->get_id() );

		$this->assertNotNull( $by_id );
		$this->assertSame( 250, $by_id->get_object_id() );
	}

	/**
	 * Tests that a read does not suppress the schema upgrade a later write depends on.
	 *
	 * The table has to already exist for this to bite: `table_available()` used to set the very
	 * flag `ensure_table()` checks, so once a read had confirmed the table was there, the write
	 * that followed skipped `maybe_upgrade_table()` entirely. On a request that reads before it
	 * writes — `get_content_hash()` then `save()`, the natural order for a sync pass — a pending
	 * schema migration would never run.
	 *
	 * @since 1.4.0
	 */
	public function test_a_read_before_a_write_still_runs_the_schema_upgrade(): void {
		// Arrange: the table already exists, as it would on any request after the first.
		$this->repository->save( $this->make_record( 1, array( 0.1, 0.2, 0.3 ), self::MODEL, 0, 'hash-1' ) );
		$this->assertTrue( $this->schema->table_exists() );

		$schema     = new Recording_Embedding_Schema();
		$repository = new Embedding_Repository( $schema );

		// A read finds the existing table.
		$this->assertSame( 'hash-1', $repository->get_content_hash( 'post', 1, self::PROVIDER, self::MODEL ) );

		// The write that follows must still consult the schema.
		$repository->save( $this->make_record( 2 ) );

		$this->assertSame(
			1,
			$schema->upgrade_calls,
			'A preceding read must not stop the write from running the schema upgrade.'
		);

		// And the upgrade is cached for the rest of the request rather than re-run per write.
		$repository->save( $this->make_record( 3 ) );
		$this->assertSame( 1, $schema->upgrade_calls );
	}

	/**
	 * Tests replacing an object's chunks for one model, including through the write-only store.
	 *
	 * Replacing with fewer chunks must leave no stranded rows, other models must be left alone, an
	 * empty list deletes, and a replace spanning several upsert batches leaves exactly the new chunks.
	 *
	 * @since 1.5.0
	 */
	public function test_replace_for_object(): void {
		$this->repository->save( $this->make_record( 7, array( 0.1, 0.2, 0.3 ), 'other-model', 3, 'other' ) );

		$old = array();

		for ( $i = 0; $i < 5; $i++ ) {
			$old[] = $this->make_record( 7, array( 0.1, 0.2, 0.3 ), self::MODEL, $i, 'old' );
		}

		$this->repository->replace_for_object( 'post', 7, self::PROVIDER, self::MODEL, $old );

		$new = array();

		for ( $i = 0; $i < 3; $i++ ) {
			$new[] = $this->make_record( 7, array( 0.4, 0.5, 0.6 ), self::MODEL, $i, 'new' );
		}

		$stored = $this->repository->replace_for_object( 'post', 7, self::PROVIDER, self::MODEL, $new );

		$this->assertCount( 3, $stored );
		$this->assertSame( array( 0, 1, 2 ), array_map( static fn( Embedding_Record $r ): int => $r->get_chunk_index(), $stored ) );
		$this->assertSame( array( 'new', 'new', 'new' ), array_map( static fn( Embedding_Record $r ): string => $r->get_content_hash(), $stored ) );
		$this->assertGreaterThan( 0, $stored[0]->get_id() );
		$this->assertCount( 3, $this->repository->get( 'post', 7, self::PROVIDER, self::MODEL ), 'Chunks beyond the new count are removed.' );

		// The write-only store replaces chunks the same way.
		$this->repository->store_for_object( 'post', 7, self::PROVIDER, self::MODEL, array( $this->make_record( 7, array( 0.7, 0.8, 0.9 ), self::MODEL, 0, 'stored' ) ) );

		$stored = $this->repository->get( 'post', 7, self::PROVIDER, self::MODEL );

		$this->assertCount( 1, $stored );
		$this->assertSame( 'stored', $stored[0]->get_content_hash() );
		$this->assertCount( 1, $this->repository->get( 'post', 7, self::PROVIDER, 'other-model' ), 'Replacing touches only the named model.' );

		$this->assertSame( array(), $this->repository->replace_for_object( 'post', 7, self::PROVIDER, self::MODEL, array() ) );
		$this->assertSame( array(), $this->repository->get( 'post', 7, self::PROVIDER, self::MODEL ), 'Replacing with no records deletes.' );

		// Across several upsert batches.
		$old = array();

		for ( $i = 0; $i < 150; $i++ ) {
			$old[] = $this->make_record( 9, array( 0.1, 0.2 ), self::MODEL, $i, 'old' );
		}

		$this->repository->replace_for_object( 'post', 9, self::PROVIDER, self::MODEL, $old );

		$this->assertCount( 150, $this->repository->get( 'post', 9, self::PROVIDER, self::MODEL ) );

		$new = array();

		for ( $i = 0; $i < 120; $i++ ) {
			$new[] = $this->make_record( 9, array( 0.3, 0.4 ), self::MODEL, $i, 'new' );
		}

		$this->repository->replace_for_object( 'post', 9, self::PROVIDER, self::MODEL, $new );

		$stored = $this->repository->get( 'post', 9, self::PROVIDER, self::MODEL );

		$this->assertCount( 120, $stored );
		$this->assertSame( range( 0, 119 ), array_map( static fn( Embedding_Record $r ): int => $r->get_chunk_index(), $stored ) );
		$this->assertSame( array( 'new' ), array_values( array_unique( array_map( static fn( Embedding_Record $r ): string => $r->get_content_hash(), $stored ) ) ) );
	}

	/**
	 * Tests that a foreign record or out-of-order chunks are rejected before anything is written.
	 *
	 * @since 1.5.0
	 */
	public function test_replace_for_object_rejects_invalid_records(): void {
		$this->repository->save( $this->make_record( 7, array( 0.1, 0.2, 0.3 ), self::MODEL, 0, 'seeded' ) );

		try {
			$this->repository->replace_for_object( 'post', 7, self::PROVIDER, self::MODEL, array( $this->make_record( 8 ) ) );
			$this->fail( 'Expected an InvalidArgumentException for a record belonging to another object.' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertStringContainsString( 'different object', $e->getMessage() );
		}

		$this->assertSame( array(), $this->repository->get( 'post', 8, self::PROVIDER, self::MODEL ), 'The foreign record is not written.' );

		try {
			$this->repository->replace_for_object(
				'post',
				7,
				self::PROVIDER,
				self::MODEL,
				array( $this->make_record( 7, array( 0.1, 0.2, 0.3 ), self::MODEL, 1 ) )
			);
			$this->fail( 'Expected an InvalidArgumentException for a gap at chunk 0.' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertStringContainsString( 'chunk', $e->getMessage() );
		}

		$stored = $this->repository->get( 'post', 7, self::PROVIDER, self::MODEL );

		$this->assertCount( 1, $stored, 'The seeded row survives both rejected replaces.' );
		$this->assertSame( 'seeded', $stored[0]->get_content_hash() );
		$this->assertSame( 0, $stored[0]->get_chunk_index() );
	}

	/**
	 * Tests that a failed keyset query throws instead of reading as an exhausted page.
	 *
	 * An empty page ends a sweep type, so a database error must not look like one.
	 *
	 * @since 1.5.0
	 */
	public function test_get_object_ids_after_throws_when_the_query_fails(): void {
		global $wpdb;

		$this->repository->save( $this->make_record( 3 ) );

		$break = static function ( string $query ): string {
			return false !== strpos( $query, 'FORCE INDEX (uniq_object_model_chunk)' )
				? str_replace( 'FORCE INDEX (uniq_object_model_chunk)', 'FORCE INDEX (no_such_index)', $query )
				: $query;
		};

		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		$thrown   = null;

		try {
			$this->repository->get_object_ids_after( 'post', self::PROVIDER, self::MODEL, 0, 10 );
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppress );
			$wpdb->last_error = '';
		}

		$this->assertInstanceOf( \RuntimeException::class, $thrown );
		$this->assertStringContainsString( 'Failed to read stored object IDs', $thrown->getMessage() );
	}
}

/**
 * Schema that counts how many times an upgrade was requested.
 *
 * @since 1.4.0
 */
class Recording_Embedding_Schema extends Embedding_Schema {

	/**
	 * Number of times maybe_upgrade_table() was called.
	 *
	 * @var int
	 */
	public int $upgrade_calls = 0;

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	public function maybe_upgrade_table(): void {
		++$this->upgrade_calls;

		parent::maybe_upgrade_table();
	}
}
