<?php
/**
 * Blocks AI requests from sources that exceeded their monthly token limit.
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
 * Enforces per-source monthly token limits.
 *
 * Listens to the AI client's before-generation events, works out which plugin, theme,
 * or core file is making the request, and stops it once that source has exceeded its
 * monthly token limit. Blocked requests are logged as failures so they show up on
 * the AI Request Logs screen. Model support and credential checks are not affected.
 *
 * Nothing is blocked for a source without a limit. Usage is checked before each
 * request, so the request that crosses a limit still runs; the ones after it are blocked.
 *
 * @since x.x.x
 */
class Source_Limit_Enforcer {

	/**
	 * Option that records which sources were emailed about this month.
	 */
	public const ALERTS_OPTION = 'wpai_source_limit_alerts';

	/**
	 * Context value that marks a log row as blocked by a source limit.
	 */
	public const BLOCKED_REASON = 'source_token_limit';

	/**
	 * This month's usage, shared with the site-wide limit.
	 *
	 * @var \WordPress\AI\Logging\Monthly_Usage
	 */
	private Monthly_Usage $usage;

	/**
	 * Log manager used to name sources and log blocked requests.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * Sends the emails about blocked sources.
	 *
	 * @var \WordPress\AI\Logging\Usage_Alerts
	 */
	private Usage_Alerts $alerts;

	/**
	 * Per-source limits.
	 *
	 * @var \WordPress\AI\Logging\Source_Token_Limits
	 */
	private Source_Token_Limits $limits;

	/**
	 * Detects the source of each request.
	 *
	 * @var \WordPress\AI\Logging\Request_Source_Detector
	 */
	private Request_Source_Detector $source_detector;

	/**
	 * Percentage of a limit at which a source is shown as close to it.
	 *
	 * @var int
	 */
	private int $threshold;

	/**
	 * Sources already logged as blocked during this PHP request.
	 *
	 * @var array<string, true>
	 */
	private array $logged_blocks = array();

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Logging\Monthly_Usage                $usage           This month's usage.
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager       $manager         Log manager.
	 * @param \WordPress\AI\Logging\Source_Token_Limits          $limits          Per-source limits.
	 * @param int                                                $threshold       Percentage of a limit at which to warn (1-100).
	 * @param \WordPress\AI\Logging\Request_Source_Detector|null $source_detector Optional source detector.
	 */
	public function __construct( Monthly_Usage $usage, AI_Request_Log_Manager $manager, Source_Token_Limits $limits, int $threshold, ?Request_Source_Detector $source_detector = null ) {
		$this->usage           = $usage;
		$this->manager         = $manager;
		$this->limits          = $limits;
		$this->alerts          = new Usage_Alerts( self::ALERTS_OPTION );
		$this->threshold       = min( 100, max( 1, $threshold ) );
		$this->source_detector = $source_detector ?? new Request_Source_Detector();
	}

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
	 * Gets the limits store.
	 *
	 * @since x.x.x
	 *
	 * @return \WordPress\AI\Logging\Source_Token_Limits
	 */
	public function get_limits_store(): Source_Token_Limits {
		return $this->limits;
	}

