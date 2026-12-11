<?php
/**
 * Tests for the object processor.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings\Sync
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings\Sync;

use WP_UnitTestCase;
use WordPress\AI\Embeddings\Embedding_Record;
use WordPress\AI\Embeddings\Embedding_Repository;
use WordPress\AI\Embeddings\Sync\Consumer_Registry;
use WordPress\AI\Embeddings\Sync\Embedding_Client_Exception;
use WordPress\AI\Embeddings\Sync\Embedding_Client_Interface;
use WordPress\AI\Embeddings\Sync\Embedding_Target;
use WordPress\AI\Embeddings\Sync\Object_Processor;
use WordPress\AI\Embeddings\Sync\Object_Result;
use WordPress\AI\Embeddings\Sync\Post_Source;
use WordPress\AI\Embeddings\Sync\Provider_Backoff;
use WordPress\AI\Embeddings\Sync\Term_Source;
use WordPress\AI\Embeddings\Text_Chunker;

/**
 * Object_Processor test case.
 *
 * @since 1.5.0
 *
 * @covers \WordPress\AI\Embeddings\Sync\Object_Processor
 * @covers \WordPress\AI\Embeddings\Sync\Object_Result
 */
class Object_ProcessorTest extends WP_UnitTestCase {

	use Captures_Warnings_Trait;
	use Sync_Tables_Trait;

	private const MODEL = 'text-embedding-3-small';

	/**
	 * Registry.
	 *
	 * @var \WordPress\AI\Embeddings\Sync\Consumer_Registry
	 */
	private Consumer_Registry $registry;

	/**
	 * Fake client.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Embeddings\Sync\Fake_Embedding_Client
	 */
	private Fake_Embedding_Client $client;

	/**
	 * Repository.
	 *
	 * @var \WordPress\AI\Embeddings\Embedding_Repository
	 */
	private Embedding_Repository $repository;

	/**
	 * Backoff.
	 *
	 * @var \WordPress\AI\Embeddings\Sync\Provider_Backoff
	 */
	private Provider_Backoff $backoff;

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

		$this->registry = new Consumer_Registry();
		$this->registry->register(
			'test',
			array(
				'provider' => 'openai',
				'model'    => self::MODEL,
				'objects'  => array(
					'post' => array( 'post' ),
					'term' => array( 'post_tag' ),
				),
			)
		);

