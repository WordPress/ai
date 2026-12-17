<?php
/**
 * Shared read check for posts the assistant may see.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Abilities\Utilities;

use WP_Post;
use WP_Post_Type;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one read rule for post content, plus ID resolution.
 *
 * @since x.x.x
 */
final class Content_Access {

	/**
	 * Longest title carried to the client or a prompt, in characters.
	 *
	 * @since x.x.x
	 *
	 * @var int
	 */
	public const MAX_TITLE_LENGTH = 200;

	/**
	 * Returns the post types exposed through the Abilities API, keyed by name.
	 *
	 * Not cached: post types can be re-registered between registration and use.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, \WP_Post_Type> Exposed post type objects keyed by name.
	 */
	public static function exposed_post_types(): array {
		$exposed_post_types = array();

		foreach ( get_post_types( array( 'show_in_abilities' => true ), 'objects' ) as $post_type_object ) {
			$exposed_post_types[ $post_type_object->name ] = $post_type_object;
		}

		return $exposed_post_types;
	}

	/**
	 * Checks if a post can be read by the current user, as the REST posts controller does.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_Post         $post             Post object.
	 * @param array<int, true> $checked_post_ids Post IDs already checked while walking inherited parents.
	 * @return bool Whether the post can be read.
	 */
	public static function can_read( WP_Post $post, array $checked_post_ids = array() ): bool {
		if ( isset( $checked_post_ids[ $post->ID ] ) ) {
			return false;
		}

		$checked_post_ids[ $post->ID ] = true;

		$post_type = get_post_type_object( $post->post_type );
		if ( ! $post_type instanceof WP_Post_Type || empty( $post_type->show_in_abilities ) ) {
			return false;
		}

		if ( is_post_publicly_viewable( $post ) ) {
			return true;
		}

		// Resolves an attachment's `inherit` through its parent.
		$post_status = get_post_status( $post );
		if ( ! is_string( $post_status ) ) {
			return false;
		}

		$post_status_object = get_post_status_object( $post_status );
		if ( ! $post_status_object instanceof \stdClass ) {
			return false;
		}

		// Public but not viewable: core's `read_post` would only require `read`.
		if ( $post_status_object->public ) {
			return current_user_can( 'edit_post', $post->ID );
		}

		if ( current_user_can( 'read_post', $post->ID ) ) {
			return true;
		}

		// Inherited-parent walk, fail-closed on missing parents or loops.
		if (
			'inherit' === $post->post_status &&
			$post->post_parent > 0 &&
			(int) $post->post_parent !== (int) $post->ID
		) {
			$parent = get_post( $post->post_parent );
			if ( $parent instanceof WP_Post ) {
				return self::can_read( $parent, $checked_post_ids );
			}
		}

		return false;
	}

	/**
	 * Resolves post IDs to readable posts, reporting those that were dropped.
	 *
	 * @since x.x.x
	 *
	 * @param array<mixed> $post_ids Candidate post IDs.
	 * @param int          $max      Most posts to consider.
	 * @return array{posts: list<array{id: int, title: string, type: string, status: string}>, dropped: list<array{id: int, reason: string}>} Readable posts and dropped IDs, in input order.
	 */
	public static function resolve( array $post_ids, int $max ): array {
		$ids = array_filter(
			array_map( 'intval', array_filter( $post_ids, 'is_numeric' ) ),
			static fn( int $id ): bool => $id > 0
		);
		$ids = array_slice( array_values( array_unique( $ids ) ), 0, max( 0, $max ) );

		$posts   = array();
		$dropped = array();

		foreach ( $ids as $id ) {
			$post = get_post( $id );

			if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
				$dropped[] = array(
					'id'     => $id,
					'reason' => 'not-found',
				);
				continue;
			}

			if ( ! self::can_read( $post ) ) {
				$dropped[] = array(
					'id'     => $id,
					'reason' => 'unavailable',
				);
				continue;
			}

			$posts[] = array(
				'id'     => $id,
				'title'  => self::title( $post ),
				'type'   => $post->post_type,
				'status' => $post->post_status,
			);
		}

		return array(
			'posts'   => $posts,
			'dropped' => $dropped,
		);
	}

	/**
	 * Returns a post's title as plain text, without the Private or Protected prefix.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_Post $post The post.
	 * @return string The flattened title.
	 */
	public static function title( WP_Post $post ): string {
		$strip = static fn(): string => '%s';

		add_filter( 'protected_title_format', $strip );
		add_filter( 'private_title_format', $strip );

		try {
			return self::flatten_title( (string) get_the_title( $post ) );
		} finally {
			remove_filter( 'protected_title_format', $strip );
			remove_filter( 'private_title_format', $strip );
		}
	}

	/**
	 * Decodes, flattens and clamps a title, so an author can't smuggle a multi-line instruction into a prompt.
	 *
	 * @since x.x.x
	 *
	 * @param string $title The post title, possibly with HTML entities.
	 * @return string The single-line, length-clamped plain-text title.
	 */
	public static function flatten_title( string $title ): string {
		$decoded   = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$flattened = trim( (string) preg_replace( '/\s+/u', ' ', $decoded ) );

		if ( mb_strlen( $flattened ) <= self::MAX_TITLE_LENGTH ) {
			return $flattened;
		}

		return mb_substr( $flattened, 0, self::MAX_TITLE_LENGTH ) . '…';
	}
}
