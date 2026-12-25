<?php
/**
 * Integration tests for the comment form AI notice.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\Comment_Moderation
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\Comment_Moderation;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Comment_Moderation\Comment_Moderation;

/**
 * Checks when the comment form tells visitors their comment goes to an AI provider.
 *
 * @since x.x.x
 */
class Form_NoticeTest extends WP_UnitTestCase {

	/**
	 * Notice shown when only saved comments are checked.
	 *
	 * @since x.x.x
	 */
	private const SAVED_NOTICE = 'Your comment, and your name if provided, will be sent to this site’s AI provider for review when you post.';

	/**
	 * Notice shown when drafts are checked in the form.
	 *
	 * @since x.x.x
	 */
	private const DRAFT_NOTICE = 'Your comment text will be sent to this site’s AI provider for review before you post. Your name, if provided, will also be sent when you post.';

	/**
	 * Public post created for the test.
	 *
	 * @var int
	 */
	private int $post_id;

	/**
	 * Prepares a public post with comments open and an anonymous visitor.
	 *
	 * @since x.x.x
	 */
	public function setUp(): void {
		parent::setUp();

		$this->post_id = self::factory()->post->create(
			array(
				'post_status'    => 'publish',
				'comment_status' => 'open',
			)
		);

		wp_set_current_user( 0 );
		update_option( 'comment_registration', false );
		delete_option( Comment_Moderation::get_field_option_name( 'check_drafts' ) );
		delete_option( Comment_Moderation::get_field_option_name( 'show_form_notice' ) );
		delete_option( Comment_Moderation::get_field_option_name( 'moderate_guests' ) );
		delete_option( 'wp_page_for_privacy_policy' );
		add_filter( 'wpai_has_ai_credentials', '__return_true' );
	}

	/**
	 * Checks that no notice is shown with default settings.
	 *
	 * @since x.x.x
	 */
	public function test_no_notice_by_default(): void {
		$this->assertStringNotContainsString( 'wpai-comment-form-notice', $this->render_form() );
	}

