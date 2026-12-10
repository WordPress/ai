<?php
/**
 * Integration tests for the Comment_Moderation experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Comment_Moderation
 */

namespace WordPress\AI\Tests\Integration\Experiments\Comment_Moderation;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Comment_Moderation\Comment_Moderation;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Features\Loader;
use WordPress\AI\Features\Registry;

/**
 * Comment_Moderation experiment test case.
 *
 * @since 0.9.0
 */
class Comment_ModerationTest extends WP_UnitTestCase {
	/**
	 * Admin user ID used for capability-sensitive tests.
	 *
	 * @var int
	 */
	private $admin_user_id;

	/**
	 * Creates a comment row directly without triggering wp_insert_comment hooks.
	 *
	 * @since 0.9.0
	 *
	 * @param int    $post_id      Optional. Post the comment belongs to. Default 0 for an orphaned comment.
	 * @param string $comment_type Optional. Comment type. Default 'comment'.
	 * @return int Comment ID.
	 */
	private function create_comment_without_hooks( int $post_id = 0, string $comment_type = 'comment' ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct insert avoids comment hooks for moderation tests.
		$wpdb->insert(
			$wpdb->comments,
			array(
				'comment_post_ID'      => $post_id,
				'comment_author'       => 'Test Author',
				'comment_author_email' => 'test@example.com',
				'comment_author_url'   => '',
				'comment_author_IP'    => '127.0.0.1',
				'comment_date'         => current_time( 'mysql' ),
				'comment_date_gmt'     => current_time( 'mysql', true ),
				'comment_content'      => 'Test comment content',
				'comment_karma'        => 0,
				'comment_approved'     => '1',
				'comment_agent'        => 'phpunit',
				'comment_type'         => $comment_type,
				'comment_parent'       => 0,
				'user_id'              => 0,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Set up test case.
	 *
	 * @since 0.9.0
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'wp_ai_client_provider_credentials', array( 'openai' => 'test-api-key' ) );
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		add_filter( 'wpai_has_ai_credentials', '__return_true' );

		update_option( 'wpai_feature_comment-moderation_enabled', true );
		$this->admin_user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_user_id );

		$registry = new Registry();
		$loader   = new Loader( $registry );
		$loader->init();

		$experiment = $registry->get_feature( 'comment-moderation' );
		$this->assertInstanceOf(
			Comment_Moderation::class,
			$experiment,
			'Comment moderation experiment should be registered in the registry.'
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.9.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		delete_option( 'wpai_feature_comment-moderation_enabled' );
		delete_option( 'wpai_feature_comment-moderation_field_moderate_guests' );
		delete_option( 'wp_ai_client_provider_credentials' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		remove_filter( 'wpai_has_ai_credentials', '__return_true' );
		unset( $_GET['wpai_analysis_queued'] );
		parent::tearDown();
	}

	/**
	 * Test that the experiment is registered correctly and register() adds the expected hooks.
	 *
	 * @since 0.9.0
	 */
	public function test_experiment_registration() {
		$experiment = new Comment_Moderation();

		$this->assertSame( 'comment-moderation', $experiment->get_id(), 'Experiment ID.' );
		$this->assertSame( 'Comment Moderation', $experiment->get_label(), 'Experiment label.' );
		$this->assertSame( Experiment_Category::ADMIN, $experiment->get_category(), 'Experiment category.' );
		$this->assertTrue( $experiment->is_enabled(), 'Experiment is enabled.' );

		$experiment->register();
		$experiment->register_ui();

		$this->assertIsInt( has_action( 'wp_abilities_api_init', array( $experiment, 'register_abilities' ) ), 'Abilities hook.' );
		$this->assertIsInt( has_action( 'wp_insert_comment', array( $experiment, 'moderate_comment' ) ), 'Comment insert hook.' );
		$this->assertIsInt( has_filter( 'manage_edit-comments_columns', array( $experiment, 'add_columns' ) ), 'Columns filter.' );
		$this->assertIsInt( has_action( 'manage_comments_custom_column', array( $experiment, 'render_column' ) ), 'Column render hook.' );
		$this->assertIsInt( has_filter( 'bulk_actions-edit-comments', array( $experiment, 'add_bulk_actions' ) ), 'Bulk actions filter.' );
		$this->assertIsInt( has_filter( 'handle_bulk_actions-edit-comments', array( $experiment, 'handle_bulk_action' ) ), 'Bulk action handler.' );
		$this->assertIsInt( has_action( 'admin_notices', array( $experiment, 'show_bulk_action_notice' ) ), 'Notice hook.' );
		$this->assertIsInt( has_filter( 'removable_query_args', array( $experiment, 'register_removable_query_args' ) ), 'Removable query args filter.' );
		$this->assertIsInt( has_action( 'load-edit-comments.php', array( $experiment, 'remove_bulk_notice_query_args' ) ), 'Request URI scrub hook.' );
		$this->assertIsInt( has_action( 'load-edit-comments.php', array( $experiment, 'handle_inline_action' ) ), 'Inline action hook.' );
		$this->assertIsInt( has_action( 'admin_enqueue_scripts', array( $experiment, 'enqueue_assets' ) ), 'Assets hook.' );
		$this->assertIsInt( has_action( 'admin_head-edit-comments.php', array( $experiment, 'add_inline_styles' ) ), 'Inline styles hook.' );
	}

	/**
	 * Test add_columns() inserts the sentiment, toxicity and value score columns after comment, and
	 * add_sortable_columns() marks the value score column as sortable.
	 *
	 * @since 0.9.0
	 * @since 1.4.0 Covers the value score column.
	 */
	public function test_add_columns_inserts_custom_columns_after_comment() {
		$experiment = new Comment_Moderation();
		$columns    = $experiment->add_columns(
			array(
				'cb'      => '<input type="checkbox" />',
				'author'  => 'Author',
				'comment' => 'Comment',
				'date'    => 'Date',
			)
		);

		$this->assertArrayHasKey( 'wpai_sentiment', $columns, 'Sentiment column.' );
		$this->assertArrayHasKey( 'wpai_toxicity', $columns, 'Toxicity column.' );
		$this->assertArrayHasKey( 'wpai_value_score', $columns, 'Value score column.' );

		$keys = array_keys( $columns );
		$this->assertSame( 'comment', $keys[2], 'Comment column stays in place.' );
		$this->assertSame( 'wpai_sentiment', $keys[3], 'Sentiment follows comment.' );
		$this->assertSame( 'wpai_toxicity', $keys[4], 'Toxicity follows sentiment.' );
		$this->assertSame( 'wpai_value_score', $keys[5], 'Value score follows toxicity.' );

		$sortable = $experiment->add_sortable_columns( array() );

		$this->assertArrayHasKey( 'wpai_value_score', $sortable, 'Value score is sortable.' );
		$this->assertSame( 'wpai_value_score', $sortable['wpai_value_score'], 'Value score sorts by its own key.' );
	}

	/**
	 * Test add_bulk_actions() and add_inline_action() offer the analysis to moderators, with a
	 * nonce-protected inline link, and add_bulk_actions() does not offer it to users who cannot moderate.
	 *
	 * @since 0.9.0
	 * @since 1.5.0 Covers users without moderate_comments.
	 */
	public function test_bulk_and_inline_actions_offer_analysis_to_moderators() {
		$experiment = new Comment_Moderation();
		$actions    = $experiment->add_bulk_actions( array( 'delete' => 'Move to Trash' ) );

		$this->assertArrayHasKey( 'wpai_analyze', $actions, 'The bulk action is offered.' );
		$this->assertSame( 'Analyze Sentiment, Toxicity, and Value', $actions['wpai_analyze'], 'The bulk action label.' );

		$comment_id = $this->create_comment_without_hooks();
		$actions    = $experiment->add_inline_action( array(), get_comment( $comment_id ) );

		$this->assertArrayHasKey( 'wpai_analyze', $actions, 'The inline action is offered.' );
		$this->assertStringContainsString( 'wpai_analyze_comment=' . $comment_id, $actions['wpai_analyze'], 'The inline link targets the comment.' );
		$this->assertStringContainsString( '_wpnonce=', $actions['wpai_analyze'], 'The inline link carries a nonce.' );
		$this->assertStringContainsString( 'Analyze Sentiment, Toxicity, and Value', $actions['wpai_analyze'], 'The inline link label.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$this->assertSame( array(), $experiment->add_bulk_actions( array() ), 'The bulk action is not offered to users who cannot moderate.' );
	}

	/**
	 * Test handle_bulk_action() ignores unrelated actions, marks selected comments as pending once each,
	 * and rejects users without the moderate_comments capability.
	 *
	 * @since 0.9.0
	 * @since 1.4.0 Covers duplicate comment IDs.
	 * @since 1.5.0 Covers users without moderate_comments.
	 */
	public function test_handle_bulk_action_marks_comments_pending_and_adds_query_arg() {
		$experiment = new Comment_Moderation();
		$redirect   = 'https://example.com/wp-admin/edit-comments.php';

		$this->assertSame( $redirect, $experiment->handle_bulk_action( $redirect, 'delete', array( 1, 2 ) ), 'Unrelated actions are ignored.' );

		$comment_id = $this->create_comment_without_hooks();

		$result = $experiment->handle_bulk_action( $redirect, 'wpai_analyze', array( $comment_id, $comment_id, $comment_id ) );

		$this->assertStringContainsString( 'wpai_analysis_queued=1', $result, 'Duplicate IDs are queued once.' );
		$this->assertStringNotContainsString( 'wpai_analysis_truncated', $result, 'Duplicates do not count toward truncation.' );
		$this->assertSame(
			Comment_Moderation::STATUS_PENDING,
			get_comment_meta( $comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
			'The comment is marked pending.'
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$other_id = $this->create_comment_without_hooks();
		$result   = $experiment->handle_bulk_action( $redirect, 'wpai_analyze', array( $other_id ) );

		$this->assertSame( $redirect, $result, 'The redirect URL should be returned untouched.' );
		$this->assertSame(
			'',
			get_comment_meta( $other_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
			'A user without moderate_comments must not be able to queue a comment for analysis.'
		);
	}

	/**
	 * Test handle_bulk_action() skips comments the current user cannot edit.
	 *
	 * @since 1.5.0
	 */
	public function test_handle_bulk_action_skips_comments_the_user_cannot_edit() {
		add_role(
			'wpai_test_moderator',
			'Comment Moderator',
			array(
				'read'                 => true,
				'edit_posts'           => true,
				'edit_published_posts' => true,
				'moderate_comments'    => true,
			)
		);

		try {
			$moderator_id = self::factory()->user->create( array( 'role' => 'wpai_test_moderator' ) );
			$other_id     = self::factory()->user->create( array( 'role' => 'author' ) );

			$own_comment_id   = $this->create_comment_without_hooks(
				self::factory()->post->create(
					array(
						'post_author' => $moderator_id,
						'post_status' => 'publish',
					)
				)
			);
			$other_comment_id = $this->create_comment_without_hooks(
				self::factory()->post->create(
					array(
						'post_author' => $other_id,
						'post_status' => 'publish',
					)
				)
			);

			wp_set_current_user( $moderator_id );

			$this->assertTrue(
				current_user_can( 'edit_comment', $own_comment_id ),
				'Test setup: the moderator should be able to edit a comment on their own post.'
			);
			$this->assertFalse(
				current_user_can( 'edit_comment', $other_comment_id ),
				"Test setup: the moderator should not be able to edit a comment on another author's post."
			);

			$experiment = new Comment_Moderation();
			$result     = $experiment->handle_bulk_action(
				'https://example.com/wp-admin/edit-comments.php',
				'wpai_analyze',
				array( $own_comment_id, $other_comment_id )
			);

			$this->assertStringContainsString( 'wpai_analysis_queued=1', $result );
			$this->assertSame(
				Comment_Moderation::STATUS_PENDING,
				get_comment_meta( $own_comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true )
			);
			$this->assertSame(
				'',
				get_comment_meta( $other_comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
				'A comment the user cannot edit must not be queued for analysis.'
			);
		} finally {
			remove_role( 'wpai_test_moderator' );
		}
	}

	/**
	 * Test that the bulk action bounds how many comments it queues, and that invalid comment IDs do not
	 * consume queue slots before the cap applies.
	 *
	 * Each queued comment costs one billed model call once it is analyzed, so the
	 * batch is bounded by the shared bulk action limit and the overflow is
	 * reported back through the notice.
	 *
	 * @since 1.4.0
	 */
	public function test_handle_bulk_action_ignores_invalid_ids_before_capping() {
		wp_set_current_user( $this->admin_user_id );

		$cap = static function (): int {
			return 2;
		};

		add_filter( 'wpai_bulk_action_max_items', $cap );

		try {
			$invalid_comment_id = 999999;
			$comment_ids        = array(
				$invalid_comment_id,
				$this->create_comment_without_hooks(),
				$this->create_comment_without_hooks(),
				$this->create_comment_without_hooks(),
			);

			$experiment = new Comment_Moderation();
			$result     = $experiment->handle_bulk_action(
				'https://example.com/wp-admin/edit-comments.php',
				'wpai_analyze',
				$comment_ids
			);

			$this->assertStringContainsString( 'wpai_analysis_queued=2', $result );
			$this->assertStringContainsString( 'wpai_analysis_truncated=1', $result );
			$this->assertSame(
				Comment_Moderation::STATUS_PENDING,
				get_comment_meta( $comment_ids[1], Comment_Moderation::META_ANALYSIS_STATUS, true )
			);
			$this->assertSame(
				Comment_Moderation::STATUS_PENDING,
				get_comment_meta( $comment_ids[2], Comment_Moderation::META_ANALYSIS_STATUS, true )
			);
			$this->assertSame(
				'',
				get_comment_meta( $comment_ids[3], Comment_Moderation::META_ANALYSIS_STATUS, true )
			);
		} finally {
			remove_filter( 'wpai_bulk_action_max_items', $cap );
		}
	}

	/**
	 * Test handle_bulk_action() redirects with the no_provider arg when credentials are missing.
	 *
	 * handle_inline_action() delegates to handle_bulk_action(), then calls wp_safe_redirect() and exit,
	 * so the underlying handle_bulk_action() path it uses is tested here.
	 *
	 * @since 1.0.0
	 */
	public function test_handle_bulk_action_from_inline_returns_no_provider_redirect() {
		remove_filter( 'wpai_has_ai_credentials', '__return_true' );

		$experiment = new Comment_Moderation();
		$comment_id = $this->create_comment_without_hooks();

		$redirect = 'https://example.com/wp-admin/edit-comments.php';
		$result   = $experiment->handle_bulk_action( $redirect, 'wpai_analyze', array( $comment_id ) );

		$this->assertStringContainsString( 'wpai_no_provider=1', $result );
		$this->assertStringNotContainsString( 'wpai_analysis_queued', $result );

		$comment_meta = get_comment_meta( $comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true );
		$this->assertEmpty( $comment_meta, 'No analysis metadata should be set when credentials are missing.' );
	}

	/**
	 * Test show_bulk_action_notice() for each query arg combination: a success notice for a valid queued
	 * count, nothing for an invalid count, a truncation warning even when none were queued, and a
	 * provider error with a connectors link when no provider is configured.
	 *
	 * @since 0.9.0
	 * @since 1.0.0 Covers the no-provider notice.
	 * @since 1.4.0 Covers the truncation warning.
	 */
	public function test_show_bulk_action_notice() {
		$original_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$experiment   = new Comment_Moderation();
		$render       = static function () use ( $experiment ): string {
			ob_start();
			$experiment->show_bulk_action_notice();
			return (string) ob_get_clean();
		};

		try {
			$_GET['wpai_analysis_queued'] = '2';
			$output                       = $render();

			$this->assertStringContainsString( 'notice-success', $output, 'A valid count renders a success notice.' );
			$this->assertStringContainsString( '2 comments queued for analysis.', $output, 'The notice states the count.' );

			$_GET['wpai_analysis_queued'] = '0';

			$this->assertSame( '', $render(), 'An invalid count renders nothing.' );

			$_GET['wpai_analysis_truncated'] = '3';
			$output                          = $render();

			$this->assertStringContainsString( 'notice-warning', $output, 'Truncation renders a warning even with nothing queued.' );
			$this->assertStringNotContainsString( '0 comments queued for analysis.', $output, 'No queued count is stated.' );
			$this->assertStringContainsString( 'batch limit was reached', $output, 'The warning explains the batch limit.' );

			$_GET                     = $original_get; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$_GET['wpai_no_provider'] = '1';
			$output                   = $render();

			$this->assertStringContainsString( 'notice-error', $output, 'No provider renders an error notice.' );
			$this->assertStringContainsString( 'options-connectors.php', $output, 'The notice links to the connectors screen.' );
			$this->assertStringContainsString( 'Settings', $output, 'The link is labelled Settings.' );
		} finally {
			$_GET = $original_get; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}

	/**
	 * Test that the bulk notice trigger params are registered as removable query args, and that the
	 * request URI scrub removes them.
	 *
	 * Core cleans removable args out of the address bar, so a reload of the
	 * results page does not re-show the notice. Sort header links are built from the request URI and
	 * only strip `paged`, so leaving the params in place re-shows the notice on every sort click.
	 * The notice reads the params from `$_GET`, which the scrub leaves intact.
	 *
	 * @since 1.3.0
	 */
	public function test_bulk_notice_params_are_removed_from_urls(): void {
		$experiment = new Comment_Moderation();
		$experiment->register();

		$removable = wp_removable_query_args();

		$this->assertContains( 'wpai_analysis_queued', $removable, 'The queued arg is removable.' );
		$this->assertContains( 'wpai_analysis_truncated', $removable, 'The truncated arg is removable.' );
		$this->assertContains( 'wpai_no_provider', $removable, 'The no-provider arg is removable.' );

		$original_request_uri = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		try {
			$_SERVER['REQUEST_URI'] = '/wp-admin/edit-comments.php?paged=2&wpai_analysis_queued=3&wpai_analysis_truncated=1&wpai_no_provider=1&orderby=date'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			$experiment->remove_bulk_notice_query_args();

			// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Asserting on the raw value.
			$this->assertStringNotContainsString( 'wpai_analysis_queued', $_SERVER['REQUEST_URI'], 'The queued arg is scrubbed.' );
			$this->assertStringNotContainsString( 'wpai_analysis_truncated', $_SERVER['REQUEST_URI'], 'The truncated arg is scrubbed.' );
			$this->assertStringNotContainsString( 'wpai_no_provider', $_SERVER['REQUEST_URI'], 'The no-provider arg is scrubbed.' );
			$this->assertStringContainsString( 'paged=2', $_SERVER['REQUEST_URI'], 'Unrelated query args must survive the scrub.' );
			$this->assertStringContainsString( 'orderby=date', $_SERVER['REQUEST_URI'], 'Unrelated query args must survive the scrub.' );
			// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		} finally {
			$_SERVER['REQUEST_URI'] = $original_request_uri;
		}
	}

	/**
	 * Test moderate_comment() analyzes comments when the current user cannot moderate comments.
	 *
	 * @since 0.9.0
	 */
	public function test_moderate_comment_analyzes_comment_for_user_without_moderate_comments_capability() {
		$user_id    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$comment_id = $this->create_comment_without_hooks();
		$experiment = new Comment_Moderation();

		wp_set_current_user( $user_id );
		add_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );

		$experiment->moderate_comment( $comment_id );

		remove_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );

		$this->assertSame(
			Comment_Moderation::STATUS_COMPLETE,
			get_comment_meta( $comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true )
		);
		$this->assertSame( 'negative', get_comment_meta( $comment_id, Comment_Moderation::META_SENTIMENT, true ) );
		$this->assertSame( '0.8', get_comment_meta( $comment_id, Comment_Moderation::META_TOXICITY_SCORE, true ) );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved );
	}

	/**
	 * Test moderate_comment() skips automatic analysis when credentials are missing.
	 *
	 * @since 1.0.0
	 */
	public function test_moderate_comment_skips_analysis_when_credentials_are_missing() {
		remove_filter( 'wpai_has_ai_credentials', '__return_true' );

		$comment_id = $this->create_comment_without_hooks();
		$experiment = new Comment_Moderation();

		$experiment->moderate_comment( $comment_id );

		$this->assertSame(
			'',
			get_comment_meta( $comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
			'Automatic analysis should not mark comments as failed when no provider credentials are configured.'
		);
		$this->assertSame( '', get_comment_meta( $comment_id, Comment_Moderation::META_SENTIMENT, true ) );
		$this->assertSame( '', get_comment_meta( $comment_id, Comment_Moderation::META_TOXICITY_SCORE, true ) );
	}

	/**
	 * Test moderate_comment() skips comments flagged as spam in pre_comment_approved.
	 *
	 * @since 1.1.0
	 */
	public function test_moderate_comment_skips_spam_comments() {
		// Simulate a spam filter.
		$filter = static function ( $approved, $commentdata ) {
			if ( 'spam-comment-test' === $commentdata['comment_content'] ) {
				return 'spam';
			}
			return $approved;
		};
		add_filter( 'pre_comment_approved', $filter, 10, 2 );

		$post_id = self::factory()->post->create();

		$comment_data = array(
			'comment_post_ID'      => $post_id,
			'comment_author'       => 'Test Spammer',
			'comment_author_email' => 'spammer@example.com',
			'comment_author_url'   => '',
			'comment_content'      => 'spam-comment-test',
			'comment_approved'     => '1',
		);

		$comment_id = wp_new_comment( $comment_data );
		remove_filter( 'pre_comment_approved', $filter, 10 );

		$this->assertNotFalse( $comment_id, 'Comment should be inserted.' );
		$comment = get_comment( $comment_id );
		$this->assertSame( 'spam', $comment->comment_approved, 'Comment approved status should be spam.' );

		$this->assertSame(
			'',
			get_comment_meta( $comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
			'Spam comment should not be analyzed by AI.'
		);
	}

	/**
	 * Test moderate_comment() skips guest comments automatically on creation while moderate_guests is
	 * disabled, still analyzes logged-in users' comments, and analyzes guest comments once it is enabled.
	 *
	 * @since 1.1.0
	 */
	public function test_moderate_comment_follows_the_moderate_guests_setting() {
		update_option( 'wpai_feature_comment-moderation_field_moderate_guests', false );

		$post_id = self::factory()->post->create();

		// Guest comment (user_id => 0) should be skipped.
		$guest_comment_data = array(
			'comment_post_ID'      => $post_id,
			'comment_author'       => 'Anonymous Author',
			'comment_author_email' => 'anonymous@example.com',
			'comment_author_url'   => '',
			'comment_content'      => 'Guest comment content',
			'comment_approved'     => '1',
			'user_id'              => 0,
		);

		add_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );
		$guest_comment_id = wp_new_comment( $guest_comment_data );
		remove_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );

		$this->assertSame(
			'',
			get_comment_meta( $guest_comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
			'Anonymous comment should not be analyzed when moderate_guests is disabled.'
		);

		// Logged-in user comment should be analyzed.
		$user_id           = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user_comment_data = array(
			'comment_post_ID'      => $post_id,
			'comment_author'       => 'Logged In User',
			'comment_author_email' => 'user@example.com',
			'comment_author_url'   => '',
			'comment_content'      => 'Logged in comment content',
			'comment_approved'     => '1',
			'user_id'              => $user_id,
		);

		add_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );
		$user_comment_id = wp_new_comment( $user_comment_data );
		remove_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );

		$this->assertSame(
			Comment_Moderation::STATUS_COMPLETE,
			get_comment_meta( $user_comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
			'Logged-in user comment should be analyzed.'
		);

		// Guest comment should be analyzed once the toggle is enabled.
		update_option( 'wpai_feature_comment-moderation_field_moderate_guests', true );

		$guest_comment_data['comment_content'] = 'Another guest comment content';

		add_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );
		$second_guest_comment_id = wp_new_comment( $guest_comment_data );
		remove_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );

		$this->assertSame(
			Comment_Moderation::STATUS_COMPLETE,
			get_comment_meta( $second_guest_comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
			'Anonymous comment should be analyzed when moderate_guests toggle is enabled.'
		);
	}

	/**
	 * Test moderate_comment() skips pingbacks, trackbacks, and block editor notes.
	 *
	 * @since 1.5.0
	 *
	 * @dataProvider data_non_moderated_comment_types
	 *
	 * @param string $comment_type The comment type that must not be analyzed.
	 */
	public function test_moderate_comment_skips_non_comment_types( string $comment_type ) {
		$comment_id = $this->create_comment_without_hooks( 0, $comment_type );
		$experiment = new Comment_Moderation();

		add_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );
		$experiment->moderate_comment( $comment_id );
		remove_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );

		$this->assertSame(
			'',
			get_comment_meta( $comment_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
			"A {$comment_type} must not be sent for automatic analysis."
		);
		$this->assertSame( '1', get_comment( $comment_id )->comment_approved, "A {$comment_type} must not be unapproved." );
	}

	/**
	 * Data provider of comment types that are not automatically moderated.
	 *
	 * @since 1.5.0
	 *
	 * @return array<string, array{string}> Comment types to skip.
	 */
	public function data_non_moderated_comment_types(): array {
		return array(
			'pingback'  => array( 'pingback' ),
			'trackback' => array( 'trackback' ),
			'note'      => array( 'note' ),
		);
	}

	/**
	 * Test moderate_comment() treats an empty comment type as a regular comment, and that the moderated
	 * comment types can be extended by filter.
	 *
	 * @since 1.5.0
	 */
	public function test_moderate_comment_analyzes_empty_and_filtered_comment_types() {
		$empty_type_id = $this->create_comment_without_hooks( 0, '' );
		$review_id     = $this->create_comment_without_hooks( 0, 'review' );
		$experiment    = new Comment_Moderation();
		$add_review    = static function ( array $comment_types ): array {
			$comment_types[] = 'review';
			return $comment_types;
		};

		add_filter( 'wpai_comment_moderation_comment_types', $add_review );
		add_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );
		$experiment->moderate_comment( $empty_type_id );
		$experiment->moderate_comment( $review_id );
		remove_filter( 'wpai_comment_analysis_result', array( $this, 'filter_comment_analysis_result' ) );
		remove_filter( 'wpai_comment_moderation_comment_types', $add_review );

		$this->assertSame(
			Comment_Moderation::STATUS_COMPLETE,
			get_comment_meta( $empty_type_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
			'An empty comment type is analyzed as a regular comment.'
		);
		$this->assertSame(
			Comment_Moderation::STATUS_COMPLETE,
			get_comment_meta( $review_id, Comment_Moderation::META_ANALYSIS_STATUS, true ),
			'A comment type added by filter is analyzed.'
		);
	}

	/**
	 * Filters the analysis result for tests.
	 *
	 * @since 0.9.0
	 *
	 * @return array{toxicity_score: float, sentiment: string} Analysis result.
	 */
	public function filter_comment_analysis_result(): array {
		return array(
			'toxicity_score' => 0.8,
			'sentiment'      => 'negative',
		);
	}

	/**
	 * Test enqueue_assets() returns early for non-comments screens.
	 *
	 * @since 0.9.0
	 */
	public function test_enqueue_assets_returns_early_for_non_comment_screens() {
		$experiment = new Comment_Moderation();
		$experiment->enqueue_assets( 'options-general.php' );

		$this->assertFalse( wp_script_is( 'ai_comment_moderation', 'enqueued' ) );
	}

	/**
	 * Test render_column() outputs pending badge markup for pending status, and failed badges in both
	 * columns for failed status.
	 *
	 * @since 0.9.0
	 * @since 1.0.0 Covers failed status.
	 */
	public function test_render_column_outputs_status_badges() {
		wp_set_current_user( $this->admin_user_id );
		$experiment = new Comment_Moderation();

		$pending_id = $this->create_comment_without_hooks();
		update_comment_meta( $pending_id, Comment_Moderation::META_ANALYSIS_STATUS, Comment_Moderation::STATUS_PENDING );

		ob_start();
		$experiment->render_column( 'wpai_sentiment', $pending_id );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'data-ai-status="pending"', $output, 'The pending badge carries its status.' );
		$this->assertStringContainsString( 'data-comment-id="' . $pending_id . '"', $output, 'The pending badge carries the comment ID.' );

		$failed_id = $this->create_comment_without_hooks();
		update_comment_meta( $failed_id, Comment_Moderation::META_ANALYSIS_STATUS, Comment_Moderation::STATUS_FAILED );

		ob_start();
		$experiment->render_column( 'wpai_sentiment', $failed_id );
		$sentiment_output = ob_get_clean();

		ob_start();
		$experiment->render_column( 'wpai_toxicity', $failed_id );
		$toxicity_output = ob_get_clean();

		$this->assertStringContainsString( 'ai-badge--failed', $sentiment_output, 'The sentiment column shows the failed badge.' );
		$this->assertStringContainsString( 'Failed', $sentiment_output, 'The sentiment column says Failed.' );
		$this->assertStringContainsString( 'ai-badge--failed', $toxicity_output, 'The toxicity column shows the failed badge.' );
		$this->assertStringContainsString( 'Failed', $toxicity_output, 'The toxicity column says Failed.' );
	}

	/**
	 * Test filtering by sentiment, toxicity and value score via handle_sorting_and_filtering().
	 *
	 * @since 1.0.0
	 * @since 1.4.0 Covers the value score.
	 */
	public function test_comment_filtering_integration() {
		set_current_screen( 'edit-comments' );
		$experiment = new Comment_Moderation();
		add_action( 'pre_get_comments', array( $experiment, 'handle_sorting_and_filtering' ) );

		try {
			$comment_pos = $this->create_comment_without_hooks();
			update_comment_meta( $comment_pos, Comment_Moderation::META_SENTIMENT, 'positive' );
			update_comment_meta( $comment_pos, Comment_Moderation::META_TOXICITY_SCORE, 0.2 );

			$comment_neg = $this->create_comment_without_hooks();
			update_comment_meta( $comment_neg, Comment_Moderation::META_SENTIMENT, 'negative' );
			update_comment_meta( $comment_neg, Comment_Moderation::META_TOXICITY_SCORE, 0.8 );

			$comment_neu = $this->create_comment_without_hooks();
			update_comment_meta( $comment_neu, Comment_Moderation::META_SENTIMENT, 'neutral' );
			update_comment_meta( $comment_neu, Comment_Moderation::META_TOXICITY_SCORE, 0.5 );

			$comment_low = $this->create_comment_without_hooks();
			update_comment_meta( $comment_low, Comment_Moderation::META_VALUE_SCORE, 0.1 );

			$comment_medium = $this->create_comment_without_hooks();
			update_comment_meta( $comment_medium, Comment_Moderation::META_VALUE_SCORE, 0.5 );

			$comment_high = $this->create_comment_without_hooks();
			update_comment_meta( $comment_high, Comment_Moderation::META_VALUE_SCORE, 0.9 );

			// Filter for positive sentiment.
			$_GET['wpai_sentiment'] = 'positive';
			$comments               = get_comments( array( 'fields' => 'ids' ) );
			$this->assertContains( $comment_pos, $comments, 'Positive sentiment filter keeps the positive comment.' );
			$this->assertNotContains( $comment_neg, $comments, 'Positive sentiment filter drops the negative comment.' );
			$this->assertNotContains( $comment_neu, $comments, 'Positive sentiment filter drops the neutral comment.' );

			// Filter for medium toxicity.
			unset( $_GET['wpai_sentiment'] );
			$_GET['wpai_toxicity'] = 'medium';
			$comments              = get_comments( array( 'fields' => 'ids' ) );
			$this->assertContains( $comment_neu, $comments, 'Medium toxicity filter keeps the medium comment.' );
			$this->assertNotContains( $comment_pos, $comments, 'Medium toxicity filter drops the low comment.' );
			$this->assertNotContains( $comment_neg, $comments, 'Medium toxicity filter drops the high comment.' );
			unset( $_GET['wpai_toxicity'] );

			$_GET['wpai_value_score'] = 'low';
			$comments                 = get_comments( array( 'fields' => 'ids' ) );
			$this->assertContains( $comment_low, $comments, 'Low value filter keeps the low comment.' );
			$this->assertNotContains( $comment_medium, $comments, 'Low value filter drops the medium comment.' );
			$this->assertNotContains( $comment_high, $comments, 'Low value filter drops the high comment.' );

			$_GET['wpai_value_score'] = 'medium';
			$comments                 = get_comments( array( 'fields' => 'ids' ) );
			$this->assertContains( $comment_medium, $comments, 'Medium value filter keeps the medium comment.' );
			$this->assertNotContains( $comment_low, $comments, 'Medium value filter drops the low comment.' );
			$this->assertNotContains( $comment_high, $comments, 'Medium value filter drops the high comment.' );

			$_GET['wpai_value_score'] = 'high';
			$comments                 = get_comments( array( 'fields' => 'ids' ) );
			$this->assertContains( $comment_high, $comments, 'High value filter keeps the high comment.' );
			$this->assertNotContains( $comment_low, $comments, 'High value filter drops the low comment.' );
			$this->assertNotContains( $comment_medium, $comments, 'High value filter drops the medium comment.' );

			// An unknown level must not filter anything out.
			$_GET['wpai_value_score'] = 'bogus';
			$comments                 = get_comments( array( 'fields' => 'ids' ) );
			$this->assertContains( $comment_low, $comments, 'An unknown level keeps the low comment.' );
			$this->assertContains( $comment_medium, $comments, 'An unknown level keeps the medium comment.' );
			$this->assertContains( $comment_high, $comments, 'An unknown level keeps the high comment.' );
		} finally {
			unset( $_GET['wpai_sentiment'], $_GET['wpai_toxicity'], $_GET['wpai_value_score'] );
			remove_action( 'pre_get_comments', array( $experiment, 'handle_sorting_and_filtering' ) );
			set_current_screen( 'front' );
		}
	}

	/**
	 * Test that sorting keeps comments without moderation metadata visible.
	 *
	 * @since 1.0.0
	 */
	public function test_comment_sorting_includes_comments_without_analysis_meta() {
		set_current_screen( 'edit-comments' );
		$experiment = new Comment_Moderation();
		add_action( 'pre_get_comments', array( $experiment, 'handle_sorting_and_filtering' ) );

		try {
			$comment_without_meta = $this->create_comment_without_hooks();

			$comment_neg = $this->create_comment_without_hooks();
			update_comment_meta( $comment_neg, Comment_Moderation::META_SENTIMENT, 'negative' );
			update_comment_meta( $comment_neg, Comment_Moderation::META_TOXICITY_SCORE, 0.8 );

			$comment_pos = $this->create_comment_without_hooks();
			update_comment_meta( $comment_pos, Comment_Moderation::META_SENTIMENT, 'positive' );
			update_comment_meta( $comment_pos, Comment_Moderation::META_TOXICITY_SCORE, 0.2 );

			$comments = get_comments(
				array(
					'fields'  => 'ids',
					'orderby' => 'wpai_sentiment',
					'order'   => 'ASC',
				)
			);

			$this->assertSame( array( $comment_without_meta, $comment_neg, $comment_pos ), $comments );

			$comments = get_comments(
				array(
					'fields'  => 'ids',
					'orderby' => 'wpai_sentiment',
					'order'   => 'DESC',
				)
			);

			$this->assertSame( array( $comment_pos, $comment_neg, $comment_without_meta ), $comments );

			$comments = get_comments(
				array(
					'fields'  => 'ids',
					'orderby' => 'wpai_toxicity',
					'order'   => 'ASC',
				)
			);

			$this->assertSame( array( $comment_without_meta, $comment_pos, $comment_neg ), $comments );

			$comments = get_comments(
				array(
					'fields'  => 'ids',
					'orderby' => 'wpai_toxicity',
					'order'   => 'DESC',
				)
			);

			$this->assertSame( array( $comment_neg, $comment_pos, $comment_without_meta ), $comments );
		} finally {
			remove_action( 'pre_get_comments', array( $experiment, 'handle_sorting_and_filtering' ) );
			set_current_screen( 'front' );
		}
	}

	/**
	 * Test that add_dashboard_pills appends HTML, value score badge included, only on the dashboard screen.
	 *
	 * @since 1.0.0
	 * @since 1.4.0 Covers the value score badge.
	 */
	public function test_add_dashboard_pills() {
		$experiment = new Comment_Moderation();
		$comment_id = $this->create_comment_without_hooks();
		$comment    = get_comment( $comment_id );

		update_comment_meta( $comment_id, Comment_Moderation::META_ANALYSIS_STATUS, Comment_Moderation::STATUS_COMPLETE );
		update_comment_meta( $comment_id, Comment_Moderation::META_SENTIMENT, 'positive' );
		update_comment_meta( $comment_id, Comment_Moderation::META_TOXICITY_SCORE, 0.2 );
		update_comment_meta( $comment_id, Comment_Moderation::META_VALUE_SCORE, 0.9 );

		$original_excerpt = 'This is an excerpt.';

		// Not on dashboard: no change.
		set_current_screen( 'edit-comments' );
		$result = $experiment->add_dashboard_pills( $original_excerpt, $comment_id, $comment );
		$this->assertSame( $original_excerpt, $result, 'Off the dashboard the excerpt is unchanged.' );

		// On dashboard: pills appended.
		set_current_screen( 'dashboard' );
		$result_dashboard = $experiment->add_dashboard_pills( $original_excerpt, $comment_id, $comment );
		$this->assertStringContainsString( 'ai-dashboard-pills', $result_dashboard, 'On the dashboard pills are appended.' );
		$this->assertStringContainsString( 'Positive', $result_dashboard, 'The sentiment pill is shown.' );
		$this->assertStringContainsString( 'ai-badge--high-value', $result_dashboard, 'The value score badge is shown.' );

		// Test filter opt-out.
		add_filter( 'wpai_comment_moderation_show_dashboard_pills', '__return_false' );
		$result_filtered = $experiment->add_dashboard_pills( $original_excerpt, $comment_id, $comment );
		$this->assertSame( $original_excerpt, $result_filtered, 'The filter can opt out of the pills.' );
		remove_filter( 'wpai_comment_moderation_show_dashboard_pills', '__return_false' );

		set_current_screen( 'front' );
	}

	/**
	 * Test that get_value_score_config() exposes the expected tiers and ranges.
	 *
	 * @since 1.4.0
	 */
	public function test_get_value_score_config_returns_expected_tiers() {
		$config = Comment_Moderation::get_value_score_config();

		$this->assertSame(
			array(
				Comment_Moderation::VALUE_SCORE_LOW,
				Comment_Moderation::VALUE_SCORE_MEDIUM,
				Comment_Moderation::VALUE_SCORE_HIGH,
			),
			array_keys( $config )
		);

		foreach ( $config as $tier ) {
			$this->assertArrayHasKey( 'label', $tier );
			$this->assertArrayHasKey( 'filterLabel', $tier );
			$this->assertArrayHasKey( 'class', $tier );
			$this->assertArrayHasKey( 'icon', $tier );
			$this->assertArrayHasKey( 'min', $tier );
			$this->assertArrayHasKey( 'max', $tier );
		}

		$this->assertSame( 0.0, $config[ Comment_Moderation::VALUE_SCORE_LOW ]['min'] );
		$this->assertSame( 1.0, $config[ Comment_Moderation::VALUE_SCORE_HIGH ]['max'] );
	}

	/**
	 * Test render_column() outputs the matching value score badge for each tier, a genuinely stored zero
	 * included.
	 *
	 * The missing-row check must not swallow a real 0.0 score.
	 *
	 * @since 1.4.0
	 */
	public function test_render_column_outputs_value_score_badge_per_tier() {
		$experiment = new Comment_Moderation();

		$tiers = array(
			// A stored zero is a real score, not a missing one.
			array( 0.0, 'ai-badge--low-value', 'Low' ),
			array( 0.1, 'ai-badge--low-value', 'Low' ),
			array( 0.5, 'ai-badge--medium-value', 'Medium' ),
			array( 0.9, 'ai-badge--high-value', 'High' ),
			// Upper boundary must resolve to the high tier, not fall through.
			array( 1.0, 'ai-badge--high-value', 'High' ),
		);

		foreach ( $tiers as [ $score, $expected_class, $expected_label ] ) {
			$comment_id = $this->create_comment_without_hooks();
			update_comment_meta( $comment_id, Comment_Moderation::META_ANALYSIS_STATUS, Comment_Moderation::STATUS_COMPLETE );
			update_comment_meta( $comment_id, Comment_Moderation::META_VALUE_SCORE, $score );

			ob_start();
			$experiment->render_column( 'wpai_value_score', $comment_id );
			$output = ob_get_clean();

			$this->assertStringContainsString( $expected_class, $output, "Score {$score} renders the {$expected_class} badge." );
			$this->assertStringContainsString( $expected_label, $output, "Score {$score} is labelled {$expected_label}." );
			$this->assertStringNotContainsString( 'ai-badge--empty', $output, "Score {$score} is not rendered as empty." );
		}
	}

	/**
	 * Test render_column() outputs an empty value score badge when no value score has been stored, and does
	 * not fabricate a low value score for older analyses.
	 *
	 * A comment analyzed before the value score existed is marked complete but has
	 * no value score row. Casting that to a float would render the lowest tier,
	 * labelling every previously analyzed comment as low value, and the range
	 * filters would then disagree with the column because they require the row.
	 *
	 * @since 1.4.0
	 */
	public function test_render_column_outputs_empty_badge_without_value_score() {
		$experiment = new Comment_Moderation();

		$unanalyzed_id = $this->create_comment_without_hooks();

		ob_start();
		$experiment->render_column( 'wpai_value_score', $unanalyzed_id );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'ai-badge--empty', $output, 'An unanalyzed comment shows the empty badge.' );

		$comment_id = $this->create_comment_without_hooks();

		// Mirror a pre-existing analysis: complete, with sentiment and toxicity only.
		update_comment_meta( $comment_id, Comment_Moderation::META_ANALYSIS_STATUS, Comment_Moderation::STATUS_COMPLETE );
		update_comment_meta( $comment_id, Comment_Moderation::META_SENTIMENT, Comment_Moderation::SENTIMENT_POSITIVE );
		update_comment_meta( $comment_id, Comment_Moderation::META_TOXICITY_SCORE, 0.1 );

		ob_start();
		$experiment->render_column( 'wpai_value_score', $comment_id );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'ai-badge--empty', $output, 'An older analysis shows the empty value badge.' );
		$this->assertStringNotContainsString( 'ai-badge--low-value', $output, 'An older analysis is not labelled low value.' );

		// The dimensions that were analyzed must still render normally.
		ob_start();
		$experiment->render_column( 'wpai_sentiment', $comment_id );
		$sentiment_output = ob_get_clean();

		$this->assertStringContainsString( 'ai-badge--positive', $sentiment_output, 'The analyzed sentiment still renders.' );
	}

