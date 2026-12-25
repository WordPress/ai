<?php
/**
 * Base class for monthly token limits that block AI requests.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

use WordPress\AI\Embeddings\Sync\Embedding_Client_Exception;
use WordPress\AiClient\Common\Exception\TokenLimitReachedException;
use WordPress\AiClient\Events\BeforeGenerateEmbeddingEvent;
use WordPress\AiClient\Events\BeforeGenerateResultEvent;

defined( 'ABSPATH' ) || exit;

/**
 * Blocks AI requests once whatever made them has exceeded its monthly token limit.
 *
 * Listens to the AI client's before-generation events, like the site-wide limit.
 * Subclasses work out what a request is limited by (a plugin or theme, or the
 * current user) and its status; this class stops the request, logs it once,
 * emails administrators once a month, and lists blocked and nearly blocked items
 * in an admin notice. Model support and credential checks are not affected.
 *
 * Usage is checked before each request, so the request that crosses a limit
 * still runs; the ones after it are blocked.
 *
 * @since x.x.x
 */
abstract class Token_Limit_Enforcer {

	/**
	 * This month's usage, shared with every other limit.
	 *
	 * @var \WordPress\AI\Logging\Monthly_Usage
	 */
	protected Monthly_Usage $usage;

	/**
	 * Log manager used to name sources and log blocked requests.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	protected AI_Request_Log_Manager $manager;

	/**
	 * Percentage of a limit at which an item is shown as close to it.
	 *
	 * @var int
	 */
	protected int $threshold;

	/**
	 * Sends the emails about blocked items.
	 *
	 * @var \WordPress\AI\Logging\Usage_Alerts
	 */
	private Usage_Alerts $alerts;

	/**
	 * Items already logged as blocked during this PHP request.
	 *
	 * @var array<string, true>
	 */
	private array $logged_blocks = array();

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Logging\Monthly_Usage          $usage         This month's usage.
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager $manager       Log manager.
	 * @param int                                          $threshold     Percentage of a limit at which to warn (1-100).
	 * @param string                                       $alerts_option Option that records which items were emailed about this month.
	 */
	public function __construct( Monthly_Usage $usage, AI_Request_Log_Manager $manager, int $threshold, string $alerts_option ) {
		$this->usage     = $usage;
		$this->manager   = $manager;
		$this->threshold = min( 100, max( 1, $threshold ) );
		$this->alerts    = new Usage_Alerts( $alerts_option );
	}

	/**
	 * Finds the limit that applies to the current request.
	 *
	 * @since x.x.x
	 *
	 * @return array{key: string, status: array<string, mixed>, context: array<string, mixed>}|null The limited item's key, its
	 *     usage status, and context to log with a blocked request; or null when no limit applies.
	 */
	abstract protected function match_request(): ?array;

	/**
	 * Whether to block a request that is over its limit. Subclasses can let it through.
	 *
	 * @since x.x.x
	 *
	 * @param array{key: string, status: array<string, mixed>, context: array<string, mixed>} $limited The matched limit.
	 * @return bool Whether to block the request.
	 */
	protected function should_enforce( array $limited ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Used by subclasses.
		return true;
	}

	/**
	 * Gets the error message the caller of a blocked request receives.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, mixed> $status Usage status.
	 * @return string
	 */
	abstract protected function get_blocked_message( array $status ): string;

	/**
	 * Gets the context value that marks a log row as blocked by this limit.
	 *
	 * @since x.x.x
	 *
	 * @return string
	 */
	abstract public function get_blocked_reason(): string;

	/**
	 * Gets the error message logged for a blocked request.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, mixed> $status Usage status.
	 * @return string
	 */
	abstract protected function get_blocked_log_message( array $status ): string;

	/**
	 * Gets the email sent the first time an item is blocked in a month.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, mixed> $status Usage status.
	 * @return array{subject: string, paragraphs: list<string>}
	 */
	abstract protected function get_block_email( array $status ): array;

	/**
	 * Gets the admin notice listing blocked items.
	 *
	 * @since x.x.x
	 *
	 * @param list<string> $names Names of the blocked items.
	 * @return string
	 */
	abstract protected function get_blocked_notice( array $names ): string;

