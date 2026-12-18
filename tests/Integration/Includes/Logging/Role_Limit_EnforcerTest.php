<?php
/**
 * Integration tests for Role_Limit_Enforcer.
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
use WordPress\AI\Logging\Role_Limit_Enforcer;
use WordPress\AI\Logging\Role_Token_Limits;
use WordPress\AI\Logging\Source_Limit_Enforcer;
use WordPress\AI\Logging\Source_Token_Limits;
use WordPress\AI\Logging\Usage_Limit_Monitor;
use WordPress\AiClient\Common\Exception\TokenLimitReachedException;
use WordPress\AiClient\Events\BeforeGenerateEmbeddingEvent;
use WordPress\AiClient\Events\BeforeGenerateResultEvent;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;

/**
 * Role_Limit_Enforcer test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Logging\Role_Limit_Enforcer
 * @covers \WordPress\AI\Logging\Token_Limit_Enforcer
 */
class Role_Limit_EnforcerTest extends WP_UnitTestCase {

	/**
	 * Log manager backed by the real request log table.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * This month's usage.
	 *
	 * @var \WordPress\AI\Logging\Monthly_Usage
	 */
	private Monthly_Usage $usage;

	/**
	 * Limits store.
	 *
	 * @var \WordPress\AI\Logging\Role_Token_Limits
	 */
	private Role_Token_Limits $limits;

	/**
	 * Detector that reports a fixed source.
	 *
	 * @var \WordPress\AI\Logging\Request_Source_Detector
	 */
	private Request_Source_Detector $detector;

	/**
	 * Enforcer under test.
	 *
	 * @var \WordPress\AI\Logging\Role_Limit_Enforcer
	 */
	private Role_Limit_Enforcer $enforcer;

	/**
	 * An author.
	 *
	 * @var int
	 */
	private int $author;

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

		delete_option( Role_Token_Limits::OPTION );
		delete_option( Source_Token_Limits::OPTION );
		delete_option( Role_Limit_Enforcer::ALERTS_OPTION );
		Monthly_Usage::flush();

		$this->emails = array();
		add_filter( 'pre_wp_mail', array( $this, 'capture_email' ), 10, 2 );

