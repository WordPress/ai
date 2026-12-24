<?php
/**
 * Embeds editor content using the same representation as background post sync.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Embeddings;

use InvalidArgumentException;
use RuntimeException;
use WP_Error;
use WP_Post;
use WordPress\AI\Embeddings\Sync\Embedding_Client_Exception;
use WordPress\AI\Embeddings\Sync\Embedding_Client_Interface;
use WordPress\AI\Embeddings\Sync\Embedding_Sync;
use WordPress\AI\Embeddings\Sync\Embedding_Target;
use WordPress\AI\Embeddings\Sync\Object_Processor;
use WordPress\AI\Embeddings\Sync\Post_Source;

use function WordPress\AI\normalize_content;

defined( 'ABSPATH' ) || exit;

/**
 * Reuses complete saved vectors and embeds unsaved content without storing it.
 *
 * @since x.x.x
 */
final class Post_Embeddings {

	/**
	 * Embedding client.
	 *
	 * @var \WordPress\AI\Embeddings\Sync\Embedding_Client_Interface
	 */
	private Embedding_Client_Interface $client;

	/**
	 * Embeddings repository.
	 *
	 * @var \WordPress\AI\Embeddings\Embedding_Repository_Interface
	 */
	private Embedding_Repository_Interface $repository;

	/**
	 * Uses the same client and repository as background sync unless provided.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Embeddings\Sync\Embedding_Client_Interface|null $client     Optional. Client. Default the sync client.
	 * @param \WordPress\AI\Embeddings\Embedding_Repository_Interface|null  $repository Optional. Repository. Default the sync repository.
	 */
	public function __construct( ?Embedding_Client_Interface $client = null, ?Embedding_Repository_Interface $repository = null ) {
		$this->client     = $client ?? Embedding_Sync::instance()->get_client();
		$this->repository = $repository ?? Embedding_Sync::instance()->get_repository();
	}

	/**
	 * Returns the chunk vectors for a post, reusing stored ones when the text is unchanged.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_Post|null $post     The post, or null to embed `$content` alone.
	 * @param string        $content  Editor content; empty uses the saved post content.
	 * @param string        $provider Embedding provider ID.
	 * @param string        $model    Embedding model ID.
	 * @return list<list<float>>|\WP_Error Chunk vectors for the post (cached or freshly embedded).
	 */
	public function get_vectors( ?WP_Post $post, string $content, string $provider, string $model ) {
		$text   = self::build_text( $post, $content );
		$chunks = self::chunk( $text );

		if ( array() === $chunks ) {
			return new WP_Error(
				'content_not_provided',
				esc_html__( 'Content is required to generate suggestions.', 'ai' )
			);
		}

		$hash      = self::hash( $text );
		$cacheable = $post instanceof WP_Post && ( new Post_Source() )->is_indexable( $post->ID );

		if ( $cacheable && $this->repository->get_content_hash( Post_Source::OBJECT_TYPE, $post->ID, $provider, $model ) === $hash ) {
			$stored = $this->get_complete_vectors(
				$this->repository->get( Post_Source::OBJECT_TYPE, $post->ID, $provider, $model ),
				count( $chunks ),
				$hash
			);

			if ( null !== $stored ) {
				return $stored;
			}
		}

		try {
			$vectors = array_values( $this->client->embed( new Embedding_Target( $provider, $model ), $chunks ) );
		} catch ( Embedding_Client_Exception $e ) {
			return self::failed( $e->get_raw_message() );
		}

		if ( count( $vectors ) !== count( $chunks ) ) {
			return self::failed( __( 'The embedding provider returned an unexpected number of vectors.', 'ai' ) );
		}

		if ( $cacheable && self::build_text( $post, '' ) === $text ) {
			$this->store( $post, $provider, $model, $vectors, $hash );
		}

		return $vectors;
	}

	/**
	 * Returns the text embedded for a post or raw content.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_Post|null $post    The post, or null to use `$content` alone.
	 * @param string        $content Editor content; empty uses the saved post content.
	 * @return string The text to embed.
	 */
	private static function build_text( ?WP_Post $post, string $content ): string {
		return $post
			? ( new Post_Source() )->build_text( $post, '' !== $content ? $content : null )
			: trim( normalize_content( $content ) );
	}

	/**
	 * Splits text into the chunks that get embedded.
	 *
	 * @since x.x.x
	 *
	 * @param string $text The text.
	 * @return list<string> The chunks, capped at the sync chunk limit.
	 */
	private static function chunk( string $text ): array {
		return array_slice( ( new Text_Chunker() )->chunk( $text ), 0, Object_Processor::max_chunks() );
	}

	/**
	 * Returns the content hash sync stores for text.
	 *
	 * @since x.x.x
	 *
	 * @param string $text The text.
	 * @return string The content hash.
	 */
	private static function hash( string $text ): string {
		return Object_Processor::hash_text( $text, Object_Processor::max_chunks(), null );
	}

	/**
	 * Returns stored vectors only when they form one complete set for the current text.
	 *
	 * @since x.x.x
	 *
	 * @param list<\WordPress\AI\Embeddings\Embedding_Record> $records The stored records, in chunk order.
	 * @param int                                             $count   Expected number of chunks.
	 * @param string                                          $hash    Expected content hash.
	 * @return list<list<float>>|null The vectors, or null when the set is partial or stale.
	 */
	private function get_complete_vectors( array $records, int $count, string $hash ): ?array {
		if ( count( $records ) !== $count ) {
			return null;
		}

		$vectors = array();

		foreach ( array_values( $records ) as $i => $record ) {
			if ( $record->get_chunk_index() !== $i || $record->get_content_hash() !== $hash ) {
				return null;
			}

			$vectors[] = $record->get_vector();
		}

		return $vectors;
	}

	/**
	 * Saves a post's vectors the way sync does.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_Post          $post     The post.
	 * @param string            $provider Embedding provider ID.
	 * @param string            $model    Embedding model ID.
	 * @param list<list<float>> $vectors  One vector per chunk.
	 * @param string            $hash     Content hash.
	 */
	private function store( WP_Post $post, string $provider, string $model, array $vectors, string $hash ): void {
		$records = array();

		foreach ( $vectors as $chunk_index => $vector ) {
			$records[] = new Embedding_Record( Post_Source::OBJECT_TYPE, $post->ID, $provider, $model, $vector, $chunk_index, $hash, 0, $post->post_type );
		}

		try {
			$this->repository->replace_for_object( Post_Source::OBJECT_TYPE, $post->ID, $provider, $model, $records );
		} catch ( InvalidArgumentException | RuntimeException $e ) {
			wp_trigger_error( __METHOD__, esc_html( $e->getMessage() ) );
		}
	}

	/**
	 * Returns the error for a failed embedding request.
	 *
	 * @since x.x.x
	 *
	 * @param string $message The failure message.
	 * @return \WP_Error The error.
	 */
	private static function failed( string $message ): WP_Error {
		return new WP_Error( 'ai_embeddings_failed', esc_html( $message ) );
	}
}
