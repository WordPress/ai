<?php
/**
 * Integration tests for Source_Limit_Enforcer.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Logging
 */

namespace WordPress\AI\Tests\Integration\Includes\Logging;

use WP_UnitTestCase;
use WordPress\AI\Embeddings\Sync\Embedding_Client;
use WordPress\AI\Embeddings\Sync\Embedding_Client_Exception;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\AI_Request_Log_Schema;
use WordPress\AI\Logging\Monthly_Usage;
use WordPress\AI\Logging\Request_Source_Detector;
use WordPress\AI\Logging\Source_Limit_Enforcer;
use WordPress\AI\Logging\Source_Token_Limits;
use WordPress\AI\Logging\Usage_Limit_Monitor;
use WordPress\AI\Logging\Usage_Month;
use WordPress\AiClient\Common\Exception\TokenLimitReachedException;
use WordPress\AiClient\Events\BeforeGenerateEmbeddingEvent;
use WordPress\AiClient\Events\BeforeGenerateResultEvent;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;

/**
 * Source_Limit_Enforcer test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Logging\Source_Limit_Enforcer
 * @covers \WordPress\AI\Logging\Usage_Month
 */
class Source_Limit_EnforcerTest extends WP_UnitTestCase {

	/**
	 * Source key for the default source.
	 */
	private const SOURCE_KEY = 'plugin:chatty-plugin';

	/**
	 * Log manager backed by the real request log table.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * This month's usage, shared with the site-wide limit.
	 *
	 * @var \WordPress\AI\Logging\Monthly_Usage
	 */
	private Monthly_Usage $usage;

	/**
	 * Limits store.
	 *
	 * @var \WordPress\AI\Logging\Source_Token_Limits
	 */
	private Source_Token_Limits $limits;

	/**
	 * Detector that reports a fixed source.
	 *
	 * @var \WordPress\AI\Logging\Request_Source_Detector
	 */
	private Request_Source_Detector $detector;

	/**
	 * Enforcer under test.
	 *
	 * @var \WordPress\AI\Logging\Source_Limit_Enforcer
	 */
	private Source_Limit_Enforcer $enforcer;

