<?php
/**
 * Admin notices and emails for usage limits.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Sends usage limit alert emails at most once per key per month, and shows usage limit notices.
 *
 * @since x.x.x
 */
class Usage_Alerts {

	/**
	 * Option that records which alerts were sent this month.
	 *
	 * @var string
	 */
	private string $option;

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param string $option Option that records which alerts were sent this month.
	 */
	public function __construct( string $option ) {
		$this->option = $option;
	}

	/**
	 * Emails site administrators about a usage limit, unless that alert was already handled this month.
	 *
	 * The alert is recorded once the email is sent, or when the filters turn the email off.
	 * An email that `wp_mail()` fails to send is tried again the next time.
	 *
	 * @since x.x.x
	 *
	 * @param list<string>         $keys       The alert's key first, then any alerts it makes unnecessary for the rest of the month.
	 * @param string               $subject    Subject, without the site title.
	 * @param list<string>         $paragraphs Message paragraphs.
	 * @param array<string, mixed> $status     Usage status passed to the filters.
	 * @return bool Whether an email was sent.
	 */
	public function send( array $keys, string $subject, array $paragraphs, array $status ): bool {
		if ( array() === $keys || in_array( $keys[0], $this->get_sent(), true ) ) {
			return false;
		}

		/**
		 * Filters whether to email administrators when AI token usage exceeds a limit or reaches its alert threshold.
		 *
		 * Covers the site-wide monthly limit and the limits for individual plugins and themes;
		 * a status with a `source` key is about one of those.
		 *
		 * @since x.x.x
		 *
		 * @param bool                 $send   Whether to send the email. Default true.
		 * @param array<string, mixed> $status Usage status.
		 */
		if ( ! apply_filters( 'wpai_usage_limit_send_email', true, $status ) ) {
			$this->record( $keys );
			return false;
		}

		/**
		 * Filters who receives AI usage limit emails.
		 *
		 * @since x.x.x
		 *
		 * @param string|list<string>  $recipients Email addresses. Default the site admin email.
		 * @param array<string, mixed> $status     Usage status.
		 */
		$recipients = apply_filters( 'wpai_usage_limit_email_recipients', get_option( 'admin_email' ), $status );

		if ( empty( $recipients ) ) {
			$this->record( $keys );
			return false;
		}

		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		$mailed = wp_mail( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- Each alert is sent at most once a month.
			$recipients,
			sprintf( '[%1$s] %2$s', $site, $subject ),
			implode( "\n\n", $paragraphs )
		);

		if ( $mailed ) {
			$this->record( $keys );
		}

		return $mailed;
	}

	/**
	 * Gets the alerts already handled this month.
	 *
	 * @return list<string> Alert keys.
	 */
	private function get_sent(): array {
		$sent = get_option( $this->option, array() );

		if ( ! is_array( $sent ) || ( $sent['month'] ?? '' ) !== Usage_Month::key() || ! is_array( $sent['sent'] ?? null ) ) {
			return array();
		}

		return array_values( array_filter( $sent['sent'], 'is_string' ) );
	}

	/**
	 * Records alerts as handled this month.
	 *
	 * @param list<string> $keys Alert keys.
	 */
	private function record( array $keys ): void {
		update_option(
			$this->option,
			array(
				'month' => Usage_Month::key(),
				'sent'  => array_values( array_unique( array_merge( $this->get_sent(), $keys ) ) ),
			),
			false
		);
	}

	/**
	 * Shows administrators a usage limit notice that links to the AI Usage Limits screen.
	 *
	 * @since x.x.x
	 *
	 * @param string $message Plain-text message.
	 * @param string $type    Notice type: `warning` or `error`.
	 * @param string $css_class Extra CSS class for the notice.
	 */
	public static function render_notice( string $message, string $type, string $css_class ): void {
		wp_admin_notice(
			sprintf(
				'%1$s <a href="%2$s">%3$s</a>',
				esc_html( $message ),
				esc_url( Usage_Limits_Page::get_url() ),
				esc_html__( 'Manage AI usage limits', 'ai' )
			),
			array(
				'type'               => $type,
				'additional_classes' => array( $css_class ),
			)
		);
	}
}
