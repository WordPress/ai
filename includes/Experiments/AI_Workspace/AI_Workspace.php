<?php
/**
 * AI Workspace experiment.
 *
 * @package WordPress\AI\Experiments\AI_Workspace
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\AI_Workspace;

use WP_Error;
use WordPress\AI\Abilities\AI_Workspace\Ask_User;
use WordPress\AI\Abilities\AI_Workspace\Propose_Drafts;
use WordPress\AI\Abilities\AI_Workspace\Propose_Post_Changes;
use WordPress\AI\Abilities\AI_Workspace\Propose_Site_Identity;
use WordPress\AI\Abilities\AI_Workspace\Propose_Template;
use WordPress\AI\Abilities\Command_Palette_Search\Command_Palette_Search;
use WordPress\AI\Abilities\Content\Read_Content_Bodies;
use WordPress\AI\Abilities\Content\Search_Content;
use WordPress\AI\Abilities\Site\Find_Admin_Screens;
use WordPress\AI\Abilities\Site\Get_Site_Info;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Access_Control\Feature_Access;
use WordPress\AI\Asset_Loader;
use WordPress\AI\Experiments\AI_Workspace\REST\Context_Controller;
use WordPress\AI\Experiments\AI_Workspace\REST\Conversation_Controller;
use WordPress\AI\Experiments\AI_Workspace\REST\Proposal_Controller;
use WordPress\AI\Experiments\AI_Workspace\REST\Stream_Responder;
use WordPress\AI\Experiments\AI_Workspace\REST\Turn_Controller;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\Abilities\Support\Features;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Provides a site-aware AI conversation surface on its own admin screen.
 *
 * @since 1.6.0
 */
class AI_Workspace extends Abstract_Feature {

	/**
	 * Script handle for the block editor handoff, without the Asset_Loader prefix.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const EDITOR_ASSET_HANDLE = 'workspace_editor';

	/**
	 * Built handoff asset path, relative to the build directory and without extension.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const EDITOR_ASSET_PATH = 'experiments/ai-workspace-editor';

	/**
	 * Script and style handle for the command palette loader, without the Asset_Loader prefix.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const PALETTE_ASSET_HANDLE = 'command_palette_search';

	/**
	 * Built command palette loader path, relative to the build directory and without extension.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const PALETTE_ASSET_PATH = 'experiments/command-palette-search';

	/**
	 * Admin page instance, created during register().
	 *
	 * @since 1.6.0
	 *
	 * @var \WordPress\AI\Experiments\AI_Workspace\Admin_Page|null
	 */
	private ?Admin_Page $admin_page = null;

	/**
	 * The workspace's tools: the reads, the proposal kinds and the question tool.
	 *
	 * @since 1.6.0
	 *
	 * @var list<\WordPress\AI\Abilities\Content\Search_Content|\WordPress\AI\Abilities\Content\Read_Content_Bodies|\WordPress\AI\Abilities\Site\Get_Site_Info|\WordPress\AI\Abilities\Site\Find_Admin_Screens|\WordPress\AI\Abilities\AI_Workspace\Propose_Drafts|\WordPress\AI\Abilities\AI_Workspace\Propose_Template|\WordPress\AI\Abilities\AI_Workspace\Propose_Post_Changes|\WordPress\AI\Abilities\AI_Workspace\Propose_Site_Identity|\WordPress\AI\Abilities\AI_Workspace\Ask_User>
	 */
	private array $tools = array();

