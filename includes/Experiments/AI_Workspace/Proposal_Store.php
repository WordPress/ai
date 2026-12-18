<?php
/**
 * Server-side storage for AI Workspace write proposals.
 *
 * @package WordPress\AI\Experiments\AI_Workspace
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\AI_Workspace;

use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Persists a proposal — a set of drafts, or a template — until a person approves or declines it.
 *
 * Proposals are owner-scoped transients; expiry is checked against the stored `expires`, not
 * the transient lifetime, and {@see self::claim()} ensures a proposal is approved at most once.
 *
 * @internal This class should not be used outside the plugin and there is no guarantee of backwards compatibility.
 *
 * @since 1.6.0
 */
final class Proposal_Store {

	/**
	 * Transient name prefix for stored proposals.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const TRANSIENT_PREFIX = 'wpai_workspace_proposal_';

	/**
	 * How long an unconfirmed proposal remains executable, in seconds.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	public const TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * Maximum number of items a single proposal may carry.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	public const MAX_ITEMS = 20;

	/**
	 * How long a stored proposal outlives its expiry, in seconds, so a late read reports it expired, not missing.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	public const GRACE = HOUR_IN_SECONDS;

	/**
	 * Option name prefix for a proposal's approval lock.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const LOCK_PREFIX = 'wpai_workspace_proposal_lock_';

	/**
	 * How long an approval may hold its lock, and stay `executing`, in seconds.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	public const LOCK_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * The kinds this store was built with, before the filter and the write gate.
	 *
	 * @since 1.6.0
	 *
	 * @var list<\WordPress\AI\Experiments\AI_Workspace\Proposal_Kind>
	 */
	private array $base_kinds;

	/**
	 * Names of kinds already reported as dropped, so each is reported once per request.
	 *
	 * @since x.x.x
	 *
	 * @var list<string>
	 */
	private static array $reported_kinds = array();

	/**
	 * Constructor.
	 *
	 * @since 1.6.0
	 *
	 * @param list<\WordPress\AI\Experiments\AI_Workspace\Proposal_Kind>|null $kinds Optional. The accepted kinds. Default drafts, templates, post-field changes and site identity changes.
	 */
	public function __construct( ?array $kinds = null ) {
		$this->base_kinds = null === $kinds ? array( new Draft_Writer(), new Template_Writer(), new Post_Field_Writer(), new Site_Identity_Writer() ) : $kinds;
	}

	/**
	 * Returns the kinds of proposal this store accepts, keyed by name.
	 *
	 * Not cached, so the write gate also applies at once to proposals already stored.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, \WordPress\AI\Experiments\AI_Workspace\Proposal_Kind> The kinds, in registration order.
	 */
	public function kinds(): array {
		/**
		 * Filters the kinds of proposal the AI Workspace accepts.
		 *
		 * A kind's propose ability must only store a proposal; it must not write. A kind whose
		 * registered ability is not annotated non-destructive and closed-world is dropped.
		 *
		 * @since 1.6.0
		 *
		 * @param list<\WordPress\AI\Experiments\AI_Workspace\Proposal_Kind> $kinds The kinds.
		 */
		$filtered = apply_filters( 'wpai_workspace_proposal_kinds', $this->base_kinds );

		if ( ! is_array( $filtered ) ) {
			return array();
		}

		/**
		 * Filters whether the agent may propose changes to existing content and settings.
		 *
		 * Kinds that only create, such as drafts, are not affected.
		 *
		 * @since 1.6.0
		 *
		 * @param bool $enabled Whether write proposals are allowed. Default true.
		 */
		$writes = (bool) apply_filters( 'wpai_workspace_write_proposals_enabled', true );

		$kinds = array();

		foreach ( $filtered as $kind ) {
			if ( ! $kind instanceof Proposal_Kind || ( ! $writes && $kind->is_update() ) ) {
				continue;
			}

			if ( ! $this->has_safe_annotations( $kind ) ) {
				continue;
			}

			$kinds[ $kind->name() ] = $kind;
		}

		return $kinds;
	}

