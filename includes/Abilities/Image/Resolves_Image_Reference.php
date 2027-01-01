<?php
/**
 * Trait that resolves image input (attachment ID, URL, or data URI) to a data URI.
 *
 * @package WordPress\AI\Abilities\Image
 */

declare( strict_types=1 );

namespace WordPress\AI\Abilities\Image;

use WP_Error;
use WP_Http;

/**
 * Provides shared logic for abilities that accept an image as input.
 *
 * @since x.x.x
 */
trait Resolves_Image_Reference {

	/**
	 * Resolves an image input array to a data URI.
	 *
	 * Accepts either `attachment_id` (preferred) or `image_url`. Returns the
	 * canonical error codes used across image-input abilities so callers can
	 * surface consistent messages.
	 *
	 * @since x.x.x
	 *
	 * @param array{attachment_id?: int|null, image_url?: string|null} $args Input arguments.
	 * @return string|\WP_Error Data URI on success, WP_Error on failure.
	 */
	protected function resolve_image_reference( array $args ) {
		if ( ! empty( $args['attachment_id'] ) ) {
			return $this->resolve_attachment_to_data_uri( absint( $args['attachment_id'] ) );
		}

		if ( ! empty( $args['image_url'] ) && is_string( $args['image_url'] ) ) {
			return $this->resolve_url_to_data_uri( $args['image_url'] );
		}

		return new WP_Error(
			'no_image_provided',
			esc_html__( 'Either attachment_id or image_url must be provided.', 'ai' )
		);
	}