	/**
	 * Reports whether the current user may use the workspace.
	 *
	 * Administrators only by default. Once access control is turned on and saved,
	 * its roles and users decide instead, so it can widen access as well as narrow it.
	 *
	 * @since 1.6.0
	 *
	 * @return bool True when the current user may use the workspace.
	 */
	public static function user_can_use(): bool {
		if ( Feature_Access::is_restricted( self::get_id() ) ) {
			return current_user_can( Feature_Access::CAPABILITY, self::get_id() ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- Plugin meta capability, mapped in Feature_Access::map_meta_cap().
		}

		return current_user_can( 'manage_options' );
	}

	/**
	 * Permission callback for the workspace's REST routes.
	 *
	 * The routes are not abilities, so they apply the feature's access control here.
	 *
	 * @since 1.6.0
	 *
	 * @return true|\WP_Error True when permitted, WP_Error otherwise.
	 */
	public static function check_rest_permission() {
		if ( self::user_can_use() ) {
			return true;
		}

		if ( Feature_Access::is_restricted( self::get_id() ) ) {
			return new WP_Error(
				'wpai_feature_access_denied',
				esc_html__( 'You do not have permission to use this feature.', 'ai' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return new WP_Error(
			'rest_forbidden',
			__( 'You do not have permission to use the AI Workspace.', 'ai' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'ai-workspace';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'          => __( 'AI Workspace', 'ai' ),
			'description'    => __( 'Adds a dedicated Workspace screen where you can hold a multi-step conversation about your own site. The assistant searches and reads your content using your capabilities, answers questions about the site, and will change nothing until you approve a proposal showing the exact values that will be written: new drafts and templates, or changes to a post or the site title and tagline. It also adds AI suggestions and an "Ask in AI Workspace" row to the Command Palette.', 'ai' ),
			'category'       => Experiment_Category::ADMIN,
			'access_control' => true,
			'capability'     => 'text_generation',
			'usage'          => array(
				'trigger'  => 'on_demand',
				'runs'     => __( 'When you send a message in the Workspace, and once after you approve or discard a proposal. A Command Palette search that finds nothing also asks for suggested screens', 'ai' ),
				'sends'    => __( 'Your message, the type and ID of any posts you add, recent messages from the chat, and what the assistant looks up with your permissions: titles, excerpts and bodies of content you can read, and site details. A Command Palette search sends your search text and the names of the available commands', 'ai' ),
				'requests' => __( 'Up to five requests per message, one per tool round. One request per Command Palette search that finds nothing. Chats are saved on your site until you delete them', 'ai' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		// Core exposes `post` and `page` from WP 7.2; older hosts need the polyfill.
		// Must run before the search ability builds its schema from `show_in_abilities` post types.
		// The polyfill belongs to the Composer-bundled package, so with the package
		// absent it cannot load — skip it rather than erroring.
		if ( WPAI_WORDPRESS_ABILITIES_AVAILABLE && ! Features::is_available( 'show_in_abilities' ) ) { // @phpstan-ignore booleanAnd.leftAlwaysTrue (The package can be absent from a source checkout; analysis always sees vendor/ installed.)
			Features::load_polyfill( 'show_in_abilities' );
		}

		// Registered here, not behind Custom Abilities, so the workspace's tools don't depend on another experiment.
		$search = new Search_Content();
		$search->init();

		$read = new Read_Content_Bodies();
		$read->init();

		$drafts = new Propose_Drafts();
		$drafts->init();

		$template = new Propose_Template();
		$template->init();

		$post_changes = new Propose_Post_Changes();
		$post_changes->init();

		$site_identity = new Propose_Site_Identity();
		$ask_user      = new Ask_User();

		$this->tools = array( $search, $read, new Get_Site_Info(), new Find_Admin_Screens(), $drafts, $template, $post_changes, $site_identity, $ask_user );
		add_action( 'wp_abilities_api_init', array( $this, 'register_tool_abilities' ), 11 );

		( new Turn_Controller() )->init();
		( new Stream_Responder() )->init();
		( new Proposal_Controller() )->init();

		// Ownership and user-removal hooks are registered by `Main`, so they hold while this is off.
		Conversation_Store::register_post_type();
		( new Conversation_Controller() )->init();
		( new Context_Controller() )->init();

		add_action( 'wp_abilities_api_init', array( $this, 'register_command_palette_ability' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.6.0
	 */
	public function register_ui(): void {
		$this->admin_page = new Admin_Page();
		$this->admin_page->register();

		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ) );

		// Priority 20: after the palette is enqueued.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_command_palette_assets' ), 20 );
	}

	/**
	 * Registers the workspace's tool abilities.
	 *
	 * @since 1.6.0
	 */
	public function register_tool_abilities(): void {
		foreach ( $this->tools as $tool ) {
			$args = $tool->get_ability_args();

			if ( null === $args ) {
				continue;
			}

			$this->register_feature_ability( $tool::ABILITY, $args );
		}
	}

	/**
	 * Registers the command palette search ability.
	 *
	 * Must run on the `wp_abilities_api_init` hook.
	 *
	 * @since 1.6.0
	 */
	public function register_command_palette_ability(): void {
		$this->register_feature_ability(
			Command_Palette_Search::ABILITY,
			array(
				'label'         => __( 'Command Palette Search', 'ai' ),
				'description'   => __( 'Suggests admin screens when the Command Palette (Cmd/Ctrl+K) has no results for a search, by choosing from the commands the palette sent.', 'ai' ),
				'category'      => WPAI_DEFAULT_ABILITY_CATEGORY,
				'ability_class' => Command_Palette_Search::class,
				// Set here, not in the class's meta: the MCP Adapter reads only registration args.
				'meta'          => array(
					'mcp' => array( 'public' => false ),
				),
			)
		);
	}

	/**
	 * Adds the AI loader to the command palette.
	 *
	 * @since 1.6.0
	 */
	public function enqueue_command_palette_assets(): void {
		if ( ! wp_script_is( 'wp-commands', 'enqueued' ) || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		Asset_Loader::enqueue_script( self::PALETTE_ASSET_HANDLE, self::PALETTE_ASSET_PATH, array( 'include_core_abilities' => true ) );
		Asset_Loader::enqueue_style( self::PALETTE_ASSET_HANDLE, self::PALETTE_ASSET_PATH, array( 'wp-commands' ) );

		// Nested because wp_localize_script() stringifies top-level values.
		$ask_ai = null;

		if ( self::user_can_use() ) {
			$ask_ai = array(
				'workspaceUrl'    => Admin_Page::url(),
				'promptArg'       => Admin_Page::PROMPT_QUERY_ARG,
				'promptMaxLength' => Admin_Page::MAX_SEED_PROMPT_LENGTH,
			);
		}

		Asset_Loader::localize_script( self::PALETTE_ASSET_HANDLE, 'CommandPaletteSearch', array( 'askAi' => $ask_ai ) );
	}

	/**
	 * Enqueues the block editor handoff action in the post editor.
	 *
	 * @since 1.6.0
	 */
	public function enqueue_editor_assets(): void {
		$screen = get_current_screen();

		if ( ! $screen instanceof \WP_Screen || 'post' !== $screen->base ) {
			return;
		}

		if ( ! self::user_can_use() ) {
			return;
		}

		Asset_Loader::enqueue_script( self::EDITOR_ASSET_HANDLE, self::EDITOR_ASSET_PATH );
		Asset_Loader::localize_script(
			self::EDITOR_ASSET_HANDLE,
			'WorkspaceHandoff',
			array(
				'workspaceUrl' => Admin_Page::url(),
				'postArg'      => Admin_Page::POST_QUERY_ARG,
			)
		);
	}
}
