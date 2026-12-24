<?php
/**
 * Integration tests for the Internal_Links Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Internal_Links\Internal_Links;
use WordPress\AI\Embeddings\Embedding_Record;
use WordPress\AI\Embeddings\Sync\Embedding_Client_Exception;
use WordPress\AI\Embeddings\Sync\Embedding_Sync;
use WordPress\AI\Experiments\Content_Classification\Content_Classification;
use WordPress\AI\Experiments\Internal_Links\Internal_Links as Internal_Links_Experiment;
use WordPress\AI\Tests\Integration\Includes\Embeddings\Sync\Fake_Embedding_Client;
use WordPress\AI\Tests\Integration\Includes\Embeddings\Sync\Sync_Tables_Trait;

/**
 * Internal_Links Ability test case.
 *
 * @since x.x.x
 */
class Internal_LinksTest extends WP_UnitTestCase {
	use Sync_Tables_Trait;

	/** Creates the index tables before test transactions begin. */
	public static function wpSetUpBeforeClass(): void {
		self::create_sync_tables();
	}

	/** Removes the index tables after the tests. */
	public static function wpTearDownAfterClass(): void {
		self::drop_sync_tables();
	}

	/**
	 * Internal_Links ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Internal_Links\Internal_Links
	 */
	private $ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Experiments\Internal_Links\Internal_Links
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since x.x.x
	 */
	public function setUp(): void {
		parent::setUp();

		Embedding_Sync::set_instance( new Embedding_Sync( null, new Fake_Embedding_Client() ) );
		update_option(
			'wpai_feature_internal-links_field_embedding',
			array(
				'provider' => 'openai',
				'model'    => 'text-embedding-3-small',
			)
		);
		$this->experiment = new Internal_Links_Experiment();
		$this->ability    = new Internal_Links(
			'ai/internal-links',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since x.x.x
	 */
	public function tearDown(): void {
		Embedding_Sync::set_instance( null );
		delete_option( 'wpai_feature_internal-links_field_embedding' );
		wp_set_current_user( 0 );
		remove_all_filters( 'wpai_internal_links_prompt_builder' );
		parent::tearDown();
	}

	/**
	 * Test that category() returns the correct category.
	 *
	 * @since x.x.x
	 */
	public function test_category_returns_correct_category() {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'category' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->ability );

		$this->assertSame( 'ai-experiments', $result, 'Category should be ai-experiments' );
	}

	/**
	 * Test that input_schema() returns the expected structure.
	 *
	 * @since x.x.x
	 */
	public function test_input_schema_returns_expected_structure() {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'input_schema' );
		$method->setAccessible( true );

		$schema = $method->invoke( $this->ability );

		$this->assertIsArray( $schema );
		$this->assertSame( 'object', $schema['type'] );
		$this->assertArrayHasKey( 'properties', $schema );
		$this->assertArrayHasKey( 'post_content', $schema['properties'] );
		$this->assertArrayHasKey( 'post_id', $schema['properties'] );
		$this->assertArrayHasKey( 'max_suggestions', $schema['properties'] );
		$this->assertSame( 5, $schema['properties']['max_suggestions']['default'] );
		$this->assertSame( 1, $schema['properties']['max_suggestions']['minimum'] );
		$this->assertSame( 10, $schema['properties']['max_suggestions']['maximum'] );
		$this->assertContains( 'post_content', $schema['required'] );
		$this->assertContains( 'post_id', $schema['required'] );
	}

	/**
	 * Test that output_schema() returns the expected structure.
	 *
	 * @since x.x.x
	 */
	public function test_output_schema_returns_expected_structure() {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'output_schema' );
		$method->setAccessible( true );

		$schema = $method->invoke( $this->ability );

		$this->assertIsArray( $schema );
		$this->assertSame( 'object', $schema['type'] );
		$this->assertArrayHasKey( 'properties', $schema );
		$this->assertArrayHasKey( 'suggestions', $schema['properties'] );