	/**
	 * Test score badge percentages are rounded rather than truncated.
	 *
	 * absint() truncates, so 0.29 rendered as 28% server-side while the JS that
	 * updates the same badge after analysis used Math.round() and showed 29%.
	 *
	 * @since 1.4.0
	 */
	public function test_render_column_rounds_score_percentage() {
		$experiment = new Comment_Moderation();
		$comment_id = $this->create_comment_without_hooks();

		update_comment_meta( $comment_id, Comment_Moderation::META_ANALYSIS_STATUS, Comment_Moderation::STATUS_COMPLETE );
		update_comment_meta( $comment_id, Comment_Moderation::META_VALUE_SCORE, 0.29 );
		update_comment_meta( $comment_id, Comment_Moderation::META_TOXICITY_SCORE, 0.29 );

		ob_start();
		$experiment->render_column( 'wpai_value_score', $comment_id );
		$value_output = ob_get_clean();

		ob_start();
		$experiment->render_column( 'wpai_toxicity', $comment_id );
		$toxicity_output = ob_get_clean();

		$this->assertStringContainsString( '(29%)', $value_output );
		$this->assertStringContainsString( '(29%)', $toxicity_output );
	}

	/**
	 * Test that sorting by value score keeps comments without the meta visible.
	 *
	 * @since 1.4.0
	 */
	public function test_value_score_sorting_includes_comments_without_analysis_meta() {
		set_current_screen( 'edit-comments' );
		$experiment = new Comment_Moderation();
		add_action( 'pre_get_comments', array( $experiment, 'handle_sorting_and_filtering' ) );

		try {
			$comment_without_meta = $this->create_comment_without_hooks();

			$comment_high = $this->create_comment_without_hooks();
			update_comment_meta( $comment_high, Comment_Moderation::META_VALUE_SCORE, 0.9 );

			$comment_low = $this->create_comment_without_hooks();
			update_comment_meta( $comment_low, Comment_Moderation::META_VALUE_SCORE, 0.1 );

			$comments = get_comments(
				array(
					'fields'  => 'ids',
					'orderby' => 'wpai_value_score',
					'order'   => 'ASC',
				)
			);

			$this->assertSame( array( $comment_without_meta, $comment_low, $comment_high ), $comments );

			$comments = get_comments(
				array(
					'fields'  => 'ids',
					'orderby' => 'wpai_value_score',
					'order'   => 'DESC',
				)
			);

			$this->assertSame( array( $comment_high, $comment_low, $comment_without_meta ), $comments );
		} finally {
			remove_action( 'pre_get_comments', array( $experiment, 'handle_sorting_and_filtering' ) );
			set_current_screen( 'front' );
		}
	}
}