	/**
	 * Emails captured from wp_mail().
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $emails = array();

	/**
	 * Set up test case.
	 */
	protected function setUp(): void {
		parent::setUp();

		delete_option( 'wpai_request_logs_schema_version' );

		$this->manager = new AI_Request_Log_Manager();
		$this->manager->init();
		$this->usage = new Monthly_Usage( $this->manager );

		global $wpdb;
		$table = $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME;
		$wpdb->query( "DELETE FROM {$table} WHERE 1=1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		delete_option( Source_Token_Limits::OPTION );
		Monthly_Usage::flush();
		delete_option( Source_Limit_Enforcer::ALERTS_OPTION );

		$this->emails = array();
		add_filter( 'pre_wp_mail', array( $this, 'capture_email' ), 10, 2 );

		$this->detector = new class() extends Request_Source_Detector {
			/**
			 * Source to report.
			 *
			 * @var array<string, string>|null
			 */
			public ?array $source = null;

			/**
			 * {@inheritDoc}
			 *
			 * @param bool $skip_hook_dispatch Unused.
			 */
			public function detect( bool $skip_hook_dispatch = false ): ?array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
				return $this->source;
			}
		};

		$this->detector->source = self::source();

		$this->limits   = new Source_Token_Limits();
		$this->enforcer = new Source_Limit_Enforcer( $this->usage, $this->manager, $this->limits, 80, $this->detector );
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		remove_all_filters( 'wpai_enforce_source_limits' );
		remove_all_filters( 'wpai_usage_limit_send_email' );
		remove_all_filters( 'wpai_usage_limit_email_recipients' );
		remove_filter( 'pre_wp_mail', array( $this, 'capture_email' ) );
		delete_option( Source_Limit_Enforcer::ALERTS_OPTION );
		delete_option( Source_Token_Limits::OPTION );
		Monthly_Usage::flush();
		delete_option( 'wpai_request_logs_schema_version' );
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Records an email instead of sending it.
	 *
	 * @param bool|null            $short_circuit Short-circuit value.
	 * @param array<string, mixed> $atts          Email arguments.
	 * @return bool
	 */
	public function capture_email( $short_circuit, array $atts ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		$this->emails[] = $atts;

		return true;
	}

	/**
	 * Gets the source the stub detector reports by default.
	 *
	 * @return array<string, string>
	 */
	private static function source(): array {
		return array(
			'type' => 'plugin',
			'slug' => 'chatty-plugin',
			'name' => 'chatty-plugin',
			'file' => 'chatty-plugin/chatty-plugin.php',
		);
	}

	/**
	 * Logs a request from the given source.
	 *
	 * @param int                        $tokens Total tokens.
	 * @param array<string, string>|null $source Source, or null for the default.
	 * @return string Log ID.
	 */
	private function log_tokens( int $tokens, ?array $source = null ): string {
		$log_id = $this->manager->log(
			array(
				'type'          => 'ai_client',
				'operation'     => 'openai:completions',
				'provider'      => 'openai',
				'tokens_input'  => $tokens,
				'tokens_output' => 0,
				'status'        => 'success',
				'context'       => array( 'source' => $source ?? self::source() ),
			)
		);

		$this->assertIsString( $log_id );

		return $log_id;
	}

	/**
	 * Builds a model whose provider and ID end up in the blocked row.
	 *
	 * @return \WordPress\AiClient\Providers\Models\Contracts\ModelInterface
	 */
	private function get_model(): ModelInterface {
		$model = $this->createMock( ModelInterface::class );
		$model->method( 'providerMetadata' )->willReturn( new ProviderMetadata( 'openai', 'OpenAI', ProviderTypeEnum::cloud() ) );
		$model->method( 'metadata' )->willReturn( new ModelMetadata( 'gpt-test', 'GPT Test', array(), array() ) );

		return $model;
	}

	/**
	 * Runs the generation check the way core does, through the before-generate action.
	 *
	 * @return string|null The block message, or null when the request was let through.
	 */
	private function generate(): ?string {
		$this->enforcer->register();

		try {
			do_action( 'wp_ai_client_before_generate_result', new BeforeGenerateResultEvent( array(), $this->get_model(), CapabilityEnum::textGeneration() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		} catch ( TokenLimitReachedException $e ) {
			return $e->getMessage();
		} finally {
			remove_action( 'wp_ai_client_before_generate_result', array( $this->enforcer, 'maybe_block_generation' ), 1 );
			remove_action( 'wp_ai_client_before_generate_embedding', array( $this->enforcer, 'maybe_block_embedding' ), 1 );
			remove_action( 'admin_notices', array( $this->enforcer, 'render_admin_notice' ) );
		}

		return null;
	}

	/**
	 * Gets the rows logged as blocked by a source limit.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function get_blocked_rows(): array {
		$rows = $this->manager->get_logs( array( 'status' => 'error' ) )['items'] ?? array();

		return array_values(
			array_filter(
				$rows,
				static function ( array $row ): bool {
					return Source_Limit_Enforcer::BLOCKED_REASON === ( $row['context']['blocked_by'] ?? null );
				}
			)
		);
	}

	/**
	 * Nothing is blocked when no source has a limit.
	 */
	public function test_does_not_block_without_limits(): void {
		$this->log_tokens( 1000000 );

		$this->assertNull( $this->generate() );
		$this->assertSame( array(), $this->get_blocked_rows() );
	}

	/**
	 * A source under its limit is allowed.
	 */
	public function test_allows_source_under_limit(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 1000 );
		$this->log_tokens( 999 );

		$this->assertNull( $this->generate() );
	}

	/**
	 * A source at its limit is blocked with an error that names it, and the blocked request is logged.
	 */
	public function test_blocks_source_at_limit_and_logs_it(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 1000 );
		$this->log_tokens( 1000 );

		$message = $this->generate();

		$this->assertIsString( $message );
		$this->assertStringContainsString( 'chatty-plugin has exceeded its monthly AI limit of 1,000 tokens', $message );

		$blocked = $this->get_blocked_rows();
		$this->assertCount( 1, $blocked );
		$this->assertSame( 'blocked:text_generation', $blocked[0]['operation'] );
		$this->assertSame( 'openai', $blocked[0]['provider'] );
		$this->assertSame( 'gpt-test', $blocked[0]['model'] );
		$this->assertSame( 1000, $blocked[0]['context']['limit'] );
		$this->assertSame( 1000, $blocked[0]['context']['used'] );
		$this->assertSame( 'chatty-plugin', $blocked[0]['context']['source']['slug'] );
		$this->assertStringContainsString( 'monthly token limit', (string) $blocked[0]['error_message'] );
	}

	/**
	 * Embedding requests are blocked with a provider error, which sync defers instead of failing.
	 */
	public function test_blocks_embeddings_with_a_provider_error(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 100 );
		$this->log_tokens( 100 );

		try {
			$this->enforcer->maybe_block_embedding( new BeforeGenerateEmbeddingEvent( array(), $this->get_model(), CapabilityEnum::embeddingGeneration() ) );
			$this->fail( 'The embedding request should have been blocked.' );
		} catch ( Embedding_Client_Exception $e ) {
			$this->assertSame( Embedding_Client_Exception::PROVIDER, Embedding_Client::classify( $e ) );
			$this->assertStringContainsString( 'chatty-plugin has exceeded its monthly AI limit', $e->getMessage() );
		}

		$blocked = $this->get_blocked_rows();
		$this->assertCount( 1, $blocked );
		$this->assertSame( 'blocked:embedding_generation', $blocked[0]['operation'] );
	}

