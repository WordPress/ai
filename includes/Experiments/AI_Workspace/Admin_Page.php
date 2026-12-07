<?php
/**
 * Admin page hosting the AI Workspace app shell.
 *
 * @package WordPress\AI\Experiments\AI_Workspace
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\AI_Workspace;

use WordPress\AI\Asset_Loader;
use WordPress\AI\Experiments\AI_Workspace\REST\Conversation_Controller;
use WordPress\AI\Experiments\AI_Workspace\REST\Proposal_Controller;
use WordPress\AI\Experiments\AI_Workspace\REST\Turn_Controller;

use function WordPress\AI\has_valid_ai_credentials;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the AI Workspace admin screen.
 *
 * @since 1.6.0
 */
final class Admin_Page {

	/**
	 * Menu slug used by the admin page.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const PAGE_SLUG = 'ai-workspace';

	/**
	 * Query argument carrying the post a handoff seeded the workspace with.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const POST_QUERY_ARG = 'wpai-post';

	/**
	 * Query argument carrying the prompt the command palette's Ask AI row opened the workspace with.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const PROMPT_QUERY_ARG = 'wpai-prompt';

	/**
	 * Longest seeded prompt carried to the client, in characters.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	public const MAX_SEED_PROMPT_LENGTH = 500;

	/**
	 * Admin body class that scopes the frame styles to this screen.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	public const FRAME_BODY_CLASS = 'ai-workspace-frame';

	/**
	 * Longest seeded post title carried to the client, in characters.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	private const MAX_SEED_TITLE_LENGTH = 200;

	/**
	 * Position in the admin menu, below Settings so it does not push Posts and Pages down.
	 *
	 * @since 1.6.0
	 *
	 * @var int
	 */
	private const MENU_POSITION = 81;

	/**
	 * Admin bar node the workspace entry hangs under (added by core at priority 70).
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const NEW_CONTENT_NODE = 'new-content';

	/**
	 * Script and style handle, without the Asset_Loader prefix.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const ASSET_HANDLE = 'workspace';

	/**
	 * Built asset path, relative to the build directory and without extension.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const ASSET_PATH = 'experiments/ai-workspace';

	/**
	 * Registers the admin menu entry.
	 *
	 * @since 1.6.0
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_bar_menu', array( $this, 'add_new_content_node' ), 80 );
	}

	/**
	 * Returns the absolute admin URL for this page.
	 *
	 * @since 1.6.0
	 *
	 * @return string The admin URL for the workspace screen.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * Adds the top-level Workspace menu.
	 *
	 * @since 1.6.0
	 */
	public function add_menu(): void {
		// Who may use it depends on access control, so the menu is added per user rather than gated by one capability.
		if ( ! AI_Workspace::user_can_use() ) {
			return;
		}

		$page_hook = add_menu_page(
			__( 'AI Workspace', 'ai' ),
			__( 'Workspace', 'ai' ),
			'read',
			self::PAGE_SLUG,
			array( $this, 'render' ),
			'dashicons-format-chat',
			self::MENU_POSITION
		);

		if ( ! $page_hook ) {
			return;
		}

		add_action( "load-{$page_hook}", array( $this, 'on_load' ) );
	}

	/**
	 * Adds Workspace to the admin bar's New menu.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_Admin_Bar $admin_bar The admin bar.
	 */
	public function add_new_content_node( \WP_Admin_Bar $admin_bar ): void {
		if ( ! AI_Workspace::user_can_use() || ! $admin_bar->get_node( self::NEW_CONTENT_NODE ) ) {
			return;
		}

		$admin_bar->add_node(
			array(
				'parent' => self::NEW_CONTENT_NODE,
				'id'     => 'new-' . self::PAGE_SLUG,
				'title'  => __( 'Workspace', 'ai' ),
				'href'   => self::url(),
			)
		);
	}

