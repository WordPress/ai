<?php
/**
 * Tells commenters that their comment is checked by an AI service.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\Comment_Moderation;

use WordPress\AI\Asset_Loader;

use function WordPress\AI\has_ai_credentials;

defined( 'ABSPATH' ) || exit;

/**
 * Adds an AI notice, linked to the privacy policy, to comment forms.
 *
 * @since x.x.x
 */
final class Form_Notice {

	/**
	 * Owning experiment.
	 *
	 * @since x.x.x
	 *
	 * @var \WordPress\AI\Experiments\Comment_Moderation\Comment_Moderation
	 */
	private Comment_Moderation $experiment;

	/**
	 * Draft checker, when draft checks are enabled.
	 *
	 * @since x.x.x
	 *
	 * @var \WordPress\AI\Experiments\Comment_Moderation\Draft_Check|null
	 */
	private ?Draft_Check $draft_check;

	/**
	 * Whether the current form already has the notice above the comment field.
	 *
	 * @since x.x.x
	 *
	 * @var bool
	 */
	private bool $rendered = false;

	/**
	 * Creates the notice for the Comment Moderation experiment.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Experiments\Comment_Moderation\Comment_Moderation $experiment  Owning experiment.
	 * @param \WordPress\AI\Experiments\Comment_Moderation\Draft_Check|null    $draft_check Draft checker, or null when draft checks are off.
	 */
	public function __construct( Comment_Moderation $experiment, ?Draft_Check $draft_check = null ) {
		$this->experiment  = $experiment;
		$this->draft_check = $draft_check;
	}

	/**
	 * Adds the notice above the comment field, before visitors type.
	 *
	 * @since x.x.x
	 *
	 * @param string $field Comment field markup.
	 * @return string Comment field markup with the notice above it.
	 */
	public function prepend_to_field( $field ): string {
		$notice         = $this->prepare_notice( (int) get_the_ID() );
		$this->rendered = '' !== $notice;

		return $notice . $field;
	}

	/**
	 * Prints the notice at the bottom of forms that don't have it above the comment field.
	 *
	 * @since x.x.x
	 *
	 * @param int|string $post_id Post the comment form is for. Empty when a theme fires the action without one.
	 */
	public function render_fallback( $post_id = 0 ): void {
		if ( $this->rendered ) {
			$this->rendered = false;
			return;
		}

		$post_id = absint( $post_id );

		if ( ! $post_id ) {
			$post_id = (int) get_the_ID();
		}

		echo $this->prepare_notice( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in prepare_notice().
	}

	/**
	 * Returns the escaped notice and enqueues its styles when there is one.
	 *
	 * @since x.x.x
	 *
	 * @param int $post_id Post the comment form is for.
	 * @return string Escaped notice markup, or an empty string when no notice applies.
	 */
	private function prepare_notice( int $post_id ): string {
		$notice = wp_kses_post( $this->get_notice( $post_id ) );

		if ( '' !== $notice ) {
			Asset_Loader::enqueue_style( 'comment_draft_check', 'experiments/comment-draft-check' );
		}

		return $notice;
	}

	/**
	 * Returns the notice markup for a post's comment form.
	 *
	 * @since x.x.x
	 *
	 * @param int $post_id Post the comment form is for.
	 * @return string Notice markup, or an empty string when no notice applies.
	 */
	public function get_notice( int $post_id ): string {
		$checks_drafts = null !== $this->draft_check && $this->draft_check->can_check( $post_id );

		if ( ! $checks_drafts && ! $this->experiment->should_show_form_notice() ) {
			return '';
		}

		if ( ! has_ai_credentials() || ( ! is_user_logged_in() && ! $this->experiment->should_moderate_guests() ) ) {
			return '';
		}

		$text = $checks_drafts
			? __( 'Your comment text will be sent to this site’s AI provider for review before you post. Your name, if provided, will also be sent when you post.', 'ai' )
			: __( 'Your comment, and your name if provided, will be sent to this site’s AI provider for review when you post.', 'ai' );
		$link = get_the_privacy_policy_link();

		$notice = '<p class="wpai-comment-form-notice">' . esc_html( $text ) . ( $link ? ' ' . $link : '' ) . '</p>';

		/**
		 * Filters the AI notice shown in comment forms.
		 *
		 * @since x.x.x
		 *
		 * @param string $notice        Notice markup. Return an empty string to hide it.
		 * @param int    $post_id       Post the comment form is for.
		 * @param bool   $checks_drafts Whether the form checks drafts before they are posted.
		 */
		return (string) apply_filters( 'wpai_comment_moderation_form_notice', $notice, $post_id, $checks_drafts );
	}
}
