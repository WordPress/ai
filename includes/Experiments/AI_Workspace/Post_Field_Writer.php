<?php
/**
 * The `post-field` kind of AI Workspace proposal.
 *
 * @package WordPress\AI\Experiments\AI_Workspace
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\AI_Workspace;

use WP_Error;
use WP_Post;
use WP_Post_Type;
use WordPress\AI\Abilities\AI_Workspace\Propose_Post_Changes;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Proposes and writes a new title, excerpt or content for an existing post.
 *
 * Deliberately has no `ai/*` write ability: MCP would expose it with no approval step.
 *
 * @internal This class should not be used outside the plugin and there is no guarantee of backwards compatibility.
 *
 * @since 1.6.0
 */
final class Post_Field_Writer implements Proposal_Kind {

	use Proposal_Writes;

	/**
	 * The kind name.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const KIND = 'post-field';

	/**
	 * Operation name recorded on every log row this class writes.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const LOG_OPERATION = 'ai/update-post-fields';

	/**
	 * The longest title that may be proposed, in characters.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	public const TITLE_MAX_LENGTH = 500;

	/**
	 * The fields an item may change, mapped to their post column.
	 *
	 * @since 1.6.0
	 *
	 * @var array<string, string>
	 */
	public const FIELDS = array( // phpcs:ignore SlevomatCodingStandard.Classes.DisallowMultiConstantDefinition -- This is a single array constant.
		'title'   => 'post_title',
		'excerpt' => 'post_excerpt',
		'content' => 'post_content',
	);

