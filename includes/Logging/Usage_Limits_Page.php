<?php
/**
 * Admin page for setting monthly AI token limits.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

use WordPress\AI\Admin\Tools_Page;
use WordPress\AI\Asset_Loader;
use WordPress\AI\Experiments\Connector_Approval\Admin_Page as Connector_Approval_Page;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the AI Usage Limits screen under Tools.
 *
 * Holds every monthly token limit in one place: the site-wide limit that warns
 * administrators, and the limits that block a single plugin, theme, core, or the
 * users in a role.
 * Usage comes from the AI request logs, so the screen is part of AI Request Logging.
 *
 * @since x.x.x
 */
class Usage_Limits_Page {

	/**
	 * Menu slug for the screen.
	 */
	public const PAGE_SLUG = 'ai-usage-limits';

	/**
	 * Log manager, used to name sources.
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * This month's token usage.
	 */
	private Monthly_Usage $usage;

	/**
	 * Site-wide monthly token limit monitor.
	 */
	private Usage_Limit_Monitor $usage_limit_monitor;

	/**
	 * Per-source monthly token limit enforcer.
	 */
	private Source_Limit_Enforcer $source_limit_enforcer;

	/**
	 * Per-role monthly token limit enforcer.
	 */
	private ?Role_Limit_Enforcer $role_limit_enforcer;

	/**
	 * Option names of the site-wide limit settings.
	 *
	 * @var array{limit: string, threshold: string}
	 */
	private array $setting_names;

