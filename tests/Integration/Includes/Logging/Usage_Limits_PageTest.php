<?php
/**
 * Integration tests for Usage_Limits_Page.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_UnitTestCase;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\AI_Request_Log_Schema;
use WordPress\AI\Logging\Monthly_Usage;
use WordPress\AI\Logging\Role_Limit_Enforcer;
use WordPress\AI\Logging\Role_Token_Limits;
use WordPress\AI\Logging\Source_Limit_Enforcer;
use WordPress\AI\Logging\Source_Token_Limits;
use WordPress\AI\Logging\Usage_Limit_Monitor;
use WordPress\AI\Logging\Usage_Limits_Page;

/**
 * Usage_Limits_Page test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Logging\Usage_Limits_Page
 */
class Usage_Limits_PageTest extends WP_UnitTestCase {

	/**
	 * Log manager.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * Set up test case.
	 */
	protected function setUp(): void {
		parent::setUp();

		delete_option( 'wpai_request_logs_schema_version' );
		delete_option( Source_Token_Limits::OPTION );
		Monthly_Usage::flush();

		$this->manager = new AI_Request_Log_Manager();
		$this->manager->init();

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( "DELETE FROM {$table} WHERE 1=1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		delete_option( Source_Token_Limits::OPTION );
		delete_option( Role_Token_Limits::OPTION );
		Monthly_Usage::flush();
		wp_set_current_user( 0 );
		wp_clear_scheduled_hook( 'wpai_request_logs_cleanup' );

		parent::tearDown();
	}

	/**
	 * Builds the page.
	 *
	 * @param int  $limit      Site-wide monthly token limit.
	 * @param bool $with_roles Whether to pass a role limit enforcer.
	 * @return \WordPress\AI\Logging\Usage_Limits_Page
	 */
	private function create_page( int $limit, bool $with_roles = false ): Usage_Limits_Page {
		$usage = new Monthly_Usage( $this->manager );

		return new Usage_Limits_Page(
			$this->manager,
			$usage,
			new Usage_Limit_Monitor( $usage, $limit, 80 ),
			new Source_Limit_Enforcer( $usage, $this->manager, new Source_Token_Limits(), 80 ),
			array(
				'limit'     => 'limit_option',
				'threshold' => 'threshold_option',
			),
			$with_roles ? new Role_Limit_Enforcer( $usage, $this->manager, new Role_Token_Limits(), 80 ) : null
		);
	}

	/**
	 * Logs a request from a source.
	 *
	 * @param array<string, string>|null $source Source, or null for none.
	 * @param int                        $tokens Tokens used.
	 */
	private function log_request( ?array $source, int $tokens ): void {
		$this->manager->log(
			array(
				'type'          => 'ai_client',
				'operation'     => 'openai:completions',
				'tokens_input'  => $tokens,
				'tokens_output' => 0,
				'status'        => 'success',
				'context'       => null !== $source ? array( 'source' => $source ) : array(),
			)
		);
	}

	/**
	 * The page data has this month's usage even without a site-wide limit.
	 */
	public function test_settings_include_usage_without_a_limit(): void {
		$this->log_request(
			array(
				'type' => 'plugin',
				'slug' => 'chatty-plugin',
			),
			300
		);
		$this->log_request( null, 50 );

		$settings = $this->create_page( 0 )->get_settings();

		$this->assertSame(
			array(
				'limit'     => 0,
				'threshold' => 80,
				'used'      => 350,
				'setInCode' => false,
				'settings'  => array(
					'limit'     => 'limit_option',
					'threshold' => 'threshold_option',
				),
			),
			$settings['siteLimit']
		);
		$this->assertSame( 'wp/v2/settings', $settings['rest']['routes']['settings'] );
		$this->assertSame( 'ai/v1/logs/source-limits', $settings['rest']['routes']['sourceLimits'] );
		$this->assertSame( array(), $settings['sourceLimits'] );
	}

	/**
	 * A filtered site-wide limit is reported as set in code, even when it matches the saved one.
	 */
	public function test_settings_report_site_limit_set_in_code(): void {
		add_filter( 'wpai_monthly_token_limit', static fn( int $limit ): int => $limit );

		$this->assertTrue( $this->create_page( 1000 )->get_settings()['siteLimit']['setInCode'] );
	}

	/**
	 * Sources are listed most used first, and requests without a source are left out.
	 */
	public function test_settings_list_sources_used_this_month(): void {
		$this->log_request(
			array(
				'type' => 'plugin',
				'slug' => 'quiet-plugin',
			),
			100
		);
		$this->log_request(
			array(
				'type' => 'theme',
				'slug' => 'busy-theme',
			),
			900
		);
		$this->log_request( null, 5000 );
		( new Source_Token_Limits() )->set_limit( 'plugin:quiet-plugin', 1000 );

		$settings = $this->create_page( 0 )->get_settings();

		$this->assertSame( array( 'theme:busy-theme', 'plugin:quiet-plugin' ), array_column( $settings['sources'], 'source' ) );
		$this->assertSame( array( 900, 100 ), array_column( $settings['sources'], 'used' ) );
		$this->assertSame( 'theme', $settings['sources'][0]['type'] );
		$this->assertSame( array( 'plugin:quiet-plugin' ), array_column( $settings['sourceLimits'], 'source' ) );
	}

	/**
	 * The usage limit notices are left out on this screen, which shows every limit's state.
	 */
	public function test_on_load_hides_usage_limit_notices(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->log_request(
			array(
				'type' => 'plugin',
				'slug' => 'busy-plugin',
			),
			900
		);

		$limits = new Source_Token_Limits();
		$limits->set_limit( 'plugin:busy-plugin', 500 );
		$role_limits = new Role_Token_Limits();
		$role_limits->set_limit( 'administrator', 500 );

		$usage           = new Monthly_Usage( $this->manager );
		$monitor         = new Usage_Limit_Monitor( $usage, 1000, 80 );
		$source_enforcer = new Source_Limit_Enforcer( $usage, $this->manager, $limits, 80 );
		$role_enforcer   = new Role_Limit_Enforcer( $usage, $this->manager, $role_limits, 80 );
		$monitor->register();
		$source_enforcer->register();
		$role_enforcer->register();

		$notices = get_echo( 'do_action', array( 'admin_notices' ) );
		$this->assertStringContainsString( 'wpai-usage-limit-notice', $notices );
		$this->assertStringContainsString( 'wpai-source-limit-notice', $notices );
		$this->assertStringContainsString( 'wpai-role-limit-notice', $notices );

		( new Usage_Limits_Page( $this->manager, $usage, $monitor, $source_enforcer, array( 'limit' => 'limit_option', 'threshold' => 'threshold_option' ), $role_enforcer ) )->on_load(); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$notices = get_echo( 'do_action', array( 'admin_notices' ) );
		$this->assertStringNotContainsString( 'wpai-usage-limit-notice', $notices );
		$this->assertStringNotContainsString( 'wpai-source-limit-notice', $notices );
		$this->assertStringNotContainsString( 'wpai-role-limit-notice', $notices );
	}

	/**
	 * Role limits are included only when roles can be limited.
	 */
	public function test_settings_include_role_limits(): void {
		$this->assertNull( $this->create_page( 0 )->get_settings()['roleLimits'] );

		( new Role_Token_Limits() )->set_limit( 'author', 5000 );

		$settings = $this->create_page( 0, true )->get_settings();

		$this->assertSame( 'ai/v1/logs/role-limits', $settings['rest']['routes']['roleLimits'] );
		$this->assertSame( 5000, array_column( $settings['roleLimits']['roles'], 'limit', 'role' )['author'] );
		$this->assertArrayHasKey( 'users', $settings['roleLimits'] );
	}

	/**
	 * Only administrators get the app's root element.
	 */
	public function test_render_page_requires_manage_options(): void {
		$page = $this->create_page( 0 );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		$page->render_page();
		$this->assertSame( '', ob_get_clean() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$page->render_page();
		$this->assertStringContainsString( 'id="ai-usage-limits-root"', (string) ob_get_clean() );
	}
}
