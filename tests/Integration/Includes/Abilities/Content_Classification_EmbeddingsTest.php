<?php
/**
 * Integration tests for the embedding branch of the Content_Classification ability.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_Post;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Content_Classification\Content_Classification;
use WordPress\AI\Embeddings\Embedding_Record;
use WordPress\AI\Embeddings\Sync\Embedding_Sync;
use WordPress\AI\Embeddings\Sync\Object_Processor;
use WordPress\AI\Embeddings\Sync\Post_Source;
use WordPress\AI\Experiments\Content_Classification\Content_Classification as Content_Classification_Experiment;
use WordPress\AI\Tests\Integration\Includes\Embeddings\Sync\Fake_Embedding_Client;
use WordPress\AI\Tests\Integration\Includes\Embeddings\Sync\Sync_Tables_Trait;

/**
 * Content_Classification ability embedding-mode test case.
 *
 * @since 1.6.0
 */
class Content_Classification_EmbeddingsTest extends WP_UnitTestCase {

	use Sync_Tables_Trait;

	private const METHOD_OPTION = 'wpai_feature_content-classification_field_method';

	private const MODEL_OPTION = 'wpai_feature_content-classification_field_embedding_model';

	private const PROVIDER = 'openai';

	private const MODEL = 'text-embedding-3-small';

	/**
	 * A vector orthogonal to every vector the fake client returns.
	 *
	 * @var list<float>
	 */
	private const ORTHOGONAL = array( 0.0, 0.25, -0.5 ); // phpcs:ignore SlevomatCodingStandard.Classes.DisallowMultiConstantDefinition -- This is a single array constant.

	/**
	 * Fake embedding client.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Embeddings\Sync\Fake_Embedding_Client
	 */
	private Fake_Embedding_Client $fake;

	/**
	 * Method passed to the ability when a test's input leaves it out, or null to pass none.
	 *
	 * @var string|null
	 */
	private ?string $method = null;

	/**
	 * Creates the sync tables once for the class.
	 *
	 * @since 1.6.0
	 */
	public static function wpSetUpBeforeClass(): void {
		self::create_sync_tables();
	}

	/**
	 * Drops the sync tables after the class.
	 *
	 * @since 1.6.0
	 */
	public static function wpTearDownAfterClass(): void {
		self::drop_sync_tables();
	}

	/**
	 * Injects the fake client.
	 *
	 * @since 1.6.0
	 */
	public function set_up(): void {
		parent::set_up();

		$this->fake = new Fake_Embedding_Client();
		Embedding_Sync::set_instance( new Embedding_Sync( null, $this->fake ) );
	}

	/**
	 * Resets the shared state.
	 *
	 * @since 1.6.0
	 */
	public function tear_down(): void {
		delete_option( self::METHOD_OPTION );
		delete_option( self::MODEL_OPTION );
		Embedding_Sync::set_instance( null );
		parent::tear_down();
	}

	/**
	 * Saves the method and embedding model, registers a fresh experiment, and passes the method to later runs.
	 *
	 * @since 1.6.0
	 *
	 * @param string $method Suggestion method.
	 */
	private function configure( string $method ): void {
		$this->method = $method;
		update_option( self::METHOD_OPTION, $method );
		update_option(
			self::MODEL_OPTION,
			array(
				'provider' => self::PROVIDER,
				'model'    => self::MODEL,
			)
		);

		$experiment = new Content_Classification_Experiment();
		$experiment->register_settings();
		$experiment->register();
	}

	/**
	 * Saves a term vector.
	 *
	 * @since 1.6.0
	 *
	 * @param int         $term_id  Term ID.
	 * @param string      $taxonomy Taxonomy.
	 * @param list<float> $vector   Vector.
	 */
	private function seed_term( int $term_id, string $taxonomy, array $vector ): void {
		Embedding_Sync::instance()->get_repository()->save(
			new Embedding_Record( 'term', $term_id, self::PROVIDER, self::MODEL, $vector, 0, '', 0, $taxonomy )
		);
	}

	/**
	 * Makes every term eligible for suggestions, whatever its use count.
	 *
	 * @since 1.6.0
	 */
	private function allow_unused_terms(): void {
		add_filter( 'wpai_content_classification_embedding_min_term_count', static fn() => 1 );
	}

