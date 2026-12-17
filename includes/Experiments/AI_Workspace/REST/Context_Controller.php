<?php
/**
 * REST controller for the AI Workspace context picker search.
 *
 * @package WordPress\AI\Experiments\AI_Workspace
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\AI_Workspace\REST;

use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WordPress\AI\Abilities\Content\Search_Content;
use WordPress\AI\Abilities\Utilities\Content_Access;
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
		$search = (string) $request->get_param( 'search' );
		$tool   = new Search_Content();
		$found  = array();

		// The second, published-only pass keeps pages visible to roles that can't query drafts of them.
		foreach ( array( array( 'publish', 'future', 'draft', 'pending', 'private' ), array( 'publish' ) ) as $statuses ) {
			$result = $tool->execute_search_content(
				array(
					'search'   => $search,
					'per_page' => self::MAX_RESULTS,
					'status'   => $statuses,
				)
			);

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			foreach ( $result['results'] as $row ) {
				if ( isset( $found[ (int) $row['id'] ] ) ) {
					continue;
				}

				$found[ (int) $row['id'] ] = $row;
			}
		}

		$rows = array();

		foreach ( $found as $row ) {
			$post = get_post( (int) $row['id'] );

			if ( ! $post instanceof WP_Post || ! Content_Access::can_read( $post ) ) {
				continue;
			}

			$rows[] = array(
				'id'     => (int) $post->ID,
				'title'  => Content_Access::flatten_title( (string) $row['title'] ),
				'type'   => $post->post_type,
				'status' => $post->post_status,
			);
		}

		return new WP_REST_Response( array_slice( $rows, 0, self::MAX_RESULTS ) );
	}
}
