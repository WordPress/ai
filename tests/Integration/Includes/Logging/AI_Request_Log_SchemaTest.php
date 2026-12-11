<?php
/**
 * Tests for the AI_Request_Log_Schema database class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_UnitTestCase;
use WordPress\AI\Logging\AI_Request_Log_Schema;

/**
 * AI_Request_Log_Schema test case.
 *
 * @covers \WordPress\AI\Logging\AI_Request_Log_Schema
 *
 * @since 1.4.0
 */
class AI_Request_Log_SchemaTest extends WP_UnitTestCase {

	/**
	 * Schema instance under test.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Schema
	 */
	private AI_Request_Log_Schema $schema;

	/**
	 * Set up test case.
	 *
	 * @since 1.4.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->schema = new AI_Request_Log_Schema();
		$this->reset_storage();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.4.0
	 */
	public function tearDown(): void {
		$this->reset_storage();

		parent::tearDown();
	}

	/**
	 * Removes the log table and its schema version option.
	 *
	 * DDL statements (CREATE TABLE, DROP TABLE, ALTER TABLE) cause implicit transaction
	 * commits in MySQL and MariaDB, which ends the transaction opened by WP_UnitTestCase.
	 * Explicit cleanup is required before and after every test.
	 *
	 * @since 1.4.0
	 */
	private function reset_storage(): void {
		global $wpdb;

		$table_name = $this->schema->get_table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		delete_option( 'wpai_request_logs_schema_version' );
	}

	/**
	 * Invokes a private or protected method on the schema instance via reflection.
	 *
	 * @param string $method_name The method name to invoke.
	 * @param array  $args        Arguments to pass to the method.
	 * @return mixed The method return value.
	 */
	private function invoke_private_method( string $method_name, array $args = array() ) {
		$reflection = new \ReflectionClass( $this->schema );
		$method     = $reflection->getMethod( $method_name );

		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		return $method->invoke( $this->schema, ...$args );
	}

	/**
	 * Tests that maybe_upgrade_table creates the prefixed table with the expected columns
	 * and indexes, records the schema version option, and is idempotent.
	 *
	 * @since 1.4.0
	 */
	public function test_maybe_upgrade_table_creates_table_with_expected_schema(): void {
		global $wpdb;

		$table_name = $this->schema->get_table_name();

		$this->assertSame( $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME, $table_name, 'The table name should be prefixed.' );
		$this->assertFalse( $this->invoke_private_method( 'table_exists' ), 'The table should not exist before the upgrade.' );

		$this->schema->maybe_upgrade_table();

		$this->assertTrue( $this->invoke_private_method( 'table_exists' ), 'The upgrade should create the table.' );
		$this->assertSame( '1', get_option( 'wpai_request_logs_schema_version' ), 'The upgrade should record the schema version.' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}" );
		$indexes = $wpdb->get_results( "SHOW INDEX FROM {$table_name}", ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$expected_columns = array(
			'id',
			'log_id',
			'timestamp',
			'type',
			'operation',
			'provider',
			'model',
			'duration_ms',
			'tokens_input',
			'tokens_output',
			'tokens_total',
			'status',
			'error_message',
			'user_id',
			'context',
			'request_preview',
			'response_preview',
		);

		$this->assertSame( $expected_columns, $columns, 'The table should have the expected columns.' );

		$index_names = array_unique( array_column( $indexes, 'Key_name' ) );

		foreach ( array( 'PRIMARY', 'idx_timestamp', 'idx_type', 'idx_status', 'idx_user_id', 'idx_log_id', 'idx_provider', 'idx_operation', 'idx_timestamp_type_status', 'idx_timestamp_provider' ) as $index ) {
			$this->assertContains( $index, $index_names, "The table should have the {$index} index." );
		}

		$this->assertIsBool( $this->schema->has_fulltext_index(), 'has_fulltext_index() should return a boolean.' );

		// Second invocation should safely no-op without errors or duplicate schema modifications.
		$this->schema->maybe_upgrade_table();

		$this->assertTrue( $this->invoke_private_method( 'table_exists' ), 'The table should still exist after a second upgrade.' );
		$this->assertSame( '1', get_option( 'wpai_request_logs_schema_version' ), 'The schema version should be unchanged after a second upgrade.' );
	}

	/**
	 * Tests that maybe_create_table creates the table even if the version option exists.
	 *
	 * @since 1.4.0
	 */
	public function test_maybe_create_table_creates_missing_table(): void {
		update_option( 'wpai_request_logs_schema_version', '1', false );
		$this->assertFalse( $this->invoke_private_method( 'table_exists' ) );

		$this->schema->maybe_create_table();

		$this->assertTrue( $this->invoke_private_method( 'table_exists' ) );
	}

	/**
	 * Tests that maybe_create_table incrementally restores missing preview columns
	 * (via maybe_add_columns) and missing indexes (via maybe_add_indexes) on an existing table.
	 *
	 * @since 1.4.0
	 */
	public function test_maybe_create_table_restores_missing_columns_and_indexes(): void {
		global $wpdb;

		$this->schema->maybe_upgrade_table();

		$table_name = $this->schema->get_table_name();

		// Drop the preview columns and an index to simulate a legacy table schema.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table_name} DROP COLUMN response_preview" );
		$wpdb->query( "ALTER TABLE {$table_name} DROP COLUMN request_preview" );
		$wpdb->query( "ALTER TABLE {$table_name} DROP INDEX idx_provider" );
		$columns_after_drop = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}" );
		$indexes_after_drop = $wpdb->get_results( "SHOW INDEX FROM {$table_name}", ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertNotContains( 'request_preview', $columns_after_drop, 'request_preview should be dropped.' );
		$this->assertNotContains( 'response_preview', $columns_after_drop, 'response_preview should be dropped.' );
		$this->assertNotContains( 'idx_provider', array_unique( array_column( $indexes_after_drop, 'Key_name' ) ), 'idx_provider should be dropped.' );

		$this->schema->maybe_create_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$restored_columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}" );
		$restored_indexes = $wpdb->get_results( "SHOW INDEX FROM {$table_name}", ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->assertContains( 'request_preview', $restored_columns, 'request_preview should be restored.' );
		$this->assertContains( 'response_preview', $restored_columns, 'response_preview should be restored.' );
		$this->assertContains( 'idx_provider', array_unique( array_column( $restored_indexes, 'Key_name' ) ), 'idx_provider should be restored.' );
	}
}
