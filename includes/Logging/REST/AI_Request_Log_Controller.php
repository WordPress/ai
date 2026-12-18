<?php
/**
 * REST API controller for AI request logs.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging\REST;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\Role_Limit_Enforcer;
use WordPress\AI\Logging\Source_Limit_Enforcer;
use WordPress\AI\Logging\Source_Token_Limits;
use WordPress\AI\Logging\Token_Limit_Enforcer;

defined( 'ABSPATH' ) || exit;

/**
 * Provides `/ai/v1/logs` routes for the AI Request Logs admin UI.
 *
 * @since 1.0.0
 */
class AI_Request_Log_Controller extends WP_REST_Controller {

	/**
	 * REST API namespace for the log routes.
	 *
	 * @since 1.4.0
	 *
	 * @var string
	 */
	private const API_NAMESPACE = 'ai/v1';

	/**
	 * Log manager instance.
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * Per-source monthly token limit enforcer.
	 */
	private ?Source_Limit_Enforcer $source_limit_enforcer;

	/**
	 * Per-role monthly token limit enforcer.
	 */
	private ?Role_Limit_Enforcer $role_limit_enforcer;

	/**
	 * Constructor.
	 *
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager     $manager               Log manager.
	 * @param \WordPress\AI\Logging\Source_Limit_Enforcer|null $source_limit_enforcer Optional per-source limit enforcer.
	 * @param \WordPress\AI\Logging\Role_Limit_Enforcer|null   $role_limit_enforcer   Optional per-role limit enforcer.
	 */
	public function __construct( AI_Request_Log_Manager $manager, ?Source_Limit_Enforcer $source_limit_enforcer = null, ?Role_Limit_Enforcer $role_limit_enforcer = null ) {
		$this->namespace             = self::API_NAMESPACE;
		$this->rest_base             = 'logs';
		$this->manager               = $manager;
		$this->source_limit_enforcer = $source_limit_enforcer;
		$this->role_limit_enforcer   = $role_limit_enforcer;
	}