	/**
	 * Resolves an attachment to a data URI.
	 *
	 * Tries the local file first; falls back to downloading the attached URL.
	 *
	 * @since x.x.x
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|\WP_Error Data URI on success, WP_Error on failure.
	 */
	protected function resolve_attachment_to_data_uri( int $attachment_id ) {
		$attachment = get_post( $attachment_id );

		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return new WP_Error(
				'invalid_attachment',
				/* translators: %d: Attachment ID. */
				sprintf( esc_html__( 'Attachment with ID %d not found.', 'ai' ), $attachment_id )
			);
		}

		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error(
				'not_an_image',
				esc_html__( 'The specified attachment is not an image.', 'ai' )
			);
		}

		// Try the local file first.
		$file_path = get_attached_file( $attachment_id );
		if ( $file_path && file_exists( $file_path ) ) {
			$data_uri = $this->image_file_to_data_uri( $file_path );
			if ( $data_uri ) {
				return $data_uri;
			}
		}

		// Fall back to downloading the URL associated with the attachment.
		$image_src = wp_get_attachment_image_src( $attachment_id, 'large' );

		if ( ! $image_src ) {
			$image_src = wp_get_attachment_image_src( $attachment_id, 'full' );
		}

		if ( ! $image_src || empty( $image_src[0] ) ) {
			return new WP_Error(
				'image_url_not_found',
				esc_html__( 'Could not retrieve image URL from attachment.', 'ai' )
			);
		}

		return $this->download_url_to_data_uri( $image_src[0] );
	}

	/**
	 * Resolves an image URL (or data URI) to a data URI.
	 * Supported data URIs are returned as-is.
	 *
	 * @since x.x.x
	 *
	 * @param string $url Image URL or data URI.
	 * @return string|\WP_Error Data URI on success, WP_Error on failure.
	 */
	protected function resolve_url_to_data_uri( string $url ) {
		// Pass supported data URIs through.
		if ( str_starts_with( $url, 'data:' ) ) {
			$is_supported = $this->validate_image_data_uri( $url );

			if ( is_wp_error( $is_supported ) ) {
				return $is_supported;
			}

			return $url;
		}

		if ( $this->maybe_map_image_url_to_local_path( $url ) ) {
			$attachment_id = attachment_url_to_postid( $url ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.attachment_url_to_postid_attachment_url_to_postid -- Only runs for uploaded URLs once per request.

			if ( $attachment_id && current_user_can( 'edit_post', $attachment_id ) ) {
				return $this->resolve_attachment_to_data_uri( $attachment_id );
			}
		}

		return $this->download_url_to_data_uri( $url );
	}

	/**
	 * Downloads a remote URL to a temp file and converts it to a data URI.
	 *
	 * @since x.x.x
	 *
	 * @param string $url Remote image URL.
	 * @return string|\WP_Error Data URI on success, WP_Error on failure.
	 */
	protected function download_url_to_data_uri( string $url ) {
		$temp_file = $this->download_remote_image_to_temp_file( $url );

		if ( is_wp_error( $temp_file ) ) {
			return $temp_file;
		}

		$data_uri = $this->image_file_to_data_uri( $temp_file );
		$this->cleanup_temporary_file( $temp_file );

		if ( ! $data_uri ) {
			return $this->remote_image_error();
		}

		return $data_uri;
	}

	/**
	 * Converts a local file to a data URI.
	 *
	 * @since x.x.x
	 *
	 * @param string $file_path Path to the file.
	 * @return string|null Data URI, or null on failure.
	 */
	protected function image_file_to_data_uri( string $file_path ): ?string {
		$mime_type = wp_get_image_mime( $file_path );

		if ( ! $mime_type || ! in_array( $mime_type, $this->get_allowed_image_mime_types(), true ) ) {
			return null;
		}

		$contents = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		if ( false === $contents ) {
			return null;
		}

		return 'data:' . $mime_type . ';base64,' . base64_encode( $contents );
	}

	/**
	 * Maps an uploads URL to a local filesystem path when possible.
	 *
	 * Returns null when the URL is not under the uploads dir, when path
	 * traversal is attempted, or when the resolved file does not exist.
	 *
	 * @since x.x.x
	 *
	 * @param string $url URL to map.
	 * @return string|null Local path, or null when no safe mapping exists.
	 */
	protected function maybe_map_image_url_to_local_path( string $url ): ?string {
		$uploads = wp_get_upload_dir();

		if (
			empty( $uploads['baseurl'] ) ||
			empty( $uploads['basedir'] )
		) {
			return null;
		}

		$normalized_url     = $this->normalize_image_upload_url( $url );
		$normalized_baseurl = $this->normalize_image_upload_url( $uploads['baseurl'] );

		if ( ! str_contains( $normalized_url, $normalized_baseurl ) ) {
			return null;
		}

		$relative_path = ltrim(
			substr( $normalized_url, strlen( $normalized_baseurl ) ),
			'/'
		);

		if ( '' === $relative_path ) {
			return null;
		}

		// Reject path traversal attempts in the relative path.
		if (
			'..' === $relative_path ||
			str_starts_with( $relative_path, '../' ) ||
			str_contains( $relative_path, '/..' )
		) {
			return null;
		}

		$base_dir       = wp_normalize_path( trailingslashit( $uploads['basedir'] ) );
		$full_path      = $base_dir . $relative_path;
		$real_full_path = realpath( $full_path );

		if ( false === $real_full_path ) {
			return null;
		}

		$real_full_path = wp_normalize_path( $real_full_path );

		// Ensure the resolved path is strictly within the uploads base directory.
		if ( ! str_starts_with( $real_full_path, $base_dir ) ) {
			return null;
		}

		if ( file_exists( $real_full_path ) && is_file( $real_full_path ) ) {
			return $real_full_path;
		}

		return null;
	}

	/**
	 * Normalizes an uploads URL for comparison (strips scheme and trailing slash).
	 *
	 * @since x.x.x
	 *
	 * @param string $url URL to normalize.
	 * @return string Normalized URL.
	 */
	protected function normalize_image_upload_url( string $url ): string {
		$without_scheme = preg_replace( '#^https?://#i', '', $url );

		return rtrim( $without_scheme ?? $url, '/' );
	}

	/**
	 * Sanitizes an image reference input string while preserving data URIs.
	 *
	 * Suitable as a `sanitize_callback` for `image_url` schema fields.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized value.
	 */
	protected function sanitize_image_reference_input( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$value = trim( $value );

		if ( '' === $value ) {
			return '';
		}

		if ( str_starts_with( $value, 'data:' ) ) {
			return $value;
		}

		return esc_url_raw( $value );
	}

	/**
	 * Builds the error returned for every remote image failure.
	 *
	 * @since x.x.x
	 *
	 * @return \WP_Error The generic remote image error.
	 */
	protected function remote_image_error(): WP_Error {
		return new WP_Error(
			'invalid_image_url',
			esc_html__( 'The provided image URL could not be retrieved as a supported image.', 'ai' )
		);
	}

	/**
	 * Returns the allowed image MIME types.
	 *
	 * @since x.x.x
	 *
	 * @return list<string> Allowed image media types.
	 */
	protected function get_allowed_image_mime_types(): array {
		/**
		 * Filters the allowed image MIME types.
		 *
		 * Only add media types that are both supported by the configured provider
		 * and safe to read from untrusted input.
		 *
		 * @since 1.4.0
		 *
		 * @param list<string> $mime_types Allowed image media types.
		 */
		$mime_types = apply_filters( 'wpai_alt_text_allowed_image_mime_types', array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' ) );

		return array_values( array_filter( array_map( 'strval', (array) $mime_types ) ) );
	}

	/**
	 * Validates that a data URI carries inline bytes for a supported type.
	 *
	 * @since x.x.x
	 *
	 * @param string $value The data URI to validate.
	 * @return true|\WP_Error True when supported, WP_Error otherwise.
	 */
	protected function validate_image_data_uri( string $value ) {
		$error = new WP_Error(
			'unsupported_image_type',
			esc_html__( 'The provided image data is not a supported image type.', 'ai' )
		);

		if ( ! preg_match( '#^data:([a-z0-9.+-]+/[a-z0-9.+-]+);base64,(.+)$#is', $value, $matches ) ) {
			return $error;
		}

		if ( ! in_array( strtolower( $matches[1] ), $this->get_allowed_image_mime_types(), true ) ) {
			return $error;
		}

		$decoded = base64_decode( (string) preg_replace( '/\s+/', '', $matches[2] ), true );

		if ( false === $decoded || '' === $decoded ) {
			return $error;
		}

		return true;
	}

	/**
	 * Validates that a remote image URL is safe for the server to request.
	 *
	 * Returns the addresses the host resolved to so that the connection can be pinned
	 * to them. Resolving here and connecting to a name resolved a second time would
	 * leave a window in which the two answers differ.
	 *
	 * @since x.x.x
	 *
	 * @param string $url The URL to validate.
	 * @return list<string>|\WP_Error Addresses to pin the connection to, empty when the
	 *                               host is the site's own and is exempt, WP_Error otherwise.
	 */
	protected function validate_remote_image_url( string $url ) {
		$error = $this->remote_image_error();

		if ( ! wp_http_validate_url( $url ) ) {
			return $error;
		}

		$parsed = wp_parse_url( $url );

		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return $error;
		}

		$host = strtolower( trim( $parsed['host'], '.' ) );

		/*
		 * Core exempts the site's own host from address checks. Preserve that, otherwise
		 * local development installs and single-host setups could not read their own uploads.
		 * Nothing is pinned for it, since the address it resolves to is trusted either way.
		 */
		if ( $this->is_site_host( $host ) ) {
			return array();
		}

		$ips = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : $this->resolve_host( $host );

		if ( ! $this->addresses_are_requestable( $ips, $host, $url ) ) {
			return $error;
		}

		return $ips;
	}

	/**
	 * Checks whether a host belongs to this site.
	 *
	 * @since x.x.x
	 *
	 * @param string $host Lowercased host name to check.
	 * @return bool True if the host is the site's own host.
	 */
	protected function is_site_host( string $host ): bool {
		foreach ( array( home_url(), site_url() ) as $site_url ) {
			$site_host = wp_parse_url( $site_url, PHP_URL_HOST );

			if ( is_string( $site_host ) && strtolower( trim( $site_host, '.' ) ) === $host ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks whether every address a host resolved to may be requested.
	 *
	 * @since x.x.x
	 *
	 * @param list<string> $ips  Addresses the host resolved to.
	 * @param string       $host Host name or IP literal.
	 * @param string       $url  The full URL, passed to the host allowance filter.
	 * @return bool True when every address is public or explicitly allowed.
	 */
	protected function addresses_are_requestable( array $ips, string $host, string $url ): bool {
		// An unresolvable host cannot be verified, so it is not requested.
		if ( array() === $ips ) {
			return false;
		}

		foreach ( $ips as $ip ) {
			if ( $this->is_public_ip( $ip ) ) {
				continue;
			}

			/** This filter is documented in wp-includes/http.php */
			if ( apply_filters( 'http_request_host_is_external', false, $host, $url ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, reused so that sites allowing an internal host keep a single escape hatch.
				continue;
			}

			return false;
		}

		return true;
	}

	/**
	 * Resolves a host name to its IPv4 addresses.
	 *
	 * @since x.x.x
	 *
	 * @param string $host Host name to resolve.
	 * @return list<string> Resolved addresses, empty when the host cannot be resolved.
	 */
	protected function resolve_host( string $host ): array {
		$ips = gethostbynamel( $host );

		return is_array( $ips ) ? $ips : array();
	}

	/**
	 * Checks whether an IP address is publicly routable.
	 *
	 * @since x.x.x
	 *
	 * @param string $ip The IPv4 address to check.
	 * @return bool True when the address is public.
	 */
	protected function is_public_ip( string $ip ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return false;
		}

		if ( $this->is_site_host( $ip ) ) {
			return false;
		}

		return (bool) wp_http_validate_url( 'http://' . $ip . '/' );
	}

	/**
	 * Downloads a remote image to a temporary file for processing.
	 *
	 * @since x.x.x
	 *
	 * @param string $url Remote image URL.
	 * @return string|\WP_Error Path to the temporary file or WP_Error on failure.
	 */
	protected function download_remote_image_to_temp_file( string $url ) {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$download_error = $this->remote_image_error();

		$url_path      = wp_parse_url( $url, PHP_URL_PATH );
		$url_file_name = is_string( $url_path ) && '' !== $url_path ? basename( $url_path ) : '';
		$temp_file     = wp_tempnam( $url_file_name );

		if ( ! $temp_file ) {
			return $download_error;
		}

		/**
		 * Filters the timeout, in seconds, for downloading a remote image input.
		 *
		 * @since 1.4.0
		 *
		 * @param int    $timeout Timeout in seconds.
		 * @param string $url     The image URL being downloaded.
		 */
		$timeout = (int) apply_filters( 'wpai_alt_text_image_download_timeout', 30, $url );

		/**
		 * Filters the maximum size, in bytes, of a remote image input download.
		 *
		 * @since 1.4.0
		 *
		 * @param int    $max_bytes Maximum response size in bytes.
		 * @param string $url       The image URL being downloaded.
		 */
		$max_bytes = (int) apply_filters( 'wpai_alt_text_image_max_download_bytes', 20 * MB_IN_BYTES, $url );

		if ( ! $this->fetch_image_to_file( $url, $temp_file, $timeout, $max_bytes ) ) {
			$this->cleanup_temporary_file( $temp_file );

			return $download_error;
		}

		return $temp_file;
	}

	/**
	 * Requests a URL into a file, following redirects a hop at a time.
	 *
	 * @since x.x.x
	 *
	 * @param string $url       The URL to request.
	 * @param string $temp_file Path the response body is written to.
	 * @param int    $timeout   Timeout in seconds, applied per hop.
	 * @param int    $max_bytes Maximum response size in bytes, applied per hop.
	 * @return bool True when the file holds the body of a successful response.
	 */
	protected function fetch_image_to_file( string $url, string $temp_file, int $timeout, int $max_bytes ): bool {
		$current_url = $url;

		for ( $hop = 0; $hop <= 3; $hop++ ) {
			$validated = $this->validate_remote_image_url( $current_url );

			if ( is_wp_error( $validated ) ) {
				return false;
			}

			$response = $this->request_pinned_url(
				$current_url,
				$validated,
				array(
					'timeout'             => $timeout,
					'redirection'         => 0,
					'limit_response_size' => $max_bytes,
					'stream'              => true,
					'filename'            => $temp_file,
				)
			);

			/*
			 * The upstream status code and body never reach the caller, since they would
			 * describe hosts the caller cannot otherwise see. Only success or failure does.
			 */
			if ( is_wp_error( $response ) ) {
				return false;
			}

			$status = (int) wp_remote_retrieve_response_code( $response );

			if ( 200 === $status ) {
				return true;
			}

			$redirect_url = $this->get_redirect_target( $response, $current_url, $status );

			if ( null === $redirect_url ) {
				return false;
			}

			$current_url = $redirect_url;
		}

		return false;
	}

	/**
	 * Reads the next URL to request from a redirect response.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, mixed>|\WP_Error $response    The response to inspect.
	 * @param string                         $current_url The URL that produced the response.
	 * @param int                            $status      The response status code.
	 * @return string|null The absolute redirect target, or null when there is not one.
	 */
	protected function get_redirect_target( $response, string $current_url, int $status ): ?string {
		if ( ! in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
			return null;
		}

		$location = wp_remote_retrieve_header( $response, 'location' );

		if ( ! is_string( $location ) || '' === $location ) {
			return null;
		}

		$absolute = WP_Http::make_absolute_url( $location, $current_url );

		return '' === $absolute ? null : $absolute;
	}

	/**
	 * Performs a GET request with the connection pinned to already validated addresses.
	 *
	 * @since x.x.x
	 *
	 * @param string               $url  The URL to request.
	 * @param list<string>         $ips  Validated addresses, empty when the host is exempt.
	 * @param array<string, mixed> $args Request arguments passed to wp_safe_remote_get().
	 * @return array<string, mixed>|\WP_Error The response, or WP_Error on failure.
	 */
	protected function request_pinned_url( string $url, array $ips, array $args ) {
		$pin = $this->build_pin_entry( $url, $ips );

		// The site's own host is exempt from address checks, so there is nothing to pin to.
		if ( null === $pin ) {
			return wp_safe_remote_get( $url, $args );
		}

		/*
		 * Only the cURL transport can pin. These are the same functions the HTTP API's
		 * transport check requires, so failing here means the request would have gone out
		 * unpinned. Checked up front so no request is made at all in that case.
		 */
		if ( ! $this->can_pin_requests() ) {
			return $this->remote_image_error();
		}

		$pinned = false;

		$apply_pin = static function ( &$handle ) use ( $pin, &$pinned ) {
			curl_setopt( $handle, CURLOPT_RESOLVE, array( $pin ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Pinning the connection requires the handle itself.

			$pinned = true;
		};

		add_action( 'http_api_curl', $apply_pin );

		try {
			$response = wp_safe_remote_get( $url, $args );
		} finally {
			remove_action( 'http_api_curl', $apply_pin );
		}

		if ( ! $pinned ) {
			return $this->remote_image_error();
		}

		return $response;
	}

	/**
	 * Checks whether this site can pin a request to a validated address.
	 *
	 * @since x.x.x
	 *
	 * @return bool True when the cURL transport is available to pin with.
	 */
	protected function can_pin_requests(): bool {
		return function_exists( 'curl_init' )
			&& function_exists( 'curl_exec' )
			&& function_exists( 'curl_setopt' )
			&& defined( 'CURLOPT_RESOLVE' );
	}

	/**
	 * Builds the CURLOPT_RESOLVE entry that pins a URL's host to a validated address.
	 *
	 * @since x.x.x
	 *
	 * @param string       $url The URL being requested.
	 * @param list<string> $ips Validated addresses for the URL's host.
	 * @return string|null The `host:port:address` entry, or null when there is nothing to pin.
	 */
	protected function build_pin_entry( string $url, array $ips ): ?string {
		$parsed  = wp_parse_url( $url );
		$address = reset( $ips );

		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) || ! is_string( $address ) ) {
			return null;
		}

		$port = isset( $parsed['port'] )
			? (int) $parsed['port']
			: ( 'https' === strtolower( (string) ( $parsed['scheme'] ?? '' ) ) ? 443 : 80 );

		return sprintf( '%s:%d:%s', strtolower( $parsed['host'] ), $port, $address );
	}

	/**
	 * Cleans up a temporary file if it exists.
	 *
	 * @since x.x.x
	 *
	 * @param string $file_path The file path to clean up.
	 * @return void
	 */
	protected function cleanup_temporary_file( string $file_path ): void {
		if ( ! file_exists( $file_path ) ) {
			return;
		}

		wp_delete_file( $file_path );
	}
}
