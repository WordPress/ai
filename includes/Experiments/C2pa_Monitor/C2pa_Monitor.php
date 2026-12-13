<?php
/**
 * C2PA Monitor experiment.
 *
 * Read-only capture of C2PA Content Credentials presence and the raw
 * JUMBF manifest bytes at attachment upload. Stores a structured record
 * in postmeta and writes the raw manifest to a sidecar file.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\C2pa_Monitor;

use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Asset_Loader;
use WordPress\AI\Experiments\Experiment_Category;

use function WordPress\AI\is_post_publicly_readable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * C2PA Monitor experiment class.
 *
 * Hooks into add_attachment and captures a structured `_wpai_monitor_record`
 * for every uploaded image. The capture is read-only, fail-open, and never
 * blocks the upload pipeline.
 *
 * @since 1.5.0
 */
class C2pa_Monitor extends Abstract_Feature {
	/**
	 * Postmeta key used to store the structured monitor record.
	 *
	 * @since 1.5.0
	 *
	 * @var string
	 */
	public const POSTMETA_KEY = '_wpai_monitor_record';

	/**
	 * Content Authenticity Initiative Verify tool URL.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	private const VERIFY_TOOL_URL = 'https://verify.contentauthenticity.org/';

	/**
	 * Postmeta key used for sortable column ordering.
	 *
	 * Stores a single integer: 1 = credentials present, 0 = absent.
	 * Written alongside POSTMETA_KEY so the Media Library can ORDER BY it.
	 * Not written when no scan record exists (unsupported MIME / pre-existing upload).
	 *
	 * @since 1.5.0
	 *
	 * @var string
	 */
	public const SORT_META_KEY = '_wpai_c2pa_present';

	/**
	 * Schema version for the postmeta record. Increment on breaking changes.
	 *
	 * @since 1.5.0
	 *
	 * @var int
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Hard cap on a single image scan. Files larger than this are skipped.
	 *
	 * @since 1.5.0
	 *
	 * @var int
	 */
	public const MAX_SCAN_BYTES = 67108864; // 64 MB.