	/**
	 * Checks that a kind's registered ability is non-destructive and closed-world.
	 *
	 * An ability that is not registered yet passes; the tool selector drops it later.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Experiments\AI_Workspace\Proposal_Kind $kind The kind.
	 * @return bool Whether the kind may be kept.
	 */
	private function has_safe_annotations( Proposal_Kind $kind ): bool {
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $kind->ability() ) ) {
			return true;
		}

		$ability = wp_get_ability( $kind->ability() );

		if ( ! $ability ) {
			return true;
		}

		$annotations = $ability->get_meta_item( 'annotations' );

		if ( is_array( $annotations ) && false === ( $annotations['destructive'] ?? null ) && false === ( $annotations['open_world'] ?? null ) ) {
			return true;
		}

		if ( ! in_array( $kind->name(), self::$reported_kinds, true ) ) {
			self::$reported_kinds[] = $kind->name();

			_doing_it_wrong(
				'wpai_workspace_proposal_kinds',
				sprintf(
					/* translators: 1: proposal kind name, 2: ability name. */
					esc_html__( 'The proposal kind "%1$s" was dropped: its ability "%2$s" must be annotated destructive false and open_world false.', 'ai' ),
					esc_html( $kind->name() ),
					esc_html( $kind->ability() )
				),
				'x.x.x'
			);
		}

		return false;
	}

	/**
	 * Returns the propose abilities of the accepted kinds.
	 *
	 * @since 1.6.0
	 *
	 * @return list<string> The ability names, in registration order.
	 */
	public function proposal_abilities(): array {
		$abilities = array();

		foreach ( $this->kinds() as $kind ) {
			$abilities[] = $kind->ability();
		}

		return array_values( array_unique( $abilities ) );
	}

	/**
	 * Returns the kind a stored proposal belongs to; drafts are stored without one.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $proposal The stored proposal.
	 * @return \WordPress\AI\Experiments\AI_Workspace\Proposal_Kind|null The kind, or null when it is not one this store accepts.
	 */
	public function kind_of( array $proposal ): ?Proposal_Kind {
		$name = isset( $proposal['kind'] ) && is_string( $proposal['kind'] ) ? $proposal['kind'] : Draft_Writer::KIND;

		return $this->kinds()[ $name ] ?? null;
	}

	/**
	 * Creates and stores a proposal.
	 *
	 * @since 1.6.0
	 *
	 * @param int                $user_id         The proposing user.
	 * @param string             $conversation_id The conversation the proposal belongs to.
	 * @param array<int, mixed>  $items           The proposed items.
	 * @param string             $kind            Optional. The kind of proposal. Default a set of drafts.
	 * @return array<string, mixed>|\WP_Error The stored proposal, or an error.
	 */
	public function create( int $user_id, string $conversation_id, array $items, string $kind = Draft_Writer::KIND ) {
		if ( $user_id <= 0 ) {
			return new WP_Error(
				'workspace_proposal_no_owner',
				__( 'A proposal must belong to a signed-in user.', 'ai' ),
				array( 'status' => 403 )
			);
		}

		$kinds = $this->kinds();

		if ( ! isset( $kinds[ $kind ] ) ) {
			return new WP_Error(
				'workspace_proposal_invalid_kind',
				__( 'That kind of proposal is not supported.', 'ai' ),
				array( 'status' => 400 )
			);
		}

		$normalized = $this->normalize_items( $kinds[ $kind ], $items );

		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		$now = time();

		$proposal = array(
			'id'              => wp_generate_uuid4(),
			'user_id'         => $user_id,
			'conversation_id' => $conversation_id,
			'created'         => $now,
			'expires'         => $now + self::TTL,
			'status'          => 'pending',
			'items'           => $normalized,
			'results'         => array(),
		);

		if ( Draft_Writer::KIND !== $kind ) {
			$proposal['kind'] = $kind;
		}

		$scope = Turn_Context::get_scope();

		if ( '' !== $scope ) {
			$proposal['scope'] = $scope;
		}

		if ( ! $this->save( $proposal ) ) {
			return new WP_Error(
				'workspace_proposal_not_stored',
				__( 'The proposal could not be stored.', 'ai' ),
				array( 'status' => 500 )
			);
		}

		Agent_Audit::proposal( 'proposal_created', 'success', $proposal );

		return $proposal;
	}

	/**
	 * Loads a proposal that has not expired; an expired one is deleted and reported as missing.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 * @param int    $user_id     The requesting user ID.
	 * @return array<string, mixed>|null The proposal, or null when it cannot be read.
	 */
	public function get( string $proposal_id, int $user_id ): ?array {
		$stored = $this->find( $proposal_id, $user_id );

		if ( null === $stored ) {
			return null;
		}

		if ( $this->is_expired( $stored ) ) {
			$this->expire( $stored );

			return null;
		}

		return $stored;
	}

	/**
	 * Loads a proposal, expired or not, for its owner.
	 *
	 * One still `executing` after {@see self::LOCK_TTL} was interrupted, and is saved as `failed`.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 * @param int    $user_id     The requesting user ID.
	 * @param bool   $fresh       Optional. Whether to read past this request's object cache. Default false.
	 * @return array<string, mixed>|null The proposal, or null when there is none for this user.
	 */
	public function find( string $proposal_id, int $user_id, bool $fresh = false ): ?array {
		if ( '' === $proposal_id || $user_id <= 0 ) {
			return null;
		}

		$stored = $this->read( $this->transient_name( $proposal_id, $user_id ), $fresh );

		if ( ! is_array( $stored ) ) {
			return null;
		}

		// Re-checked so a hand-written transient cannot hand over a proposal.
		if ( ! isset( $stored['user_id'] ) || (int) $stored['user_id'] !== $user_id ) {
			return null;
		}

		$since = isset( $stored['executing_since'] ) ? (int) $stored['executing_since'] : 0;

		if ( isset( $stored['status'] ) && 'executing' === $stored['status'] && $since + self::LOCK_TTL <= time() ) {
			$stored['status'] = 'failed';
			$this->save( $stored );

			// Saved as `failed`, so this is recorded once, by the first read past the window.
			Agent_Audit::proposal( 'proposal_failed', 'error', $stored, array(), 'workspace_proposal_interrupted' );
		}

		return $stored;
	}

	/**
	 * Deletes an expired proposal and records that it expired.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $proposal The stored proposal.
	 */
	public function expire( array $proposal ): void {
		$proposal_id = isset( $proposal['id'] ) && is_string( $proposal['id'] ) ? $proposal['id'] : '';
		$user_id     = isset( $proposal['user_id'] ) ? (int) $proposal['user_id'] : 0;

		$this->delete( $proposal_id, $user_id );

		Agent_Audit::proposal( 'proposal_expired', 'timeout', $proposal, array(), 'workspace_proposal_expired' );
	}

	/**
	 * Reports whether a stored proposal has passed its expiry.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $proposal The proposal.
	 * @return bool True when the proposal may no longer be executed.
	 */
	public function is_expired( array $proposal ): bool {
		$expires = isset( $proposal['expires'] ) ? (int) $proposal['expires'] : 0;

		return $expires <= 0 || $expires <= time();
	}

	/**
	 * Saves a proposal, refreshing its expiry window.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $proposal The proposal.
	 * @return bool True when it was written.
	 */
	public function save( array $proposal ): bool {
		$proposal_id = isset( $proposal['id'] ) && is_string( $proposal['id'] ) ? $proposal['id'] : '';
		$user_id     = isset( $proposal['user_id'] ) ? (int) $proposal['user_id'] : 0;

		if ( '' === $proposal_id || $user_id <= 0 ) {
			return false;
		}

		// The stored `expires`, not this lifetime, is enforced, so re-saving cannot extend the window.
		return set_transient( $this->transient_name( $proposal_id, $user_id ), $proposal, self::TTL + self::GRACE );
	}

	/**
	 * Claims a proposal for one approval.
	 *
	 * `INSERT IGNORE`, as `WP_Upgrader::create_lock()` does; `add_option()` upserts, so it can't lock.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 * @param int    $user_id     The owning user ID.
	 * @return bool True when this request holds the claim.
	 */
	public function claim( string $proposal_id, int $user_id ): bool {
		if ( '' === $proposal_id || $user_id <= 0 ) {
			return false;
		}

		$name = $this->lock_name( $proposal_id, $user_id );

		if ( $this->insert_lock( $name ) ) {
			return true;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The lock row is written outside the options cache; read it the same way.
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		$at   = is_string( $held ) && str_starts_with( $held, 'running:' ) ? (int) substr( $held, strlen( 'running:' ) ) : 0;

		if ( time() - $at <= self::LOCK_TTL ) {
			return false;
		}

		// Another request deleted the stale lock first, and may hold a fresh one now.
		if ( ! is_string( $held ) || ! $this->delete_lock( $name, $held ) ) {
			return false;
		}

		return $this->insert_lock( $name );
	}

	/**
	 * Deletes a lock row only while it still holds the given value.
	 *
	 * @since 1.6.0
	 *
	 * @param string $name The lock's option name.
	 * @param string $held The value the row held when it was read.
	 * @return bool True when this request deleted the row.
	 */
	private function delete_lock( string $name, string $held ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A conditional delete; the options API cannot compare the value it deletes.
		$deleted = $wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => $held,
			)
		);

		wp_cache_delete( $name, 'options' );

		return 1 === $deleted;
	}

	/**
	 * Inserts a lock row, failing when one already exists.
	 *
	 * @since 1.6.0
	 *
	 * @param string $name The lock's option name.
	 * @return bool True when this request's row was inserted.
	 */
	private function insert_lock( string $name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An atomic insert is the lock; the options API cannot fail on an existing row.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )",
				$name,
				'running:' . time()
			)
		);

		return 1 === $inserted;
	}

	/**
	 * Releases a proposal's approval claim.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 * @param int    $user_id     The owning user ID.
	 */
	public function release( string $proposal_id, int $user_id ): void {
		if ( '' === $proposal_id || $user_id <= 0 ) {
			return;
		}

		delete_option( $this->lock_name( $proposal_id, $user_id ) );
	}

	/**
	 * Applies the person's edits to a proposal's items; the caller saves the result.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $proposal The stored proposal.
	 * @param array<mixed>         $edits    Edited fields keyed by item key.
	 * @return array<string, mixed>|\WP_Error The proposal with its edited items, or an error.
	 */
	public function apply_edits( array $proposal, array $edits ) {
		if ( array() === $edits ) {
			return $proposal;
		}

		$kind = $this->kind_of( $proposal );

		if ( null === $kind ) {
			return new WP_Error(
				'workspace_proposal_invalid_kind',
				__( 'That kind of proposal is not supported.', 'ai' ),
				array( 'status' => 400 )
			);
		}

		if ( ! $kind->accepts_edits() ) {
			return new WP_Error(
				'workspace_proposal_edits_not_accepted',
				__( 'This kind of proposal cannot be edited. Ask the assistant to propose it again instead.', 'ai' ),
				array( 'status' => 400 )
			);
		}

		$items = isset( $proposal['items'] ) && is_array( $proposal['items'] ) ? array_values( $proposal['items'] ) : array();
		$index = array();

		foreach ( $items as $position => $item ) {
			if ( ! is_array( $item ) || ! isset( $item['key'] ) || ! is_string( $item['key'] ) ) {
				continue;
			}

			$index[ $item['key'] ] = $position;
		}

		foreach ( $edits as $key => $fields ) {
			$key = (string) $key;

			if ( ! isset( $index[ $key ] ) ) {
				return new WP_Error(
					'workspace_proposal_unknown_item',
					__( 'That proposal does not contain one of the edited items.', 'ai' ),
					array( 'status' => 400 )
				);
			}

			if ( ! is_array( $fields ) ) {
				return new WP_Error(
					'workspace_proposal_invalid_edit',
					__( 'Each edit must be a set of fields.', 'ai' ),
					array( 'status' => 400 )
				);
			}

			// An edit changes what is written, never what it is written to.
			if ( array() !== array_diff( array_keys( $fields ), array( 'value' ) ) ) {
				return new WP_Error(
					'workspace_proposal_invalid_edit',
					__( 'Only the proposed value can be edited.', 'ai' ),
					array( 'status' => 400 )
				);
			}

			$stored = $items[ $index[ $key ] ];

			$input = array_merge( $stored, $fields );
			unset( $input['key'] );

			$normalized = $kind->normalize_item( $input );

			if ( is_wp_error( $normalized ) ) {
				// Names the edited item, so the card can show the message beside its field.
				$data = $normalized->get_error_data();

				$normalized->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'item_key' => $key ) ) );

				return $normalized;
			}

			if ( array_key_exists( Proposal_Kind::SNAPSHOT_FIELD, $stored ) ) {
				$normalized[ Proposal_Kind::SNAPSHOT_FIELD ] = $stored[ Proposal_Kind::SNAPSHOT_FIELD ];
			}

			$items[ $index[ $key ] ] = array_merge( array( 'key' => $key ), $normalized );
		}

		$proposal['items'] = $items;

		return $proposal;
	}

	/**
	 * Deletes a proposal.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 * @param int    $user_id     The owning user ID.
	 */
	public function delete( string $proposal_id, int $user_id ): void {
		if ( '' === $proposal_id || $user_id <= 0 ) {
			return;
		}

		delete_transient( $this->transient_name( $proposal_id, $user_id ) );
	}

	/**
	 * Builds the transient name holding a proposal.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 * @param int    $user_id     The owning user ID.
	 * @return string The transient name.
	 */
	private function transient_name( string $proposal_id, int $user_id ): string {
		return self::TRANSIENT_PREFIX . md5( $user_id . '|' . $proposal_id );
	}

	/**
	 * Builds the option name of a proposal's approval lock.
	 *
	 * @since 1.6.0
	 *
	 * @param string $proposal_id The proposal ID.
	 * @param int    $user_id     The owning user ID.
	 * @return string The option name.
	 */
	private function lock_name( string $proposal_id, int $user_id ): string {
		return self::LOCK_PREFIX . md5( $user_id . '|' . $proposal_id );
	}

	/**
	 * Reads a stored proposal's transient.
	 *
	 * @since 1.6.0
	 *
	 * @param string $name  The transient name.
	 * @param bool   $fresh Whether to read past this request's object cache.
	 * @return mixed The stored value, or false.
	 */
	private function read( string $name, bool $fresh ) {
		if ( $fresh ) {
			if ( wp_using_ext_object_cache() ) {
				return wp_cache_get( $name, 'transient', true );
			}

			wp_cache_delete( '_transient_' . $name, 'options' );
			wp_cache_delete( '_transient_timeout_' . $name, 'options' );
		}

		return get_transient( $name );
	}

	/**
	 * Normalizes and validates the proposed items.
	 *
	 * @since 1.6.0
	 *
	 * @param \WordPress\AI\Experiments\AI_Workspace\Proposal_Kind $kind  The kind of proposal.
	 * @param array<int, mixed>                                    $items The raw items.
	 * @return list<array<string, mixed>>|\WP_Error The normalized items, or an error.
	 */
	private function normalize_items( Proposal_Kind $kind, array $items ) {
		$items = array_values( $items );

		if ( array() === $items ) {
			return new WP_Error(
				'workspace_proposal_empty',
				__( 'A proposal must contain at least one item.', 'ai' ),
				array( 'status' => 400 )
			);
		}

		if ( count( $items ) > $kind->max_items() ) {
			return new WP_Error(
				'workspace_proposal_too_large',
				sprintf(
					/* translators: %d: the maximum number of items a proposal may contain. */
					__( 'A proposal may contain at most %d items so a person can review every one of them before approving.', 'ai' ),
					$kind->max_items()
				),
				array( 'status' => 400 )
			);
		}

		$normalized = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				return new WP_Error(
					'workspace_proposal_invalid_item',
					__( 'Each proposed item must be an object.', 'ai' ),
					array( 'status' => 400 )
				);
			}

			// The server takes its own snapshot; never trust one the model supplied.
			unset( $item[ Proposal_Kind::SNAPSHOT_FIELD ] );

			$prepared = $kind->normalize_item( $item );

			if ( is_wp_error( $prepared ) ) {
				return $prepared;
			}

			$normalized[] = array_merge( array( 'key' => wp_generate_uuid4() ), $prepared );
		}

		return $normalized;
	}
}