	/**
	 * Gets the admin notice listing items close to their limit.
	 *
	 * @since x.x.x
	 *
	 * @param list<string> $names Names of the items.
	 * @return string
	 */
	abstract protected function get_warning_notice( array $names ): string;

	/**
	 * Gets the CSS class of the admin notices.
	 *
	 * @since x.x.x
	 *
	 * @return string
	 */
	abstract protected function get_notice_class(): string;

	/**
	 * Gets the key an item's status is stored under, such as a source key.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, mixed> $status Usage status.
	 * @return string
	 */
	abstract protected function get_status_key( array $status ): string;

	/**
	 * Gets the usage status of every item that has a limit.
	 *
	 * @since x.x.x
	 *
	 * @param bool $force_refresh Whether to bypass the usage cache.
	 * @return list<array<string, mixed>> Statuses, most used first.
	 */
	abstract public function get_statuses( bool $force_refresh = false ): array;

	/**
	 * Gets the limits store.
	 *
	 * @since x.x.x
	 *
	 * @return \WordPress\AI\Logging\Token_Limits
	 */
	abstract public function get_limits_store(): Token_Limits;

	/**
	 * Registers the hooks that enforce limits and show notices.
	 *
	 * Usage is kept current by the shared Monthly_Usage counter.
	 *
	 * @since x.x.x
	 */
	public function register(): void {
		// Early priority, so a blocked request is stopped before other listeners start tracking it.
		add_action( 'wp_ai_client_before_generate_result', array( $this, 'maybe_block_generation' ), 1 );
		add_action( 'wp_ai_client_before_generate_embedding', array( $this, 'maybe_block_embedding' ), 1 );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
	}