	/**
	 * Hooks the screen-specific behaviour once WordPress dispatches this page.
	 *
	 * @since 1.6.0
	 */
	public function on_load(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'admin_body_class', array( $this, 'add_frame_body_class' ) );
	}

	/**
	 * Adds the class that aligns this screen with the admin frame.
	 *
	 * @since 1.6.0
	 *
	 * @param string $classes Space-separated list of admin body classes.
	 * @return string The list with the frame class added.
	 */
	public function add_frame_body_class( string $classes ): string {
		return $classes . ' ' . self::FRAME_BODY_CLASS . ' ';
	}

	/**
	 * Enqueues the workspace bundle and passes its localized data.
	 *
	 * @since 1.6.0
	 */
	public function enqueue_assets(): void {
		if ( ! AI_Workspace::user_can_use() ) {
			return;
		}

		// `wp-dataviews` is not a registered style on every supported WordPress version.
		$dataviews_css = WPAI_PLUGIN_DIR . 'build/admin/dataviews.css';

		if ( ! wp_styles()->query( 'wp-dataviews' ) && file_exists( $dataviews_css ) ) {
			wp_enqueue_style(
				'ai-dataviews',
				WPAI_PLUGIN_URL . 'build/admin/dataviews.css',
				array(),
				(string) filemtime( $dataviews_css )
			);
		}

		Asset_Loader::enqueue_script(
			self::ASSET_HANDLE,
			self::ASSET_PATH,
			array( 'include_core_abilities' => true )
		);

		Asset_Loader::enqueue_style( self::ASSET_HANDLE, self::ASSET_PATH );

		// Core only inlines DataViews strings in block-editor contexts.
		wp_set_script_translations( 'wp-dataviews', 'default' );

		Asset_Loader::localize_script(
			self::ASSET_HANDLE,
			'Workspace',
			array(
				'rest'          => array(
					'root'   => esc_url_raw( rest_url() ),
					'routes' => array(
						'messages'      => Turn_Controller::MESSAGES_ROUTE,
						'cancel'        => Turn_Controller::CANCEL_ROUTE,
						'proposals'     => Proposal_Controller::PROPOSALS_ROUTE,
						'conversations' => Conversation_Controller::CONVERSATIONS_ROUTE,
					),
				),
				'availability'  => $this->get_availability(),
				'connectorsUrl' => admin_url( 'options-connectors.php' ),
				// A post handoff carries only its ID; the body is read through the permission-checked tool path.
				'seed'          => $this->get_seed(),
			)
		);
	}

	/**
	 * Outputs the root DOM node the React application mounts into.
	 *
	 * @since 1.6.0
	 */
	public function render(): void {
		if ( ! AI_Workspace::user_can_use() ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'ai' ) );
		}

		echo '<div class="wrap ai-workspace">';
		echo '<h1 class="screen-reader-text">' . esc_html__( 'AI Workspace', 'ai' ) . '</h1>';
		echo '<div id="ai-workspace-root"></div>';
		echo '</div>';
	}

	/**
	 * Resolves what a handoff opened the workspace with; a palette prompt wins over an editor post.
	 *
	 * @since 1.6.0
	 *
	 * @return array{postId: int, status: string, postType: string, title: string, prompt: string}|null
	 *         The seed, or null when no handoff parameter was supplied.
	 */
	private function get_seed(): ?array {
		$prompt = $this->get_seed_prompt();

		if ( '' !== $prompt ) {
			return array(
				'postId'   => 0,
				'status'   => 'prompt',
				'postType' => '',
				'title'    => '',
				'prompt'   => $prompt,
			);
		}

		return $this->get_post_seed();
	}

	/**
	 * Reads the prompt the command palette's Ask AI row carried.
	 *
	 * @since 1.6.0
	 *
	 * @return string The plain-text, length-clamped prompt, or an empty string.
	 */
	private function get_seed_prompt(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only navigation parameter on a capability-gated screen; nothing is written or sent, and the value is reduced to plain text below.
		$raw = $_GET[ self::PROMPT_QUERY_ARG ] ?? null;

		if ( ! is_string( $raw ) ) {
			return '';
		}

		$prompt = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( wp_unslash( $raw ) ) ) );

		return mb_substr( $prompt, 0, self::MAX_SEED_PROMPT_LENGTH );
	}

	/**
	 * Resolves the post a block editor handoff pointed the workspace at.
	 *
	 * @since 1.6.0
	 *
	 * @return array{postId: int, status: string, postType: string, title: string, prompt: string}|null
	 *         The seed, or null when no handoff parameter was supplied.
	 */
	private function get_post_seed(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only navigation parameter on a capability-gated screen; nothing is written, and the value is reduced to a positive integer below.
		$raw = $_GET[ self::POST_QUERY_ARG ] ?? null;

		if ( ! is_scalar( $raw ) ) {
			return null;
		}

		$post_id = absint( $raw );

		if ( 0 === $post_id ) {
			return null;
		}

		$seed = array(
			'postId'   => $post_id,
			'status'   => 'not-found',
			'postType' => '',
			'title'    => '',
			'prompt'   => '',
		);

		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return $seed;
		}

		if ( ! current_user_can( 'read_post', $post_id ) ) {
			$seed['status'] = 'denied';

			return $seed;
		}

		$seed['status']   = 'ready';
		$seed['postType'] = $post->post_type;
		$seed['title']    = $this->normalize_seed_title( (string) get_the_title( $post ) );

		return $seed;
	}

	/**
	 * Flattens and clamps a seeded post title, so an author can't smuggle a multi-line instruction into the prompt.
	 *
	 * @since 1.6.0
	 *
	 * @param string $title The post title.
	 * @return string The single-line, length-clamped title.
	 */
	private function normalize_seed_title( string $title ): string {
		$flattened = trim( (string) preg_replace( '/\s+/u', ' ', $title ) );

		if ( mb_strlen( $flattened ) <= self::MAX_SEED_TITLE_LENGTH ) {
			return $flattened;
		}

		return mb_substr( $flattened, 0, self::MAX_SEED_TITLE_LENGTH ) . '…';
	}

	/**
	 * Describes whether the workspace can operate, and why not when it cannot.
	 *
	 * @since 1.6.0
	 *
	 * @return array{status: string} The workspace availability status.
	 */
	private function get_availability(): array {
		if ( ! has_valid_ai_credentials() ) {
			return array( 'status' => 'no-credentials' );
		}

		if ( ! Function_Calling_Support::is_available() ) {
			return array( 'status' => 'no-function-calling' );
		}

		return array( 'status' => 'ready' );
	}
}
