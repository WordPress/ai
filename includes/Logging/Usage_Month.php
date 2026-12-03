<?php
/**
 * Calendar month boundaries for usage limits.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Works out the current calendar month in the site's time zone.
 *
 * Monthly token limits reset at midnight on the first day of each month, site time.
 *
 * @since x.x.x
 */
final class Usage_Month {

	/**
	 * Gets the current month as `Y-m` in the site's time zone.
	 *
	 * @since x.x.x
	 *
	 * @return string Month key.
	 */
	public static function key(): string {
		return self::start()->format( 'Y-m' );
	}

	/**
	 * Gets the start of the current month in the site's time zone.
	 *
	 * @since x.x.x
	 *
	 * @return \DateTimeImmutable
	 */
	public static function start(): DateTimeImmutable {
		return ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( 'first day of this month' )->setTime( 0, 0 );
	}

	/**
	 * Gets the start of next month in the site's time zone.
	 *
	 * @since x.x.x
	 *
	 * @return \DateTimeImmutable
	 */
	public static function next_start(): DateTimeImmutable {
		return self::start()->modify( '+1 month' );
	}

	/**
	 * Gets the start of the current month as a GMT MySQL datetime.
	 *
	 * @since x.x.x
	 *
	 * @return string
	 */
	public static function start_gmt(): string {
		return self::start()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Gets the start of next month as a GMT ISO 8601 date.
	 *
	 * @since x.x.x
	 *
	 * @return string
	 */
	public static function resets_at(): string {
		return self::next_start()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Formats the date usage resets on, using the site's date format.
	 *
	 * @since x.x.x
	 *
	 * @return string
	 */
	public static function resets_on(): string {
		return (string) wp_date( (string) get_option( 'date_format' ), self::next_start()->getTimestamp() );
	}
}
