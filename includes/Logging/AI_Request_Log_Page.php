<?php
/**
 * Admin page for viewing AI request logs.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

use WordPress\AI\Admin\Tools_Page;
use WordPress\AI\Asset_Loader;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the AI Request Logs screen under Tools.
 *
 * @since 1.0.0
 */
class AI_Request_Log_Page {

	/**
	 * Menu slug for the settings screen.
	 */
	private const PAGE_SLUG = 'ai-request-logs';

	/**
	 * Log manager instance.
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * Monthly token limit monitor.
	 */
	private ?Usage_Limit_Monitor $usage_limit_monitor;

	/**
	 * Gets the URL of the AI Request Logs screen.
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
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager   $manager             Manager dependency.
	 * @param \WordPress\AI\Logging\Usage_Limit_Monitor|null $usage_limit_monitor Optional monthly token limit monitor.
	 */
	public function __construct( AI_Request_Log_Manager $manager, ?Usage_Limit_Monitor $usage_limit_monitor = null ) {
		$this->manager             = $manager;
		$this->usage_limit_monitor = $usage_limit_monitor;
	}

	/**
	 * Registers the Tools page.
	 */
	public function register_menu(): void {
		$page_hook = Tools_Page::add_page(
			self::PAGE_SLUG,
			__( 'AI Request Logs', 'ai' ),
			__( 'View and filter recorded AI requests.', 'ai' ),
			array( $this, 'render_page' )
		);

		if ( ! $page_hook ) {
			return;
		}

		add_action( "load-{$page_hook}", array( $this, 'on_load' ) );
	}

	/**
	 * Ensures assets are loaded when the page is visited.
	 */
	public function on_load(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		if ( null === $this->usage_limit_monitor ) {
			return;
		}

		// This screen shows usage in its own card, so the site-wide notice would only repeat it.
		remove_action( 'admin_notices', array( $this->usage_limit_monitor, 'render_admin_notice' ) );
	}

	/**
	 * Enqueues the React bundle and passes localized data.
	 */
	public function enqueue_assets(): void {
		Asset_Loader::enqueue_dataviews_style();

		Asset_Loader::enqueue_script( 'ai_request_logs', 'admin/ai-request-logs' );
		Asset_Loader::enqueue_style( 'ai_request_logs', 'admin/ai-request-logs' );

		/*
		 * Explicitly load translations for the `wp-dataviews` script.
		 * The DataViews component ships its own UI strings that are only
		 * inlined by WordPress in block-editor contexts.
		 */
		wp_set_script_translations( 'wp-dataviews', 'default' );

		Asset_Loader::localize_script(
			'ai_request_logs',
			'RequestLogsSettings',
			array(
				'rest'             => array(
					'nonce'  => wp_create_nonce( 'wp_rest' ),
					'root'   => esc_url_raw( rest_url() ),
					'routes' => array(
						'logs'    => 'ai/v1/logs',
						'summary' => 'ai/v1/logs/summary',
						'filters' => 'ai/v1/logs/filters',
					),
				),
				'initialState'     => array(
					'summary' => $this->manager->get_summary( 'day' ),
					'filters' => $this->manager->get_filter_options(),
				),
				'usageLimit'       => $this->get_usage_limit_data(),
				'limitsUrl'        => Usage_Limits_Page::get_url(),
				'connectorsUrl'    => admin_url( 'options-connectors.php' ),
				'providerMetadata' => $this->get_provider_metadata(),
			)
		);
	}

	/**
	 * Outputs the root DOM node for the React app.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap ai-request-logs">
			<div id="ai-request-logs-admin-notices">
				<hr class="wp-header-end" />
			</div>
			<div id="ai-request-logs-root"></div>
		</div>
		<?php
	}

	/**
	 * Builds the monthly token limit payload sent to the React app.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, mixed>|null Usage status, or null when no limit is set.
	 */
	private function get_usage_limit_data(): ?array {
		if ( null === $this->usage_limit_monitor || ! $this->usage_limit_monitor->is_enabled() ) {
			return null;
		}

		$status = $this->usage_limit_monitor->get_status( true );

		$status['settings_url'] = Usage_Limits_Page::get_url();

		return $status;
	}

	/**
	 * Builds the provider metadata payload sent to the React app.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_provider_metadata(): array {
		$providers = array();

		foreach ( wp_get_connectors() as $slug => $connector_data ) {
			if ( ! is_array( $connector_data ) || 'ai_provider' !== ( $connector_data['type'] ?? '' ) ) {
				continue;
			}

			$auth = isset( $connector_data['authentication'] ) && is_array( $connector_data['authentication'] )
				? $connector_data['authentication']
				: array();

			$entry = array(
				'id'   => (string) $slug,
				'name' => isset( $connector_data['name'] ) && is_string( $connector_data['name'] ) ? $connector_data['name'] : (string) $slug,
				'type' => 'none' === ( $auth['method'] ?? '' ) ? 'client' : 'cloud',
			);

			if ( ! empty( $connector_data['logo_url'] ) && is_string( $connector_data['logo_url'] ) ) {
				$entry['logo'] = $connector_data['logo_url'];
			}

			if ( ! empty( $auth['credentials_url'] ) && is_string( $auth['credentials_url'] ) ) {
				$entry['url'] = $auth['credentials_url'];
			}

			$providers[ (string) $slug ] = $entry;
		}

		return $providers;
	}
}
