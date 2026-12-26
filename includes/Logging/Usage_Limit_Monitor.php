<?php
/**
 * Monthly token limit warnings for AI requests.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

use WordPress\AI\Embeddings\Sync\Embedding_Client_Exception;
use WordPress\AiClient\Common\Exception\TokenLimitReachedException;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks token usage for the current calendar month against a configured limit.
 *
 * When usage reaches the alert threshold or exceeds the limit, site administrators
 * see an admin notice and get one email per state per month. Requests are not
 * blocked unless the `wpai_usage_limit_block_requests` filter opts in.
 *
 * @since x.x.x
 */
class Usage_Limit_Monitor {

	/**
	 * Usage state below the alert threshold.
	 */
	public const STATE_OK = 'ok';

	/**
	 * Usage state at or above the alert threshold but below the limit.
	 */
	public const STATE_WARNING = 'warning';

	/**
	 * Usage state at or above the limit.
	 */
	public const STATE_EXCEEDED = 'exceeded';

	/**
	 * Option that records which alert emails were sent this month.
	 */
	public const ALERTS_OPTION = 'wpai_usage_limit_alerts';

	/**
	 * This month's usage.
	 *
	 * @var \WordPress\AI\Logging\Monthly_Usage
	 */
	private Monthly_Usage $usage;

	/**
	 * Sends this monitor's alerts.
	 *
	 * @var \WordPress\AI\Logging\Usage_Alerts
	 */
	private Usage_Alerts $alerts;

	/**
	 * Monthly token limit, or 0 when no limit is set.
	 *
	 * @var int
	 */
	private int $limit;

	/**
	 * Percentage of the limit at which to warn.
	 *
	 * @var int
	 */
	private int $threshold;

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Logging\Monthly_Usage $usage     This month's usage.
	 * @param int                                 $limit     Monthly token limit, or 0 for no limit.
	 * @param int                                 $threshold Percentage of the limit at which to warn (1-100).
	 */
	public function __construct( Monthly_Usage $usage, int $limit, int $threshold ) {
		$this->usage     = $usage;
		$this->alerts    = new Usage_Alerts( self::ALERTS_OPTION );
		$this->limit     = max( 0, $limit );
		$this->threshold = min( 100, max( 1, $threshold ) );
	}

	/**
	 * Works out how much of a limit has been used and which state that puts usage in.
	 *
	 * @since x.x.x
	 *
	 * @param int $used      Tokens used.
	 * @param int $limit     Token limit. 0 means no limit.
	 * @param int $threshold Percentage of the limit at which to warn.
	 * @return array{percent: int, state: string} Percentage used, rounded down, and the usage state.
	 */
	public static function evaluate( int $used, int $limit, int $threshold ): array {
		if ( $limit <= 0 ) {
			return array(
				'percent' => 0,
				'state'   => self::STATE_OK,
			);
		}

		$percent = (int) floor( $used / $limit * 100 );

		if ( $used >= $limit ) {
			$state = self::STATE_EXCEEDED;
		} elseif ( $percent >= $threshold ) {
			$state = self::STATE_WARNING;
		} else {
			$state = self::STATE_OK;
		}

		return array(
			'percent' => $percent,
			'state'   => $state,
		);
	}

	/**
	 * Registers the hooks that send alerts, show warnings, and block requests when opted in.
	 *
	 * @since x.x.x
	 */
	public function register(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		add_action( 'wpai_request_logged', array( $this, 'handle_request_logged' ) );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );

