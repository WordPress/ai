<?php
/**
 * Suggests existing terms for a post by embedding similarity.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Abilities\Content_Classification;

use InvalidArgumentException;
use RuntimeException;
use WP_Error;
use WP_Post;
use WP_Term;
use WordPress\AI\Embeddings\Embedding_Repository_Interface;
use WordPress\AI\Embeddings\Post_Embeddings;
use WordPress\AI\Embeddings\Similarity_Search;
use WordPress\AI\Embeddings\Sync\Embedding_Client_Interface;
use WordPress\AI\Embeddings\Sync\Embedding_Sync;
use WordPress\AI\Embeddings\Vector_Math;

defined( 'ABSPATH' ) || exit;

/**
 * Embeds the post being edited and ranks stored term embeddings against it.
 *
 * @since x.x.x
 */
final class Embedding_Suggester {

	/**
	 * Default minimum cosine similarity for a term to be suggested.
	 *
	 * @since x.x.x
	 *
	 * @var float
	 */
	public const DEFAULT_MIN_SCORE = 0.3;

	/**
	 * Extra candidates fetched beyond the assigned terms.
	 *
	 * @since x.x.x
	 *
	 * @var int
	 */
	private const SEARCH_HEADROOM = 5;

	/**
	 * Default minimum number of posts a term must be used on to be suggested.
	 *
	 * @since x.x.x
	 *
	 * @var int
	 */
	public const DEFAULT_MIN_TERM_COUNT = 2;

	/**
	 * Shared post embedding generation and cache handling.
	 *
	 * @var \WordPress\AI\Embeddings\Post_Embeddings
	 */
	private Post_Embeddings $post_embeddings;

	/**
	 * Similarity search.
	 *
	 * @var \WordPress\AI\Embeddings\Similarity_Search
	 */
	private Similarity_Search $search;

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Embeddings\Sync\Embedding_Client_Interface|null $client     Optional. Client. Default the sync client.
	 * @param \WordPress\AI\Embeddings\Embedding_Repository_Interface|null  $repository Optional. Repository. Default the sync repository.
	 * @param \WordPress\AI\Embeddings\Similarity_Search|null              $search     Optional. Search. Default one over the repository.
	 */
	public function __construct( ?Embedding_Client_Interface $client = null, ?Embedding_Repository_Interface $repository = null, ?Similarity_Search $search = null ) {
		$client                = $client ?? Embedding_Sync::instance()->get_client();
		$repository            = $repository ?? Embedding_Sync::instance()->get_repository();
		$this->post_embeddings = new Post_Embeddings( $client, $repository );
		$this->search          = $search ?? new Similarity_Search( $repository );
	}

	/**
	 * Checks whether a model's term embeddings are ready to suggest from.
	 *
	 * @since x.x.x
	 *
	 * @param string       $provider   Embedding provider ID.
	 * @param string       $model      Embedding model ID.
	 * @param list<string> $taxonomies Taxonomies that must be embedded.
	 * @return array{ready: bool, reason: string} Readiness; `reason` is `''` when ready, else `running` or `not_embedded`.
	 */
	public static function get_readiness( string $provider, string $model, array $taxonomies ): array {
		if ( self::has_term_vectors( $provider, $model, $taxonomies ) ) {
			return self::readiness( '' );
		}

		return self::readiness( Embedding_Sync::is_backfill_running( $provider, $model ) ? 'running' : 'not_embedded' );
	}

	/**
	 * Checks whether every taxonomy that has indexable terms has at least one term embedded.
	 *
	 * @since x.x.x
	 *
	 * @param string       $provider   Embedding provider ID.
	 * @param string       $model      Embedding model ID.
	 * @param list<string> $taxonomies Taxonomies that must be embedded.
	 * @return bool True when there are term vectors to rank against.
	 */
	private static function has_term_vectors( string $provider, string $model, array $taxonomies ): bool {
		$coverage    = Embedding_Sync::get_coverage( $provider, $model, array( 'term' => $taxonomies ) );
		$any_indexed = false;

		foreach ( $taxonomies as $taxonomy ) {
			$counts = $coverage['term'][ $taxonomy ] ?? array(
				'indexed'   => 0,
				'indexable' => 0,
			);

			if ( $counts['indexable'] < 1 ) {
				continue;
			}

			if ( $counts['indexed'] < 1 ) {
				return false;
			}

			$any_indexed = true;
		}

		return $any_indexed;
	}

	/**
	 * Builds a readiness result.
	 *
	 * @since x.x.x
	 *
	 * @param string $reason Reason, or `''` when ready.
	 * @return array{ready: bool, reason: string} The result.
	 */
	private static function readiness( string $reason ): array {
		return array(
			'ready'  => '' === $reason,
			'reason' => $reason,
		);
	}