	/**
	 * Embedding requests from a source under its limit are let through.
	 */
	public function test_allows_embeddings_under_limit(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 100 );
		$this->log_tokens( 99 );

		$this->enforcer->maybe_block_embedding( new BeforeGenerateEmbeddingEvent( array(), $this->get_model(), CapabilityEnum::embeddingGeneration() ) );

		$this->assertSame( array(), $this->get_blocked_rows() );
	}

	/**
	 * Other sources keep working when one source is over its limit.
	 */
	public function test_only_blocks_the_source_over_its_limit(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 1000 );
		$this->log_tokens( 5000 );

		$this->detector->source = array(
			'type' => 'theme',
			'slug' => 'quiet-theme',
			'name' => 'Quiet Theme',
			'file' => 'quiet-theme/functions.php',
		);

		$this->assertNull( $this->generate() );
	}

	/**
	 * Requests without a detected source are never blocked.
	 */
	public function test_does_not_block_unknown_source(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 1 );
		$this->log_tokens( 10 );
		$this->detector->source = null;

		$this->assertNull( $this->generate() );
	}

	/**
	 * The `wpai_enforce_source_limits` filter can let a request through.
	 */
	public function test_enforce_filter_can_allow_request(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 1000 );
		$this->log_tokens( 2000 );

		$seen = null;
		add_filter(
			'wpai_enforce_source_limits',
			static function ( bool $enforce, array $source, array $status ) use ( &$seen ): bool {
				$seen = array( $source, $status );

				return false;
			},
			10,
			3
		);

		$this->assertNull( $this->generate() );
		$this->assertSame( 'chatty-plugin', $seen[0]['slug'] );
		$this->assertSame( Usage_Limit_Monitor::STATE_EXCEEDED, $seen[1]['state'] );
		$this->assertSame( array(), $this->get_blocked_rows() );
	}

	/**
	 * Usage from before this month does not count.
	 */
	public function test_ignores_usage_from_previous_months(): void {
		global $wpdb;

		$this->limits->set_limit( self::SOURCE_KEY, 1000 );

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME,
			array(
				'log_id'       => wp_generate_uuid4(),
				'timestamp'    => gmdate( 'Y-m-d H:i:s', strtotime( Usage_Month::start_gmt() . ' UTC' ) - HOUR_IN_SECONDS ),
				'type'         => 'ai_client',
				'operation'    => 'openai:completions',
				'status'       => 'success',
				'tokens_total' => 5000,
				'source'       => self::SOURCE_KEY,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		$this->assertSame( 0, $this->usage->get_by_source( true )[ self::SOURCE_KEY ] ?? 0 );
		$this->assertNull( $this->generate() );
	}

	/**
	 * Newly logged requests are added to the cached usage without a recount.
	 */
	public function test_logged_requests_update_cached_usage(): void {
		$this->usage->register();
		$this->limits->set_limit( self::SOURCE_KEY, 1000 );

		$this->assertSame( array(), $this->usage->get_by_source( true ) );

		$this->log_tokens( 600 );
		$this->log_tokens( 400 );

		$this->assertSame( 1000, $this->usage->get_by_source()[ self::SOURCE_KEY ] );
		$this->assertSame( 1000, get_transient( Monthly_Usage::TRANSIENT )['by_source'][ self::SOURCE_KEY ] );
		$this->assertNotNull( $this->generate() );
	}

	/**
	 * Deleting logs clears the cached usage so a source is unblocked straight away.
	 */
	public function test_deleting_logs_clears_cached_usage(): void {
		$this->usage->register();
		$this->limits->set_limit( self::SOURCE_KEY, 100 );
		$this->log_tokens( 100 );

		$this->assertSame( 100, $this->usage->get_by_source()[ self::SOURCE_KEY ] );

		$this->manager->purge_all_logs();

		$this->assertFalse( get_transient( Monthly_Usage::TRANSIENT ) );

		$enforcer = new Source_Limit_Enforcer( $this->usage, $this->manager, $this->limits, 80, $this->detector );
		$this->enforcer = $enforcer;
		$this->assertNull( $this->generate() );
	}

	/**
	 * Statuses cover every limited source, most used first.
	 */
	public function test_get_statuses(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 1000 );
		$this->limits->set_limit( 'theme:quiet-theme', 1000 );
		$this->limits->set_limit( 'core:wordpress', 1000 ); // phpcs:ignore WordPress.WP.CapitalPDangit -- Source key.

		$this->log_tokens( 1200 );
		$this->log_tokens(
			850,
			array(
				'type' => 'theme',
				'slug' => 'quiet-theme',
			)
		);

		$statuses = $this->enforcer->get_statuses( true );

		$this->assertSame( array( self::SOURCE_KEY, 'theme:quiet-theme', 'core:wordpress' ), array_column( $statuses, 'source' ) ); // phpcs:ignore WordPress.WP.CapitalPDangit -- Source key.
		$this->assertSame( array( Usage_Limit_Monitor::STATE_EXCEEDED, Usage_Limit_Monitor::STATE_WARNING, Usage_Limit_Monitor::STATE_OK ), array_column( $statuses, 'state' ) );
		$this->assertSame( array( 120, 85, 0 ), array_column( $statuses, 'percent' ) );
		$this->assertSame( 'WordPress Core', $statuses[2]['name'] );
		$this->assertSame( 'plugin', $statuses[0]['type'] );
	}

	/**
	 * Administrators see which sources are blocked and which are close.
	 */
	public function test_admin_notice_lists_blocked_and_warning_sources(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 1000 );
		$this->limits->set_limit( 'theme:quiet-theme', 1000 );
		$this->log_tokens( 1000 );
		$this->log_tokens(
			900,
			array(
				'type' => 'theme',
				'slug' => 'quiet-theme',
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$output = get_echo( array( $this->enforcer, 'render_admin_notice' ) );

		$this->assertStringContainsString( 'notice-error', $output );
		$this->assertStringContainsString( 'AI requests from chatty-plugin are blocked until', $output );
		$this->assertStringContainsString( 'notice-warning', $output );
		$this->assertStringContainsString( 'quiet-theme has used 80% or more', $output );
		$this->assertStringContainsString( 'page=ai-usage-limits', $output );
	}

	/**
	 * Users who cannot manage options see no notice.
	 */
	public function test_admin_notice_hidden_from_non_admins(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 10 );
		$this->log_tokens( 100 );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( '', get_echo( array( $this->enforcer, 'render_admin_notice' ) ) );
	}

	/**
	 * A source blocked several times in one PHP request is logged once.
	 */
	public function test_logs_one_blocked_row_per_source_per_request(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 100 );
		$this->log_tokens( 100 );

		$this->assertNotNull( $this->generate() );
		$this->assertNotNull( $this->generate() );

		$this->assertCount( 1, $this->get_blocked_rows() );
	}

	/**
	 * Administrators get one email per blocked source per month.
	 */
	public function test_emails_once_per_source_per_month(): void {
		$this->usage->register();
		$this->limits->set_limit( self::SOURCE_KEY, 100 );
		$this->log_tokens( 100 );

		$this->assertNotNull( $this->generate() );
		$this->assertCount( 1, $this->emails );
		$this->assertSame( get_option( 'admin_email' ), $this->emails[0]['to'] );
		$this->assertStringContainsString( 'AI requests from chatty-plugin are paused', $this->emails[0]['subject'] );
		$this->assertStringContainsString( 'exceeding its monthly limit of 100 tokens', $this->emails[0]['message'] );
		$this->assertStringContainsString( 'page=ai-usage-limits', $this->emails[0]['message'] );

		// A later PHP request blocks again, but the email is not repeated.
		$enforcer = new Source_Limit_Enforcer( $this->usage, $this->manager, $this->limits, 80, $this->detector );
		$this->enforcer = $enforcer;
		$this->assertNotNull( $this->generate() );
		$this->assertCount( 1, $this->emails );

		// A different source gets its own email.
		$this->limits->set_limit( 'theme:quiet-theme', 10 );
		$this->detector->source = array(
			'type' => 'theme',
			'slug' => 'quiet-theme',
			'name' => 'Quiet Theme',
			'file' => 'quiet-theme/functions.php',
		);
		$this->log_tokens( 10, $this->detector->source );
		$this->assertNotNull( $this->generate() );
		$this->assertCount( 2, $this->emails );
		$this->assertStringContainsString( 'quiet-theme', $this->emails[1]['subject'] );
	}

	/**
	 * An alert recorded for last month does not stop this month's email.
	 */
	public function test_emails_again_in_a_new_month(): void {
		update_option(
			Source_Limit_Enforcer::ALERTS_OPTION,
			array(
				'month' => '2000-01',
				'sent'  => array( self::SOURCE_KEY ),
			)
		);

		$this->limits->set_limit( self::SOURCE_KEY, 100 );
		$this->log_tokens( 100 );

		$this->assertNotNull( $this->generate() );
		$this->assertCount( 1, $this->emails );
		$this->assertSame( Usage_Month::key(), get_option( Source_Limit_Enforcer::ALERTS_OPTION )['month'] );
	}

	/**
	 * The email can be turned off or sent to other recipients.
	 */
	public function test_email_filters(): void {
		$this->limits->set_limit( self::SOURCE_KEY, 100 );
		$this->log_tokens( 100 );

		add_filter( 'wpai_usage_limit_send_email', '__return_false' );
		$this->assertFalse( $this->enforcer->maybe_send_block_alert( $this->enforcer->get_statuses()[0] ) );
		$this->assertCount( 0, $this->emails );

		delete_option( Source_Limit_Enforcer::ALERTS_OPTION );
		remove_filter( 'wpai_usage_limit_send_email', '__return_false' );
		add_filter(
			'wpai_usage_limit_email_recipients',
			static function () {
				return array( 'ops@example.com' );
			}
		);

		$this->assertTrue( $this->enforcer->maybe_send_block_alert( $this->enforcer->get_statuses()[0] ) );
		$this->assertSame( array( 'ops@example.com' ), $this->emails[0]['to'] );
	}
}
