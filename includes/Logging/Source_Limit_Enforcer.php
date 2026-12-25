<?php
/**
 * Blocks AI requests from sources that exceeded their monthly token limit.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Enforces per-source monthly token limits.
 *
 * Works out which plugin, theme, or core file is making each request and
 * stops it once that source has exceeded its monthly token limit. Nothing is
 * blocked for a source without a limit.
 *
 * @since x.x.x
 */
class Source_Limit_Enforcer extends Token_Limit_Enforcer {

	/**
	 * Option that records which sources were emailed about this month.
	 */
	public const ALERTS_OPTION = 'wpai_source_limit_alerts';

	/**
	 * Context value that marks a log row as blocked by a source limit.
	 */
	public const BLOCKED_REASON = 'source_token_limit';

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
		parent::__construct( $usage, $manager, $threshold, self::ALERTS_OPTION );

		$this->limits          = $limits;
		$this->source_detector = $source_detector ?? new Request_Source_Detector();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return \WordPress\AI\Logging\Source_Token_Limits
	 */
	public function get_limits_store(): Token_Limits {
		return $this->limits;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_blocked_reason(): string {
		return self::BLOCKED_REASON;
	}

	/**
	 * Gets the usage status of every source that has a limit.
	 *
	 * @since x.x.x
	 *
	 * @param bool $force_refresh Whether to bypass the usage cache.
	 * @return list<array<string, mixed>> Statuses, most used first.
	 */
	public function get_statuses( bool $force_refresh = false ): array {
		$limits = $this->limits->get_limits();

		if ( array() === $limits ) {
			return array();
		}

		$usage    = $this->usage->get_by_source( $force_refresh );
		$statuses = array();

		foreach ( $limits as $key => $limit ) {
			$statuses[] = $this->build_source_status( $key, $limit, $usage[ $key ] ?? 0 );
		}

		return $this->sort_statuses( $statuses );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function match_request(): ?array {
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

		return array(
			'key'     => $key,
			'status'  => $this->build_source_status( $key, $limits[ $key ], $used ),
			'context' => array( 'source' => $source ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_notice_names(): array {
		$limits = $this->limits->get_limits();

		if ( array() === $limits ) {
			return array( array(), array() );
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

		return array( $blocked, $warning );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_blocked_message( array $status ): string {
		return sprintf(
			/* translators: 1: Plugin, theme, or core name. 2: Monthly token limit. 3: Date the limit resets. */
			__( '%1$s has exceeded its monthly AI limit of %2$s tokens. Its AI requests are paused until %3$s. An administrator can change the limit on the AI Usage Limits screen under Tools.', 'ai' ),
			$status['name'],
			number_format_i18n( $status['limit'] ),
			Usage_Month::resets_on()
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_status_key( array $status ): string {
		return (string) $status['source'];
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_blocked_log_message( array $status ): string {
		return sprintf(
			/* translators: 1: Plugin, theme, or core name. 2: Tokens used this month. 3: Monthly token limit. */
			__( 'Blocked: %1$s exceeded its monthly token limit (%2$s of %3$s tokens).', 'ai' ),
			$status['name'],
			number_format_i18n( $status['used'] ),
			number_format_i18n( $status['limit'] )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_block_email( array $status ): array {
		return array(
			'subject'    => sprintf(
				/* translators: %s: Plugin, theme, or core name. */
				__( 'AI requests from %s are paused: monthly token limit exceeded', 'ai' ),
				$status['name']
			),
			'paragraphs' => array(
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
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_blocked_notice( array $names ): string {
		return sprintf(
			/* translators: 1: Comma-separated list of plugin, theme, or core names. 2: Date the limits reset. */
			_n(
				'AI requests from %1$s are blocked until %2$s because it exceeded its monthly token limit.',
				'AI requests from %1$s are blocked until %2$s because they exceeded their monthly token limits.',
				count( $names ),
				'ai'
			),
			wp_sprintf_l( '%l', $names ),
			Usage_Month::resets_on()
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_warning_notice( array $names ): string {
		return sprintf(
			/* translators: 1: Comma-separated list of plugin, theme, or core names. 2: Alert threshold percentage. */
			_n(
				'%1$s has used %2$s%% or more of its monthly AI token limit. Its AI requests will be blocked once it exceeds the limit.',
				'%1$s have used %2$s%% or more of their monthly AI token limits. Their AI requests will be blocked once they exceed the limit.',
				count( $names ),
				'ai'
			),
			wp_sprintf_l( '%l', $names ),
			number_format_i18n( $this->threshold )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_notice_class(): string {
		return 'wpai-source-limit-notice';
	}

	/**
	 * Builds one source's usage status.
	 *
	 * @param string $key   Source key.
	 * @param int    $limit Monthly token limit.
	 * @param int    $used  Tokens used this month.
	 * @return array<string, mixed> Status.
	 */
	private function build_source_status( string $key, int $limit, int $used ): array {
		return $this->build_status(
			array_merge( array( 'source' => $key ), $this->manager->describe_source( $key ) ),
			$limit,
			$used
		);
	}
}