		// Early priority, so a blocked request is stopped before other listeners start tracking it.
		add_action( 'wp_ai_client_before_generate_result', array( $this, 'maybe_block_generation' ), 1 );
		add_action( 'wp_ai_client_before_decide', array( $this, 'maybe_block_generation' ), 1 );
		add_action( 'wp_ai_client_before_generate_embedding', array( $this, 'maybe_block_embedding' ), 1 );
	}

	/**
	 * Stops a generation or decision request once the monthly limit is exceeded, if blocking is turned on.
	 *
	 * @since x.x.x
	 *
	 * @throws \WordPress\AiClient\Common\Exception\TokenLimitReachedException When requests are blocked.
	 */
	public function maybe_block_generation(): void {
		$status = $this->get_status();

		if ( ! $status['blocking'] ) {
			return;
		}

		throw new TokenLimitReachedException( esc_html( $this->get_blocked_message( $status ) ), (int) $status['limit'] );
	}

	/**
	 * Stops an embedding request once the monthly limit is exceeded, if blocking is turned on.
	 *
	 * Throws a provider-level sync error, so background embedding sync pauses the model and
	 * defers its content instead of using up retry attempts and failing it.
	 *
	 * @since x.x.x
	 *
	 * @throws \WordPress\AI\Embeddings\Sync\Embedding_Client_Exception When requests are blocked.
	 */
	public function maybe_block_embedding(): void {
		$status = $this->get_status();

		if ( ! $status['blocking'] ) {
			return;
		}

		throw new Embedding_Client_Exception( esc_html( $this->get_blocked_message( $status ) ), Embedding_Client_Exception::PROVIDER ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The second argument is a class constant naming the failure type, not output.
	}

	/**
	 * Whether a monthly limit is set.
	 *
	 * @since x.x.x
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->limit > 0;
	}

	/**
	 * Sends any alert that a newly logged request made due.
	 *
	 * Monthly_Usage adds the request to this month's usage first.
	 *
	 * @since x.x.x
	 */
	public function handle_request_logged(): void {
		$this->maybe_send_alert();
	}

	/**
	 * Gets the tokens used so far this calendar month, in the site's time zone.
	 *
	 * @since x.x.x
	 *
	 * @param bool $force_refresh Whether to bypass the cache.
	 * @return int Tokens used this month.
	 */
	public function get_month_usage( bool $force_refresh = false ): int {
		return $this->usage->get_total( $force_refresh );
	}

	/**
	 * Gets the current usage against the limit.
	 *
	 * @since x.x.x
	 *
	 * @param bool $force_refresh Whether to bypass the usage cache.
	 * @return array{limit: int, threshold: int, used: int, percent: int, state: string, resets_at: string, blocking: bool} Usage status. `resets_at` is a GMT ISO 8601 date. `blocking` is whether AI requests are being blocked.
	 */
	public function get_status( bool $force_refresh = false ): array {
		$used      = $this->is_enabled() ? $this->get_month_usage( $force_refresh ) : 0;
		$evaluated = self::evaluate( $used, $this->limit, $this->threshold );

		$status = array(
			'limit'     => $this->limit,
			'threshold' => $this->threshold,
			'used'      => $used,
			'percent'   => $evaluated['percent'],
			'state'     => $evaluated['state'],
			'resets_at' => Usage_Month::resets_at(),
			'blocking'  => false,
		);

		if ( self::STATE_EXCEEDED === $status['state'] ) {
			/**
			 * Filters whether to block AI requests once the monthly token limit is reached.
			 *
			 * Off by default, so exceeding the limit only sends warnings. When this returns true,
			 * AI generation and embedding requests fail with an error until usage resets at the
			 * start of next month. Model support and credential checks are not affected.
			 *
			 * @since x.x.x
			 *
			 * @param bool                 $block  Whether to block AI requests. Default false.
			 * @param array<string, mixed> $status Usage status, without the `blocking` key.
			 */
			$status['blocking'] = (bool) apply_filters( 'wpai_usage_limit_block_requests', false, array_diff_key( $status, array( 'blocking' => true ) ) );
		}

		return $status;
	}

	/**
	 * Emails site administrators the first time each state is reached in a month.
	 *
	 * @since x.x.x
	 *
	 * @return bool Whether an email was sent.
	 */
	public function maybe_send_alert(): bool {
		$status = $this->get_status();

		if ( self::STATE_OK === $status['state'] ) {
			return false;
		}

		// Exceeding the limit covers the warning too, so it is never sent afterwards.
		$keys = self::STATE_EXCEEDED === $status['state']
			? array( self::STATE_EXCEEDED, self::STATE_WARNING )
			: array( self::STATE_WARNING );

		return $this->alerts->send( $keys, $this->get_email_subject( $status ), $this->get_email_paragraphs( $status ), $status );
	}

	/**
	 * Shows a warning to administrators while usage is at or above the alert threshold.
	 *
	 * @since x.x.x
	 */
	public function render_admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$status = $this->get_status();

		if ( self::STATE_OK === $status['state'] ) {
			return;
		}

		Usage_Alerts::render_notice(
			$this->get_status_message( $status ),
			self::STATE_EXCEEDED === $status['state'] ? 'error' : 'warning',
			'wpai-usage-limit-notice'
		);
	}

	/**
	 * Describes the usage status in a sentence.
	 *
	 * @since x.x.x
	 *
	 * @param array{limit: int, threshold: int, used: int, percent: int, state: string, resets_at: string, blocking: bool} $status Usage status.
	 * @return string Message.
	 */
	public function get_status_message( array $status ): string {
		if ( self::STATE_EXCEEDED === $status['state'] && $status['blocking'] ) {
			return sprintf(
				/* translators: 1: Tokens used. 2: Monthly token limit. 3: Date usage resets. */
				__( 'AI requests on this site have used %1$s tokens this month, exceeding the monthly limit of %2$s tokens. AI requests are paused until %3$s.', 'ai' ),
				number_format_i18n( $status['used'] ),
				number_format_i18n( $status['limit'] ),
				Usage_Month::resets_on()
			);
		}

		if ( self::STATE_EXCEEDED === $status['state'] ) {
			return sprintf(
				/* translators: 1: Tokens used. 2: Monthly token limit. */
				__( 'AI requests on this site have used %1$s tokens this month, exceeding the monthly limit of %2$s tokens.', 'ai' ),
				number_format_i18n( $status['used'] ),
				number_format_i18n( $status['limit'] )
			);
		}

		return sprintf(
			/* translators: 1: Percentage of the limit used. 2: Tokens used. 3: Monthly token limit. */
			__( 'AI requests on this site have used %1$s%% of the monthly token limit (%2$s of %3$s tokens).', 'ai' ),
			number_format_i18n( $status['percent'] ),
			number_format_i18n( $status['used'] ),
			number_format_i18n( $status['limit'] )
		);
	}

	/**
	 * Describes why a request was blocked, for the error the caller receives.
	 *
	 * @param array{limit: int, threshold: int, used: int, percent: int, state: string, resets_at: string, blocking: bool} $status Usage status.
	 * @return string Message.
	 */
	private function get_blocked_message( array $status ): string {
		return sprintf(
			/* translators: 1: Monthly token limit. 2: Date usage resets. */
			__( 'This site has exceeded its monthly AI limit of %1$s tokens. AI requests are paused until %2$s.', 'ai' ),
			number_format_i18n( $status['limit'] ),
			Usage_Month::resets_on()
		);
	}

	/**
	 * Builds the alert email subject, without the site title.
	 *
	 * @param array{limit: int, threshold: int, used: int, percent: int, state: string, resets_at: string, blocking: bool} $status Usage status.
	 * @return string Subject.
	 */
	private function get_email_subject( array $status ): string {
		if ( self::STATE_EXCEEDED === $status['state'] ) {
			return __( 'Monthly AI token limit exceeded', 'ai' );
		}

		/* translators: %s: Percentage of the limit used. */
		return sprintf( __( 'AI token usage is at %s%% of the monthly limit', 'ai' ), number_format_i18n( $status['percent'] ) );
	}

	/**
	 * Builds the alert email body.
	 *
	 * @param array{limit: int, threshold: int, used: int, percent: int, state: string, resets_at: string, blocking: bool} $status Usage status.
	 * @return list<string> Paragraphs.
	 */
	private function get_email_paragraphs( array $status ): array {
		return array(
			$this->get_status_message( $status ),
			sprintf(
				/* translators: %s: Date the usage resets. */
				__( 'Usage resets on %s.', 'ai' ),
				Usage_Month::resets_on()
			),
			sprintf(
				/* translators: %s: URL of the AI request logs screen. */
				__( 'See which plugins and features are using AI: %s', 'ai' ),
				AI_Request_Log_Page::get_url()
			),
			sprintf(
				/* translators: %s: URL of the AI Usage Limits screen. */
				__( 'Change the limit: %s', 'ai' ),
				Usage_Limits_Page::get_url()
			),
		);
	}
}