	/**
	 * JSON-LD context URL embedded in every stored postmeta record.
	 *
	 * Permanent identifier served via w3id.org, which 302-redirects to the
	 * OpenVerifiable JSON-LD context maintained in the DIF credential-schemas
	 * repo (community-schemas/WordPress/schemas/wpai-monitor-record/context.json).
	 * Using the w3id.org identifier keeps the value baked into every stored
	 * record stable even if the underlying document location changes. Bump
	 * SCHEMA_VERSION only if the context vocabulary itself changes, not when
	 * the redirect target moves.
	 *
	 * @see https://github.com/perma-id/w3id.org/pull/6376 w3id.org redirect registration.
	 *
	 * @since 1.5.0
	 *
	 * @var string
	 */
	public const CONTEXT_URL = 'https://w3id.org/openverifiable/v1';

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'c2pa-monitor';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => __( 'Content Verification', 'ai' ),
			'description' => __( 'Detects C2PA Content Credentials in uploaded images, writes the raw manifest to a sidecar file, and stores a structured record in postmeta.', 'ai' ),
			'category'    => Experiment_Category::ADMIN,
			'stability'   => 'experimental',
			'capability'  => 'none',
			'usage'       => array(
				'trigger' => 'automatic',
				'runs'    => __( 'Automatically, on each new JPEG, PNG, or WebP upload', 'ai' ),
				'sends'   => __( 'Nothing', 'ai' ),
				'details' => __( 'Stores Content Credentials data with each image', 'ai' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'add_attachment', array( $this, 'capture_for_attachment' ), 20, 1 );
		add_action( 'delete_attachment', array( $this, 'delete_sidecar_for_attachment' ), 10, 1 );
		add_filter( 'manage_media_columns', array( $this, 'add_media_column' ) );
		add_filter( 'manage_upload_columns', array( $this, 'add_media_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_media_column' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_styles' ) );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue_media_assets' ) );
		add_filter( 'manage_upload_sortable_columns', array( $this, 'register_sortable_column' ) );
		add_filter( 'posts_clauses', array( $this, 'sort_by_c2pa_column' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'add_attachment_fields' ), 10, 2 );
		add_action( 'add_meta_boxes_attachment', array( $this, 'add_attachment_meta_box' ) );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'add_attachment_js_data' ), 10, 2 );
	}

	/**
	 * Enqueues shared admin CSS on every admin page.
	 *
	 * Using admin_enqueue_scripts (rather than admin_head-upload.php /
	 * admin_head-post.php) ensures the styles are present whenever the media
	 * modal is opened — including from the block editor, the widgets screen,
	 * the customizer, and any third-party admin page that embeds the media
	 * library frame.
	 *
	 * wp_register_style with a false src is the canonical way to attach
	 * inline-only styles without registering a real file.
	 *
	 * @since 1.5.0
	 *
	 * @return void
	 */
	public function enqueue_admin_styles(): void {
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NoExplicitVersion -- No real resource; version is irrelevant for inline-only styles.
		wp_register_style( 'wpai-c2pa-monitor', false, array(), false );
		wp_enqueue_style( 'wpai-c2pa-monitor' );
		wp_add_inline_style(
			'wpai-c2pa-monitor',
			// Tooltip for the compact Media Library list-table column.
			'[data-wpai-tooltip]{position:relative}'
			. '[data-wpai-tooltip]::after{'
			. 'content:attr(data-wpai-tooltip);'
			. 'display:none;'
			. 'position:absolute;'
			. 'bottom:calc(100% + 6px);'
			. 'left:50%;'
			. 'transform:translateX(-50%);'
			. 'background:#1d2327;'
			. 'color:#fff;'
			. 'font-size:12px;'
			. 'line-height:1.4;'
			. 'padding:5px 8px;'
			. 'border-radius:3px;'
			. 'white-space:normal;'
			. 'width:200px;'
			. 'text-align:center;'
			. 'z-index:9999;'
			. 'pointer-events:none;'
			. '}'
			. '[data-wpai-tooltip]:hover::after{display:block}'
			// Alignment fix for the compat field in the Attachment Details modal
			// and the upload.php?item=<id> screen. Core lays these rows out as
			// floats rather than table cells: the label is float:left with
			// margin-right:4% and the field is float:right at width:65%. The
			// label therefore has to stay at 30% for the two to share a line —
			// anything wider overflows and drops the field onto its own row.
			. '.compat-field-wpai_c2pa th.label{width:30%}'
			// Core floats the label span and pads it 8px from the top so it
			// centres against an input. This field renders static text instead,
			// so undo both to line the label up with the first line of the value.
			. '.compat-field-wpai_c2pa th.label span.alignleft{float:none;display:inline}'
			. '.compat-field-wpai_c2pa th.label br.clear{display:none}'
			// Decoded claims in the Edit Media meta box.
			. '.wpai-c2pa-claims dl,.wpai-c2pa-claims dd{margin:0}'
			. '.wpai-c2pa-claims dt{font-weight:600;margin-top:8px}'
			. '.wpai-c2pa-claims ol{margin:4px 0 0 1.5em}'
			. '.wpai-c2pa-claims code{font-size:12px;overflow-wrap:anywhere}'
			. '.wpai-c2pa-raw{color:#646970}'
			. '.wpai-c2pa-claims dd>.wpai-c2pa-raw{display:block}'
			. '.wpai-c2pa-identity{margin:4px 0 0}'
			. '.wpai-c2pa-identity li{margin-bottom:8px}'
		);
	}

	/**
	 * Enqueues the Media Library grid indicator script and styles.
	 *
	 * @since 1.5.0
	 */
	public function enqueue_media_assets(): void {
		Asset_Loader::enqueue_script( 'c2pa_monitor_grid', 'experiments/c2pa-monitor-grid' );
		Asset_Loader::enqueue_style( 'c2pa_monitor_grid', 'experiments/c2pa-monitor-grid' );
	}

	/**
	 * Registers the C2PA status column in the Media Library list table.
	 *
	 * @since 1.5.0
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_media_column( array $columns ): array {
		$columns['wpai_c2pa'] = __( 'Content Verification', 'ai' );
		return $columns;
	}

	/**
	 * Returns whether C2PA data was detected for the given attachment.
	 *
	 * @since 1.5.0
	 *
	 * @param int $post_id The attachment post ID.
	 * @return bool|null True when detected, false when scanned and not found,
	 *                   null when no usable scan record exists.
	 */
	private static function get_detection_state( int $post_id ): ?bool {
		$record = Record::load( $post_id );
		if ( null === $record || ! isset( $record['c2pa']['present'] ) ) {
			return null;
		}

		return (bool) $record['c2pa']['present'];
	}

	/**
	 * Returns the HTML badge representing the C2PA status for the given attachment.
	 *
	 * Used by render_media_column(), add_attachment_fields(), and
	 * render_attachment_meta_box(). Returns one of three states:
	 * - "✓ Credentials found" (linked to the CAI verify tool) when a manifest was detected.
	 * - "No credentials" when the attachment was scanned and none were found.
	 * - "Unchecked" when no scan record exists (e.g. uploaded before the experiment
	 *   was enabled, or a non-image MIME type).
	 *
	 * Pass `false` for $with_tooltip when rendering on screens that have
	 * enough room for a visible help text paragraph; the CSS tooltip is best
	 * reserved for the compact Media Library list table column.
	 *
	 * @since 1.5.0
	 *
	 * @param int  $post_id      The attachment post ID.
	 * @param bool $with_tooltip Whether to emit the data-wpai-tooltip attribute.
	 * @return string HTML fragment (already escaped).
	 */
	private function get_status_html( int $post_id, bool $with_tooltip = true ): string {
		$present = self::get_detection_state( $post_id );
		if ( null === $present ) {
			return '<span>' . esc_html__( 'Unchecked', 'ai' ) . '</span>';
		}

		if ( $present ) {
			$tooltip = $with_tooltip
				? ' data-wpai-tooltip="' . esc_attr__( 'Unverified — credentials were detected but have not been validated. Click to open the Content Authenticity Initiative verify tool.', 'ai' ) . '"'
				: '';
			return '<a href="' . esc_url( $this->get_verify_tool_url( $post_id ) ) . '" target="_blank" rel="noopener noreferrer"'
				. ' style="color:#2271b1;text-decoration:none"'
				. $tooltip . '>'
				. '&#10003; ' . esc_html__( 'Credentials found', 'ai' )
				. '</a>';
		}

		$tooltip = $with_tooltip
			? ' data-wpai-tooltip="' . esc_attr__( 'No C2PA Content Credentials were detected in this file.', 'ai' ) . '"'
			: '';
		return '<span style="color:#666"' . $tooltip . '>'
			. esc_html__( 'No credentials', 'ai' )
			. '</span>';
	}

	/**
	 * Returns the CAI Verify tool URL for an attachment.
	 *
	 * @since 1.6.0
	 *
	 * @param int $post_id The attachment post ID.
	 * @return string The CAI Verify tool URL.
	 */
	private function get_verify_tool_url( int $post_id ): string {
		$verify_tool_url = self::VERIFY_TOOL_URL;
		$attachment      = get_post( $post_id );
		if ( ! $attachment ) {
			return $verify_tool_url;
		}

		// Never pre-fill media that isn't public: a private attachment, or one
		// attached to a draft, private, password-protected or non-viewable post.
		$parent = $attachment->post_parent ? get_post( $attachment->post_parent ) : null;
		if (
			! is_post_publicly_viewable( $attachment )
			|| ( $parent && ! is_post_publicly_readable( $parent ) )
		) {
			return $verify_tool_url;
		}

		/**
		 * Filters the publicly reachable attachment URL sent to the CAI Verify tool.
		 *
		 * The URL is fetched by the Content Authenticity Initiative's servers. Only
		 * return a URL that loads without authentication and serves the original
		 * uploaded bytes, or the tool will report that no credentials were found.
		 *
		 * @since 1.6.0
		 *
		 * @param string       $public_url   The publicly reachable attachment URL, or an empty string.
		 * @param int          $post_id      The attachment post ID.
		 * @param string|false $original_url URL of the originally uploaded file, from wp_get_original_image_url().
		 */
		$public_url = apply_filters( 'wpai_c2pa_public_verify_url', '', $post_id, wp_get_original_image_url( $post_id ) );
		if ( ! is_string( $public_url ) || '' === trim( $public_url ) ) {
			return $verify_tool_url;
		}

		$public_url = trim( $public_url );
		$url_parts  = wp_parse_url( $public_url );
		if (
			! is_array( $url_parts )
			|| empty( $url_parts['scheme'] )
			|| ! in_array( strtolower( (string) $url_parts['scheme'] ), array( 'http', 'https' ), true )
			|| empty( $url_parts['host'] )
			|| isset( $url_parts['user'] )
			|| isset( $url_parts['pass'] )
		) {
			return $verify_tool_url;
		}

		return add_query_arg( 'source', rawurlencode( $public_url ), $verify_tool_url );
	}

	/**
	 * Returns a plain-text explanation of the C2PA status for the given attachment.
	 *
	 * Intended for use as visible help text on screens with enough room to
	 * display it (Attachment details, Edit Media meta box), where a CSS tooltip
	 * would either clip or be inaccessible.
	 *
	 * Returns an empty string for the "Unchecked" state because "Unchecked" is
	 * self-explanatory in context and a missing explanation is less confusing
	 * than a generic one.
	 *
	 * @since 1.5.0
	 *
	 * @param int $post_id The attachment post ID.
	 * @return string Plain text (already escaped via esc_html__()).
	 */
	private function get_status_help_text( int $post_id ): string {
		$present = self::get_detection_state( $post_id );
		if ( null === $present ) {
			return '';
		}

		if ( $present ) {
			if ( self::VERIFY_TOOL_URL !== $this->get_verify_tool_url( $post_id ) ) {
				return esc_html__(
					'C2PA Content Credentials were detected in the original uploaded image (generated sub-sizes do not carry embedded credentials). The original image URL is pre-filled in the Content Authenticity Initiative verify tool.',
					'ai'
				);
			}

			return esc_html__(
				'C2PA Content Credentials were detected in the original uploaded image (generated sub-sizes do not carry embedded credentials). To verify them, download the original image and drag it into the Content Authenticity Initiative verify tool.',
				'ai'
			);
		}

		return esc_html__( 'No C2PA Content Credentials were detected in this file.', 'ai' );
	}

	/**
	 * Renders the C2PA status cell for the given attachment.
	 *
	 * Outputs one of three states:
	 * - "✓ Credentials found" when a C2PA manifest was detected.
	 * - "No credentials" when the attachment was scanned and none were found.
	 * - "Unchecked" when no scan record exists (e.g. uploaded before the experiment
	 *   was enabled, or a non-image MIME type).
	 *
	 * @since 1.5.0
	 *
	 * @param string $column_name The column being rendered.
	 * @param int    $post_id     The attachment post ID.
	 * @return void
	 */
	public function render_media_column( string $column_name, int $post_id ): void {
		if ( 'wpai_c2pa' !== $column_name ) {
			return;
		}

		if ( ! wp_attachment_is_image( $post_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_status_html() returns pre-escaped HTML.
		echo $this->get_status_html( $post_id );
	}

	/**
	 * Adds a Content Credentials field to the Attachment Details panel.
	 *
	 * Fires on the `attachment_fields_to_edit` filter, which populates fields
	 * shown in the media modal and on the `upload.php?item=<id>` screen.
	 *
	 * `show_in_edit` is set to false so this field is suppressed on the classic
	 * Edit Media screen (`post.php?post=<id>&action=edit`), where the meta box
	 * registered via add_attachment_meta_box() is shown instead. Without this
	 * flag WordPress would render the field in the main column *and* the meta
	 * box in the sidebar, duplicating the information.
	 *
	 * Help text is provided via the `helps` key rather than a CSS tooltip because
	 * the tooltip's `position:absolute` positioning gets clipped by the media
	 * modal's overflow container.
	 *
	 * @since 1.5.0
	 *
	 * @param array<string, mixed> $form_fields Existing form fields.
	 * @param \WP_Post             $post        The attachment post object.
	 * @return array<string, mixed>
	 */
	public function add_attachment_fields( array $form_fields, \WP_Post $post ): array {
		if ( ! wp_attachment_is_image( $post->ID ) ) {
			return $form_fields;
		}

		$form_fields['wpai_c2pa'] = array(
			'label'        => __( 'Content Verification', 'ai' ),
			'input'        => 'html',
			'show_in_edit' => false,
			'html'         => $this->get_status_html( $post->ID, false ),
			'helps'        => $this->get_status_help_text( $post->ID ),
		);
		return $form_fields;
	}

	/**
	 * Registers the Content Credentials meta box on the Edit Media screen.
	 *
	 * Fires on the `add_meta_boxes_attachment` action, which runs when loading
	 * the classic `post.php?post=<id>&action=edit` screen for an attachment.
	 *
	 * @since 1.5.0
	 *
	 * @param \WP_Post $post The attachment post object.
	 * @return void
	 */
	public function add_attachment_meta_box( \WP_Post $post ): void {
		if ( ! wp_attachment_is_image( $post->ID ) ) {
			return;
		}

		add_meta_box(
			'wpai-c2pa-monitor',
			__( 'Content Verification', 'ai' ),
			array( $this, 'render_attachment_meta_box' ),
			'attachment',
			'side',
			'default'
		);
	}

	/**
	 * Renders the Content Credentials meta box on the Edit Media screen.
	 *
	 * Outputs the status badge without the CSS tooltip (which is reserved for
	 * the compact list table column), a visible help text paragraph, and the
	 * decoded claims when there are any.
	 *
	 * @since 1.5.0
	 *
	 * @param \WP_Post $post The attachment post object.
	 * @return void
	 */
	public function render_attachment_meta_box( \WP_Post $post ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helpers return pre-escaped HTML/text.
		echo '<p>' . $this->get_status_html( $post->ID, false ) . '</p>';

		$help = $this->get_status_help_text( $post->ID );
		if ( '' !== $help ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_status_help_text() uses esc_html__().
			echo '<p class="description">' . $help . '</p>';
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_decoded_claims_html() escapes every value.
		echo self::get_decoded_claims_html( $post->ID );
	}

	/**
	 * Returns the decoded claims of an attachment as a definition list.
	 *
	 * The values are unvalidated, so both warnings required by C2PA §15.3 are
	 * always shown with them.
	 *
	 * @since x.x.x
	 *
	 * @param int $post_id The attachment post ID.
	 * @return string HTML fragment (already escaped), or '' when nothing was decoded.
	 */
	private static function get_decoded_claims_html( int $post_id ): string {
		$record = Record::load( $post_id );
		$c2pa   = is_array( $record['c2pa'] ?? null ) ? $record['c2pa'] : array();
		if ( empty( $c2pa['present'] ) || ! is_array( $c2pa['decoded'] ?? null ) ) {
			return '';
		}
		$decoded = $c2pa['decoded'];

		$rows      = '';
		$generator = self::format_agent( $decoded['claim_generator'] ?? null );
		if ( '' !== $generator ) {
			$rows .= '<dt>' . esc_html__( 'Generator', 'ai' ) . '</dt><dd>' . esc_html( $generator ) . '</dd>';
		}

		$source = $decoded['digital_source_type'] ?? null;
		if ( is_string( $source ) && '' !== $source ) {
			$rows .= '<dt>' . esc_html__( 'Source type', 'ai' ) . '</dt><dd>' . self::labelled_value( Claim_Labels::source_type_label( $source ), $source ) . '</dd>';
		}

		$items   = '';
		$actions = is_array( $decoded['actions'] ?? null ) ? $decoded['actions'] : array();
		foreach ( $actions as $action ) {
			if ( ! is_array( $action ) || ! is_string( $action['action'] ?? null ) ) {
				continue;
			}

			$parts = array( self::labelled_value( Claim_Labels::action_label( $action['action'] ), $action['action'] ) );

			$agent = self::format_agent( $action['softwareAgent'] ?? null );
			if ( '' !== $agent ) {
				/* translators: %s: Software name and version, e.g. "Photoshop 26.0". */
				$parts[] = esc_html( sprintf( __( 'by %s', 'ai' ), $agent ) );
			}

			$action_source = $action['digitalSourceType'] ?? null;
			if ( is_string( $action_source ) && '' !== $action_source ) {
				$parts[] = self::labelled_value( Claim_Labels::source_type_label( $action_source ), $action_source );
			}

			if ( is_string( $action['when'] ?? null ) && '' !== $action['when'] ) {
				$parts[] = '<time datetime="' . esc_attr( $action['when'] ) . '">' . esc_html( $action['when'] ) . '</time>';
			}

			$items .= '<li>' . implode( ' · ', $parts ) . '</li>';
		}
		if ( '' !== $items ) {
			$rows .= '<dt>' . esc_html__( 'Recorded actions', 'ai' ) . '</dt><dd><ol>' . $items . '</ol></dd>';
		}

		$identity = self::get_identity_html( $decoded['identity'] ?? null );
		if ( '' === $rows && '' === $identity ) {
			return '';
		}

		return '<div class="wpai-c2pa-claims">'
			. '<h4>' . esc_html__( 'What the file’s credentials claim', 'ai' ) . '</h4>'
			. '<p class="description">' . esc_html__( 'These details have not been validated.', 'ai' ) . '</p>'
			. '<p class="description">' . esc_html__( 'Do not attribute them to whoever signed the credentials.', 'ai' ) . '</p>'
			. ( '' !== $rows ? '<dl>' . $rows . '</dl>' : '' )
			. $identity
			. '</div>';
	}

	/**
	 * Returns the decoded CAWG identity assertions as a separate group.
	 *
	 * Plain text only, with no logo or trust styling, because the identities
	 * have not been validated (CAWG identity assertion, "Display of named actor logo").
	 *
	 * @since x.x.x
	 *
	 * @param mixed $identities Decoded `c2pa.decoded.identity` list.
	 * @return string HTML fragment (already escaped), or '' when there is nothing to show.
	 */
	private static function get_identity_html( $identities ): string {
		if ( ! is_array( $identities ) ) {
			return '';
		}

		$items = '';
		foreach ( $identities as $identity ) {
			if ( ! is_array( $identity ) ) {
				continue;
			}

			$lines = array();

			$roles = array();
			foreach ( is_array( $identity['role'] ?? null ) ? $identity['role'] : array() as $role ) {
				if ( ! is_string( $role ) ) {
					continue;
				}

				$roles[] = Claim_Labels::role_label( $role ) ?? $role;
			}
			if ( array() !== $roles ) {
				/* translators: %s: Comma-separated roles, e.g. "Creator, Editor". */
				$lines[] = esc_html( sprintf( __( 'Role: %s', 'ai' ), implode( ', ', $roles ) ) );
			}

			$verified = is_array( $identity['verified_identities'] ?? null ) ? $identity['verified_identities'] : array();
			foreach ( $verified as $entry ) {
				$line = is_array( $entry ) ? self::format_verified_identity( $entry ) : '';
				if ( '' === $line ) {
					continue;
				}

				$lines[] = esc_html( $line );
			}

			$issuer = self::first_string( $identity['credential_issuer']['name'] ?? null, $identity['credential_issuer']['id'] ?? null );
			if ( '' !== $issuer ) {
				/* translators: %s: Name or identifier of the service that issued the identity credential. */
				$lines[] = esc_html( sprintf( __( 'Identity credential issued by %s', 'ai' ), $issuer ) );
			}

			$subject = self::format_certificate_name( $identity['certificate']['subject'] ?? null );
			if ( '' !== $subject ) {
				/* translators: %s: Organization and/or name from the signing certificate. */
				$lines[] = esc_html( sprintf( __( 'Certificate holder: %s', 'ai' ), $subject ) );
			}
			$cert_issuer = self::format_certificate_name( $identity['certificate']['issuer'] ?? null );
			if ( '' !== $cert_issuer ) {
				/* translators: %s: Organization and/or name of the certificate authority. */
				$lines[] = esc_html( sprintf( __( 'Certificate issued by %s', 'ai' ), $cert_issuer ) );
			}

			if ( array() === $lines || ( array() !== $roles && 1 === count( $lines ) ) ) {
				$sig_type = is_string( $identity['sig_type'] ?? null ) ? $identity['sig_type'] : '';
				$lines[]  = esc_html__( 'The identity details could not be read.', 'ai' )
					. ( '' !== $sig_type ? ' <code>' . esc_html( $sig_type ) . '</code>' : '' );
			}

			$items .= '<li>' . implode( '<br>', $lines ) . '</li>';
		}

		if ( '' === $items ) {
			return '';
		}

		return '<h4>' . esc_html__( 'Claimed creator (not validated)', 'ai' ) . '</h4>'
			. '<ul class="wpai-c2pa-identity">' . $items . '</ul>';
	}

	/**
	 * Formats one decoded verified identity as plain text.
	 *
	 * @since x.x.x
	 *
	 * @param array<int|string, mixed> $entry Decoded verified identity.
	 * @return string Plain text, or '' when it names no one.
	 */
	private static function format_verified_identity( array $entry ): string {
		$provider = self::first_string( $entry['provider']['name'] ?? null, $entry['provider']['id'] ?? null );
		$who      = self::first_string( $entry['name'] ?? null, $entry['username'] ?? null, $entry['uri'] ?? null );
		if ( '' === $who ) {
			$who      = $provider;
			$provider = '';
		}
		if ( '' === $who ) {
			return '';
		}

		$username = is_string( $entry['username'] ?? null ) ? $entry['username'] : '';
		if ( '' !== $username && $username !== $who ) {
			$who .= ' (@' . $username . ')';
		}

		$type  = is_string( $entry['type'] ?? null ) ? $entry['type'] : '';
		$label = '' !== $type ? ( Claim_Labels::identity_type_label( $type ) ?? $type ) : '';
		$text  = '' !== $label ? $label . ': ' . $who : $who;

		/* translators: 1: Identity, e.g. "Social media account: Jane Doe". 2: Service the credential names as its provider. */
		return '' !== $provider ? sprintf( __( '%1$s, via %2$s', 'ai' ), $text, $provider ) : $text;
	}

	/**
	 * Formats a decoded certificate name as "Organization (Common name)".
	 *
	 * @since x.x.x
	 *
	 * @param mixed $name Decoded `{ common_name, organization }`.
	 * @return string Plain text, or '' when neither is present.
	 */
	private static function format_certificate_name( $name ): string {
		if ( ! is_array( $name ) ) {
			return '';
		}

		$organization = self::first_string( $name['organization'] ?? null );
		$common_name  = self::first_string( $name['common_name'] ?? null );
		if ( '' !== $organization && '' !== $common_name && $organization !== $common_name ) {
			return $organization . ' (' . $common_name . ')';
		}

		return '' !== $organization ? $organization : $common_name;
	}

	/**
	 * Returns the first non-empty string among $values, or ''.
	 *
	 * @since x.x.x
	 *
	 * @param mixed ...$values Candidate values.
	 * @return string
	 */
	private static function first_string( ...$values ): string {
		foreach ( $values as $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * Returns a plain-language label followed by the raw value, or the raw value alone.
	 *
	 * @since x.x.x
	 *
	 * @param string|null $label Translated label, or null when the value has none.
	 * @param string      $raw   Raw value read from the file.
	 * @return string HTML fragment (already escaped).
	 */
	private static function labelled_value( ?string $label, string $raw ): string {
		$code = '<code>' . esc_html( $raw ) . '</code>';
		if ( null === $label ) {
			return $code;
		}

		return esc_html( $label ) . ' <span class="wpai-c2pa-raw">' . $code . '</span>';
	}

	/**
	 * Formats a decoded `{ name, version }` generator or software agent.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $agent Decoded agent.
	 * @return string Plain text, or '' when there is no name.
	 */
	private static function format_agent( $agent ): string {
		if ( ! is_array( $agent ) || ! is_string( $agent['name'] ?? null ) || '' === $agent['name'] ) {
			return '';
		}

		$version = $agent['version'] ?? null;
		return is_string( $version ) && '' !== $version ? $agent['name'] . ' ' . $version : $agent['name'];
	}

	/**
	 * Exposes the C2PA detection status to the media modal and grid view.
	 *
	 * @since 1.5.0
	 *
	 * @param array<string, mixed> $response   Attachment data prepared for JS.
	 * @param \WP_Post             $attachment The attachment post object.
	 * @return array<string, mixed>
	 */
	public function add_attachment_js_data( array $response, \WP_Post $attachment ): array {
		if ( ! wp_attachment_is_image( $attachment->ID ) ) {
			return $response;
		}

		$present = self::get_detection_state( $attachment->ID );
		if ( null === $present ) {
			return $response;
		}

		$response['wpaiC2pa'] = array( 'present' => $present );
		return $response;
	}

	/**
	 * Marks the Content Credentials column as sortable.
	 *
	 * @since 1.5.0
	 *
	 * @param array<string, string|array<int, string|bool>> $columns Sortable columns map.
	 * @return array<string, string|array<int, string|bool>>
	 */
	public function register_sortable_column( array $columns ): array {
		// Second element `true` means the initial click sorts descending (credentials first).
		$columns['wpai_c2pa'] = array( 'wpai_c2pa', true );
		return $columns;
	}

	/**
	 * Modifies the Media Library query when sorting by the Content Credentials column.
	 *
	 * Attachments with credentials (sort key = 1) appear first on a descending
	 * sort; those with no credentials (0) come next; unscanned attachments
	 * (no sort meta row) appear last. A named clause with `compare => 'EXISTS'`
	 * uses a LEFT JOIN so rows without the meta key are still returned.
	 *
	 * @since 1.5.0
	 *
	 * @param \WP_Query $query The current query.
	 * @return void
	 */
	/**
	 * Adds an explicit LEFT JOIN + COALESCE ORDER BY for the Content Credentials column.
	 *
	 * Hooked to `posts_clauses` (not `pre_get_posts`) so we can inject a named
	 * table alias directly into the SQL rather than going through `WP_Meta_Query`.
	 *
	 * The `WP_Meta_Query` approach (EXISTS + NOT EXISTS with `relation => OR`)
	 * rewrites every join to LEFT JOIN and adds DISTINCT, causing unscanned
	 * attachments — which have no `_wpai_c2pa_present` row but do have many
	 * other postmeta rows — to produce non-deterministic sort values (WordPress
	 * reads `wp_postmeta.meta_value` from an arbitrary row, often a serialised
	 * metadata blob, which sorts above '1' as a string).
	 *
	 * The LEFT JOIN here carries the meta_key condition in the ON clause, so
	 * every attachment gets exactly one joined row. COALESCE maps unscanned
	 * attachments (NULL) to -1, placing them last on a DESC sort and first on
	 * ASC. The handler is only active on the Media Library list screen.
	 *
	 * @since 1.5.0
	 *
	 * @param array<string, string> $clauses   SQL clause fragments.
	 * @param \WP_Query             $query     The current query.
	 * @return array<string, string>
	 */
	public function sort_by_c2pa_column( array $clauses, \WP_Query $query ): array {
		if (
			! is_admin()
			|| ! $query->is_main_query()
			|| 'wpai_c2pa' !== $query->get( 'orderby' )
			|| ! function_exists( 'get_current_screen' )
			|| ! ( get_current_screen() instanceof \WP_Screen )
			|| 'upload' !== get_current_screen()->base
		) {
			return $clauses;
		}

		global $wpdb;

		// Appending the join a second time would produce a duplicate table
		// alias and fail the whole query, so bail if it is already present.
		if ( isset( $clauses['join'] ) && false !== strpos( $clauses['join'], 'wpai_c2pa_sort' ) ) {
			return $clauses;
		}

		$order = $query->get( 'order' );
		if ( ! is_string( $order ) || '' === $order ) {
			$order = 'DESC';
		}
		$order = strtoupper( $order ) === 'ASC' ? 'ASC' : 'DESC';

		$clauses['join'] .= $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names are trusted WordPress globals.
			" LEFT JOIN {$wpdb->postmeta} AS wpai_c2pa_sort ON ( {$wpdb->posts}.ID = wpai_c2pa_sort.post_id AND wpai_c2pa_sort.meta_key = %s )",
			self::SORT_META_KEY
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- order validated to ASC/DESC above; table names trusted globals.
		$clauses['orderby'] = "COALESCE( wpai_c2pa_sort.meta_value + 0, -1 ) {$order}, {$wpdb->posts}.ID DESC";

		return $clauses;
	}

	/**
	 * Removes the sidecar file when the attachment is deleted from the Media Library.
	 *
	 * Postmeta is removed automatically by WordPress core on delete. This handler
	 * cleans up the corresponding file in the ai-c2pa uploads subdirectory.
	 *
	 * @since 1.5.0
	 *
	 * @param int $attachment_id The attachment post ID that is being deleted.
	 * @return void
	 */
	public function delete_sidecar_for_attachment( int $attachment_id ): void {
		( new Sidecar_Writer() )->delete( $attachment_id );
	}

	/**
	 * Captures C2PA presence and raw manifest for a freshly created attachment.
	 *
	 * Wrapped in a fail-open boundary: issues are recorded in the `errors`
	 * array inside the persisted postmeta (when this experiment applies to the
	 * attachment) alongside whatever partial data was collected. This handler
	 * never throws, never returns an error, and never blocks the upload.
	 * Unsupported MIME types are left untouched: no postmeta is written.
	 *
	 * @since 1.5.0
	 *
	 * @param int $attachment_id The newly created attachment ID.
	 * @return void
	 */
	public function capture_for_attachment( int $attachment_id ): void {
		$started_at     = microtime( true );
		$should_persist = true;
		$errors         = array();
		$source         = array(
			'attachment_id'          => $attachment_id,
			'original_path_relative' => '',
			'size_bytes'             => 0,
			'mime'                   => '',
		);
		$c2pa           = array(
			'present' => false,
			'format'  => null,
		);

		try {
			$mime           = (string) get_post_mime_type( $attachment_id );
			$source['mime'] = $mime;

			if ( ! self::is_supported_mime( $mime ) ) {
				$should_persist = false;
				return;
			}

			$path = self::get_original_path( $attachment_id );
			if ( '' === $path || ! is_readable( $path ) ) {
				$errors[] = array(
					'stage'   => 'resolve_path',
					'message' => esc_html__( 'Attachment file is not readable.', 'ai' ),
				);
				return;
			}

			$size = filesize( $path );
			if ( false === $size ) {
				$errors[] = array(
					'stage'   => 'stat',
					'message' => esc_html__( 'Could not determine the file size.', 'ai' ),
				);
				return;
			}

			$source['size_bytes']             = (int) $size;
			$source['original_path_relative'] = self::relative_to_uploads( $path );

			if ( $size > self::MAX_SCAN_BYTES ) {
				$errors[] = array(
					'stage'   => 'size_cap',
					/* translators: %d: maximum number of bytes the scanner will read. */
					'message' => sprintf( esc_html__( 'File exceeds the maximum scan size of %d bytes.', 'ai' ), self::MAX_SCAN_BYTES ),
				);
				return;
			}

			$detector       = new Format_Detector();
			$format         = $detector->detect_format( $path );
			$c2pa['format'] = $format;

			if ( null === $format ) {
				return;
			}

			$location = $detector->find_manifest_location( $path, $format );
			if ( null === $location ) {
				return;
			}

			$reader   = new Manifest_Reader();
			$manifest = $reader->read( $path, $location );
			if ( null === $manifest ) {
				$errors[] = array(
					'stage'   => 'read_manifest',
					'message' => esc_html__( 'The manifest could not be read.', 'ai' ),
				);
				return;
			}

			// Record the detection result before attempting the sidecar write.
			// A write failure (disk full, permissions) must not erase the fact
			// that a manifest was successfully found and read.
			$c2pa = array(
				'present'               => true,
				'format'                => $manifest->format,
				'container'             => $manifest->container,
				'manifest_sha256'       => $manifest->sha256,
				'manifest_length'       => $manifest->bytes_length,
				'sidecar_path_relative' => null,
				'decoded'               => null,
			);

			try {
				$writer                        = new Sidecar_Writer();
				$c2pa['sidecar_path_relative'] = $writer->write( $attachment_id, $manifest );
			} catch ( \RuntimeException $e ) {
				$errors[] = array(
					'stage'   => 'sidecar_write',
					'message' => $e->getMessage(),
				);
			}

			// Decode failures land in $errors and leave the raw capture intact.
			$c2pa['decoded'] = ( new Manifest_Decoder() )->decode( $manifest->bytes, $errors );
		} catch ( \RuntimeException $e ) {
			$errors[] = array(
				'stage'   => 'scan',
				'message' => $e->getMessage(),
			);
		} catch ( \Throwable $e ) {
			$errors[] = array(
				'stage'   => 'unexpected',
				'message' => $e->getMessage(),
			);
		} finally {
			if ( $should_persist ) {
				$duration_ms = (int) round( ( microtime( true ) - $started_at ) * 1000 );
				Record::store(
					$attachment_id,
					array(
						'@context'       => array( 'https://schema.org/', self::CONTEXT_URL ),
						'schema_version' => self::SCHEMA_VERSION,
						'captured_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
						'duration_ms'    => $duration_ms,
						'source'         => $source,
						'traditional'    => array(
							'exif' => array(),
							'iptc' => array(),
							'xmp'  => array(),
						),
						'c2pa'           => $c2pa,
						'errors'         => $errors,
					)
				);
			}
		}
	}

	/**
	 * Returns true for image MIME types this experiment knows how to inspect.
	 *
	 * @since 1.5.0
	 *
	 * @param string $mime MIME type.
	 * @return bool
	 */
	public static function is_supported_mime( string $mime ): bool {
		return in_array(
			$mime,
			array( 'image/jpeg', 'image/png', 'image/webp' ),
			true
		);
	}

	/**
	 * Resolves the absolute path to the original uploaded file.
	 *
	 * Falls back to get_attached_file() when wp_get_original_image_path() does
	 * not return a usable path (non-image attachments, edited media, etc.).
	 *
	 * @since 1.5.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string Absolute filesystem path, or empty string when unresolved.
	 */
	private static function get_original_path( int $attachment_id ): string {
		$path = wp_get_original_image_path( $attachment_id );
		if ( is_string( $path ) && '' !== $path ) {
			return $path;
		}

		$path = get_attached_file( $attachment_id );
		return is_string( $path ) ? $path : '';
	}

	/**
	 * Returns the path relative to the uploads basedir, or the absolute path
	 * if it lives outside uploads.
	 *
	 * @since 1.5.0
	 *
	 * @param string $absolute Absolute path.
	 * @return string Relative path or original absolute path.
	 */
	private static function relative_to_uploads( string $absolute ): string {
		$uploads = wp_upload_dir( null, false );
		if ( ! is_array( $uploads ) || empty( $uploads['basedir'] ) ) {
			return $absolute;
		}

		$basedir = trailingslashit( (string) $uploads['basedir'] );
		if ( 0 === strpos( $absolute, $basedir ) ) {
			return substr( $absolute, strlen( $basedir ) );
		}

		return $absolute;
	}
}