	/**
	 * Creates a term.
	 *
	 * @since 1.6.0
	 *
	 * @param string $name      Term name.
	 * @param string $taxonomy  Taxonomy.
	 * @param int    $parent_id Optional. Parent term ID. Default 0.
	 * @return int The term ID.
	 */
	private function make_term( string $name, string $taxonomy, int $parent_id = 0 ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
				'parent'   => $parent_id,
			)
		);
	}

	/**
	 * Seeds the default category far from every post so both taxonomies count as embedded.
	 *
	 * @since 1.6.0
	 */
	private function seed_default_category(): void {
		$this->seed_term( (int) get_option( 'default_category' ), 'category', self::ORTHOGONAL );
	}

	/**
	 * Returns the vector the fake client gives a post's text.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_Post $post The post.
	 * @return list<float> The vector.
	 */
	private function post_vector( WP_Post $post ): array {
		return Fake_Embedding_Client::vector_for( ( new Post_Source() )->build_text( $post ) );
	}

	/**
	 * Runs the ability.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $input Input; `method` defaults to the configured one.
	 * @return mixed The result.
	 */
	private function execute( array $input ) {
		if ( null !== $this->method ) {
			$input += array( 'method' => $this->method );
		}

		$ability = new Content_Classification(
			'ai/content-classification',
			array(
				'label'       => 'Content Classification',
				'description' => 'AI-powered suggestions for post tags and categories.',
			)
		);

		$method = ( new \ReflectionClass( $ability ) )->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		return $method->invoke( $ability, $input );
	}

	/**
	 * Returns the suggested term names.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $result The ability result.
	 * @return list<string> Names.
	 */
	private function names( $result ): array {
		$this->assertIsArray( $result );

		return array_column( $result['suggestions'], 'term' );
	}

	/**
	 * Creates a published post.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $args Optional. Post arguments.
	 * @return \WP_Post The post.
	 */
	private function make_post( array $args = array() ): WP_Post {
		return self::factory()->post->create_and_get(
			array_merge(
				array(
					'post_title'   => 'Weeknight pasta',
					'post_content' => 'Boil the water, salt it, and cook the pasta.',
					'post_status'  => 'publish',
				),
				$args
			)
		);
	}

	/**
	 * Tests which existing terms are suggested.
	 *
	 * The closest terms above the cutoff are suggested, terms already on the post are not, and a term
	 * deleted after it was embedded is dropped even though its vector is still stored.
	 *
	 * @since 1.6.0
	 */
	public function test_suggests_closest_unassigned_existing_terms(): void {
		$this->configure( 'embeddings' );
		$this->allow_unused_terms();
		$post    = $this->make_post();
		$cooking = $this->make_term( 'Cooking', 'post_tag' );
		$finance = $this->make_term( 'Finance', 'post_tag' );
		$this->seed_term( $cooking, 'post_tag', $this->post_vector( $post ) );
		$this->seed_term( $finance, 'post_tag', self::ORTHOGONAL );
		$this->seed_default_category();

		$input = array(
			'post_id'  => $post->ID,
			'taxonomy' => 'post_tag',
		);

		$result = $this->execute( $input );

		$this->assertSame( array( 'Cooking' ), $this->names( $result ), 'Only the closest term above the cutoff is suggested.' );
		$this->assertFalse( $result['suggestions'][0]['is_new'], 'The suggestion is an existing term.' );

		$pasta = $this->make_term( 'Pasta', 'post_tag' );
		$this->seed_term( $pasta, 'post_tag', $this->post_vector( $post ) );
		wp_set_post_terms( $post->ID, array( 'Cooking' ), 'post_tag' );

		$this->assertSame( array( 'Pasta' ), $this->names( $this->execute( $input ) ), 'Terms already on the post are not suggested.' );

		$soup = $this->make_term( 'Soup', 'post_tag' );
		$this->seed_term( $soup, 'post_tag', $this->post_vector( $post ) );
		wp_delete_term( $soup, 'post_tag' );

		$this->assertSame( 1, count( Embedding_Sync::instance()->get_repository()->get( 'term', $soup, self::PROVIDER, self::MODEL ) ), 'The deleted term vector is still stored.' );
		$this->assertSame( array( 'Pasta' ), $this->names( $this->execute( $input ) ), 'A term deleted after embedding is not suggested.' );
	}

	/**
	 * Tests how post vectors are cached and stored.
	 *
	 * Unchanged content reuses the stored vectors, and the stored rows carry the hash sync would
	 * compute, so sync skips them. Unsaved editor content is embedded on each click but never stored,
	 * and password-protected posts and drafts are embedded but not stored, since sync only indexes
	 * published, public posts.
	 *
	 * @since 1.6.0
	 */
	public function test_post_vectors_are_cached_and_stored_like_sync(): void {
		$this->configure( 'embeddings' );
		$this->allow_unused_terms();
		$post    = $this->make_post();
		$cooking = $this->make_term( 'Cooking', 'post_tag' );
		$this->seed_term( $cooking, 'post_tag', $this->post_vector( $post ) );
		$this->seed_default_category();

		$input = array(
			'post_id'  => $post->ID,
			'taxonomy' => 'post_tag',
		);
		$this->execute( $input );
		$this->execute( $input );

		$repository = Embedding_Sync::instance()->get_repository();
		$hash       = Object_Processor::hash_text( ( new Post_Source() )->build_text( $post ), Object_Processor::max_chunks(), null );

		$this->assertSame( 1, count( $this->fake->calls ), 'Unchanged content reuses the stored post vectors.' );
		$this->assertSame( $hash, $repository->get_content_hash( 'post', $post->ID, self::PROVIDER, self::MODEL ), 'Stored post rows match the sync hash.' );

		$this->execute( $input + array( 'content' => 'First draft about pasta.' ) );
		$this->execute( $input + array( 'content' => 'Second draft about risotto.' ) );

		$this->assertSame( 3, count( $this->fake->calls ), 'Unsaved editor content is embedded on each click.' );
		$this->assertSame( $hash, $repository->get_content_hash( 'post', $post->ID, self::PROVIDER, self::MODEL ), 'Unsaved editor content is never stored for the post.' );

		foreach ( array(
			'password-protected' => array( 'post_password' => 'secret' ),
			'draft'              => array( 'post_status' => 'draft' ),
		) as $label => $args ) {
			$calls  = count( $this->fake->calls );
			$other  = $this->make_post( $args );
			$result = $this->execute(
				array(
					'post_id'  => $other->ID,
					'taxonomy' => 'post_tag',
				)
			);

			$this->assertSame( array( 'Cooking' ), $this->names( $result ), "A {$label} post gets suggestions." );
			$this->assertSame( $calls + 1, count( $this->fake->calls ), "A {$label} post is embedded." );
			$this->assertSame( array(), $repository->get( 'post', $other->ID, self::PROVIDER, self::MODEL ), "A {$label} post is not stored." );
		}

		$this->assertSame( 1, $repository->count_objects( 'post', self::PROVIDER, self::MODEL ), 'Only the published post is stored.' );
	}

	/**
	 * Tests the embeddings method from input alone, with nothing saved and no consumer registered:
	 * with no model it is not ready, and with a model passed it suggests terms.
	 *
	 * @since 1.6.0
	 */
	public function test_embeddings_method_without_saved_settings(): void {
		$post  = $this->make_post();
		$input = array(
			'post_id'  => $post->ID,
			'taxonomy' => 'post_tag',
			'method'   => 'embeddings',
		);

		$result = $this->execute( $input );

		$this->assertWPError( $result, 'No model passed or saved is an error.' );
		$this->assertSame( 'ai_embeddings_not_ready', $result->get_error_code(), 'No model passed or saved is not ready.' );
		$this->assertSame( array(), $this->fake->calls, 'Nothing is embedded without a model.' );

		$this->allow_unused_terms();
		$cooking = $this->make_term( 'Cooking', 'post_tag' );
		$this->seed_term( $cooking, 'post_tag', $this->post_vector( $post ) );
		$this->seed_default_category();

		$result = $this->execute(
			$input + array(
				'embedding_model' => array(
					'provider' => self::PROVIDER,
					'model'    => self::MODEL,
				),
			)
		);

		$this->assertSame( array( 'Cooking' ), $this->names( $result ), 'The embeddings method works from input alone.' );
	}

	/**
	 * Tests the saved settings: missing term vectors are not ready, a passed embedding model overrides
	 * the saved one, and the ability uses the llm method when no method is passed, whatever is saved.
	 *
	 * @since 1.6.0
	 */
	public function test_saved_settings_and_overrides(): void {
		$this->configure( 'embeddings' );
		$post  = $this->make_post();
		$input = array(
			'post_id'  => $post->ID,
			'taxonomy' => 'post_tag',
		);

		$result = $this->execute( $input );

		$this->assertInstanceOf( WP_Error::class, $result, 'Missing term vectors are an error.' );
		$this->assertSame( 'ai_embeddings_not_ready', $result->get_error_code(), 'Missing term vectors are not ready.' );
		$this->assertSame( array(), $this->fake->calls, 'Nothing is embedded before the terms are.' );

		$this->allow_unused_terms();
		$cooking = $this->make_term( 'Cooking', 'post_tag' );
		$this->seed_term( $cooking, 'post_tag', $this->post_vector( $post ) );
		$this->seed_default_category();

		$result = $this->execute(
			$input + array(
				'embedding_model' => array(
					'provider' => self::PROVIDER,
					'model'    => 'text-embedding-3-large',
				),
			)
		);

		$this->assertWPError( $result, 'The overriding model has no term vectors.' );
		$this->assertSame( 'ai_embeddings_not_ready', $result->get_error_code(), 'A passed embedding model overrides the saved one.' );
		$this->assertSame( array(), $this->fake->calls, 'Nothing is embedded for the overriding model.' );

		$this->method = null;

		$this->execute( $input );

		$this->assertSame( array(), $this->fake->calls, 'With no method passed, the llm method is used even when embeddings is saved.' );
	}

	/**
	 * Tests that a child category suggestion names its parent.
	 *
	 * @since 1.6.0
	 */
	public function test_category_suggestion_includes_parent_name(): void {
		$this->configure( 'embeddings' );
		$this->allow_unused_terms();
		$post   = $this->make_post();
		$food   = $this->make_term( 'Food', 'category' );
		$baking = $this->make_term( 'Baking', 'category', $food );
		$this->seed_term( $baking, 'category', $this->post_vector( $post ) );
		$this->seed_term( $food, 'category', self::ORTHOGONAL );
		$this->seed_default_category();

		$result = $this->execute(
			array(
				'post_id'  => $post->ID,
				'taxonomy' => 'category',
			)
		);

		$this->assertSame( array( 'Baking' ), $this->names( $result ) );
		$this->assertSame( 'Food', $result['suggestions'][0]['parent'] );
	}

	/**
	 * Tests that the post is not embedded when no term is used often enough, and that terms used on
	 * fewer posts than the minimum count are not suggested.
	 *
	 * @since 1.6.0
	 */
	public function test_skips_terms_used_fewer_than_min_count(): void {
		$this->configure( 'embeddings' );
		$post    = $this->make_post();
		$vector  = $this->post_vector( $post );
		$cooking = $this->make_term( 'Cooking', 'post_tag' );
		$this->seed_term( $cooking, 'post_tag', $vector );
		$this->seed_default_category();

		$input = array(
			'post_id'  => $post->ID,
			'taxonomy' => 'post_tag',
		);

		$result = $this->execute( $input );

		$this->assertWPError( $result, 'No eligible term is an error.' );
		$this->assertSame( 'no_results', $result->get_error_code(), 'No eligible term gives no results.' );
		$this->assertSame( 0, count( $this->fake->calls ), 'The post is not embedded when no term is eligible.' );

		$baking = $this->make_term( 'Baking', 'post_tag' );
		$this->seed_term( $baking, 'post_tag', array( $vector[0], $vector[1], $vector[2] + 0.1 ) );

		wp_set_post_terms( $this->make_post( array( 'post_title' => 'Soup' ) )->ID, array( $cooking ), 'post_tag' );
		wp_set_post_terms( $this->make_post( array( 'post_title' => 'Bread' ) )->ID, array( $baking ), 'post_tag' );
		wp_set_post_terms( $this->make_post( array( 'post_title' => 'Cake' ) )->ID, array( $baking ), 'post_tag' );

		$this->assertSame( array( 'Baking' ), $this->names( $this->execute( $input ) ), 'Only terms used often enough are suggested.' );

		$this->allow_unused_terms();

		$this->assertSame( array( 'Cooking', 'Baking' ), $this->names( $this->execute( $input ) ), 'Lowering the minimum count admits the less-used term.' );
	}
}