	/**
	 * Checks that the opt-in notice links to a published privacy policy.
	 *
	 * @since x.x.x
	 */
	public function test_opt_in_notice_links_to_privacy_policy(): void {
		$policy_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Privacy Policy',
			)
		);
		update_option( 'wp_page_for_privacy_policy', $policy_id );

		$output = $this->render_form( array( 'show_form_notice' => true ) );

		$this->assertStringContainsString( esc_html( self::SAVED_NOTICE ), $output );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $policy_id ) ) . '"', $output );
	}

	/**
	 * Checks that the notice has no link when the site has no published privacy policy.
	 *
	 * @since x.x.x
	 */
	public function test_opt_in_notice_without_privacy_policy_has_no_link(): void {
		$output = $this->render_form( array( 'show_form_notice' => true ) );

		$this->assertMatchesRegularExpression( '#<p class="wpai-comment-form-notice">[^<]+</p>#', $output );
	}

	/**
	 * Checks that the settings screen field saves the option that turns the notice on.
	 *
	 * @since x.x.x
	 */
	public function test_settings_field_turns_notice_on(): void {
		$experiment = new Comment_Moderation();
		$fields     = wp_list_pluck( $experiment->get_settings_fields_metadata(), 'type', 'id' );
		$option     = Comment_Moderation::get_field_option_name( 'show_form_notice' );

		$this->assertSame( 'boolean', $fields[ $option ] ?? null );

		$experiment->register_settings();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new \WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_body_params( array( $option => 'true' ) );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );

		wp_set_current_user( 0 );

		$this->assertStringContainsString( esc_html( self::SAVED_NOTICE ), $this->render_form() );
	}

	/**
	 * Checks that draft checks always show the draft notice.
	 *
	 * @since x.x.x
	 */
	public function test_draft_checks_show_draft_notice(): void {
		$output = $this->render_form( array( 'check_drafts' => true ) );

		$this->assertStringContainsString( esc_html( self::DRAFT_NOTICE ), $output );
		$this->assertStringNotContainsString( esc_html( self::SAVED_NOTICE ), $output );
	}

	/**
	 * Checks that the notice is printed once, between the form notes and the comment field, in both modes.
	 *
	 * @since x.x.x
	 */
	public function test_notice_is_printed_once_above_comment_field(): void {
		foreach ( array( 'show_form_notice', 'check_drafts' ) as $option ) {
			$output = $this->render_form( array( $option => true ) );

			$this->assertSame( 1, substr_count( $output, 'wpai-comment-form-notice' ), $option );
			$this->assertLessThan( strpos( $output, '<textarea' ), strpos( $output, 'wpai-comment-form-notice' ), $option );
			$this->assertGreaterThan( strpos( $output, 'comment-notes' ), strpos( $output, 'wpai-comment-form-notice' ), $option );
		}
	}

	/**
	 * Checks that a theme form that only fires `comment_form` still shows the notice.
	 *
	 * @since x.x.x
	 */
	public function test_notice_falls_back_to_comment_form_action(): void {
		$this->render_form( array( 'check_drafts' => true ) );

		ob_start();
		do_action( 'comment_form', $this->post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Simulates a theme that builds its own form.
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( esc_html( self::DRAFT_NOTICE ), $output );
	}

	/**
	 * Checks that the notice only shows to visitors whose comments are checked.
	 *
	 * @since x.x.x
	 */
	public function test_guests_see_no_notice_when_guest_moderation_is_off(): void {
		$options = array(
			'show_form_notice' => true,
			'check_drafts'     => true,
			'moderate_guests'  => false,
		);

		$this->assertStringNotContainsString( 'wpai-comment-form-notice', $this->render_form( $options ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertStringContainsString( esc_html( self::DRAFT_NOTICE ), $this->render_form( $options ) );
	}

	/**
	 * Checks that no notice is shown without AI credentials.
	 *
	 * @since x.x.x
	 */
	public function test_no_notice_without_credentials(): void {
		remove_filter( 'wpai_has_ai_credentials', '__return_true' );
		add_filter( 'wpai_has_ai_credentials', '__return_false' );

		$this->assertStringNotContainsString( 'wpai-comment-form-notice', $this->render_form( array( 'show_form_notice' => true ) ) );
	}

	/**
	 * Checks that the notice can be changed or hidden with a filter.
	 *
	 * @since x.x.x
	 */
	public function test_filter_can_replace_or_hide_notice(): void {
		$received = null;
		add_filter(
			'wpai_comment_moderation_form_notice',
			static function ( string $notice, int $post_id, bool $checks_drafts ) use ( &$received ): string {
				$received = array( $post_id, $checks_drafts );
				return '<p class="wpai-comment-form-notice">Custom notice.</p>';
			},
			10,
			3
		);

		$this->assertStringContainsString( 'Custom notice.', $this->render_form( array( 'check_drafts' => true ) ) );
		$this->assertSame( array( $this->post_id, true ), $received );

		add_filter( 'wpai_comment_moderation_form_notice', '__return_empty_string', 20 );

		$this->assertStringNotContainsString( 'wpai-comment-form-notice', $this->render_form( array( 'check_drafts' => true ) ) );
	}

	/**
	 * Registers the experiment with the given settings and renders the comment form.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, bool> $options Experiment field values keyed by field ID.
	 * @return string Rendered comment form.
	 */
	private function render_form( array $options = array() ): string {
		foreach ( $options as $field => $value ) {
			update_option( Comment_Moderation::get_field_option_name( $field ), $value );
		}

		remove_all_filters( 'comment_form_field_comment' );
		remove_all_actions( 'comment_form' );
		( new Comment_Moderation() )->register();
		$this->go_to( get_permalink( $this->post_id ) );

		ob_start();
		comment_form( array(), $this->post_id );

		return (string) ob_get_clean();
	}
}
