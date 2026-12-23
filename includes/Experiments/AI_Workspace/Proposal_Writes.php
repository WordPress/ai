<?php
/**
 * The write loop and log row every AI Workspace proposal kind shares.
 *
 * @package WordPress\AI\Experiments\AI_Workspace
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\AI_Workspace;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Writes the selected items of a proposal and logs each attempt in one shape.
 *
 * @internal This trait should not be used outside the plugin and there is no guarantee of backwards compatibility.
 *
 * @since 1.6.0
 */
trait Proposal_Writes {

	/**
	 * Writes the selected items of a proposal; unselected items are reported as `deselected`.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $proposal The stored proposal.
	 * @param array<int, string>   $selected The item keys the person approved.
	 * @param callable|null        $on_item  Optional. Receives each item's outcome once it is done.
	 * @return array{items: list<array<string, mixed>>, created: int, updated: int, unchanged: int, stale: int, locked: int, failed: int, denied: int, duplicate: int, deselected: int} The per-item outcomes and their counts.
	 */
	public function write( array $proposal, array $selected, ?callable $on_item = null ): array {
		$items           = isset( $proposal['items'] ) && is_array( $proposal['items'] ) ? $proposal['items'] : array();
		$proposal_id     = isset( $proposal['id'] ) && is_string( $proposal['id'] ) ? $proposal['id'] : '';
		$conversation_id = isset( $proposal['conversation_id'] ) && is_string( $proposal['conversation_id'] )
			? $proposal['conversation_id']
			: '';

		$outcomes = array();
		$counts   = array_fill_keys( Proposal_Kind::OUTCOMES, 0 );

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$outcome = in_array( $this->field( $item, 'key' ), $selected, true )
				? $this->write_item( $item, $proposal_id, $conversation_id )
				: $this->deselected_outcome( $item );

			if ( isset( $counts[ $outcome['outcome'] ] ) ) {
				++$counts[ $outcome['outcome'] ];
			}

			$outcomes[] = $outcome;

			if ( null === $on_item ) {
				continue;
			}

			$on_item( $outcome );
		}

		return array(
			'items'      => $outcomes,
			'created'    => $counts['created'],
			'updated'    => $counts['updated'],
			'unchanged'  => $counts['unchanged'],
			'stale'      => $counts['stale'],
			'locked'     => $counts['locked'],
			'failed'     => $counts['failed'],
			'denied'     => $counts['denied'],
			'duplicate'  => $counts['duplicate'],
			'deselected' => $counts['deselected'],
		);
	}

	/**
	 * Writes one item.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $item            The proposal item.
	 * @param string               $proposal_id     The proposal ID.
	 * @param string               $conversation_id The conversation ID.
	 * @return array<string, mixed> The item outcome.
	 */
	abstract protected function write_item( array $item, string $proposal_id, string $conversation_id ): array;

	/**
	 * Builds the outcome of an item the person did not select.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $item The proposal item.
	 * @return array<string, mixed> The `deselected` outcome.
	 */
	abstract protected function deselected_outcome( array $item ): array;

	/**
	 * Returns the kind-specific fields of an item's log row; never field values.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $item The proposal item.
	 * @return array<string, mixed> The fields.
	 */
	abstract protected function log_details( array $item ): array;

	/**
	 * Writes the log row for one write attempt, in the same shape as {@see Turn_Runner}'s tool-call rows.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $item            The proposal item.
	 * @param string               $proposal_id     The proposal ID.
	 * @param string               $conversation_id The conversation ID.
	 * @param string               $status          The outcome status.
	 * @param int                  $duration        Duration in milliseconds.
	 * @param string               $error_code      The error code, when there is one.
	 * @param string               $error_message   The error message, when there is one.
	 */
	protected function log(
		array $item,
		string $proposal_id,
		string $conversation_id,
		string $status,
		int $duration,
		string $error_code,
		string $error_message
	): void {
		$operation = $this->log_operation();
		$key       = $this->field( $item, 'key' );

		$context = array(
			'surface'         => Turn_Runner::LOG_SURFACE,
			'conversation_id' => $conversation_id,
			'round'           => 0,
			'tool'            => array(
				'ability'  => $operation,
				'function' => $operation,
				'call_id'  => $key,
			),
			'proposal'        => array_merge(
				array(
					'id'       => $proposal_id,
					'item_key' => $key,
				),
				$this->log_details( $item )
			),
		);

		if ( '' !== $error_code ) {
			$context['error_code'] = $error_code;
		}

		if ( Turn_Runner::LOG_STATUS_DENIED === $status ) {
			$context['denial_reason'] = $error_code;
		}

		$log_data = array(
			'operation'   => $operation,
			'status'      => $status,
			'user_id'     => get_current_user_id(),
			'context'     => $context,
			'duration_ms' => $duration,
		);

		if ( '' !== $error_message ) {
			$log_data['error_message'] = $error_message;
		}

		Agent_Audit::record( $log_data );
	}

	/**
	 * Reads a string field from a stored item.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $item  The stored item.
	 * @param string               $field The field.
	 * @return string The value, or an empty string.
	 */
	protected function field( array $item, string $field ): string {
		return isset( $item[ $field ] ) && is_string( $item[ $field ] ) ? $item[ $field ] : '';
	}

	/**
	 * Refuses a proposed title that carries HTML.
	 *
	 * Titles are plain text, and core only filters them for users without `unfiltered_html`,
	 * so markup in a model-proposed title would be stored as is for most approvers.
	 *
	 * @since 1.6.0
	 *
	 * @param string $title The proposed title.
	 * @return \WP_Error|null The error, or null when the title is plain text.
	 */
	protected function title_markup_error( string $title ): ?\WP_Error {
		if ( wp_strip_all_tags( $title ) === $title ) {
			return null;
		}

		return new \WP_Error(
			'workspace_proposal_title_markup',
			__( 'A title must be plain text, with no HTML tags.', 'ai' ),
			array( 'status' => 400 )
		);
	}
}