	/**
	 * Gets the URL of the AI Usage Limits screen.
	 *
	 * @since x.x.x
	 *
	 * @return string
	 */
	public static function get_url(): string {
		return admin_url( 'tools.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager $manager               Log manager.
	 * @param \WordPress\AI\Logging\Monthly_Usage          $usage                 This month's token usage.
	 * @param \WordPress\AI\Logging\Usage_Limit_Monitor    $usage_limit_monitor   Site-wide monthly token limit monitor.
	 * @param \WordPress\AI\Logging\Source_Limit_Enforcer  $source_limit_enforcer Per-source limit enforcer.
	 * @param array{limit: string, threshold: string}      $setting_names         Option names of the site-wide limit and alert threshold.
	 * @param \WordPress\AI\Logging\Role_Limit_Enforcer|null $role_limit_enforcer Optional per-role limit enforcer.
	 */
	public function __construct( AI_Request_Log_Manager $manager, Monthly_Usage $usage, Usage_Limit_Monitor $usage_limit_monitor, Source_Limit_Enforcer $source_limit_enforcer, array $setting_names, ?Role_Limit_Enforcer $role_limit_enforcer = null ) {
		$this->manager               = $manager;
		$this->usage                 = $usage;
		$this->usage_limit_monitor   = $usage_limit_monitor;
		$this->source_limit_enforcer = $source_limit_enforcer;
		$this->setting_names         = $setting_names;
		$this->role_limit_enforcer   = $role_limit_enforcer;
	}

	/**
	 * Registers the Tools page.
	 *
	 * @since x.x.x
	 */
	public function register_menu(): void {
		$page_hook = Tools_Page::add_page(
			self::PAGE_SLUG,
			__( 'AI Usage Limits', 'ai' ),
			__( 'Set how many tokens AI requests can use each month, for the whole site, a single plugin or theme, or each user in a role.', 'ai' ),
			array( $this, 'render_page' )
		);

		if ( ! $page_hook ) {
			return;
		}

		add_action( "load-{$page_hook}", array( $this, 'on_load' ) );
	}

	/**
	 * Ensures assets are loaded when the page is visited.
	 *
	 * @since x.x.x
	 */
	public function on_load(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// This screen shows every limit's usage and state, so the usage limit notices would only repeat it.
		remove_action( 'admin_notices', array( $this->usage_limit_monitor, 'render_admin_notice' ) );
		remove_action( 'admin_notices', array( $this->source_limit_enforcer, 'render_admin_notice' ) );

		if ( null === $this->role_limit_enforcer ) {
			return;
		}

		remove_action( 'admin_notices', array( $this->role_limit_enforcer, 'render_admin_notice' ) );
	}

	/**
	 * Enqueues the React bundle and passes localized data.
	 *
	 * @since x.x.x
	 */
	public function enqueue_assets(): void {
		Asset_Loader::enqueue_script( 'ai_usage_limits', 'admin/ai-usage-limits' );
		Asset_Loader::enqueue_style( 'ai_usage_limits', 'admin/ai-usage-limits' );

		Asset_Loader::localize_script( 'ai_usage_limits', 'UsageLimitsSettings', $this->get_settings() );
	}

	/**
	 * Builds the data sent to the React app.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		// Only link to Connector Approvals when that experiment registered its screen.
		$approval_url = menu_page_url( Connector_Approval_Page::PAGE_SLUG, false );

		return array(
			'rest'                 => array(
				'nonce'  => wp_create_nonce( 'wp_rest' ),
				'root'   => esc_url_raw( rest_url() ),
				'routes' => array(
					'settings'     => 'wp/v2/settings',
					'sourceLimits' => 'ai/v1/logs/source-limits',
					'roleLimits'   => 'ai/v1/logs/role-limits',
				),
			),
			'resetsAt'             => Usage_Month::resets_at(),
			'siteLimit'            => $this->get_site_limit_data(),
			'sources'              => $this->get_source_usage(),
			'sourceLimits'         => $this->source_limit_enforcer->get_statuses( true ),
			'sourcesSetInCode'     => $this->source_limit_enforcer->get_limits_store()->get_sources_set_in_code(),
			'roleLimits'           => null !== $this->role_limit_enforcer ? $this->role_limit_enforcer->get_overview( true ) : null,
			'logsUrl'              => AI_Request_Log_Page::get_url(),
			'connectorApprovalUrl' => '' !== $approval_url ? $approval_url : null,
		);
	}

	/**
	 * Outputs the root DOM node for the React app.
	 *
	 * @since x.x.x
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap ai-usage-limits">
			<div id="ai-usage-limits-admin-notices">
				<hr class="wp-header-end" />
			</div>
			<div id="ai-usage-limits-root"></div>
		</div>
		<?php
	}

	/**
	 * Builds the site-wide limit data.
	 *
	 * @return array{limit: int, threshold: int, used: int, setInCode: bool, settings: array{limit: string, threshold: string}} Limit, alert threshold, tokens used this month, whether code decides the limit, and the option names to save them under.
	 */
	private function get_site_limit_data(): array {
		$status = $this->usage_limit_monitor->get_status();

		return array(
			'limit'     => $status['limit'],
			'threshold' => $status['threshold'],
			// Counted even without a limit, so administrators can pick one.
			'used'      => $this->usage_limit_monitor->get_month_usage( true ),
			// A limit saved here would not take effect while the filter decides it.
			'setInCode' => has_filter( 'wpai_monthly_token_limit' ),
			'settings'  => $this->setting_names,
		);
	}

	/**
	 * Lists the plugins, themes, and core files that used tokens this month.
	 *
	 * Sources that cannot have a limit are left out.
	 *
	 * @return list<array<string, mixed>> Source key, type, slug, name, and tokens used, most used first.
	 */
	private function get_source_usage(): array {
		$sources = array();

		foreach ( $this->usage->get_by_source() as $key => $used ) {
			$key = (string) $key;

			if ( ! Source_Token_Limits::is_valid_source_key( $key ) ) {
				continue;
			}

			$sources[] = array_merge(
				array( 'source' => $key ),
				$this->manager->describe_source( $key ),
				array( 'used' => (int) $used )
			);
		}

		usort(
			$sources,
			static function ( array $a, array $b ): int {
				return array( $b['used'], $a['source'] ) <=> array( $a['used'], $b['source'] );
			}
		);

		return $sources;
	}
}
