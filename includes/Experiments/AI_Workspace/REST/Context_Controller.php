<?php
/**
 * REST controller for the AI Workspace context picker search.
 *
 * @package WordPress\AI\Experiments\AI_Workspace
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\AI_Workspace\REST;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WordPress\AI\Abilities\Content\Search_Content;
use WordPress\AI\Abilities\Utilities\Content_Access;
use WordPress\AI\Abilities\Utilities\Exposed_Post_Types;
use WordPress\AI\Experiments\AI_Workspace\AI_Workspace;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Provides the `/ai/v1/workspace/context` route.
 *
 * @since x.x.x
 */
final class Context_Controller {

	/**
	 * The REST API namespace.
	 *
	 * @since x.x.x
	 *
	 * @var string
	 */
	public const API_NAMESPACE = 'ai/v1';

	/**
	 * Full path of the search route, as advertised to the client.
	 *
	 * @since x.x.x
	 *
	 * @var string
	 */
	public const CONTEXT_ROUTE = 'ai/v1/workspace/context';

	/**
	 * Maximum number of results.
	 *
	 * @since x.x.x
	 *
	 * @var int
	 */
	private const MAX_RESULTS = 10;

	/**
	 * Hooks route registration.
	 *
	 * @since x.x.x
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the route.
	 *
	 * @since x.x.x
	 */
	public function register_routes(): void {
		register_rest_route(
			self::API_NAMESPACE,
			'/workspace/context',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'search' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'search' => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 200,
						),
					),
				),
			)
		);
	}

	/**
	 * Checks whether the current user may use the workspace.
	 *
	 * @since x.x.x
	 *
	 * @return true|\WP_Error True when permitted, WP_Error otherwise.
	 */
	public function check_permission() {
		return AI_Workspace::check_rest_permission();
	}

	/**
	 * Searches posts the person can add as context.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error The matching posts.
	 */
	public function search( WP_REST_Request $request ) {
		$tool   = new Search_Content();
		$groups = array();
		$lists  = array();
		$ids    = array();

		// Asking for drafts of a type the person can't edit would leave that type out, so those are searched apart.
		foreach ( Exposed_Post_Types::all() as $name => $post_type ) {
			// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- Capability is resolved from the post type's capability object.
			$groups[ current_user_can( $post_type->cap->edit_posts ) ? 'any' : 'published' ][] = $name;
		}

		foreach ( $groups as $group => $post_types ) {
			$result = $tool->execute_search_content(
				array(
					'search'    => (string) $request->get_param( 'search' ),
					'per_page'  => self::MAX_RESULTS,
					'post_type' => $post_types,
					'status'    => 'any' === $group ? array( 'publish', 'future', 'draft', 'pending', 'private' ) : array( 'publish' ),
				)
			);

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$lists[] = array_column( $result['results'], 'id' );
		}

		// Taken in turn, so neither group crowds the other out.
		for ( $i = 0; $i < self::MAX_RESULTS; $i++ ) {
			foreach ( $lists as $list ) {
				if ( ! isset( $list[ $i ] ) ) {
					continue;
				}

				$ids[] = $list[ $i ];
			}
		}

		return new WP_REST_Response( Content_Access::resolve( $ids, self::MAX_RESULTS )['posts'] );
	}
}