		$this->client     = new Fake_Embedding_Client();
		$this->repository = new Embedding_Repository();
		$this->backoff    = new Provider_Backoff();
	}

	/**
	 * Builds the processor under test.
	 *
	 * @since 1.5.0
	 *
	 * @return \WordPress\AI\Embeddings\Sync\Object_Processor The processor.
	 */
	private function processor(): Object_Processor {
		return new Object_Processor(
			$this->registry,
			array(
				'post' => new Post_Source(),
				'term' => new Term_Source(),
			),
			$this->repository,
			$this->client,
			$this->backoff
		);
	}

	/**
	 * Tests the embed-or-skip decision.
	 *
	 * A new post is embedded and stored with its hash, and a term goes through the same path.
	 * Unchanged content, multibyte included, makes no API call. Shrinking content leaves no stranded
	 * chunks. Unchanged text is re-embedded when the target's dimensions change.
	 *
	 * @since 1.5.0
	 */
	public function test_embeds_new_content_and_skips_unchanged_content(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Hello',
				'post_content' => 'World.',
			)
		);

		$results = $this->processor()->process( 'post', array( $post_id ) );

		$this->assertSame( Object_Result::DONE, $results[ $post_id ]->get_status(), 'A new post is embedded.' );
		$this->assertCount( 1, $this->client->calls, 'A new post costs one call.' );
		$this->assertSame( array( "Hello\n\nWorld." ), $this->client->calls[0]['inputs'], 'The post text is sent.' );

		$stored = $this->repository->get( 'post', $post_id, 'openai', self::MODEL );

		$this->assertCount( 1, $stored, 'One chunk is stored.' );
		$this->assertSame( 'post', $stored[0]->get_object_subtype(), 'The subtype is stored.' );
		$this->assertSame( Object_Processor::hash_text( "Hello\n\nWorld.", Object_Processor::DEFAULT_MAX_CHUNKS, null ), $stored[0]->get_content_hash(), 'The content hash is stored.' );

		// Terms go through the same path.
		$tag = self::factory()->tag->create( array( 'name' => 'Cats' ) );

		$this->assertSame( Object_Result::DONE, $this->processor()->process( 'term', array( $tag ) )[ $tag ]->get_status(), 'A term is embedded.' );
		$this->assertCount( 1, $this->repository->get( 'term', $tag, 'openai', self::MODEL ), 'The term vector is stored.' );

		// Unchanged content makes no API call.
		$calls   = count( $this->client->calls );
		$results = $this->processor()->process( 'post', array( $post_id ) );

		$this->assertSame( Object_Result::SKIPPED, $results[ $post_id ]->get_status(), 'An unchanged post is skipped.' );
		$this->assertCount( $calls, $this->client->calls, 'An unchanged post makes no call.' );

		// Unchanged multibyte content is not re-embedded.
		$multibyte = self::factory()->post->create( array( 'post_content' => str_repeat( '日本語のテキスト🙂。', 200 ) ) );

		$this->processor()->process( 'post', array( $multibyte ) );
		$calls = count( $this->client->calls );

		$this->processor()->process( 'post', array( $multibyte ) );

		$this->assertGreaterThan( 1, count( $this->repository->get( 'post', $multibyte, 'openai', self::MODEL ) ), 'Multibyte content is chunked.' );
		$this->assertCount( $calls, $this->client->calls, 'Unchanged multibyte content makes no call.' );

		// Shrinking content leaves no stranded chunks.
		$long = self::factory()->post->create( array( 'post_content' => str_repeat( 'word ', 600 ) ) );
		$this->processor()->process( 'post', array( $long ) );
		$this->assertGreaterThan( 1, count( $this->repository->get( 'post', $long, 'openai', self::MODEL ) ), 'Long content is stored as several chunks.' );

		wp_update_post(
			array(
				'ID'           => $long,
				'post_content' => 'Short now.',
			)
		);
		$this->processor()->process( 'post', array( $long ) );

		$this->assertCount( 1, $this->repository->get( 'post', $long, 'openai', self::MODEL ), 'Shorter content replaces all chunks.' );

		// Unchanged text is re-embedded when the target's dimensions change.
		$this->registry->unregister( 'test' );
		$this->registry->register(
			'test',
			array(
				'provider'   => 'openai',
				'model'      => self::MODEL,
				'dimensions' => 512,
				'objects'    => array( 'post' => array( 'post' ) ),
			)
		);

		$calls   = count( $this->client->calls );
		$results = $this->processor()->process( 'post', array( $post_id ) );

		$this->assertSame( Object_Result::DONE, $results[ $post_id ]->get_status(), 'Changed dimensions re-embed unchanged text.' );
		$this->assertCount( $calls + 1, $this->client->calls, 'The re-embed makes one call.' );

		// Unchanged again under the new dimensions: skipped.
		$results = $this->processor()->process( 'post', array( $post_id ) );

		$this->assertSame( Object_Result::SKIPPED, $results[ $post_id ]->get_status(), 'Unchanged under the new dimensions is skipped.' );
		$this->assertCount( $calls + 1, $this->client->calls, 'No further call under the new dimensions.' );
	}


	/**
	 * Tests that only the given target is processed, and that two consumers on one model cost one call while two models cost one call each.
	 *
	 * @since 1.5.0
	 */
	public function test_calls_once_per_model_and_respects_only_target(): void {
		$this->registry->register(
			'other-model',
			array(
				'provider' => 'google',
				'model'    => 'gemini-embedding-001',
				'objects'  => array( 'post' => array( 'post' ) ),
			)
		);
		$post_id = self::factory()->post->create();

		$this->processor()->process( 'post', array( $post_id ), $this->registry->get_target_for_consumer( 'test' ) );

		$this->assertNotSame( array(), $this->client->calls, 'The given target is called.' );
		$this->assertSame( array( 'openai' ), array_values( array_unique( array_column( $this->client->calls, 'provider' ) ) ), 'Only the given target is called.' );
		$this->assertSame( array(), $this->repository->get( 'post', $post_id, 'google', 'gemini-embedding-001' ), 'Other targets store nothing.' );
		$this->assertCount( 1, $this->repository->get( 'post', $post_id, 'openai', self::MODEL ), 'The given target stores its vector.' );

		$this->client->calls = array();

		$this->registry->register(
			'same-model',
			array(
				'provider' => 'openai',
				'model'    => self::MODEL,
				'objects'  => array( 'post' => array( 'post' ) ),
			)
		);

		$post_id = self::factory()->post->create();

		$this->processor()->process( 'post', array( $post_id ) );

		$this->assertCount( 2, $this->client->calls, 'Two consumers on one model cost one call; the other model costs one more.' );
		$this->assertCount( 1, $this->repository->get( 'post', $post_id, 'google', 'gemini-embedding-001' ), 'The other model stores its vector.' );
	}

	/**
	 * Tests that a rate limit defers the object, pauses only that provider, and charges nothing.
	 *
	 * @since 1.5.0
	 */
	public function test_rate_limit_defers_and_pauses_only_that_provider(): void {
		$this->registry->register(
			'other-model',
			array(
				'provider' => 'google',
				'model'    => 'gemini-embedding-001',
				'objects'  => array( 'post' => array( 'post' ) ),
			)
		);
		$this->client->fail_when = static function ( array $inputs, $target ) {
			return 'openai' === $target->get_provider()
				? new Embedding_Client_Exception( 'Too Many Requests (429)', Embedding_Client_Exception::RATE_LIMITED )
				: null;
		};

		$post_id = self::factory()->post->create();
		$results = $this->processor()->process( 'post', array( $post_id ) );

		$this->assertSame( Object_Result::DEFERRED, $results[ $post_id ]->get_status() );
		$this->assertTrue( $this->backoff->is_paused( 'openai' ) );
		$this->assertFalse( $this->backoff->is_paused( 'google' ) );
		$this->assertCount( 1, $this->repository->get( 'post', $post_id, 'google', 'gemini-embedding-001' ) );
	}

	/**
	 * Tests that a paused provider gets no calls at all.
	 *
	 * @since 1.5.0
	 */
	public function test_paused_provider_is_not_called(): void {
		$this->backoff->record_rate_limit( 'openai', 'Too Many Requests (429)' );
		$post_id = self::factory()->post->create();

		$results = $this->processor()->process( 'post', array( $post_id ) );

		$this->assertSame( Object_Result::DEFERRED, $results[ $post_id ]->get_status() );
		$this->assertNotNull( $results[ $post_id ]->get_retry_at() );
		$this->assertSame( array(), $this->client->calls );
	}

	/**
	 * Tests that one bad object in a shared request fails alone.
	 *
	 * @since 1.5.0
	 */
	public function test_item_error_in_a_shared_request_fails_only_the_bad_object(): void {
		$good = self::factory()->post->create(
			array(
				'post_title'   => 'Good',
				'post_content' => 'Fine.',
			)
		);
		$bad  = self::factory()->post->create(
			array(
				'post_title'   => 'BAD',
				'post_content' => 'Broken.',
			)
		);

		$this->client->fail_when = static function ( array $inputs ) {
			foreach ( $inputs as $input ) {
				if ( false !== strpos( $input, 'BAD' ) ) {
					return new Embedding_Client_Exception( 'Bad Request (400)', Embedding_Client_Exception::ITEM );
				}
			}

			return null;
		};

		$results = $this->processor()->process( 'post', array( $good, $bad ) );

		$this->assertSame( Object_Result::DONE, $results[ $good ]->get_status() );
		$this->assertSame( Object_Result::FAILED, $results[ $bad ]->get_status() );
		$this->assertSame( Embedding_Client_Exception::ITEM, $results[ $bad ]->get_error_class() );
		$this->assertCount( 1, $this->repository->get( 'post', $good, 'openai', self::MODEL ) );
		$this->assertSame( array(), $this->repository->get( 'post', $bad, 'openai', self::MODEL ) );
		$this->assertCount( 3, $this->client->calls );
	}

	/**
	 * Tests transient failures: a throwing text preparation fails only that object, a client failure
	 * message is reported unescaped, and an unexpected client error fails the group transiently.
	 *
	 * @since 1.5.0
	 */
	public function test_failures_are_transient_and_reported_raw(): void {
		$bad    = self::factory()->post->create( array( 'post_title' => 'Bad' ) );
		$good   = self::factory()->post->create( array( 'post_title' => 'Good' ) );
		$filter = static function ( string $text, \WP_Post $post ) use ( $bad ): string {
			if ( $bad === $post->ID ) {
				throw new \LogicException( 'Broken text filter.' );
			}

			return $text;
		};

		add_filter( 'wpai_embedding_sync_post_text', $filter, 10, 2 );
		$results = $this->processor()->process( 'post', array( $bad, $good ) );
		remove_filter( 'wpai_embedding_sync_post_text', $filter, 10 );

		$this->assertSame( Object_Result::FAILED, $results[ $bad ]->get_status(), 'A throwing preparation fails that object.' );
		$this->assertSame( Embedding_Client_Exception::TRANSIENT, $results[ $bad ]->get_error_class(), 'A throwing preparation is transient.' );
		$this->assertSame( 'Broken text filter.', $results[ $bad ]->get_message(), 'The preparation error message is kept.' );
		$this->assertSame( Object_Result::DONE, $results[ $good ]->get_status(), 'The other object is still embedded.' );
		$this->assertCount( 1, $this->repository->get( 'post', $good, 'openai', self::MODEL ), 'The other object is stored.' );

		// A transient client failure is reported with its message unescaped.
		$original               = new \RuntimeException( 'Input "too" long & <bad>' );
		$this->client->failures = array( new Embedding_Client_Exception( esc_html( $original->getMessage() ), Embedding_Client_Exception::TRANSIENT, $original ) );
		$post_id                = self::factory()->post->create();

		$result = $this->processor()->process( 'post', array( $post_id ) )[ $post_id ];

		$this->assertSame( Object_Result::FAILED, $result->get_status(), 'A transient client failure fails the object.' );
		$this->assertSame( Embedding_Client_Exception::TRANSIENT, $result->get_error_class(), 'The failure is transient.' );
		$this->assertSame( 'Input "too" long & <bad>', $result->get_message(), 'Failure messages are raw.' );

		// An unexpected error from the client fails the group transiently.
		$post_id                 = self::factory()->post->create();
		$this->client->fail_when = static function () {
			throw new \Error( 'Unexpected client error.' );
		};

		$result = $this->processor()->process( 'post', array( $post_id ) )[ $post_id ];

		$this->assertSame( Object_Result::FAILED, $result->get_status(), 'An unexpected client error fails the object.' );
		$this->assertSame( Embedding_Client_Exception::TRANSIENT, $result->get_error_class(), 'An unexpected client error is transient.' );
		$this->assertSame( 'Unexpected client error.', $result->get_message(), 'The unexpected error message is kept.' );
	}

	/**
	 * Tests that a throwing object_indexed subscriber is reported and the object stays done.
	 *
	 * @since 1.5.0
	 */
	public function test_throwing_indexed_subscriber_is_reported(): void {
		$post_id    = self::factory()->post->create();
		$subscriber = static function (): void {
			throw new \RuntimeException( 'Broken subscriber.' );
		};

		add_action( 'wpai_embedding_sync_object_indexed', $subscriber );
		$result   = null;
		$warnings = $this->capture_warnings(
			function () use ( $post_id, &$result ): void {
				$result = $this->processor()->process( 'post', array( $post_id ) )[ $post_id ];
			}
		);

		$this->assertSame( Object_Result::DONE, $result->get_status() );
		$this->assertCount( 1, $this->repository->get( 'post', $post_id, 'openai', self::MODEL ) );
		$this->assertCount( 1, $warnings );
		$this->assertSame( E_USER_WARNING, $warnings[0][2] );
		$this->assertStringContainsString( 'Broken subscriber.', $warnings[0][1] );
	}

	/**
	 * Tests removals and skips without calls: not indexable, empty text and missing objects lose their
	 * stored vectors, and an uncovered post type is skipped.
	 *
	 * @since 1.5.0
	 */
	public function test_removes_objects_that_should_have_no_vectors(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$empty = self::factory()->post->create(
			array(
				'post_title'   => '',
				'post_content' => '<!-- wp:spacer /-->',
			)
		);
		$this->repository->save( new Embedding_Record( 'post', $draft, 'openai', self::MODEL, array( 0.1, 0.2, 0.3 ), 0, 'old-hash', 0, 'post' ) );

		$results = $this->processor()->process( 'post', array( $draft, $empty, 999999 ) );

		$this->assertSame( Object_Result::REMOVED, $results[ $draft ]->get_status(), 'A draft is removed.' );
		$this->assertSame( Object_Result::REMOVED, $results[ $empty ]->get_status(), 'Empty text is removed.' );
		$this->assertSame( Object_Result::REMOVED, $results[999999]->get_status(), 'A missing object is removed.' );
		$this->assertSame( array(), $this->repository->get( 'post', $draft, 'openai', self::MODEL ), 'The draft vectors are deleted.' );

		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$this->assertSame( Object_Result::SKIPPED, $this->processor()->process( 'post', array( $page ) )[ $page ]->get_status(), 'An uncovered post type is skipped.' );
		$this->assertSame( array(), $this->client->calls, 'Neither removals nor skips make a call.' );
	}


	/**
	 * Tests request packing: vectors land on the right object in chunk order, requests respect the
	 * input cap, and the chunk cap filter limits chunks.
	 *
	 * @since 1.5.0
	 */
	public function test_request_packing(): void {
		$ids = array(
			self::factory()->post->create( array( 'post_content' => str_repeat( 'alpha ', 600 ) ) ),
			self::factory()->post->create( array( 'post_content' => str_repeat( 'beta ', 600 ) ) ),
			self::factory()->post->create( array( 'post_content' => 'Gamma.' ) ),
		);

		$this->processor()->process( 'post', $ids );

		$this->assertCount( 1, $this->client->calls, 'The objects share one request.' );

		$source  = new Post_Source();
		$chunker = new Text_Chunker();

		foreach ( $ids as $index => $post_id ) {
			$chunks = $chunker->chunk( $source->get_text( $post_id ) );
			$stored = $this->repository->get( 'post', $post_id, 'openai', self::MODEL );

			if ( $index < 2 ) {
				$this->assertGreaterThan( 1, count( $chunks ), "Object {$index} has several chunks." );
			}

			$this->assertCount( count( $chunks ), $stored, "Object {$index} stores every chunk." );

			foreach ( $chunks as $chunk_index => $chunk ) {
				$this->assertSame( $chunk_index, $stored[ $chunk_index ]->get_chunk_index(), "Object {$index} chunk {$chunk_index} is in order." );
				$this->assertEqualsWithDelta( Fake_Embedding_Client::vector_for( $chunk ), $stored[ $chunk_index ]->get_vector(), 1e-6, "Object {$index} chunk {$chunk_index} has its own vector." );
			}
		}

		// Request packing by input count.
		$this->client->calls = array();
		$max_inputs          = static fn(): int => 2;

		add_filter( 'wpai_embedding_sync_request_max_inputs', $max_inputs );
		$this->processor()->process( 'post', self::factory()->post->create_many( 3 ) );
		remove_filter( 'wpai_embedding_sync_request_max_inputs', $max_inputs );

		$this->assertCount( 2, $this->client->calls, 'Requests respect the input cap.' );
		$this->assertSame( 3, $this->client->input_count(), 'Every input is sent.' );

		// The chunk cap.
		$this->client->calls = array();

		add_filter( 'wpai_embedding_sync_max_chunks', static fn(): int => 2 );
		$post_id = self::factory()->post->create( array( 'post_content' => str_repeat( 'word ', 2000 ) ) );

		$this->processor()->process( 'post', array( $post_id ) );

		$this->assertSame( 2, $this->client->input_count(), 'The chunk cap limits inputs.' );
		$this->assertCount( 2, $this->repository->get( 'post', $post_id, 'openai', self::MODEL ), 'The chunk cap limits stored chunks.' );
	}

	/**
	 * Tests that a short response fails every object in the shared request, stores nothing and keeps the backoff,
	 * and that a later successful embed clears an expired-but-stored backoff.
	 *
	 * The pause ended 400 s ago; the transient lives PROVIDER_PAUSE + MAX_DELAY from now, so the state is still stored.
	 *
	 * @since 1.5.0
	 */
	public function test_short_response_fails_the_whole_group_without_storing(): void {
		$seeded = self::factory()->post->create( array( 'post_content' => str_repeat( 'word ', 600 ) ) );
		$fresh  = self::factory()->post->create( array( 'post_content' => 'Fresh.' ) );
		$this->repository->save( new Embedding_Record( 'post', $seeded, 'openai', self::MODEL, array( 0.1, 0.2, 0.3 ), 0, 'old-hash', 0, 'post' ) );
		$this->backoff->record_provider_error( 'openai', 'Unauthorized (401)', time() - 4000 );

		// Drops the last vector, so every slice but the final object's would look complete.
		$short = new class() implements Embedding_Client_Interface {
			/**
			 * Number of calls made.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * {@inheritDoc}
			 *
			 * @since 1.5.0
			 */
			public function embed( Embedding_Target $target, array $inputs ): array {
				++$this->calls;

				return array_map( array( Fake_Embedding_Client::class, 'vector_for' ), array_slice( $inputs, 0, -1 ) );
			}
		};

		$processor = new Object_Processor(
			$this->registry,
			array( 'post' => new Post_Source() ),
			$this->repository,
			$short,
			$this->backoff
		);

		$results = $processor->process( 'post', array( $seeded, $fresh ) );
		$stored  = $this->repository->get( 'post', $seeded, 'openai', self::MODEL );

		$this->assertSame( 1, $short->calls );

		foreach ( array( $seeded, $fresh ) as $post_id ) {
			$this->assertSame( Object_Result::FAILED, $results[ $post_id ]->get_status() );
			$this->assertSame( Embedding_Client_Exception::TRANSIENT, $results[ $post_id ]->get_error_class() );
		}

		$this->assertCount( 1, $stored );
		$this->assertSame( 'old-hash', $stored[0]->get_content_hash() );
		$this->assertSame( array(), $this->repository->get( 'post', $fresh, 'openai', self::MODEL ), 'Nothing is stored for the fresh object.' );
		$this->assertNotNull( $this->backoff->get( 'openai' ), 'A short response keeps the expired-but-stored backoff.' );
		$this->assertFalse( $this->backoff->is_paused( 'openai' ), 'The stored backoff has expired.' );

		// A successful embed clears it.
		$post_id = self::factory()->post->create();
		$result  = $this->processor()->process( 'post', array( $post_id ) )[ $post_id ];

		$this->assertSame( Object_Result::DONE, $result->get_status(), 'The later embed succeeds.' );
		$this->assertNull( $this->backoff->get( 'openai' ), 'Success clears the backoff.' );
	}

	/**
	 * Tests that requests stop once the deadline passes, after at least one request, and that a pause
	 * mid-batch defers the later request groups without calling them.
	 *
	 * @since 1.5.0
	 */
	public function test_deadline_and_pause_defer_later_groups(): void {
		add_filter( 'wpai_embedding_sync_request_max_inputs', static fn(): int => 1 );
		$ids = self::factory()->post->create_many( 3 );

		$results = $this->processor()->process( 'post', $ids, null, microtime( true ) - 1 );

		$this->assertCount( 1, $this->client->calls, 'The first request always runs.' );
		$this->assertSame( Object_Result::DONE, $results[ $ids[0] ]->get_status(), 'The first group is done before the deadline stop.' );
		$this->assertSame( Object_Result::DEFERRED, $results[ $ids[1] ]->get_status(), 'The second group is deferred past the deadline.' );
		$this->assertSame( Object_Result::DEFERRED, $results[ $ids[2] ]->get_status(), 'The third group is deferred past the deadline.' );
		$this->assertLessThanOrEqual( time(), $results[ $ids[1] ]->get_retry_at(), 'A deadline deferral is due at once.' );

		$this->client->calls    = array();
		$this->client->failures = array(
			null,
			new Embedding_Client_Exception( 'Too Many Requests (429)', Embedding_Client_Exception::RATE_LIMITED ),
		);

		$ids     = self::factory()->post->create_many( 3 );
		$results = $this->processor()->process( 'post', $ids );

		$this->assertSame( Object_Result::DONE, $results[ $ids[0] ]->get_status(), 'The group before the pause is done.' );
		$this->assertSame( Object_Result::DEFERRED, $results[ $ids[1] ]->get_status(), 'The rate-limited group is deferred.' );
		$this->assertSame( Object_Result::DEFERRED, $results[ $ids[2] ]->get_status(), 'The group after the pause is deferred.' );
		$this->assertCount( 2, $this->client->calls, 'No call is made after the pause.' );
	}

	/**
	 * Tests that a provider-level failure defers the object, records the class and pauses only the failing model.
	 *
	 * @since 1.5.0
	 */
	public function test_provider_error_pauses_only_that_model(): void {
		$this->registry->register(
			'other-model',
			array(
				'provider' => 'openai',
				'model'    => 'text-embedding-3-large',
				'objects'  => array( 'post' => array( 'post' ) ),
			)
		);
		$this->client->fail_when = static function ( array $inputs, $target ) {
			return self::MODEL === $target->get_model()
				? new Embedding_Client_Exception( 'Not Found (404)', Embedding_Client_Exception::PROVIDER )
				: null;
		};
		$post_id                 = self::factory()->post->create();

		$result = $this->processor()->process( 'post', array( $post_id ) )[ $post_id ];

		$this->assertSame( Object_Result::DEFERRED, $result->get_status() );
		$this->assertSame( Embedding_Client_Exception::PROVIDER, $this->backoff->get( 'openai', self::MODEL )['error_class'] );
		$this->assertFalse( $this->backoff->is_paused( 'openai' ) );
		$this->assertCount( 1, $this->repository->get( 'post', $post_id, 'openai', 'text-embedding-3-large' ) );
	}

	/**
	 * Tests that three single retries rejected in a row trip the breaker and pause the model.
	 *
	 * The streak is charged as a transient failure, so the attempt cap ends a run of genuinely
	 * bad inputs; the objects not yet tried are deferred until the pause ends.
	 *
	 * @since 1.5.0
	 */
	public function test_circuit_breaker_pauses_after_three_rejections(): void {
		$ids                     = self::factory()->post->create_many( 6 );
		$this->client->fail_when = static fn() => new Embedding_Client_Exception( 'Bad Request (400)', Embedding_Client_Exception::ITEM );

		$results = $this->processor()->process( 'post', $ids );
		$streak  = array_slice( $ids, 0, Object_Processor::CIRCUIT_BREAKER_THRESHOLD );
		$untried = array_slice( $ids, Object_Processor::CIRCUIT_BREAKER_THRESHOLD );

		$this->assertCount( 1 + Object_Processor::CIRCUIT_BREAKER_THRESHOLD, $this->client->calls, 'One shared request, then three singles.' );

		foreach ( $streak as $id ) {
			$this->assertSame( Object_Result::FAILED, $results[ $id ]->get_status() );
			$this->assertSame( Embedding_Client_Exception::TRANSIENT, $results[ $id ]->get_error_class() );
			$this->assertStringContainsString( 'pausing this model as likely misconfigured', $results[ $id ]->get_message() );
		}

		foreach ( $untried as $id ) {
			$this->assertSame( Object_Result::DEFERRED, $results[ $id ]->get_status() );
			$this->assertGreaterThan( time(), $results[ $id ]->get_retry_at() );
		}

		$state = $this->backoff->get( 'openai', self::MODEL );

		$this->assertSame( Embedding_Client_Exception::PROVIDER, $state['error_class'] );
		$this->assertStringContainsString( 'Bad Request (400)', $state['error'] );
	}

	/**
	 * Tests that a tripped breaker charges only the rejection streak and defers the untried rest.
	 *
	 * Rejections before a success keep their own item failures, and the success resets the streak.
	 *
	 * @since 1.5.0
	 */
	public function test_circuit_breaker_charges_only_the_streak(): void {
		$early = array(
			self::factory()->post->create( array( 'post_title' => 'BAD early one' ) ),
			self::factory()->post->create( array( 'post_title' => 'BAD early two' ) ),
		);
		$good  = self::factory()->post->create( array( 'post_title' => 'Good' ) );
		$late  = array(
			self::factory()->post->create( array( 'post_title' => 'BAD one' ) ),
			self::factory()->post->create( array( 'post_title' => 'BAD two' ) ),
			self::factory()->post->create( array( 'post_title' => 'BAD three' ) ),
		);
		$after = self::factory()->post->create( array( 'post_title' => 'Good after' ) );

		$this->client->fail_when = static function ( array $inputs ) {
			foreach ( $inputs as $input ) {
				if ( false !== strpos( $input, 'BAD' ) ) {
					return new Embedding_Client_Exception( 'Bad Request (400)', Embedding_Client_Exception::ITEM );
				}
			}

			return null;
		};

		$results = $this->processor()->process( 'post', array_merge( $early, array( $good ), $late, array( $after ) ) );

		foreach ( $early as $id ) {
			$this->assertSame( Object_Result::FAILED, $results[ $id ]->get_status() );
			$this->assertSame( Embedding_Client_Exception::ITEM, $results[ $id ]->get_error_class() );
		}

		$this->assertSame( Object_Result::DONE, $results[ $good ]->get_status() );

		foreach ( $late as $id ) {
			$this->assertSame( Object_Result::FAILED, $results[ $id ]->get_status() );
			$this->assertSame( Embedding_Client_Exception::TRANSIENT, $results[ $id ]->get_error_class() );
		}

		$this->assertSame( Object_Result::DEFERRED, $results[ $after ]->get_status() );

		$this->assertNotNull( $this->backoff->get_until_for( new Embedding_Target( 'openai', self::MODEL ) ) );
	}

	/**
	 * Tests that single retries after a rejected shared request stop at the deadline.
	 *
	 * The first single retry is exempt, so every split settles at least one object; otherwise a shared
	 * request that spends the budget and fails on an item would defer the whole group on every run.
	 *
	 * @since 1.5.0
	 */
	public function test_single_retries_stop_at_the_deadline(): void {
		$ids = array(
			self::factory()->post->create( array( 'post_title' => 'BAD one' ) ),
			self::factory()->post->create( array( 'post_title' => 'Good one' ) ),
			self::factory()->post->create( array( 'post_title' => 'BAD two' ) ),
			self::factory()->post->create( array( 'post_title' => 'Good two' ) ),
		);

		$this->client->fail_when = static function ( array $inputs ) {
			foreach ( $inputs as $input ) {
				if ( false !== strpos( $input, 'BAD' ) ) {
					return new Embedding_Client_Exception( 'Bad Request (400)', Embedding_Client_Exception::ITEM );
				}
			}

			return null;
		};

		$results = $this->processor()->process( 'post', $ids, null, microtime( true ) - 1 );

		$this->assertCount( 2, $this->client->calls, 'The shared request and one single retry; no further retry past the deadline.' );
		$this->assertSame( Object_Result::FAILED, $results[ $ids[0] ]->get_status() );
		$this->assertSame( Embedding_Client_Exception::ITEM, $results[ $ids[0] ]->get_error_class() );

		foreach ( array_slice( $ids, 1 ) as $id ) {
			$this->assertSame( Object_Result::DEFERRED, $results[ $id ]->get_status() );
			$this->assertLessThanOrEqual( time(), $results[ $id ]->get_retry_at() );
		}

		$this->assertNull( $this->backoff->get( 'openai', self::MODEL ), 'Item failures do not pause the model.' );

		// A split past the deadline still settles its first object, even when it is good.
		$this->client->calls = array();

		$ids = array(
			self::factory()->post->create( array( 'post_title' => 'Good three' ) ),
			self::factory()->post->create( array( 'post_title' => 'BAD three' ) ),
			self::factory()->post->create( array( 'post_title' => 'Good four' ) ),
		);

		$results = $this->processor()->process( 'post', $ids, null, microtime( true ) - 1 );

		$this->assertCount( 2, $this->client->calls, 'The shared request, then one single retry.' );
		$this->assertCount( 3, $this->client->calls[0]['inputs'], 'The posts share one request.' );
		$this->assertSame( Object_Result::DONE, $results[ $ids[0] ]->get_status(), 'The first single retry is exempt from the deadline.' );

		foreach ( array_slice( $ids, 1 ) as $id ) {
			$this->assertSame( Object_Result::DEFERRED, $results[ $id ]->get_status(), 'The rest of the split is deferred.' );
		}
	}
}