	/**
	 * Stops a generation request when its source has exceeded its monthly limit.
	 *
	 * Core turns the exception into a `prompt_token_limit_reached` error for prompt builder callers.
	 *
	 * @since x.x.x
	 *
	 * @param object $event The before-generate event.
	 *
	 * @throws \WordPress\AiClient\Common\Exception\TokenLimitReachedException When the source is blocked.
	 */
	public function maybe_block_generation( object $event ): void {
		$status = $this->check_request( $event );

		if ( null === $status ) {
			return;
		}

		throw new TokenLimitReachedException( $this->get_blocked_message( $status ), (int) $status['limit'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Core returns this as a plain-text WP_Error message, which is escaped where it is shown.
	}

	/**
	 * Stops an embedding request when its source has exceeded its monthly limit.
	 *
	 * Throws a provider-level sync error, so background embedding sync pauses the model and
	 * defers its content instead of using up retry attempts and failing it.
	 *
	 * @since x.x.x
	 *
	 * @param object $event The before-generate event.
	 *
	 * @throws \WordPress\AI\Embeddings\Sync\Embedding_Client_Exception When the source is blocked.
	 */
	public function maybe_block_embedding( object $event ): void {
		$status = $this->check_request( $event );

		if ( null === $status ) {
			return;
		}

		throw new Embedding_Client_Exception( esc_html( $this->get_blocked_message( $status ) ), Embedding_Client_Exception::PROVIDER ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The second argument is a class constant naming the failure type, not output.
	}

	/**
	 * Checks whether the source making a request has exceeded its limit, and logs and reports the block if so.
	 *
	 * @param object $event The before-generate event.
	 * @return array{source: string, type: string, slug: string, name: string, limit: int, used: int, percent: int, state: string}|null The blocked source's usage status, or null when the request may run.
	 */
	private function check_request( object $event ): ?array {
		$limits = $this->limits->get_limits();

		if ( array() === $limits ) {
			return null;
		}

		// Skip the hook dispatch files so the caller is found, not the code that fired the event.
		$source = $this->source_detector->detect( true );
		$key    = null !== $source ? AI_Request_Log_Repository::build_source_key( array( 'source' => $source ) ) : null;

		if ( null === $key || ! isset( $limits[ $key ] ) ) {
			return null;
		}

		$used = $this->usage->get_by_source()[ $key ] ?? 0;

		// Checked before building the status, which reads every plugin's headers to find the name.
		if ( Usage_Limit_Monitor::STATE_EXCEEDED !== $this->get_state( $used, $limits[ $key ] ) ) {
			return null;
		}

		$status = $this->build_status( $key, $limits[ $key ], $used );

		// Log one row per source per PHP request, so a feature that retries or loops is not logged many times.
		if ( ! isset( $this->logged_blocks[ $key ] ) ) {
			$this->logged_blocks[ $key ] = true;
			$this->log_blocked_request( $source, $status, $event );
			$this->maybe_send_block_alert( $status );
		}

		return $status;
	}

	/**
	 * Gets the usage status of every source that has a limit.
	 *
	 * @since x.x.x
	 *
	 * @param bool $force_refresh Whether to bypass the usage cache.
	 * @return list<array{source: string, type: string, slug: string, name: string, limit: int, used: int, percent: int, state: string}> Statuses, most used first.
	 */
	public function get_statuses( bool $force_refresh = false ): array {
		$limits = $this->limits->get_limits();

		if ( array() === $limits ) {
			return array();
		}

		$usage    = $this->usage->get_by_source( $force_refresh );
		$statuses = array();

		foreach ( $limits as $key => $limit ) {
			$statuses[] = $this->build_status( $key, $limit, $usage[ $key ] ?? 0 );
		}

		usort(
			$statuses,
			static function ( array $a, array $b ): int {
				return array( $b['percent'], $a['source'] ) <=> array( $a['percent'], $b['source'] );
			}
		);

		return $statuses;
	}

	/**
	 * Emails administrators the first time a source is blocked in a month.
	 *
	 * Uses the same filters as the site-wide limit's emails: `wpai_usage_limit_send_email`
	 * and `wpai_usage_limit_email_recipients`. The status has a `source` key.
	 *
	 * @since x.x.x
	 *
	 * @param array{source: string, type: string, slug: string, name: string, limit: int, used: int, percent: int, state: string} $status The blocked source's usage status.
	 * @return bool Whether an email was sent.
	 */
	public function maybe_send_block_alert( array $status ): bool {
		return $this->alerts->send(
			array( $status['source'] ),
			sprintf(
				/* translators: %s: Plugin, theme, or core name. */
				__( 'AI requests from %s are paused: monthly token limit exceeded', 'ai' ),
				$status['name']
			),
			array(
				sprintf(
					/* translators: 1: Plugin, theme, or core name. 2: Tokens used this month. 3: Monthly token limit. 4: Date the limit resets. */
					__( '%1$s has used %2$s tokens this month, exceeding its monthly limit of %3$s tokens. Its AI requests are blocked until %4$s. Other plugins and themes are not affected.', 'ai' ),
					$status['name'],
					number_format_i18n( $status['used'] ),
					number_format_i18n( $status['limit'] ),
					Usage_Month::resets_on()
				),
				sprintf(
					/* translators: %s: URL of the AI Usage Limits screen. */
					__( 'See its usage, or raise or remove the limit: %s', 'ai' ),
					Usage_Limits_Page::get_url()
				),
			),
			$status
		);
	}

	/**
	 * Lists sources at or over their limit, or close to it, to administrators.
	 *
	 * @since x.x.x
	 */
	public function render_admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$limits = $this->limits->get_limits();

		if ( array() === $limits ) {
			return;
		}

		$usage   = $this->usage->get_by_source();
		$blocked = array();
		$warning = array();

		foreach ( $limits as $key => $limit ) {
			$state = $this->get_state( $usage[ $key ] ?? 0, $limit );

			// Only look up the names the notices need, as this runs on every admin screen.
			if ( Usage_Limit_Monitor::STATE_EXCEEDED === $state ) {
				$blocked[] = $this->manager->describe_source( $key )['name'];
			} elseif ( Usage_Limit_Monitor::STATE_WARNING === $state ) {
				$warning[] = $this->manager->describe_source( $key )['name'];
			}
		}

		if ( array() !== $blocked ) {
			Usage_Alerts::render_notice(
				sprintf(
					/* translators: 1: Comma-separated list of plugin, theme, or core names. 2: Date the limits reset. */
					_n(
						'AI requests from %1$s are blocked until %2$s because it exceeded its monthly token limit.',
						'AI requests from %1$s are blocked until %2$s because they exceeded their monthly token limits.',
						count( $blocked ),
						'ai'
					),
					wp_sprintf_l( '%l', $blocked ),
					Usage_Month::resets_on()
				),
				'error',
				'wpai-source-limit-notice'
			);
		}

		if ( array() === $warning ) {
			return;
		}

		Usage_Alerts::render_notice(
			sprintf(
				/* translators: 1: Comma-separated list of plugin, theme, or core names. 2: Alert threshold percentage. */
				_n(
					'%1$s has used %2$s%% or more of its monthly AI token limit. Its AI requests will be blocked once it exceeds the limit.',
					'%1$s have used %2$s%% or more of their monthly AI token limits. Their AI requests will be blocked once they exceed the limit.',
					count( $warning ),
					'ai'
				),
				wp_sprintf_l( '%l', $warning ),
				number_format_i18n( $this->threshold )
			),
			'warning',
			'wpai-source-limit-notice'
		);
	}

	/**
	 * Works out the usage state of a source with a limit.
	 *
	 * @param int $used  Tokens used this month.
	 * @param int $limit Monthly token limit.
	 * @return string One of the Usage_Limit_Monitor::STATE_* constants.
	 */
	private function get_state( int $used, int $limit ): string {
		return Usage_Limit_Monitor::evaluate( $used, $limit, $this->threshold )['state'];
	}

	/**
	 * Builds one source's usage status.
	 *
	 * @param string $key   Source key.
	 * @param int    $limit Monthly token limit.
	 * @param int    $used  Tokens used this month.
	 * @return array{source: string, type: string, slug: string, name: string, limit: int, used: int, percent: int, state: string} Status.
	 */
	private function build_status( string $key, int $limit, int $used ): array {
		return array_merge(
			array( 'source' => $key ),
			$this->manager->describe_source( $key ),
			array(
				'limit' => $limit,
				'used'  => $used,
			),
			Usage_Limit_Monitor::evaluate( $used, $limit, $this->threshold )
		);
	}

	/**
	 * Describes why a request was blocked, for the error the caller receives.
	 *
	 * @param array{source: string, type: string, slug: string, name: string, limit: int, used: int, percent: int, state: string} $status The blocked source's usage status.
	 * @return string Message.
	 */
	private function get_blocked_message( array $status ): string {
		return sprintf(
			/* translators: 1: Plugin, theme, or core name. 2: Monthly token limit. 3: Date the limit resets. */
			__( '%1$s has exceeded its monthly AI limit of %2$s tokens. Its AI requests are paused until %3$s. An administrator can change the limit on the AI Usage Limits screen under Tools.', 'ai' ),
			$status['name'],
			number_format_i18n( $status['limit'] ),
			Usage_Month::resets_on()
		);
	}

	/**
	 * Logs a blocked request as a failure.
	 *
	 * @param array<string, mixed>                                                                                    $source Source that made the request.
	 * @param array{source: string, type: string, slug: string, name: string, limit: int, used: int, percent: int, state: string} $status Source usage status.
	 * @param object                                                                                                  $event  The before-generate event.
	 */
	private function log_blocked_request( array $source, array $status, object $event ): void {
		$row = array(
			'type'          => 'ai_client',
			'operation'     => 'blocked',
			'status'        => 'error',
			'error_message' => sprintf(
				/* translators: 1: Plugin, theme, or core name. 2: Tokens used this month. 3: Monthly token limit. */
				__( 'Blocked: %1$s exceeded its monthly token limit (%2$s of %3$s tokens).', 'ai' ),
				$status['name'],
				number_format_i18n( $status['used'] ),
				number_format_i18n( $status['limit'] )
			),
			'user_id'       => get_current_user_id(),
			'context'       => array(
				'source'     => $source,
				'blocked_by' => self::BLOCKED_REASON,
				'limit'      => $status['limit'],
				'used'       => $status['used'],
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
