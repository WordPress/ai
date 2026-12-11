<?php
/**
 * Integration tests for the public request logging helper.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use ReflectionProperty;
use WP_UnitTestCase;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\AI_Request_Log_Schema;
use WordPress\AI\Logging\Logging_Integration;

use function WordPress\AI\log_ai_request;

/**
 * log_ai_request() test case.
 *
 * @since 1.3.0
 *
 * @covers \WordPress\AI\log_ai_request
 */
class Log_Ai_RequestTest extends WP_UnitTestCase {

	/**
	 * Manager instance shared with the integration.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * Manager the logging integration held before this test replaced it.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager|null
	 */
	private ?AI_Request_Log_Manager $original_shared_manager = null;

	/**
	 * Set up test case.
	 *
	 * @since 1.3.0
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->original_shared_manager = Logging_Integration::get_log_manager();

		// Force schema recreation in case a prior test's TRUNCATE broke the table state.
		delete_option( 'wpai_request_logs_schema_version' );

		$this->manager = new AI_Request_Log_Manager();
		$this->manager->init();

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( "DELETE FROM {$table} WHERE 1=1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.3.0
	 */
	protected function tearDown(): void {
		// Restore whatever the integration held, rather than assuming it was empty:
		// Logging_Integration::init() will not run a second time to repopulate it.
		$this->set_shared_manager( $this->original_shared_manager );
		delete_option( 'wpai_request_logs_schema_version' );
		wp_clear_scheduled_hook( 'wpai_request_logs_cleanup' );

		parent::tearDown();
	}

	/**
	 * Sets the manager the logging integration shares.
	 *
	 * Logging_Integration::init() is guarded against running twice, so the
	 * shared manager is set directly to model both the active and inactive
	 * states of the experiment.
	 *
	 * @since 1.3.0
	 *
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager|null $manager Manager instance, or null to model a disabled experiment.
	 */
	private function set_shared_manager( ?AI_Request_Log_Manager $manager ): void {
		$property = new ReflectionProperty( Logging_Integration::class, 'log_manager' );
		$property->setAccessible( true );
		$property->setValue( null, $manager );
	}

	/**
	 * Tests that the helper returns false when logging is inactive, and writes a row when it is active.
	 *
	 * @since 1.3.0
	 */
	public function test_writes_entry_only_when_logging_is_active(): void {
		$data = array(
			'type'      => 'mcp_tool',
			'operation' => 'example-tool',
			'status'    => 'success',
		);

		$this->set_shared_manager( null );

		$this->assertFalse( log_ai_request( $data ), 'Should return false when logging is inactive.' );

		$this->set_shared_manager( $this->manager );

		$log_id = log_ai_request( $data );

		$this->assertIsString( $log_id, 'Should return the log ID when logging is active.' );

		$entry = $this->manager->get_log( $log_id );

		$this->assertIsArray( $entry, 'The entry should be stored.' );
		$this->assertSame( 'mcp_tool', $entry['type'], 'The stored type should match.' );
		$this->assertSame( 'example-tool', $entry['operation'], 'The stored operation should match.' );
	}

	/**
	 * Tests that the helper rejects an unsupported type and data missing a required field.
	 *
	 * `operation` and `status` are stored in columns that cannot be null, so an
	 * incomplete payload is refused instead of reaching the insert. Each row makes
	 * one call, so the expected incorrect usage proves that call triggered it.
	 *
	 * @since 1.3.0
	 *
	 * @dataProvider data_invalid_data
	 *
	 * @param array<string, mixed> $data Invalid log data.
	 */
	public function test_rejects_invalid_data( array $data ): void {
		$this->setExpectedIncorrectUsage( 'WordPress\AI\Logging\AI_Request_Log_Manager::log' );
		$this->set_shared_manager( $this->manager );

		$this->assertFalse( log_ai_request( $data ), 'Should reject invalid data.' );
	}

	/**
	 * Data provider for test_rejects_invalid_data().
	 *
	 * @since 1.3.0
	 *
	 * @return array<string, array{array<string, mixed>}> Test data.
	 */
	public function data_invalid_data(): array {
		return array(
			'unsupported type'       => array(
				array(
					'type'      => 'not-a-real-type',
					'operation' => 'example',
					'status'    => 'success',
				),
			),
			'missing required field' => array(
				array( 'type' => 'mcp_tool' ),
			),
		);
	}
}