	/**
	 * Stops a generation request when the limit that applies to it has been exceeded.
	 *
	 * Core turns the exception into a `prompt_token_limit_reached` error for prompt builder callers.
	 *
	 * @since x.x.x
	 *
	 * @param object $event The before-generate event.
	 *
	 * @throws \WordPress\AiClient\Common\Exception\TokenLimitReachedException When the request is blocked.
	 */
	public function maybe_block_generation( object $event ): void {
		$status = $this->check_request( $event );

		if ( null === $status ) {
			return;
		}

		throw new TokenLimitReachedException( $this->get_blocked_message( $status ), (int) $status['limit'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Core returns this as a plain-text WP_Error message, which is escaped where it is shown.
	}

	/**
	 * Stops an embedding request when the limit that applies to it has been exceeded.
	 *
	 * Throws a provider-level sync error, so background embedding sync pauses the model and
	 * defers its content instead of using up retry attempts and failing it.
	 *
	 * @since x.x.x
	 *
	 * @param object $event The before-generate event.
	 *
	 * @throws \WordPress\AI\Embeddings\Sync\Embedding_Client_Exception When the request is blocked.
	 */
	public function maybe_block_embedding( object $event ): void {
		$status = $this->check_request( $event );

		if ( null === $status ) {
			return;
		}

		throw new Embedding_Client_Exception( esc_html( $this->get_blocked_message( $status ) ), Embedding_Client_Exception::PROVIDER ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The second argument is a class constant naming the failure type, not output.
	}

	/**
	 * Emails administrators the first time an item is blocked in a month.
	 *
	 * Uses the same filters as the site-wide limit's emails: `wpai_usage_limit_send_email`
	 * and `wpai_usage_limit_email_recipients`.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, mixed> $status The blocked item's usage status.
	 * @return bool Whether an email was sent.
	 */
	public function maybe_send_block_alert( array $status ): bool {
		$email = $this->get_block_email( $status );

		return $this->alerts->send( array( $this->get_status_key( $status ) ), $email['subject'], $email['paragraphs'], $status );
	}

	/**
	 * Lists items at or over their limit, or close to it, to administrators.
	 *
	 * @since x.x.x
	 */
	public function render_admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		[ $blocked, $warning ] = $this->get_notice_names();

		if ( array() !== $blocked ) {
			Usage_Alerts::render_notice( $this->get_blocked_notice( $blocked ), 'error', $this->get_notice_class() );
		}

		if ( array() === $warning ) {
			return;
		}

		Usage_Alerts::render_notice( $this->get_warning_notice( $warning ), 'warning', $this->get_notice_class() );
	}

	/**
	 * Gets the names of blocked items, and of items close to their limit, for the admin notices.
	 *
	 * @since x.x.x
	 *
	 * @return array{0: list<string>, 1: list<string>} Blocked names, then names close to their limit.
	 */
	protected function get_notice_names(): array {
		$blocked = array();
		$warning = array();

		foreach ( $this->get_statuses() as $status ) {
			if ( Usage_Limit_Monitor::STATE_EXCEEDED === $status['state'] ) {
				$blocked[] = (string) $status['name'];
			} elseif ( Usage_Limit_Monitor::STATE_WARNING === $status['state'] ) {
				$warning[] = (string) $status['name'];
			}
		}

		return array( $blocked, $warning );
	}

	/**
	 * Works out the usage state of an item with a limit.
	 *
	 * @since x.x.x
	 *
	 * @param int $used  Tokens used this month.
	 * @param int $limit Monthly token limit.
	 * @return string One of the Usage_Limit_Monitor::STATE_* constants.
	 */
	protected function get_state( int $used, int $limit ): string {
		return Usage_Limit_Monitor::evaluate( $used, $limit, $this->threshold )['state'];
	}

	/**
	 * Adds the usage, percentage and state to an item's status.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, mixed> $item  The item's identifying fields, such as its key and name.
	 * @param int                  $limit Monthly token limit.
	 * @param int                  $used  Tokens used this month.
	 * @return array<string, mixed> Status.
	 */
	protected function build_status( array $item, int $limit, int $used ): array {
		return array_merge(
			$item,
			array(
				'limit' => $limit,
				'used'  => $used,
			),
			Usage_Limit_Monitor::evaluate( $used, $limit, $this->threshold )
		);
	}

	/**
	 * Sorts statuses by how much of their limit they used, most first.
	 *
	 * @since x.x.x
	 *
	 * @param list<array<string, mixed>> $statuses Statuses.
	 * @return list<array<string, mixed>> Sorted statuses.
	 */
	protected function sort_statuses( array $statuses ): array {
		usort(
			$statuses,
			function ( array $a, array $b ): int {
				return array( $b['percent'], $this->get_status_key( $a ) ) <=> array( $a['percent'], $this->get_status_key( $b ) );
			}
		);

		return $statuses;
	}

	/**
	 * Checks whether the limit that applies to a request has been exceeded, and logs and reports the block if so.
	 *
	 * @param object $event The before-generate event.
	 * @return array<string, mixed>|null The blocked item's usage status, or null when the request may run.
	 */
	private function check_request( object $event ): ?array {
		$limited = $this->match_request();

		if ( null === $limited || Usage_Limit_Monitor::STATE_EXCEEDED !== $limited['status']['state'] || ! $this->should_enforce( $limited ) ) {
			return null;
		}

		// Log one row per item per PHP request, so a feature that retries or loops is not logged many times.
		if ( ! isset( $this->logged_blocks[ $limited['key'] ] ) ) {
			$this->logged_blocks[ $limited['key'] ] = true;
			$this->log_blocked_request( $limited, $event );
			$this->maybe_send_block_alert( $limited['status'] );
		}

		return $limited['status'];
	}

	/**
	 * Logs a blocked request as a failure.
	 *
	 * @param array{key: string, status: array<string, mixed>, context: array<string, mixed>} $limited The matched limit.
	 * @param object                                                                          $event   The before-generate event.
	 */
	private function log_blocked_request( array $limited, object $event ): void {
		$row = array(
			'type'          => 'ai_client',
			'operation'     => 'blocked',
			'status'        => 'error',
			'error_message' => $this->get_blocked_log_message( $limited['status'] ),
			'user_id'       => get_current_user_id(),
			'context'       => array_merge(
				$limited['context'],
				array(
					'blocked_by' => $this->get_blocked_reason(),
					'limit'      => $limited['status']['limit'],
					'used'       => $limited['status']['used'],
				)
			),
		);

		if ( $event instanceof BeforeGenerateResultEvent || $event instanceof BeforeGenerateEmbeddingEvent ) {
			$model      = $event->getModel();
			$capability = $event->getCapability();

			$row['provider'] = $model->providerMetadata()->getId();
			$row['model']    = $model->metadata()->getId();

			if ( null !== $capability ) {
				$row['operation'] = 'blocked:' . (string) $capability;
			}
		}

		$this->manager->log( $row );
	}
}