	/**
	 * The post type feature each field needs.
	 *
	 * @since 1.6.0
	 *
	 * @var array<string, string>
	 */
	private const SUPPORTS = array( // phpcs:ignore SlevomatCodingStandard.Classes.DisallowMultiConstantDefinition -- This is a single array constant.
		'title'   => 'title',
		'excerpt' => 'excerpt',
		'content' => 'editor',
	);

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function name(): string {
		return self::KIND;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function max_items(): int {
		return Proposal_Store::MAX_ITEMS;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function ability(): string {
		return Propose_Post_Changes::ABILITY;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Each item is also checked against `edit_post` for its own post.
	 *
	 * @since 1.6.0
	 */
	public function capability(): string {
		return 'edit_posts';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function instruction(): string {
		return __( 'To change the title, excerpt or content of an existing post, call the post changes tool with one item per field, each with the post ID, the field and its complete new value; the person sees the current value next to yours and approves it, and proposing it also ends your turn. A change to a published post goes live as soon as it is approved. Before changing a post\'s content, read the post with the read content bodies tool and "raw": true, then propose the complete block markup from its "content_raw", changed only where the person asked; never rebuild content from the plain-text body, which has lost its blocks.', 'ai' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function is_update(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function accepts_edits(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function log_operation(): string {
		return self::LOG_OPERATION;
	}

	/**
	 * Normalizes and validates one proposed field change.
	 *
	 * @since 1.6.0
	 *
	 * @param array<mixed> $item The raw item.
	 * @return array<string, string>|\WP_Error The normalized item, or an error.
	 */
	public function normalize_item( array $item ) {
		$post_id = isset( $item['post_id'] ) && is_numeric( $item['post_id'] ) ? absint( $item['post_id'] ) : 0;
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post instanceof WP_Post ) {
			return new WP_Error(
				'workspace_post_change_not_found',
				__( 'That post was not found.', 'ai' ),
				array( 'status' => 404 )
			);
		}

		$post_type_object = get_post_type_object( $post->post_type );

		if (
			! $post_type_object instanceof WP_Post_Type
			|| empty( $post_type_object->show_in_abilities )
			|| false !== wp_is_post_revision( $post )
			|| false !== wp_is_post_autosave( $post )
		) {
			return new WP_Error(
				'workspace_post_change_invalid_post',
				__( 'The assistant cannot change that item. Only posts of a type it may write to can be changed, not revisions or autosaves.', 'ai' ),
				array( 'status' => 400 )
			);
		}

		if ( 'trash' === $post->post_status ) {
			return new WP_Error(
				'workspace_post_change_trashed',
				__( 'That post is in the trash, so it cannot be changed. Restore it first.', 'ai' ),
				array( 'status' => 400 )
			);
		}

		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error(
				'workspace_post_change_denied',
				__( 'You do not have permission to edit that post.', 'ai' ),
				array( 'status' => 403 )
			);
		}

		$field = isset( $item['field'] ) && is_string( $item['field'] ) ? sanitize_key( $item['field'] ) : '';

		if ( ! isset( self::FIELDS[ $field ] ) ) {
			return new WP_Error(
				'workspace_post_change_invalid_field',
				__( 'Only a post\'s title, excerpt or content can be changed.', 'ai' ),
				array( 'status' => 400 )
			);
		}

		if ( ! post_type_supports( $post->post_type, self::SUPPORTS[ $field ] ) ) {
			return new WP_Error(
				'workspace_post_change_unsupported_field',
				sprintf(
					/* translators: 1: a post field, such as excerpt. 2: a post type label, such as Pages. */
					__( 'Items of type %2$s have no %1$s, so it cannot be changed.', 'ai' ),
					$field,
					(string) $post_type_object->labels->name
				),
				array( 'status' => 400 )
			);
		}

		$value = $this->normalize_value( $field, isset( $item['value'] ) && is_string( $item['value'] ) ? $item['value'] : '' );

		if ( is_wp_error( $value ) ) {
			return $value;
		}

		if ( 'content' === $field && $this->kses_would_remove_markup( $post->post_content ) ) {
			return new WP_Error(
				'workspace_post_change_unsafe_content',
				__( 'This post\'s content holds markup, such as an embed or an iframe, that the assistant cannot rewrite without removing it, so its content cannot be changed here. Its title and excerpt can still be changed.', 'ai' ),
				array( 'status' => 400 )
			);
		}

		// Refuse content built from a read older than the post; the snapshot below is taken now and can't tell.
		$read = 'content' === $field ? Turn_Context::read_hash( (int) $post->ID ) : '';

		if ( '' !== $read && ! hash_equals( $read, hash( 'sha256', (string) $post->post_content ) ) ) {
			return new WP_Error(
				'workspace_post_change_content_changed',
				__( 'This post\'s content changed after you read it. Read it again with the read content bodies tool and "raw": true, then propose the change from its new "content_raw".', 'ai' ),
				array( 'status' => 409 )
			);
		}

		// An edited item keeps the snapshot it was proposed with.
		$snapshot = isset( $item[ self::SNAPSHOT_FIELD ] ) && is_string( $item[ self::SNAPSHOT_FIELD ] )
			? $item[ self::SNAPSHOT_FIELD ]
			: hash( 'sha256', $this->current_value( $post, $field ) );

		return array(
			'post_id'            => (string) $post->ID,
			'field'              => $field,
			'value'              => $value,
			self::SNAPSHOT_FIELD => $snapshot,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * The current value is read live, so the card shows the post as it is now.
	 *
	 * @since 1.6.0
	 */
	public function present_item( array $item ): array {
		$post  = $this->item_post( $item );
		$field = $this->field( $item, 'field' );

		$status = $post instanceof WP_Post ? $post->post_status : '';

		return array(
			'post_id'   => $post instanceof WP_Post ? $post->ID : 0,
			'post_type' => $post instanceof WP_Post ? $post->post_type : '',
			'title'     => $post instanceof WP_Post ? $post->post_title : '',
			'status'    => $status,
			'live'      => 'publish' === $status,
			'field'     => $field,
			'current'   => $post instanceof WP_Post && isset( self::FIELDS[ $field ] ) ? $this->current_value( $post, $field ) : '',
			'value'     => $this->field( $item, 'value' ),
		);
	}

	/**
	 * Writes one field change.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $item            The proposal item.
	 * @param string               $proposal_id     The proposal ID.
	 * @param string               $conversation_id The conversation ID.
	 * @return array<string, mixed> The item outcome.
	 */
	protected function write_item( array $item, string $proposal_id, string $conversation_id ): array {
		$post  = $this->item_post( $item );
		$field = $this->field( $item, 'field' );
		$value = $this->field( $item, 'value' );

		$started = microtime( true );

		if ( ! $post instanceof WP_Post || 'trash' === $post->post_status || ! isset( self::FIELDS[ $field ] ) ) {
			$this->log( $item, $proposal_id, $conversation_id, 'error', 0, 'post_not_found', 'The post is gone or in the trash.' );

			return $this->outcome( $item, 'failed', 'post_not_found', __( 'That post no longer exists or is in the trash.', 'ai' ) );
		}

		// Re-checked: a capability can be revoked after the proposal was made.
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			$this->log( $item, $proposal_id, $conversation_id, Turn_Runner::LOG_STATUS_DENIED, 0, 'cannot_edit_post', 'The user may no longer edit this post.' );

			return $this->outcome( $item, 'denied', 'cannot_edit_post', __( 'You no longer have permission to edit this post.', 'ai' ) );
		}

		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}

		if ( false !== wp_check_post_lock( $post->ID ) ) {
			$this->log( $item, $proposal_id, $conversation_id, 'skipped', 0, 'post_locked', 'Another user is editing the post.' );

			return $this->outcome( $item, 'locked', 'post_locked', __( 'Someone else is editing this post, so it was left as it is.', 'ai' ) );
		}

		$current = $this->current_value( $post, $field );

		if ( $current === $value ) {
			$this->log( $item, $proposal_id, $conversation_id, 'skipped', 0, 'unchanged', '' );

			return $this->outcome( $item, 'unchanged', '', '' );
		}

		// Per-field hash, not the modified date, so writing one field doesn't make the next look stale.
		if ( ! hash_equals( $this->field( $item, self::SNAPSHOT_FIELD ), hash( 'sha256', $current ) ) ) {
			$this->log( $item, $proposal_id, $conversation_id, 'skipped', 0, 'stale', 'The field changed after the proposal was made.' );

			return $this->outcome( $item, 'stale', 'stale', __( 'This field changed after the change was proposed, so it was left as it is.', 'ai' ) );
		}

		$this->save_revision_before_write( $post );

		// wp_update_post() unslashes its input, so the value is slashed to keep backslashes.
		$kept = $this->keep_other_columns( $post, self::FIELDS[ $field ] );

		try {
			$result = wp_update_post(
				wp_slash(
					array(
						'ID'                   => $post->ID,
						self::FIELDS[ $field ] => $value,
					)
				),
				true
			);
		} finally {
			foreach ( $kept as $hook => $callback ) {
				remove_filter( $hook, $callback, PHP_INT_MAX );
			}
		}

		$duration = (int) round( ( microtime( true ) - $started ) * 1000 );

		if ( is_wp_error( $result ) ) {
			$code = (string) $result->get_error_code();

			$this->log( $item, $proposal_id, $conversation_id, 'error', $duration, $code, $result->get_error_message() );

			return $this->outcome( $item, 'failed', $code, $result->get_error_message() );
		}

		$this->log( $item, $proposal_id, $conversation_id, 'success', $duration, '', '' );

		return $this->outcome( $item, 'updated', '', '' );
	}

	/**
	 * Keeps every text column but the one being written exactly as stored.
	 *
	 * Otherwise kses on save would strip, e.g., an iframe from content when only the title changed.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_Post $post   The post being written.
	 * @param string   $column The column being written.
	 * @return array<string, \Closure> The added filters keyed by hook, for removal.
	 */
	private function keep_other_columns( WP_Post $post, string $column ): array {
		$stored = array();

		foreach ( array( 'post_title', 'post_excerpt', 'post_content', 'post_content_filtered' ) as $other ) {
			if ( $other === $column ) {
				continue;
			}

			$stored[ $other ] = wp_slash( (string) $post->$other );
		}

		$post_id = (int) $post->ID;

		$keep = static function ( $data, $postarr ) use ( $stored, $post_id ) {
			if ( ! is_array( $data ) || ! is_array( $postarr ) || ! isset( $postarr['ID'] ) || $post_id !== (int) $postarr['ID'] ) {
				return $data;
			}

			return array_merge( $data, $stored );
		};

		add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX, 2 );

		return array( 'wp_insert_post_data' => $keep );
	}

	/**
	 * Saves the post as it is now as a revision, so Revisions can restore what the write replaces.
	 *
	 * Core only saves a revision after an update, so a post not updated since it was inserted
	 * would otherwise keep no copy of the value being replaced. No copy is kept when kses would
	 * strip markup from its title, excerpt or content, since restoring it would damage the post.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_Post $post The post about to be written.
	 */
	private function save_revision_before_write( WP_Post $post ): void {
		// Without `unfiltered_html`, the revision insert runs the same kses filters as any save.
		if ( ! current_user_can( 'unfiltered_html' ) && (
			$this->kses_would_remove_markup( $post->post_title, 'title_save_pre' )
			|| $this->kses_would_remove_markup( $post->post_excerpt )
			|| $this->kses_would_remove_markup( $post->post_content )
		) ) {
			return;
		}

		wp_save_post_revision( $post->ID );
	}

	/**
	 * Whether kses would remove anything from a stored value.
	 *
	 * Compares parsed tokens, not bytes, since kses re-serializes markup it keeps (`<img/>` to `<img />`).
	 *
	 * @since 1.6.0
	 * @since x.x.x Added the `$context` parameter.
	 *
	 * @param string $content The stored value.
	 * @param string $context The kses context: `post`, as `wp_kses_post()`, or `title_save_pre`, as core's title filter.
	 * @return bool True when kses would remove something.
	 */
	private function kses_would_remove_markup( string $content, string $context = 'post' ): bool {
		$filtered = wp_kses( $content, $context );

		if ( $filtered === $content ) {
			return false;
		}

		$original = $this->markup_tokens( $content );
		$kept     = $this->markup_tokens( $filtered );

		return null === $original || null === $kept || $original !== $kept;
	}

	/**
	 * Reads markup as a list of tokens that ignores how it is serialized.
	 *
	 * @since 1.6.0
	 *
	 * @param string $html The markup.
	 * @return list<array<int, mixed>>|null The tokens, or null when the markup could not be read to its end.
	 */
	private function markup_tokens( string $html ): ?array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$tokens    = array();
		$text      = null;

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();

			if ( '#text' === $type ) {
				$text = ( $text ?? '' ) . $processor->get_modifiable_text();
				continue;
			}

			if ( null !== $text ) {
				$tokens[] = array( '#text', $text );
				$text     = null;
			}

			if ( '#tag' !== $type ) {
				$tokens[] = array( (string) $type, $processor->get_modifiable_text() );
				continue;
			}

			$attributes = array();

			foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
				$value = $processor->get_attribute( $name );

				// Kses rejoins the declarations it keeps without spacing around `;`.
				if ( 'style' === $name && is_string( $value ) ) {
					$value = implode(
						';',
						array_filter(
							array_map( 'trim', explode( ';', $value ) ),
							static function ( string $declaration ): bool {
								return '' !== $declaration;
							}
						)
					);
				}

				$attributes[ $name ] = $value;
			}

			ksort( $attributes );

			$tokens[] = array(
				( $processor->is_tag_closer() ? '/' : '' ) . (string) $processor->get_tag(),
				$attributes,
				$processor->get_modifiable_text(),
			);
		}

		if ( $processor->paused_at_incomplete_token() ) {
			return null;
		}

		if ( null !== $text ) {
			$tokens[] = array( '#text', $text );
		}

		return $tokens;
	}

	/**
	 * Sanitizes and validates a proposed value for a field.
	 *
	 * @since 1.6.0
	 *
	 * @param string $field The field.
	 * @param string $value The raw value.
	 * @return string|\WP_Error The value to store, or an error.
	 */
	private function normalize_value( string $field, string $value ) {
		if ( 'title' !== $field ) {
			$value = wp_kses_post( $value );

			if ( 'content' === $field && '' === trim( $value ) ) {
				return new WP_Error(
					'workspace_post_change_empty',
					__( 'A post\'s new content cannot be empty.', 'ai' ),
					array( 'status' => 400 )
				);
			}

			return $value;
		}

		$value = trim( $value );

		if ( '' === $value ) {
			return new WP_Error(
				'workspace_post_change_empty',
				__( 'A post\'s new title cannot be empty.', 'ai' ),
				array( 'status' => 400 )
			);
		}

		$markup_error = $this->title_markup_error( $value );

		if ( null !== $markup_error ) {
			return $markup_error;
		}

		if ( mb_strlen( $value ) > self::TITLE_MAX_LENGTH ) {
			return new WP_Error(
				'workspace_post_change_title_too_long',
				sprintf(
					/* translators: %d: the maximum title length in characters. */
					__( 'A title can be at most %d characters long.', 'ai' ),
					self::TITLE_MAX_LENGTH
				),
				array( 'status' => 400 )
			);
		}

		return $value;
	}

	/**
	 * Builds one item outcome; content is reported by length only, to keep the model's context small.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $item          The proposal item.
	 * @param string               $outcome       The outcome name.
	 * @param string               $error_code    The error code, when there is one.
	 * @param string               $error_message The error message, when there is one.
	 * @return array<string, mixed> The outcome record.
	 */
	private function outcome( array $item, string $outcome, string $error_code, string $error_message ): array {
		$post  = $this->item_post( $item );
		$field = $this->field( $item, 'field' );
		$value = $this->field( $item, 'value' );

		$record = array(
			'key'           => $this->field( $item, 'key' ),
			'title'         => $post instanceof WP_Post ? $post->post_title : '',
			'post_type'     => $post instanceof WP_Post ? $post->post_type : '',
			'status'        => $post instanceof WP_Post ? $post->post_status : '',
			'outcome'       => $outcome,
			'post_id'       => $post instanceof WP_Post ? $post->ID : 0,
			'edit_link'     => $post instanceof WP_Post ? (string) get_edit_post_link( $post->ID, 'raw' ) : '',
			'error_code'    => $error_code,
			'error_message' => $error_message,
			'field'         => $field,
		);

		if ( 'content' === $field ) {
			$record['length'] = mb_strlen( $value );
		} else {
			$record['value'] = $value;
		}

		return $record;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	protected function deselected_outcome( array $item ): array {
		return $this->outcome( $item, 'deselected', '', '' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	protected function log_details( array $item ): array {
		$post = $this->item_post( $item );

		return array(
			'post_id'   => $post instanceof WP_Post ? $post->ID : 0,
			'post_type' => $post instanceof WP_Post ? $post->post_type : '',
			'status'    => $post instanceof WP_Post ? $post->post_status : '',
			'field'     => $this->field( $item, 'field' ),
		);
	}

	/**
	 * Returns a post's current raw value for a field.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_Post $post  The post.
	 * @param string   $field The field, one of {@see self::FIELDS}.
	 * @return string The value.
	 */
	private function current_value( WP_Post $post, string $field ): string {
		$column = self::FIELDS[ $field ];

		return (string) $post->$column;
	}

	/**
	 * Returns the post an item names, read fresh.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $item The stored item.
	 * @return \WP_Post|null The post, or null.
	 */
	private function item_post( array $item ): ?WP_Post {
		$post_id = isset( $item['post_id'] ) && is_numeric( $item['post_id'] ) ? (int) $item['post_id'] : 0;

		if ( $post_id <= 0 ) {
			return null;
		}

		$post = get_post( $post_id );

		return $post instanceof WP_Post ? $post : null;
	}
}