		$this->detector = new class() extends Request_Source_Detector {
			/**
			 * {@inheritDoc}
			 *
			 * @param bool $skip_hook_dispatch Unused.
			 */
			public function detect( bool $skip_hook_dispatch = false ): ?array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
				return array(
					'type' => 'plugin',
					'slug' => 'chatty-plugin',
					'name' => 'chatty-plugin',
					'file' => 'chatty-plugin/chatty-plugin.php',
				);
			}
		};

		$this->limits   = new Role_Token_Limits();
		$this->enforcer = new Role_Limit_Enforcer( $this->usage, $this->manager, $this->limits, 80, $this->detector );
		$this->author   = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Ada Author',
			)
		);
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		remove_all_filters( 'wpai_enforce_role_limits' );
		remove_all_filters( 'wpai_user_token_limit' );
		remove_filter( 'pre_wp_mail', array( $this, 'capture_email' ) );
		delete_option( Role_Token_Limits::OPTION );
		delete_option( Source_Token_Limits::OPTION );
		delete_option( Role_Limit_Enforcer::ALERTS_OPTION );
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
	 * Logs a request for a user.
	 *
	 * @param int $user_id User ID.
	 * @param int $tokens  Total tokens.
	 */
	private function log_tokens( int $user_id, int $tokens ): void {
		$this->manager->log(
			array(
				'type'          => 'ai_client',
				'operation'     => 'openai:completions',
				'tokens_input'  => $tokens,
				'tokens_output' => 0,
				'status'        => 'success',
				'user_id'       => $user_id,
			)
		);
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
	 * Fires the before-generate action the way core does, with the given enforcers listening.
	 *
	 * @param list<\WordPress\AI\Logging\Token_Limit_Enforcer>|null $enforcers Enforcers to register, in order. Defaults to the one under test.
	 * @return string|null The block message, or null when the request was let through.
	 */
	private function generate( ?array $enforcers = null ): ?string {
		$enforcers = $enforcers ?? array( $this->enforcer );

		foreach ( $enforcers as $enforcer ) {
			$enforcer->register();
		}

		try {
			do_action( 'wp_ai_client_before_generate_result', new BeforeGenerateResultEvent( array(), $this->get_model(), CapabilityEnum::textGeneration() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		} catch ( TokenLimitReachedException $e ) {
			return $e->getMessage();
		} finally {
			foreach ( $enforcers as $enforcer ) {
				remove_action( 'wp_ai_client_before_generate_result', array( $enforcer, 'maybe_block_generation' ), 1 );
				remove_action( 'wp_ai_client_before_generate_embedding', array( $enforcer, 'maybe_block_embedding' ), 1 );
				remove_action( 'admin_notices', array( $enforcer, 'render_admin_notice' ) );
			}
		}

		return null;
	}

	/**
	 * Gets the rows logged as blocked by a role limit.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function get_blocked_rows(): array {
		$rows = $this->manager->get_logs( array( 'status' => 'error' ) )['items'] ?? array();

		return array_values(
			array_filter(
				$rows,
				static function ( array $row ): bool {
					return Role_Limit_Enforcer::BLOCKED_REASON === ( $row['context']['blocked_by'] ?? null );
				}
			)
		);
	}

	/**
	 * A user under their role's limit is allowed; at the limit they are blocked with an error and the request is logged.
	 */
	public function test_blocks_user_at_role_limit(): void {
		$this->limits->set_limit( 'author', 1000 );
		wp_set_current_user( $this->author );

		$this->log_tokens( $this->author, 999 );
		$this->assertNull( $this->generate() );

		$this->log_tokens( $this->author, 1 );
		Monthly_Usage::flush();

		$message = $this->generate();
		$this->assertIsString( $message );
		$this->assertStringContainsString( 'You have exceeded the monthly AI limit of 1,000 tokens for your role', $message );

		$blocked = $this->get_blocked_rows();
		$this->assertCount( 1, $blocked );
		$this->assertSame( 'blocked:text_generation', $blocked[0]['operation'] );
		$this->assertSame( (int) $this->author, (int) $blocked[0]['user_id'] );
		$this->assertSame( 1000, $blocked[0]['context']['limit'] );
		$this->assertSame( 'chatty-plugin', $blocked[0]['context']['source']['slug'], 'The blocked row keeps the request source.' );
		$this->assertStringContainsString( 'Ada Author exceeded their monthly token limit', (string) $blocked[0]['error_message'] );
	}

	/**
	 * The limit is per user: another author's usage does not count.
	 */
	public function test_limit_is_per_user(): void {
		$this->limits->set_limit( 'author', 1000 );
		$other = self::factory()->user->create( array( 'role' => 'author' ) );

		$this->log_tokens( $other, 5000 );
		wp_set_current_user( $this->author );

		$this->assertNull( $this->generate() );
	}

	/**
	 * Requests without a logged-in user and users in roles without a limit are never blocked.
	 */
	public function test_does_not_block_logged_out_or_unlimited_users(): void {
		$this->limits->set_limit( 'author', 10 );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->log_tokens( $editor, 5000 );
		$this->log_tokens( 0, 5000 );

		wp_set_current_user( 0 );
		$this->assertNull( $this->generate() );

		wp_set_current_user( $editor );
		$this->assertNull( $this->generate() );
	}

	/**
	 * The filters can let a request through or raise one user's limit.
	 */
	public function test_filters_can_allow_request(): void {
		$this->limits->set_limit( 'author', 100 );
		$this->log_tokens( $this->author, 100 );
		wp_set_current_user( $this->author );

		add_filter( 'wpai_enforce_role_limits', '__return_false' );
		$this->assertNull( $this->generate() );
		remove_all_filters( 'wpai_enforce_role_limits' );

		add_filter(
			'wpai_user_token_limit',
			static function (): int {
				return 500;
			}
		);
		$this->assertNull( $this->generate() );
		$this->assertSame( array(), $this->get_blocked_rows() );
	}

	/**
	 * A blocked user is logged once per request and emailed about once a month.
	 */
	public function test_block_is_logged_and_emailed_once(): void {
		$this->limits->set_limit( 'author', 100 );
		$this->log_tokens( $this->author, 150 );
		wp_set_current_user( $this->author );

		$this->assertNotNull( $this->generate() );
		$this->assertNotNull( $this->generate() );

		$this->assertCount( 1, $this->get_blocked_rows() );
		$this->assertCount( 1, $this->emails );
		$this->assertStringContainsString( 'AI requests from Ada Author are paused', (string) $this->emails[0]['subject'] );
		$this->assertStringContainsString( 'limit of 100 tokens for their role', (string) $this->emails[0]['message'] );

		$this->assertFalse( $this->enforcer->maybe_send_block_alert( $this->enforcer->get_statuses()[0] ) );
	}

	/**
	 * Embedding requests are blocked with a provider error, which sync defers instead of failing.
	 */
	public function test_blocks_embeddings_with_a_provider_error(): void {
		$this->limits->set_limit( 'author', 100 );
		$this->log_tokens( $this->author, 100 );
		wp_set_current_user( $this->author );

		try {
			$this->enforcer->maybe_block_embedding( new BeforeGenerateEmbeddingEvent( array(), $this->get_model(), CapabilityEnum::embeddingGeneration() ) );
			$this->fail( 'The embedding request should have been blocked.' );
		} catch ( Embedding_Client_Exception $e ) {
			$this->assertSame( Embedding_Client_Exception::PROVIDER, Embedding_Client::classify( $e ) );
			$this->assertStringContainsString( 'monthly AI limit of 100 tokens for your role', $e->getMessage() );
		}

		$this->assertSame( 'blocked:embedding_generation', $this->get_blocked_rows()[0]['operation'] );
	}

	/**
	 * With the role limit registered first, as the experiment does, a user over both limits hears about their own.
	 */
	public function test_user_block_is_reported_before_source_block(): void {
		$source_limits = new Source_Token_Limits();
		$source_limits->set_limit( 'plugin:chatty-plugin', 10 );
		$source_enforcer = new Source_Limit_Enforcer( $this->usage, $this->manager, $source_limits, 80, $this->detector );

		$this->limits->set_limit( 'author', 100 );
		wp_set_current_user( $this->author );
		$this->manager->log(
			array(
				'type'          => 'ai_client',
				'operation'     => 'openai:completions',
				'tokens_input'  => 150,
				'tokens_output' => 0,
				'status'        => 'success',
				'user_id'       => $this->author,
				'context'       => array( 'source' => $this->detector->detect() ),
			)
		);

		$message = $this->generate( array( $this->enforcer, $source_enforcer ) );

		$this->assertIsString( $message );
		$this->assertStringContainsString( 'for your role', $message );
		$this->assertCount( 1, $this->get_blocked_rows() );
	}

	/**
	 * Statuses list only users with a limit; the overview lists every role and the top users.
	 */
	public function test_statuses_and_overview(): void {
		$this->limits->set_limit( 'author', 1000 );
		$editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Eve Editor',
			)
		);

		$this->log_tokens( $this->author, 850 );
		$this->log_tokens( $editor, 5000 );

		$statuses = $this->enforcer->get_statuses( true );
		$this->assertCount( 1, $statuses );
		$this->assertSame( (int) $this->author, $statuses[0]['user_id'] );
		$this->assertSame( 'Ada Author', $statuses[0]['name'] );
		$this->assertSame( array( 'Author' ), $statuses[0]['roles'] );
		$this->assertSame( 85, $statuses[0]['percent'] );
		$this->assertSame( Usage_Limit_Monitor::STATE_WARNING, $statuses[0]['state'] );

		$overview = $this->enforcer->get_overview();
		$roles    = array_column( $overview['roles'], 'limit', 'role' );
		$this->assertSame( 1000, $roles['author'] );
		$this->assertSame( 0, $roles['editor'] );
		$this->assertSame( array( 'Eve Editor', 'Ada Author' ), array_column( $overview['users'], 'name' ), 'Top users are sorted by tokens.' );
		$this->assertSame( 0, $overview['users'][0]['limit'] );
	}

	/**
	 * Administrators see blocked and nearly blocked users.
	 */
	public function test_admin_notice(): void {
		$this->limits->set_limit( 'author', 1000 );
		$this->limits->set_limit( 'contributor', 100 );
		$contributor = self::factory()->user->create(
			array(
				'role'         => 'contributor',
				'display_name' => 'Cy Contributor',
			)
		);
		$this->log_tokens( $this->author, 900 );
		$this->log_tokens( $contributor, 100 );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		$this->enforcer->render_admin_notice();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'AI requests from Cy Contributor are blocked', $output );
		$this->assertStringContainsString( 'Ada Author has used 80% or more', $output );
		$this->assertStringContainsString( 'wpai-role-limit-notice', $output );
	}

}
