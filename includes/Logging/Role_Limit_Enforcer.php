<?php
/**
 * Blocks AI requests from users who exceeded their role's monthly token limit.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Enforces per-user monthly token limits set by role.
 *
 * Each logged-in user gets the limit of their role to themselves. Requests made
 * without a logged-in user, such as cron jobs and WP-CLI, are never blocked here;
 * per-source limits still apply to them.
 *
 * @since x.x.x
 */
class Role_Limit_Enforcer extends Token_Limit_Enforcer {

	/**
	 * Option that records which users were emailed about this month.
	 */
	public const ALERTS_OPTION = 'wpai_role_limit_alerts';

	/**
	 * Context value that marks a log row as blocked by a role limit.
	 */
	public const BLOCKED_REASON = 'role_token_limit';

	/**
	 * How many users the usage table lists.
	 */
	private const MAX_LISTED_USERS = 20;

	/**
	 * Per-role limits.
	 *
	 * @var \WordPress\AI\Logging\Role_Token_Limits
	 */
	private Role_Token_Limits $limits;

	/**
	 * Detects the source of each request, so blocked rows are attributed.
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
	 * @param \WordPress\AI\Logging\Role_Token_Limits            $limits          Per-role limits.
	 * @param int                                                $threshold       Percentage of a limit at which to warn (1-100).
	 * @param \WordPress\AI\Logging\Request_Source_Detector|null $source_detector Optional source detector.
	 */
	public function __construct( Monthly_Usage $usage, AI_Request_Log_Manager $manager, Role_Token_Limits $limits, int $threshold, ?Request_Source_Detector $source_detector = null ) {
		parent::__construct( $usage, $manager, $threshold, self::ALERTS_OPTION );

		$this->limits          = $limits;
		$this->source_detector = $source_detector ?? new Request_Source_Detector();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return \WordPress\AI\Logging\Role_Token_Limits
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
	 * Lists every role with its monthly token limit per user.
	 *
	 * @since x.x.x
	 *
	 * @return list<array{role: string, name: string, limit: int}> Roles in the order WordPress lists them. A limit of 0 means none.
	 */
	public function get_role_limits(): array {
		$limits = $this->limits->get_limits();
		$roles  = array();

		foreach ( wp_roles()->get_names() as $role => $name ) {
			$roles[] = array(
				'role'  => (string) $role,
				'name'  => translate_user_role( $name ),
				'limit' => $limits[ $role ] ?? 0,
			);
		}

		return $roles;
	}

	/**
	 * Gets every role's limit and the top users this month, for the AI Usage Limits screen.
	 *
	 * @since x.x.x
	 *
	 * @param bool $force_refresh Whether to bypass the usage cache.
	 * @return array{roles: list<array{role: string, name: string, limit: int}>, users: list<array<string, mixed>>, resets_at: string}
	 */
	public function get_overview( bool $force_refresh = false ): array {
		return array(
			'roles'     => $this->get_role_limits(),
			'users'     => $this->get_top_users( $force_refresh ),
			'resets_at' => Usage_Month::resets_at(),
		);
	}

	/**
	 * Gets the usage status of every user who has a limit and used tokens this month.
	 *
	 * @since x.x.x
	 *
	 * @param bool $force_refresh Whether to bypass the usage cache.
	 * @return list<array<string, mixed>> Statuses, most used first.
	 */
	public function get_statuses( bool $force_refresh = false ): array {
		if ( ! $this->has_limits() ) {
			return array();
		}

		$statuses = array();

		foreach ( $this->get_user_statuses( $this->usage->get_by_user( $force_refresh ) ) as $status ) {
			if ( $status['limit'] <= 0 ) {
				continue;
			}

			$statuses[] = $status;
		}

		return $this->sort_statuses( $statuses );
	}

	/**
	 * Gets the users who used the most tokens this month, with their limits.
	 *
	 * @since x.x.x
	 *
	 * @param bool $force_refresh Whether to bypass the usage cache.
	 * @return list<array<string, mixed>> Up to 20 users, most tokens first. A limit of 0 means none.
	 */
	public function get_top_users( bool $force_refresh = false ): array {
		$usage = $this->usage->get_by_user( $force_refresh );

		arsort( $usage );

		return $this->get_user_statuses( array_slice( $usage, 0, self::MAX_LISTED_USERS, true ) );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function match_request(): ?array {
		$user_id = get_current_user_id();

		if ( $user_id <= 0 || ! $this->has_limits() ) {
			return null;
		}

		$user  = get_userdata( $user_id );
		$limit = $this->limits->get_user_limit( $user_id );

		if ( false === $user || $limit <= 0 ) {
			return null;
		}

		// Skip the hook dispatch files so the caller is found, not the code that fired the event.
		$source = $this->source_detector->detect( true );

		return array(
			'key'     => 'user:' . $user_id,
			'status'  => $this->build_user_status( $user, $limit, $this->usage->get_by_user()[ $user_id ] ?? 0 ),
			'context' => array( 'source' => $source ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function should_enforce( array $limited ): bool {
		/**
		 * Filters whether to block an AI request from a user who exceeded their monthly token limit.
		 *
		 * Return false to let the request through, for every user or only some.
		 *
		 * @since x.x.x
		 *
		 * @param bool                 $enforce Whether to block the request. Default true.
		 * @param int                  $user_id ID of the user making the request.
		 * @param array<string, mixed> $status  The user's usage status from Role_Limit_Enforcer::get_statuses().
		 */
		return (bool) apply_filters( 'wpai_enforce_role_limits', true, $limited['status']['user_id'], $limited['status'] );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_blocked_message( array $status ): string {
		return sprintf(
			/* translators: 1: Monthly token limit. 2: Date the limit resets. */
			__( 'You have exceeded the monthly AI limit of %1$s tokens for your role. Your AI requests are paused until %2$s. An administrator can change the limit on the AI Usage Limits screen under Tools.', 'ai' ),
			number_format_i18n( $status['limit'] ),
			Usage_Month::resets_on()
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_status_key( array $status ): string {
		return 'user:' . (int) $status['user_id'];
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_blocked_log_message( array $status ): string {
		return sprintf(
			/* translators: 1: User's display name. 2: Tokens used this month. 3: Monthly token limit. */
			__( 'Blocked: %1$s exceeded their monthly token limit (%2$s of %3$s tokens).', 'ai' ),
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
				/* translators: %s: User's display name. */
				__( 'AI requests from %s are paused: monthly token limit exceeded', 'ai' ),
				$status['name']
			),
			'paragraphs' => array(
				sprintf(
					/* translators: 1: User's display name. 2: Tokens used this month. 3: Monthly token limit. 4: Date the limit resets. */
					__( '%1$s has used %2$s tokens this month, exceeding the monthly limit of %3$s tokens for their role. Their AI requests are blocked until %4$s. Other users are not affected.', 'ai' ),
					$status['name'],
					number_format_i18n( $status['used'] ),
					number_format_i18n( $status['limit'] ),
					Usage_Month::resets_on()
				),
				sprintf(
					/* translators: %s: URL of the AI Usage Limits screen. */
					__( 'See their usage, or change the limit for their role: %s', 'ai' ),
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
			/* translators: 1: Comma-separated list of user display names. 2: Date the limits reset. */
			_n(
				'AI requests from %1$s are blocked until %2$s because they exceeded the monthly token limit for their role.',
				'AI requests from %1$s are blocked until %2$s because they exceeded the monthly token limits for their roles.',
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
			/* translators: 1: Comma-separated list of user display names. 2: Alert threshold percentage. */
			_n(
				'%1$s has used %2$s%% or more of the monthly AI token limit for their role. Their AI requests will be blocked once they exceed it.',
				'%1$s have used %2$s%% or more of the monthly AI token limits for their roles. Their AI requests will be blocked once they exceed them.',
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
		return 'wpai-role-limit-notice';
	}

	/**
	 * Whether any user can have a limit.
	 *
	 * @return bool
	 */
	private function has_limits(): bool {
		return $this->limits->has_limits() || has_filter( 'wpai_user_token_limit' );
	}

	/**
	 * Builds statuses for users with known usage.
	 *
	 * @param array<int, int> $usage Tokens keyed by user ID.
	 * @return list<array<string, mixed>> Statuses of users that still exist.
	 */
	private function get_user_statuses( array $usage ): array {
		if ( array() === $usage ) {
			return array();
		}

		// Load every user in one query instead of one per user.
		cache_users( array_keys( $usage ) );

		$statuses = array();

		foreach ( $usage as $user_id => $used ) {
			$user = get_userdata( (int) $user_id );

			if ( false === $user ) {
				continue;
			}

			$statuses[] = $this->build_user_status( $user, $this->limits->get_user_limit( $user->ID ), $used );
		}

		return $statuses;
	}

	/**
	 * Builds one user's usage status.
	 *
	 * @param \WP_User $user  User.
	 * @param int      $limit Monthly token limit, or 0 for none.
	 * @param int      $used  Tokens used this month.
	 * @return array<string, mixed> Status.
	 */
	private function build_user_status( WP_User $user, int $limit, int $used ): array {
		$names = wp_roles()->get_names();
		$roles = array();

		foreach ( (array) $user->roles as $role ) {
			$roles[] = isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : (string) $role;
		}

		return $this->build_status(
			array(
				'user_id' => (int) $user->ID,
				'name'    => (string) $user->display_name,
				'roles'   => $roles,
			),
			$limit,
			$used
		);
	}
}
