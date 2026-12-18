<?php
/**
 * Request-scoped context describing the workspace turn an ability runs inside.
 *
 * @package WordPress\AI\Experiments\AI_Workspace
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\AI_Workspace;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Names the conversation an ability invocation belongs to, for the length of one request.
 *
 * Set by {@see Turn_Runner}, never from model arguments, which are attacker-influenceable. Inactive when the
 * current user is not the turn's user.
 *
 * @internal This class should not be used outside the plugin and there is no guarantee of backwards compatibility.
 *
 * @since 1.6.0
 */
final class Turn_Context {

	/**
	 * The conversation the current turn belongs to.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private static $conversation_id = '';

	/**
	 * The user the current turn is running as.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	private static $user_id = 0;

	/**
	 * The scope of the current turn.
	 *
	 * @since x.x.x
	 *
	 * @var string
	 */
	private static $scope = '';

	/**
	 * The post IDs the person picked for the current turn.
	 *
	 * @since x.x.x
	 *
	 * @var list<int>
	 */
	private static $context_post_ids = array();

	/**
	 * The ability whose raw reads are remembered.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const READ_ABILITY = 'ai/read-content-bodies';

	/**
	 * SHA-256 hashes of the stored markup read this turn, keyed by post ID.
	 *
	 * @since 1.6.0
	 *
	 * @var array<int, string>
	 */
	private static $read_hashes = array();

	/**
	 * Enters a turn context.
	 *
	 * @since 1.6.0
	 *
	 * @param string            $conversation_id  The conversation ID.
	 * @param int               $user_id          The user the turn runs as.
	 * @param string            $scope            The turn scope.
	 * @param array<int|string> $context_post_ids The picked post IDs.
	 */
	public static function enter( string $conversation_id, int $user_id, string $scope = Tool_Selector::SCOPE_SITE, array $context_post_ids = array() ): void {
		self::$conversation_id  = $conversation_id;
		self::$user_id          = $user_id;
		self::$scope            = $scope;
		self::$context_post_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', array_filter( $context_post_ids, 'is_numeric' ) ),
					static function ( int $id ): bool {
						return $id > 0;
					}
				)
			)
		);
		self::$read_hashes      = array();

		add_action( 'wp_after_execute_ability', array( self::class, 'record_read' ), 10, 3 );
	}

	/**
	 * Leaves the current turn context.
	 *
	 * @since 1.6.0
	 */
	public static function leave(): void {
		self::$conversation_id  = '';
		self::$user_id          = 0;
		self::$scope            = '';
		self::$context_post_ids = array();
		self::$read_hashes      = array();

		remove_action( 'wp_after_execute_ability', array( self::class, 'record_read' ), 10 );
	}

	/**
	 * Remembers the stored markup of each post a raw read returned, so a later stale edit can be refused.
	 *
	 * @since 1.6.0
	 *
	 * @param string $ability_name The ability that ran.
	 * @param mixed  $input        Its input.
	 * @param mixed  $result       Its result.
	 */
	public static function record_read( $ability_name, $input, $result ): void {
		if ( self::READ_ABILITY !== $ability_name || ! self::is_active() || ! is_array( $result ) || ! isset( $result['posts'] ) || ! is_array( $result['posts'] ) ) {
			return;
		}

		foreach ( $result['posts'] as $post ) {
			if ( ! is_array( $post ) || ! isset( $post['id'], $post['content_raw'] ) || ! is_string( $post['content_raw'] ) ) {
				continue;
			}

			self::$read_hashes[ (int) $post['id'] ] = hash( 'sha256', $post['content_raw'] );
		}
	}

	/**
	 * Returns the hash of a post's stored markup as the model read it this turn.
	 *
	 * @since 1.6.0
	 *
	 * @param int $post_id The post ID.
	 * @return string The SHA-256 hash, or an empty string when the post was not read raw this turn.
	 */
	public static function read_hash( int $post_id ): string {
		return self::is_active() && isset( self::$read_hashes[ $post_id ] ) ? self::$read_hashes[ $post_id ] : '';
	}

	/**
	 * Reports whether a turn context is active for the current user.
	 *
	 * @since 1.6.0
	 *
	 * @return bool True when an ability is running inside this user's workspace turn.
	 */
	public static function is_active(): bool {
		return '' !== self::$conversation_id
			&& self::$user_id > 0
			&& get_current_user_id() === self::$user_id;
	}

	/**
	 * Returns the conversation ID of the active turn.
	 *
	 * @since 1.6.0
	 *
	 * @return string The conversation ID, or an empty string when no context is active.
	 */
	public static function get_conversation_id(): string {
		return self::is_active() ? self::$conversation_id : '';
	}

	/**
	 * Returns the scope of the active turn.
	 *
	 * @since x.x.x
	 *
	 * @return string The scope, or an empty string when no context is active.
	 */
	public static function get_scope(): string {
		return self::is_active() ? self::$scope : '';
	}

	/**
	 * Returns the post IDs picked for the active turn that are still saved on its chat.
	 *
	 * @since x.x.x
	 *
	 * @return list<int> The post IDs, or an empty list when no context is active.
	 */
	public static function get_context_post_ids(): array {
		if ( ! self::is_active() ) {
			return array();
		}

		$saved = ( new Conversation_Store() )->saved_context( self::$conversation_id, self::$user_id );

		// A chat not saved yet has no removals to honour.
		return null === $saved ? self::$context_post_ids : array_values( array_intersect( self::$context_post_ids, $saved ) );
	}

	/**
	 * Reports whether the active turn is limited to picked posts.
	 *
	 * @since x.x.x
	 *
	 * @return bool True when a turn is active and its scope is general.
	 */
	public static function is_restricted(): bool {
		return self::is_active() && Tool_Selector::SCOPE_GENERAL === self::$scope;
	}
}
