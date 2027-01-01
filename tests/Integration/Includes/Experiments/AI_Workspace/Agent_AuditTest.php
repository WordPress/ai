<?php
/**
 * Tests for the agent audit trail.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace
 */

declare( strict_types=1 );

namespace WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace;

use ReflectionProperty;
use WP_UnitTestCase;
use WordPress\AI\Experiments\AI_Workspace\Agent_Audit;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\AI_Request_Log_Schema;
use WordPress\AI\Logging\Logging_Integration;

/**
 * Agent_Audit test case.
 *
 * @since 1.6.0
 *
 * @covers \WordPress\AI\Experiments\AI_Workspace\Agent_Audit
 */
class Agent_AuditTest extends WP_UnitTestCase {

	/**
	 * Manager the logging integration held before the test replaced it.
	 *
	 * @since 1.6.0
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager|null
	 */
	private $original_shared_manager = null;

	/**
	 * Set up test case.
	 *
	 * @since 1.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->original_shared_manager = Logging_Integration::get_log_manager();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		$this->set_shared_manager( $this->original_shared_manager );

		delete_option( 'wpai_request_logs_schema_version' );
		wp_clear_scheduled_hook( 'wpai_request_logs_cleanup' );

		parent::tearDown();
	}

	/**
	 * Replaces the manager the logging integration shares.
	 *
	 * @since 1.6.0
	 *
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager|null $manager Manager, or null for a disabled experiment.
	 */
	private function set_shared_manager( ?AI_Request_Log_Manager $manager ): void {
		$property = new ReflectionProperty( Logging_Integration::class, 'log_manager' );
		$property->setAccessible( true );
		$property->setValue( null, $manager );
	}

	/**
	 * Boots the request log table and shares a fresh manager with the integration.
	 *
	 * @since 1.6.0
	 */
	private function boot_logging(): void {
		delete_option( 'wpai_request_logs_schema_version' );

		$manager = new AI_Request_Log_Manager();
		$manager->init();

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( "DELETE FROM {$table} WHERE 1=1" ); // phpcs:ignore

		$this->set_shared_manager( $manager );
	}

	/**
	 * Returns the agent log rows written so far.
	 *
	 * @since 1.6.0
	 *
	 * @return list<array<string, mixed>> The rows, oldest first.
	 */
	private function rows(): array {
		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE type = %s ORDER BY id ASC", Agent_Audit::LOG_TYPE ), ARRAY_A ); // phpcs:ignore

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Records the hook calls made from here on.
	 *
	 * @since 1.6.0
	 *
	 * @return \ArrayObject<int, list<mixed>> The arguments of each call, in order.
	 */
	private function capture(): \ArrayObject {
		$calls = new \ArrayObject();

		add_action(
			Agent_Audit::ACTION,
			static function ( ...$args ) use ( $calls ): void {
				$calls[] = $args;
			},
			10,
			4
		);

		return $calls;
	}

	/**
	 * An event writes one agent row and fires the hook once with its operation, status, context and error.
	 *
	 * @since 1.6.0
	 */
	public function test_an_event_writes_one_row_and_fires_the_hook(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->boot_logging();
		$calls = $this->capture();

		$context = array(
			'surface'         => 'ai-workspace',
			'conversation_id' => 'c1',
		);

		Agent_Audit::record(
			array(
				'operation'     => 'ai/search-content',
				'status'        => 'error',
				'user_id'       => $user_id,
				'context'       => $context,
				'duration_ms'   => 12,
				'error_message' => 'It broke.',
			)
		);

		$this->assertSame( array( array( 'ai/search-content', 'error', $context, 'It broke.' ) ), $calls->getArrayCopy() );

		$rows = $this->rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( 'ai/search-content', $rows[0]['operation'] );
		$this->assertSame( 'error', $rows[0]['status'] );
		$this->assertSame( (string) $user_id, (string) $rows[0]['user_id'] );
		$this->assertSame( '12', (string) $rows[0]['duration_ms'] );
		$this->assertSame( 'It broke.', $rows[0]['error_message'] );
		$stored = json_decode( (string) $rows[0]['context'], true );
		$this->assertSame( 'ai', $stored['source']['slug'] );
		unset( $stored['source'] );
		$this->assertSame( $context, $stored );
	}

	/**
	 * With the AI Request Logging experiment off, the hook still fires and nothing is written.
	 *
	 * @since 1.6.0
	 */
	public function test_the_hook_fires_with_logging_off(): void {
		$this->boot_logging();
		$this->set_shared_manager( null );
		$calls = $this->capture();

		Agent_Audit::record(
			array(
				'operation' => 'proposal_created',
				'status'    => 'success',
				'context'   => array(),
			)
		);

		$this->assertCount( 1, $calls );
		$this->assertSame( '', $calls[0][3], 'An event without an error passes an empty string.' );
		$this->assertSame( array(), $this->rows() );
	}
}
