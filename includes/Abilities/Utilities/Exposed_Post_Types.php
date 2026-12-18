<?php
/**
 * Resolves post types exposed to content and workspace post abilities.
 *
 * @package WordPress\AI\Abilities\Utilities
 */

declare( strict_types=1 );

namespace WordPress\AI\Abilities\Utilities;

use WP_Post_Type;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Shared helper to get post types that are exposed to Abilities.
 *
 * Core exposes attachments to media abilities, so content and draft abilities
 * must exclude them even when `show_in_abilities` is true.
 *
 * @internal This class should not be used outside the plugin and there is no guarantee of backwards compatibility.
 *
 * @since x.x.x
 */
final class Exposed_Post_Types {

	/**
	 * Returns all exposed content post type objects keyed by post type slug.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, \WP_Post_Type> Exposed post type objects keyed by name.
	 */
	public static function all(): array {
		$post_types = get_post_types( array( 'show_in_abilities' => true ), 'objects' );
		unset( $post_types['attachment'] );

		return $post_types;
	}

	/**
	 * Returns the post type object when it is exposed to content abilities.
	 *
	 * @since x.x.x
	 *
	 * @param string $post_type The post type slug.
	 * @return \WP_Post_Type|null The exposed post type object, or null when unexposed or excluded.
	 */
	public static function get( string $post_type ): ?WP_Post_Type {
		if ( 'attachment' === $post_type ) {
			return null;
		}

		$post_type_object = get_post_type_object( $post_type );

		return empty( $post_type_object->show_in_abilities ) ? null : $post_type_object;
	}
}
