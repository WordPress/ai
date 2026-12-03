<?php
/**
 * This calendar month's AI token usage.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Counts the tokens AI requests have used since the start of the month, in total and by source.
 *
 * The count is cached for five minutes and topped up as requests are logged,
 * so checking usage does not recount the whole log table each time. Topping up
 * keeps the original expiry, so the count is still recounted every five minutes.
 * Every usage limit reads from this one cache.
 *
 * @since x.x.x
 */
class Monthly_Usage {

	/**
	 * Transient that caches this month's usage.
	 */
	public const TRANSIENT = 'wpai_usage_limit_month_tokens';

	/**
	 * How long the cached usage is trusted, in seconds.
	 */
	private const CACHE_EXPIRATION = 5 * MINUTE_IN_SECONDS;

	/**
	 * Log manager used to count usage.
	 *
	 * @var \WordPress\AI\Logging\AI_Request_Log_Manager
	 */
	private AI_Request_Log_Manager $manager;

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager $manager Log manager.
	 */
	public function __construct( AI_Request_Log_Manager $manager ) {
		$this->manager = $manager;
	}

	/**
	 * Keeps the cached usage current as requests are logged.
	 *
	 * Runs before the default priority so limit checks on the same action see the new total.
	 *
	 * @since x.x.x
	 */
	public function register(): void {
		add_action( 'wpai_request_logged', array( $this, 'handle_request_logged' ), 5, 2 );
	}

	/**
	 * Gets the tokens used so far this calendar month, in the site's time zone.
	 *
	 * @since x.x.x
	 *
	 * @param bool $force_refresh Whether to recount from the logs instead of using the cache.
	 * @return int Tokens used this month.
	 */
	public function get_total( bool $force_refresh = false ): int {
		return $this->get( $force_refresh )['total'];
	}

	/**
	 * Gets the tokens each source has used so far this calendar month.
	 *
	 * @since x.x.x
	 *
	 * @param bool $force_refresh Whether to recount from the logs instead of using the cache.
	 * @return array<string, int> Tokens keyed by source key. Requests without a detected source are left out.
	 */
	public function get_by_source( bool $force_refresh = false ): array {
		return $this->get( $force_refresh )['by_source'];
	}

	/**
	 * Adds a newly logged request to the cached usage.
	 *
	 * When nothing is cached for this month, the next read counts it from the logs.
	 *
	 * @since x.x.x
	 *
	 * @param string               $log_id Log ID.
	 * @param array<string, mixed> $data   Logged data.
	 */
	public function handle_request_logged( string $log_id, array $data ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Required by the action signature.
		$tokens = isset( $data['tokens_total'] ) ? (int) $data['tokens_total'] : 0;
		$cached = self::read_cache();

		if ( $tokens <= 0 || null === $cached ) {
			return;
		}

		$cached['total'] += $tokens;

		$source = isset( $data['source'] ) && is_string( $data['source'] ) ? $data['source'] : '';
		if ( '' !== $source ) {
			$cached['by_source'][ $source ] = ( $cached['by_source'][ $source ] ?? 0 ) + $tokens;
		}

		self::write_cache( $cached );
	}

	/**
	 * Drops the cached usage, for example after logs are deleted.
	 *
	 * @since x.x.x
	 */
	public static function flush(): void {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * Gets this month's usage, from the cache when possible.
	 *
	 * @param bool $force_refresh Whether to recount from the logs instead of using the cache.
	 * @return array{month: string, total: int, by_source: array<string, int>, expires: int}
	 */
	private function get( bool $force_refresh ): array {
		$cached = $force_refresh ? null : self::read_cache();

		if ( null !== $cached ) {
			return $cached;
		}

		$counted = $this->manager->get_token_usage_since( Usage_Month::start_gmt() );
		$usage   = array(
			'month'     => Usage_Month::key(),
			'total'     => $counted['total'],
			'by_source' => $counted['by_source'],
			'expires'   => time() + self::CACHE_EXPIRATION,
		);

		self::write_cache( $usage );

		return $usage;
	}

	/**
	 * Reads this month's cached usage.
	 *
	 * @return array{month: string, total: int, by_source: array<string, int>, expires: int}|null Cached usage, or null when nothing current is cached for this month.
	 */
	private static function read_cache(): ?array {
		$cached = get_transient( self::TRANSIENT );

		if ( ! is_array( $cached ) || ( $cached['month'] ?? '' ) !== Usage_Month::key() || ! isset( $cached['total'] ) ) {
			return null;
		}

		$expires = (int) ( $cached['expires'] ?? 0 );

		if ( $expires <= time() ) {
			return null;
		}

		return array(
			'month'     => (string) $cached['month'],
			'total'     => (int) $cached['total'],
			'by_source' => is_array( $cached['by_source'] ?? null ) ? array_map( 'intval', $cached['by_source'] ) : array(),
			'expires'   => $expires,
		);
	}

	/**
	 * Writes the cached usage until its own expiry.
	 *
	 * @param array{month: string, total: int, by_source: array<string, int>, expires: int} $usage Usage to cache.
	 */
	private static function write_cache( array $usage ): void {
		set_transient( self::TRANSIENT, $usage, max( 1, $usage['expires'] - time() ) );
	}
}