	/**
	 * Returns the existing terms closest to a post's content.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_Post|null $post            The post, or null to embed `$content` alone.
	 * @param string        $content         Editor content; empty uses the saved post content.
	 * @param string        $taxonomy        Taxonomy to suggest from.
	 * @param int           $max_suggestions Maximum number of suggestions.
	 * @param list<string>  $assigned_terms  Names already on the post.
	 * @param string        $provider        Embedding provider ID.
	 * @param string        $model           Embedding model ID.
	 * @return list<array{term: string, confidence: float, is_new: false, parent?: string}>|\WP_Error The suggestions, best first, or an error.
	 */
	public function suggest( ?WP_Post $post, string $content, string $taxonomy, int $max_suggestions, array $assigned_terms, string $provider, string $model ) {
		$eligible = self::get_eligible_term_ids( $taxonomy );

		// No term is used often enough to be suggested, so skip the paid embedding call.
		if ( array() === $eligible ) {
			return array();
		}

		$vectors = $this->get_post_vectors( $post, $content, $provider, $model );

		if ( is_wp_error( $vectors ) ) {
			return $vectors;
		}

		try {
			$scores = $this->search->search(
				Vector_Math::centroid( $vectors ),
				$provider,
				$model,
				'term',
				array( $taxonomy ),
				$max_suggestions + count( $assigned_terms ) + self::SEARCH_HEADROOM,
				$eligible
			);
		} catch ( InvalidArgumentException | RuntimeException $e ) {
			wp_trigger_error( __METHOD__, esc_html( $e->getMessage() ), E_USER_WARNING );

			return self::failed( __( 'Similarity search failed. Please try again.', 'ai' ) );
		}

		$assigned    = array_map( 'mb_strtolower', $assigned_terms );
		$min_score   = self::get_min_score( $provider, $model, $taxonomy );
		$suggestions = array();

		foreach ( $scores as $term_id => $score ) {
			if ( count( $suggestions ) >= $max_suggestions ) {
				break;
			}

			// Scores arrive best first, so nothing after this one clears the cutoff either.
			if ( $score < $min_score ) {
				break;
			}

			// The vector may outlive its term until sync catches up.
			$term = get_term( (int) $term_id, $taxonomy );

			if ( ! $term instanceof WP_Term || in_array( mb_strtolower( $term->name ), $assigned, true ) ) {
				continue;
			}

			$suggestion = array(
				'term'       => $term->name,
				'confidence' => max( 0.0, min( 1.0, (float) $score ) ),
				'is_new'     => false,
			);

			if ( $term->parent > 0 ) {
				$parent = get_term( $term->parent, $taxonomy );

				if ( $parent instanceof WP_Term ) {
					$suggestion['parent'] = $parent->name;
				}
			}

			$suggestions[] = $suggestion;
		}

		return $suggestions;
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
	public function get_post_vectors( ?WP_Post $post, string $content, string $provider, string $model ) {
		return $this->post_embeddings->get_vectors( $post, $content, $provider, $model );
	}

	/**
	 * Returns the minimum similarity for a term to be suggested.
	 *
	 * @since x.x.x
	 *
	 * @param string $provider Embedding provider ID.
	 * @param string $model    Embedding model ID.
	 * @param string $taxonomy Taxonomy.
	 * @return float The minimum cosine similarity.
	 */
	public static function get_min_score( string $provider, string $model, string $taxonomy ): float {
		/**
		 * Filters the minimum cosine similarity for an embedding term suggestion.
		 *
		 * @since x.x.x
		 *
		 * @param float  $min_score Minimum similarity. Default 0.3.
		 * @param string $provider  Embedding provider ID.
		 * @param string $model     Embedding model ID.
		 * @param string $taxonomy  Taxonomy.
		 */
		return (float) apply_filters( 'wpai_content_classification_embedding_min_score', self::DEFAULT_MIN_SCORE, $provider, $model, $taxonomy );
	}

	/**
	 * Returns the IDs of the terms in a taxonomy used often enough to be suggested.
	 *
	 * @since x.x.x
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return list<int>|null Term IDs whose use count meets the minimum, or null when every term
	 *                        is eligible (a minimum of 1, which includes unused terms).
	 */
	public static function get_eligible_term_ids( string $taxonomy ): ?array {
		global $wpdb;

		/**
		 * Filters the minimum number of posts a term must be used on to be suggested in embedding mode.
		 *
		 * Return 1 to consider every term. Values below 1 are treated as 1.
		 *
		 * @since x.x.x
		 *
		 * @param int    $min_count Minimum term count. Default 2.
		 * @param string $taxonomy  Taxonomy.
		 */
		$min_count = max( 1, (int) apply_filters( 'wpai_content_classification_embedding_min_term_count', self::DEFAULT_MIN_TERM_COUNT, $taxonomy ) );

		if ( 1 === $min_count ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live counts are needed and no core API filters terms by count without loading them.
		$term_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND count >= %d",
				$taxonomy,
				$min_count
			)
		);

		return array_values( array_map( 'intval', $term_ids ) );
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