		$item_props = $schema['properties']['suggestions']['items']['properties'];
		$this->assertArrayHasKey( 'anchor_text', $item_props );
		$this->assertArrayHasKey( 'url', $item_props );
		$this->assertArrayHasKey( 'title', $item_props );
		$this->assertArrayHasKey( 'context', $item_props );
	}

	/** Tests that both callbacks reject a nonexistent post before processing content. */
	public function test_callbacks_reject_invalid_post_id(): void {
		$post_id = self::factory()->post->create();
		wp_delete_post( $post_id, true );
		foreach ( array( 'execute_callback', 'permission_callback' ) as $callback ) {
			$method = new \ReflectionMethod( $this->ability, $callback );
			$method->setAccessible( true );
			$result = $method->invoke(
				$this->ability,
				array(
					'post_id'      => $post_id,
					'post_content' => 'Use the REST API.',
				)
			);
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'post_not_found', $result->get_error_code() );
		}
	}

	/**
	 * Test that execute_callback() returns error when post_content is missing.
	 *
	 * @since x.x.x
	 */
	public function test_execute_callback_without_post_content() {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$result = $method->invoke(
			$this->ability,
			array(
				'post_id'      => self::factory()->post->create(),
				'post_content' => '',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'post_content_required', $result->get_error_code() );
	}

	/**
	 * Test that execute_callback() returns a WP_Error when no text-generation model is available.
	 *
	 * @since x.x.x
	 */
	public function test_execute_callback_returns_error_when_no_text_generation_model_available() {
		remove_filter( 'wpai_has_ai_credentials', '__return_true' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		delete_option( 'wp_ai_client_provider_credentials' );

		if ( ! \WordPress\AI\supports_embedding_generation() ) {
			$this->markTestSkipped( 'Embedding generation is not available; text-generation-missing path cannot be reached.' );
		}

		$ability = $this->mock_generation_ability();
		$ability->expects( $this->once() )->method( 'get_embedding_for_text' )->willReturn( array( 1.0, 0.0 ) );
		$ability->method( 'find_similar_posts' )->willReturn(
			array(
				array(
					'url'   => 'https://example.com/other/',
					'title' => 'Other Post',
				),
			)
		);

		$prompt_builder = $this->getMockBuilder( \WP_AI_Client_Prompt_Builder::class )
			->disableOriginalConstructor()
			->addMethods( array( 'is_supported_for_text_generation', 'generate_text' ) )
			->getMock();
		$prompt_builder->expects( $this->once() )
			->method( 'is_supported_for_text_generation' )
			->willReturn( false );
		$prompt_builder->expects( $this->never() )->method( 'generate_text' );
		add_filter(
			'wpai_internal_links_prompt_builder',
			static function () use ( $prompt_builder ) {
				return $prompt_builder;
			}
		);

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$reflection = new \ReflectionClass( $ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$result = $method->invoke(
			$ability,
			array(
				'post_id'      => $post_id,
				'post_content' => 'Check out our Other Post for more details.',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'unsupported_model', $result->get_error_code() );
	}

	/**
	 * Test that permission_callback() allows authorized users.
	 *
	 * @since x.x.x
	 */
	public function test_permission_callback_allows_authorized_user() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->ability, array( 'post_id' => $post_id ) );

		$this->assertTrue( $result );
	}

	/**
	 * Test that permission_callback() denies unauthorized users.
	 *
	 * @since x.x.x
	 */
	public function test_permission_callback_denies_unauthorized_user() {
		$post_id = self::factory()->post->create();
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );

		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->ability, array( 'post_id' => $post_id ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'insufficient_capabilities', $result->get_error_code() );
	}

	/**
	 * Test that meta() returns expected shape.
	 *
	 * @since x.x.x
	 */
	public function test_meta_returns_expected_structure() {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'meta' );
		$method->setAccessible( true );

		$meta = $method->invoke( $this->ability );

		$this->assertIsArray( $meta );
		$this->assertArrayHasKey( 'show_in_rest', $meta );
		$this->assertTrue( $meta['show_in_rest'] );
	}

	/**
	 * Test that get_system_instruction() returns expected content.
	 *
	 * @since x.x.x
	 */
	public function test_get_system_instruction_returns_expected_content() {
		$system_instruction = $this->ability->get_system_instruction();

		$this->assertIsString( $system_instruction );
		$this->assertNotEmpty( $system_instruction );
		$this->assertStringContainsString( 'internal-linking assistant', $system_instruction );
	}

	/**
	 * Test that candidate retrieval rejects an unusable query embedding.
	 *
	 * @since x.x.x
	 */
	public function test_find_similar_posts_rejects_zero_content_embedding() {
		$this->expectException( \InvalidArgumentException::class );

		$this->ability->find_similar_posts( array( 0.0, 0.0 ), 0 );
	}

	/**
	 * Test that find_similar_posts() returns candidates and excludes the current post.
	 *
	 * @since x.x.x
	 */
	public function test_find_similar_posts_excludes_current_post() {
		$current = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$other   = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Other Published Post',
			)
		);
		$client  = Embedding_Sync::instance()->get_client();

		foreach ( array( $current, $other ) as $id ) {
			Embedding_Sync::instance()->get_repository()->save(
				new Embedding_Record( 'post', $id, 'openai', 'text-embedding-3-small', array( 1.0, 0.0 ), 0, '', 0, 'post' )
			);
		}

		// Stale index entries must not expose drafts, private posts, or protected posts.
		foreach ( array( 'draft', 'private', 'publish' ) as $status ) {
			$id = self::factory()->post->create(
				array(
					'post_status'   => $status,
					'post_password' => 'publish' === $status ? 'secret' : '',
				)
			);
			Embedding_Sync::instance()->get_repository()->save(
				new Embedding_Record( 'post', $id, 'openai', 'text-embedding-3-small', array( 1.0, 0.0 ), 0, '', 0, 'post' )
			);
		}

		$this->assertSame(
			array(
				array(
					'url'   => get_permalink( $other ),
					'title' => 'Other Published Post',
				),
			),
			$this->ability->find_similar_posts( array( 1.0, 0.0 ), $current )
		);
		$this->assertInstanceOf( Fake_Embedding_Client::class, $client );
		$this->assertSame( array(), $client->calls, 'Candidate retrieval must use stored vectors without provider requests.' );
	}

	/**
	 * Test parse_and_validate_response() validates anchor text, candidate URLs, and removes invalid suggestions.
	 *
	 * @since x.x.x
	 */
	public function test_parse_and_validate_response() {
		$plain_text = 'Learn more about WordPress REST API for content management.';
		$candidates = array(
			array(
				'url'   => 'https://example.com/rest-api/',
				'title' => 'REST API Guide',
			),
		);

		$raw_json = wp_json_encode(
			array(
				'suggestions' => array(
					// Valid suggestion.
					array(
						'anchor_text' => 'REST API',
						'url'         => 'https://example.com/rest-api/',
						'title'       => 'REST API Guide',
						'context'     => 'Learn more about WordPress REST API for content management.',
					),
					// Invalid anchor text (not in plain text).
					array(
						'anchor_text' => 'Gutenberg',
						'url'         => 'https://example.com/rest-api/',
						'title'       => 'REST API Guide',
						'context'     => 'Invalid',
					),
					// Invalid URL (not in candidates).
					array(
						'anchor_text' => 'content management',
						'url'         => 'https://example.com/other/',
						'title'       => 'Other',
						'context'     => 'Invalid',
					),
				),
			)
		);

		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'parse_and_validate_response' );
		$method->setAccessible( true );

		$suggestions = $method->invoke( $this->ability, $raw_json, $plain_text, $candidates, 5 );

		$this->assertCount( 1, $suggestions );
		$this->assertSame( 'REST API', $suggestions[0]['anchor_text'] );
		$this->assertSame( 'https://example.com/rest-api/', $suggestions[0]['url'] );
	}

	/** Tests that configured generation returns a usable link. */
	public function test_generation_returns_suggestions(): void {
		$ability = $this->mock_generation_ability();
		$ability->method( 'get_embedding_for_text' )->willReturn( array( 1.0, 0.0 ) );
		$ability->method( 'find_similar_posts' )->willReturn(
			array(
				array(
					'url'   => 'https://example.com/guide/',
					'title' => 'Guide',
				),
			)
		);
		$builder = $this->getMockBuilder( \WP_AI_Client_Prompt_Builder::class )
			->disableOriginalConstructor()->addMethods( array( 'is_supported_for_text_generation', 'generate_text' ) )->getMock();
		$builder->method( 'is_supported_for_text_generation' )->willReturn( true );
		$builder->method( 'generate_text' )->willReturn( '{"suggestions":[{"anchor_text":"REST API","url":"https://example.com/guide/","title":"Guide","context":"Use the REST API."}]}' );
		add_filter(
			'wpai_internal_links_prompt_builder',
			static function () use ( $builder ) {
				return $builder;
			}
		);
		$result = $this->execute_generation( $ability );
		$this->assertCount( 1, $result['suggestions'] );
		$this->assertSame( 'https://example.com/guide/', $result['suggestions'][0]['url'] );
	}

	/** Tests that embedding failures are returned unchanged. */
	public function test_generation_returns_embedding_error(): void {
		$ability = $this->mock_generation_ability();
		$error   = new WP_Error( 'provider_failed', 'Provider failed.' );
		$ability->method( 'get_embedding_for_text' )->willReturn( $error );
		$ability->expects( $this->never() )->method( 'find_similar_posts' );
		$this->assertSame( $error, $this->execute_generation( $ability ) );
	}

	/** Tests that candidate failures are returned unchanged. */
	public function test_generation_returns_candidate_error(): void {
		$ability = $this->mock_generation_ability();
		$error   = new WP_Error( 'provider_failed', 'Provider failed.' );
		$ability->method( 'get_embedding_for_text' )->willReturn( array( 1.0, 0.0 ) );
		$ability->method( 'find_similar_posts' )->willReturn( $error );
		$this->assertSame( $error, $this->execute_generation( $ability ) );
	}

	/** Tests that an empty candidate list returns no suggestions. */
	public function test_generation_without_candidates(): void {
		$ability = $this->mock_generation_ability();
		$ability->method( 'get_embedding_for_text' )->willReturn( array( 1.0, 0.0 ) );
		$ability->method( 'find_similar_posts' )->willReturn( array() );
		$this->assertSame( array( 'suggestions' => array() ), $this->execute_generation( $ability ) );
	}

	/** Tests the configuration error without calling a provider. */
	public function test_embedding_requires_configuration(): void {
		delete_option( 'wpai_feature_internal-links_field_embedding' );
		$result = $this->ability->get_embedding_for_text( 'Content' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'internal_links_embeddings_not_configured', $result->get_error_code() );
	}

	/** Tests that an empty index returns the setup error before calling a provider. */
	public function test_generation_requires_indexed_targets(): void {
		$result = $this->execute_generation( $this->ability );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'internal_links_embeddings_not_ready', $result->get_error_code() );
		$client = Embedding_Sync::instance()->get_client();
		$this->assertInstanceOf( Fake_Embedding_Client::class, $client );
		$this->assertSame( array(), $client->calls );
	}

	/** Tests the shared client path and propagation of a real provider failure. */
	public function test_embedding_generation_and_provider_failure(): void {
		$post_id = self::factory()->post->create();
		$vector  = $this->ability->get_embedding_for_text( 'Use the REST API.', $post_id );
		$this->assertCount( 3, $vector );
		$client = Embedding_Sync::instance()->get_client();
		$this->assertCount( 1, $client->calls );
		$client->failures[] = new Embedding_Client_Exception( 'Provider unavailable.', Embedding_Client_Exception::TRANSIENT );
		$error              = $this->ability->get_embedding_for_text( 'Changed content.', $post_id );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'ai_embeddings_failed', $error->get_error_code() );
	}

	/** Tests readiness from setup through backfill to the first indexed target. */
	public function test_consumer_registration_and_embedding_readiness(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$config = Internal_Links_Experiment::get_embedding_config();
		$option = Internal_Links_Experiment::get_field_option_name( 'embedding' );
		delete_option( $option );
		$this->assertStringContainsString( 'Choose an embedding model', Internal_Links_Experiment::get_embedding_readiness()['notice'] );
		update_option( $option, $config );
		$experiment = new Internal_Links_Experiment();
		$experiment->register();
		$this->assertSame( array( 'post' => array( 'post', 'page' ) ), Embedding_Sync::instance()->get_registry()->get_consumer( 'internal-links' )['objects'] );
		$this->assertStringContainsString( 'Generate embeddings', Internal_Links_Experiment::get_embedding_readiness()['notice'] );
		Embedding_Sync::start_backfill( 'internal-links' );
		$this->assertStringContainsString( 'start becoming available', Internal_Links_Experiment::get_embedding_readiness()['notice'] );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		Embedding_Sync::instance()->get_repository()->save(
			new Embedding_Record( 'post', $post_id, $config['provider'], $config['model'], array( 1.0, 0.0 ), 0, '', 0, 'post' )
		);
		$this->assertSame(
			array(
				'ready'  => true,
				'notice' => '',
			),
			Internal_Links_Experiment::get_embedding_readiness()
		);
	}

	/** Tests that changing models preserves a disabled experiment's stored vectors. */
	public function test_model_change_preserves_disabled_classification_embeddings(): void {
		$config = Internal_Links_Experiment::get_embedding_config();
		update_option( 'wpai_feature_content-classification_enabled', false );
		update_option( Content_Classification::get_field_option_name( 'embedding_model' ), $config );
		$repository = Embedding_Sync::instance()->get_repository();
		$term_id    = self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		$repository->save( new Embedding_Record( 'term', $term_id, $config['provider'], $config['model'], array( 1.0, 0.0 ), 0, '', 0, 'post_tag' ) );
		( new Internal_Links_Experiment() )->handle_embedding_model_change(
			$config,
			array(
				'provider' => 'openai',
				'model'    => 'new',
			)
		);
		$this->assertSame( 1, $repository->count_objects( 'term', $config['provider'], $config['model'] ) );
	}

	/** Tests that shared vectors survive until the last consumer stops using them. */
	public function test_model_change_prunes_only_an_unused_target(): void {
		$config     = Internal_Links_Experiment::get_embedding_config();
		$experiment = new Internal_Links_Experiment();
		$experiment->register();
		$sync       = Embedding_Sync::instance();
		$post_id    = self::factory()->post->create();
		$repository = $sync->get_repository();
		$repository->save( new Embedding_Record( 'post', $post_id, $config['provider'], $config['model'], array( 1.0, 0.0 ), 0, '', 0, 'post' ) );
		$experiment->handle_embedding_model_change( $config, $config );
		$this->assertSame( 1, $repository->count_objects( 'post', $config['provider'], $config['model'] ) );
		$sync->get_registry()->register( 'other', $config + array( 'objects' => array( 'post' => array( 'post' ) ) ) );
		$new = array(
			'provider' => 'openai',
			'model'    => 'new',
		);
		$experiment->handle_embedding_model_change( $config, $new );
		$this->assertSame( 1, $repository->count_objects( 'post', $config['provider'], $config['model'] ) );
		$sync->get_registry()->unregister( 'other' );
		$experiment->handle_embedding_model_change( $config, $new );
		$this->assertSame( 0, $repository->count_objects( 'post', $config['provider'], $config['model'] ) );
	}

	/** Creates an ability whose provider calls can be stubbed. */
	private function mock_generation_ability() {
		$ability = $this->getMockBuilder( Internal_Links::class )
			->setConstructorArgs(
				array(
					'ai/internal-links',
					array(
						'label'       => 'Links',
						'description' => 'Links',
					),
				)
			)
			->onlyMethods( array( 'get_embedding_readiness', 'get_embedding_for_text', 'find_similar_posts' ) )->getMock();
		$ability->method( 'get_embedding_readiness' )->willReturn(
			array(
				'ready'  => true,
				'notice' => '',
			)
		);
		return $ability;
	}

	/** Invokes the callback with a small, fixed post. */
	private function execute_generation( Internal_Links $ability ) {
		if ( ! \WordPress\AI\supports_embedding_generation() ) {
			$this->markTestSkipped( 'Embedding generation is unavailable.' );
		}
		$method = new \ReflectionMethod( Internal_Links::class, 'execute_callback' );
		$method->setAccessible( true );
		return $method->invoke(
			$ability,
			array(
				'post_id'          => self::factory()->post->create(),
				'post_content'     => 'Use the REST API.',
				'excluded_anchors' => array( 'already linked' ),
			)
		);
	}
}