	/**
	 * Registers REST routes.
	 */
	public function register_routes(): void {
		// GET /ai/v1/logs - List logs with filtering.
		// DELETE /ai/v1/logs - Delete all logs, or only those older than `before_days`.
		register_rest_route(
			self::API_NAMESPACE,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_logs' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'purge_logs' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'before_days' => array(
							'description' => __( 'Delete only logs older than this many days. 0 deletes all logs.', 'ai' ),
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
						),
					),
				),
			)
		);

		// GET /ai/v1/logs/summary - Get aggregate statistics.
		register_rest_route(
			self::API_NAMESPACE,
			'/' . $this->rest_base . '/summary',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_summary' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'period' => array(
							'type'    => 'string',
							'enum'    => array( 'minute', 'hour', 'day', 'week', 'month', 'all' ),
							'default' => 'day',
						),
					),
				),
			)
		);

		// GET /ai/v1/logs/filters - Get filter options.
		register_rest_route(
			self::API_NAMESPACE,
			'/' . $this->rest_base . '/filters',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_filters' ),
					'permission_callback' => array( $this, 'permissions_check' ),
				),
			)
		);

		// GET /ai/v1/logs/source-limits - Usage against each source's monthly token limit.
		// POST /ai/v1/logs/source-limits - Set or clear one source's limit.
		if ( null !== $this->source_limit_enforcer ) {
			register_rest_route(
				self::API_NAMESPACE,
				'/' . $this->rest_base . '/source-limits',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $this, 'get_source_limits' ),
						'permission_callback' => array( $this, 'permissions_check' ),
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'update_source_limit' ),
						'permission_callback' => array( $this, 'permissions_check' ),
						'args'                => array(
							'source' => array(
								'description'       => __( 'Source key, such as plugin:my-plugin.', 'ai' ),
								'type'              => 'string',
								'required'          => true,
								'validate_callback' => static function ( $value ): bool {
									return is_string( $value ) && Source_Token_Limits::is_valid_source_key( $value );
								},
							),
							'limit'  => array(
								'description' => __( 'Monthly token limit. 0 removes the limit.', 'ai' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'required'    => true,
							),
						),
					),
				)
			);
		}

		// GET /ai/v1/logs/role-limits - Each role's monthly token limit per user, and the top users this month.
		// POST /ai/v1/logs/role-limits - Set or clear one role's limit.
		if ( null !== $this->role_limit_enforcer ) {
			$roles = $this->role_limit_enforcer->get_limits_store();

			register_rest_route(
				self::API_NAMESPACE,
				'/' . $this->rest_base . '/role-limits',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $this, 'get_role_limits' ),
						'permission_callback' => array( $this, 'permissions_check' ),
					),
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'update_role_limit' ),
						'permission_callback' => array( $this, 'permissions_check' ),
						'args'                => array(
							'role'  => array(
								'description'       => __( 'Role slug, such as author.', 'ai' ),
								'type'              => 'string',
								'required'          => true,
								'validate_callback' => static function ( $value ) use ( $roles ): bool {
									return is_string( $value ) && $roles->is_valid_key( $value );
								},
							),
							'limit' => array(
								'description' => __( 'Monthly token limit for each user in the role. 0 removes the limit.', 'ai' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'required'    => true,
							),
						),
					),
				)
			);
		}

		// GET /ai/v1/logs/{id} - Get single log entry.
		register_rest_route(
			self::API_NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>[a-f0-9\-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_log' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'id' => array(
							'type'              => 'string',
							'required'          => true,
							'validate_callback' => static function ( $value ): bool {
								return wp_is_uuid( $value );
							},
						),
					),
				),
			)
		);
	}

	/**
	 * Permission check - restricted to administrators.
	 */
	public function permissions_check(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Gets usage against each source's monthly token limit.
	 *
	 * @since x.x.x
	 *
	 * @return \WP_REST_Response
	 */
	public function get_source_limits(): WP_REST_Response {
		return new WP_REST_Response( $this->get_source_limit_statuses( true ) );
	}

	/**
	 * Sets or clears one source's monthly token limit.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_source_limit( WP_REST_Request $request ) {
		if ( null === $this->source_limit_enforcer ) {
			return new WP_Error( 'rest_no_route', __( 'Source limits are not available.', 'ai' ), array( 'status' => 404 ) );
		}

		$saved = $this->save_limit( $this->source_limit_enforcer, (string) $request->get_param( 'source' ), (int) $request->get_param( 'limit' ) );

		return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $this->get_source_limit_statuses( false ) );
	}

	/**
	 * Gets each role's monthly token limit per user, and the top users this month.
	 *
	 * @since x.x.x
	 *
	 * @return \WP_REST_Response
	 */
	public function get_role_limits(): WP_REST_Response {
		return new WP_REST_Response( null !== $this->role_limit_enforcer ? $this->role_limit_enforcer->get_overview( true ) : array() );
	}

	/**
	 * Sets or clears one role's monthly token limit.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_role_limit( WP_REST_Request $request ) {
		if ( null === $this->role_limit_enforcer ) {
			return new WP_Error( 'rest_no_route', __( 'Role limits are not available.', 'ai' ), array( 'status' => 404 ) );
		}

		$saved = $this->save_limit( $this->role_limit_enforcer, (string) $request->get_param( 'role' ), (int) $request->get_param( 'limit' ) );

		return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $this->role_limit_enforcer->get_overview( false ) );
	}

	/**
	 * Saves one limit through an enforcer's store.
	 *
	 * @param \WordPress\AI\Logging\Token_Limit_Enforcer $enforcer Enforcer that owns the limit.
	 * @param string                                     $key      Limit key.
	 * @param int                                        $limit    Monthly token limit, or 0 to remove it.
	 * @return true|\WP_Error True when saved.
	 */
	private function save_limit( Token_Limit_Enforcer $enforcer, string $key, int $limit ) {
		if ( ! $enforcer->get_limits_store()->set_limit( $key, $limit ) ) {
			return new WP_Error( 'rest_invalid_param', __( 'Invalid limit key.', 'ai' ), array( 'status' => 400 ) );
		}

		return true;
	}

	/**
	 * Gets the source limit statuses.
	 *
	 * @param bool $force_refresh Whether to recount usage from the logs.
	 * @return list<array<string, mixed>>
	 */
	private function get_source_limit_statuses( bool $force_refresh ): array {
		return null !== $this->source_limit_enforcer ? $this->source_limit_enforcer->get_statuses( $force_refresh ) : array();
	}

	/**
	 * Retrieves logs with filtering and pagination.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_logs( WP_REST_Request $request ): WP_REST_Response {
		$args = array(
			'type'             => $request->get_param( 'type' ) ?? '',
			'status'           => $request->get_param( 'status' ) ?? '',
			'source'           => $request->get_param( 'source' ) ?? '',
			'provider'         => $request->get_param( 'provider' ) ?? '',
			'operation'        => $request->get_param( 'operation' ) ?? '',
			'tokens_filter'    => $request->get_param( 'tokens_filter' ) ?? '',
			'user_id'          => $request->get_param( 'user_id' ) ?? 0,
			'date_from'        => $request->get_param( 'date_from' ) ?? '',
			'date_to'          => $request->get_param( 'date_to' ) ?? '',
			'search'           => $request->get_param( 'search' ) ?? '',
			'page'             => $request->get_param( 'page' ) ?? 1,
			'per_page'         => $request->get_param( 'per_page' ) ?? 25,
			'orderby'          => $request->get_param( 'orderby' ) ?? 'timestamp',
			'order'            => $request->get_param( 'order' ) ?? 'DESC',
			'cursor_id'        => $request->get_param( 'cursor_id' ),
			'cursor_timestamp' => $request->get_param( 'cursor_timestamp' ),
		);

		$result = $this->manager->get_logs( $args );

		$response = rest_ensure_response( $result['items'] );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) $result['pages'] );

		// Include cursor info for cursor-based pagination.
		if ( isset( $result['next_cursor'] ) ) {
			$response->header( 'X-WP-NextCursorId', (string) $result['next_cursor']['id'] );
			$response->header( 'X-WP-NextCursorTimestamp', $result['next_cursor']['timestamp'] );
		}

		return $response;
	}

	/**
	 * Retrieves a single log entry.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_log( WP_REST_Request $request ) {
		$log_id = $request->get_param( 'id' );
		$log    = $this->manager->get_log( $log_id );

		if ( ! $log ) {
			return new WP_Error(
				'wpai_log_not_found',
				__( 'Log entry not found.', 'ai' ),
				array( 'status' => 404 )
			);
		}

		return rest_ensure_response( $log );
	}

	/**
	 * Retrieves aggregate statistics.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_summary( WP_REST_Request $request ): WP_REST_Response {
		$period  = $request->get_param( 'period' ) ?? 'day';
		$summary = $this->manager->get_summary( $period );

		return rest_ensure_response( $summary );
	}

	/**
	 * Retrieves filter options.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_filters( WP_REST_Request $request ): WP_REST_Response {
		$filters = $this->manager->get_filter_options();

		return rest_ensure_response( $filters );
	}

	/**
	 * Deletes logs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function purge_logs( WP_REST_Request $request ): WP_REST_Response {
		$deleted = $this->manager->delete_logs_older_than( (int) $request->get_param( 'before_days' ) );

		return rest_ensure_response(
			array(
				'success' => true,
				'deleted' => $deleted,
				'message' => sprintf(
					/* translators: %s: Number of deleted logs. */
					_n( 'Successfully deleted %s log entry.', 'Successfully deleted %s log entries.', $deleted, 'ai' ),
					number_format_i18n( $deleted )
				),
			)
		);
	}

	/**
	 * Gets collection parameters for logs list endpoint.
	 *
	 * @return array<string, array<string, mixed>> Parameter definitions.
	 */
	public function get_collection_params(): array {
		return array(
			'type'             => array(
				'description' => __( 'Filter by log type.', 'ai' ),
				'type'        => 'string',
				'enum'        => array_merge( array( '' ), AI_Request_Log_Manager::get_types() ),
				'default'     => '',
			),
			'status'           => array(
				'description' => __( 'Filter by status.', 'ai' ),
				'type'        => 'string',
				'enum'        => array( '', 'success', 'error', 'timeout', 'denied', 'failed' ),
				'default'     => '',
			),
			'source'           => array(
				'description' => __( 'Filter by stored request source key. Use unattributed for requests without a source.', 'ai' ),
				'type'        => 'string',
				'default'     => '',
			),
			'provider'         => array(
				'description' => __( 'Filter by AI provider.', 'ai' ),
				'type'        => 'string',
				'default'     => '',
			),
			'operation'        => array(
				'description' => __( 'Filter by operation. Accepts a single value or a comma-separated list.', 'ai' ),
				'type'        => 'string',
				'default'     => '',
			),
			'user_id'          => array(
				'description' => __( 'Filter by user ID.', 'ai' ),
				'type'        => 'integer',
				'default'     => 0,
			),
			'date_from'        => array(
				'description' => __( 'Filter logs from this date (YYYY-MM-DD HH:MM:SS).', 'ai' ),
				'type'        => 'string',
				'format'      => 'date-time',
			),
			'date_to'          => array(
				'description' => __( 'Filter logs until this date (YYYY-MM-DD HH:MM:SS).', 'ai' ),
				'type'        => 'string',
				'format'      => 'date-time',
			),
			'search'           => array(
				'description' => __( 'Search in operations, request previews, response previews, and error messages.', 'ai' ),
				'type'        => 'string',
				'default'     => '',
			),
			'tokens_filter'    => array(
				'description' => __( 'Filter by tokens: "gt:N", "lt:N", or "none".', 'ai' ),
				'type'        => 'string',
				'default'     => '',
			),
			'page'             => array(
				'description' => __( 'Current page of the collection.', 'ai' ),
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			),
			'per_page'         => array(
				'description' => __( 'Maximum number of items per page.', 'ai' ),
				'type'        => 'integer',
				'default'     => 25,
				'minimum'     => 1,
				'maximum'     => 100,
			),
			'orderby'          => array(
				'description' => __( 'Sort collection by attribute.', 'ai' ),
				'type'        => 'string',
				'enum'        => array( 'timestamp', 'type', 'operation', 'duration_ms', 'tokens_total', 'status' ),
				'default'     => 'timestamp',
			),
			'order'            => array(
				'description' => __( 'Order sort attribute ascending or descending.', 'ai' ),
				'type'        => 'string',
				'enum'        => array( 'ASC', 'DESC' ),
				'default'     => 'DESC',
			),
			'cursor_id'        => array(
				'description' => __( 'Cursor ID for cursor-based pagination (use with cursor_timestamp).', 'ai' ),
				'type'        => 'integer',
				'minimum'     => 1,
			),
			'cursor_timestamp' => array(
				'description' => __( 'Cursor timestamp for cursor-based pagination (use with cursor_id).', 'ai' ),
				'type'        => 'string',
				'format'      => 'date-time',
			),
		);
	}
}
