<?php
/**
 * Get started guide messages shown outside Settings > AI.
 *
 * @package WordPress\AI\Onboarding
 *
 * @since x.x.x
 */

declare( strict_types=1 );

namespace WordPress\AI\Onboarding;

use WP_Admin_Bar;
use WordPress\AI\Asset_Loader;

use function WordPress\AI\get_ai_connectors;
use function WordPress\AI\get_connector_api_key_source;
use function WordPress\AI\has_valid_ai_credentials;
use function WordPress\AI\is_connector_plugin_active;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Renders Wapuu's welcome on the Plugins screen and keeps Wapuu on the Connectors screen.
 *
 * The messages are shown to administrators only, are never modal, and stop
 * once use cases are chosen or the administrator hides the guide.
 *
 * @since x.x.x
 */
final class Guide_Notices {

	/**
	 * ID of the toolbar item shown on the Connectors screen.
	 *
	 * @since x.x.x
	 *
	 * @var string
	 */
	public const TOOLBAR_NODE_ID = 'wpai-guide';

	/**
	 * Query argument used to dismiss the welcome notice.
	 *
	 * @since x.x.x
	 *
	 * @var string
	 */
	private const DISMISS_QUERY_ARG = 'wpai_guide_dismiss';

	/**
	 * Nonce action for dismissal.
	 *
	 * @since x.x.x
	 *
	 * @var string
	 */
	private const DISMISS_NONCE = 'wpai_guide_dismiss';

	/**
	 * Style handle for the guide messages.
	 *
	 * @since x.x.x
	 *
	 * @var string
	 */
	private const STYLE_HANDLE = 'wpai-onboarding-guide';

	/**
	 * The guide state.
	 *
	 * @since x.x.x
	 *
	 * @var \WordPress\AI\Onboarding\Onboarding
	 */
	private Onboarding $onboarding;

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Onboarding\Onboarding $onboarding The guide state.
	 */
	public function __construct( Onboarding $onboarding ) {
		$this->onboarding = $onboarding;
	}

	/**
	 * Hooks up rendering and dismissal handling.
	 *
	 * @since x.x.x
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_handle_dismiss' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_styles' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_connectors_script' ) );
		add_action( 'admin_notices', array( $this, 'render_welcome' ) );
		add_action( 'admin_bar_menu', array( $this, 'add_connectors_toolbar_item' ), 100 );
	}

	/**
	 * Stores the dismissal when the user follows a dismiss link.
	 *
	 * @since x.x.x
	 */
	public function maybe_handle_dismiss(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is verified below.
		if ( ! isset( $_GET[ self::DISMISS_QUERY_ARG ] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::DISMISS_NONCE ) ) {
			return;
		}

		update_user_meta( get_current_user_id(), Onboarding::META_WELCOME_DISMISSED, '1' );

		wp_safe_redirect( remove_query_arg( array( self::DISMISS_QUERY_ARG, '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Enqueues the styles on the screens that show a guide message.
	 *
	 * @since x.x.x
	 */
	public function enqueue_styles(): void {
		$is_guiding_on_connectors = $this->is_guiding_on_connectors_screen();

		if ( ! $this->should_render_welcome() && ! $is_guiding_on_connectors ) {
			return;
		}

		$styles = $this->get_styles();
		if ( $is_guiding_on_connectors ) {
			$styles .= $this->get_connectors_banner_styles();
		}

		wp_register_style( self::STYLE_HANDLE, false, array(), WPAI_VERSION );
		wp_enqueue_style( self::STYLE_HANDLE );
		wp_add_inline_style( self::STYLE_HANDLE, $styles );
	}

	/**
	 * Enqueues the script that updates the toolbar item when a provider connects.
	 *
	 * @since x.x.x
	 */
	public function enqueue_connectors_script(): void {
		if ( ! $this->is_guiding_on_connectors_screen() ) {
			return;
		}

		Asset_Loader::enqueue_script( 'onboarding_connectors', 'admin/onboarding-connectors' );
		Asset_Loader::localize_script( 'onboarding_connectors', 'OnboardingConnectorsData', $this->get_connectors_script_data() );
	}

	/**
	 * Returns what the Connectors script needs to keep the toolbar item current.
	 *
	 * @since x.x.x
	 *
	 * @return array{
	 *   nodeId: string,
	 *   providers: list<array{settingName: string, name: string, isConnected: bool, isFixed: bool}>,
	 *   pending: array{label: string, sprite: string},
	 *   connected: array{label: string, labelWithName: string, sprite: string}
	 * }
	 */
	public function get_connectors_script_data(): array {
		return array(
			'nodeId'    => self::TOOLBAR_NODE_ID,
			'providers' => $this->get_api_key_providers(),
			'pending'   => array(
				'label'  => __( "Step 1 of 3: connect a provider below. I'll wait here.", 'ai' ),
				'sprite' => Onboarding::get_sprite_url( 'navigating' ),
			),
			'connected' => array(
				'label'         => __( 'Connected. Next: tell me what to help with', 'ai' ),
				/* translators: %s: AI provider name, such as OpenAI. */
				'labelWithName' => __( 'Connected to %s. Next: tell me what to help with', 'ai' ),
				'sprite'        => Onboarding::get_sprite_url( 'working' ),
			),
		);
	}

	/**
	 * Renders the welcome notice on the Plugins screen after activation.
	 *
	 * @since x.x.x
	 */
	public function render_welcome(): void {
		if ( ! $this->should_render_welcome() ) {
			return;
		}

		printf(
			'<div class="notice notice-info wpai-guide wpai-guide--notice">%s<div class="wpai-guide__body"><p><strong>%s</strong> %s</p><p class="wpai-guide__actions"><a class="button button-primary" href="%s">%s</a> <a class="button-link" href="%s">%s</a></p></div></div>',
			$this->get_sprite_html( 'experimenting' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in get_sprite_html().
			esc_html__( 'AI is installed.', 'ai' ),
			esc_html__( "I'm Wapuu, and I'll help you set it up. It takes three steps. Most tools are Experiments that may change between releases, so a staging site is the best place to try them first.", 'ai' ),
			esc_url( Onboarding::get_settings_url() ),
			esc_html__( 'Get started', 'ai' ),
			esc_url( $this->get_dismiss_url() ),
			esc_html__( 'Dismiss', 'ai' )
		);
	}

	/**
	 * Keeps Wapuu with the site owner on the Connectors screen.
	 *
	 * Step one of the guide sends the owner here. Until a provider is
	 * connected the item says so and waits. Once one is connected it points
	 * to step two, and a small script makes that change as soon as the
	 * provider is saved, without a reload.
	 *
	 * The Connectors screen hides admin notices, and anything pinned over the
	 * screen could cover its buttons, so the message lives in the toolbar.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_Admin_Bar $admin_bar The toolbar instance.
	 */
	public function add_connectors_toolbar_item( WP_Admin_Bar $admin_bar ): void {
		if ( ! $this->is_guiding_on_connectors_screen() ) {
			return;
		}

		$data   = $this->get_connectors_script_data();
		$label  = $data['pending']['label'];
		$sprite = 'navigating';

		if ( has_valid_ai_credentials() ) {
			$provider = $this->onboarding->get_connected_provider_name();
			$label    = '' !== $provider
				? sprintf( $data['connected']['labelWithName'], $provider )
				: $data['connected']['label'];
			$sprite   = 'working';
		}

		$admin_bar->add_node(
			array(
				'id'    => self::TOOLBAR_NODE_ID,
				'title' => $this->get_sprite_html( $sprite, 24 ) . '<span class="ab-label">' . esc_html( $label ) . '</span>',
				'href'  => Onboarding::get_settings_url(),
				'meta'  => array(
					'class' => 'wpai-guide-toolbar',
				),
			)
		);
	}

	/**
	 * Whether the welcome notice should show on the current screen.
	 *
	 * @since x.x.x
	 *
	 * @return bool True when the welcome notice should render.
	 */
	private function should_render_welcome(): bool {
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return false;
		}

		if ( ! get_option( Onboarding::OPTION_WELCOME, false ) ) {
			return false;
		}

		if ( get_user_meta( get_current_user_id(), Onboarding::META_WELCOME_DISMISSED, true ) ) {
			return false;
		}

		return $this->onboarding->is_setup_pending_for_current_user();
	}

	/**
	 * Whether the guide is leading the current user through the Connectors screen.
	 *
	 * @since x.x.x
	 *
	 * @return bool True on the Connectors screen while setup is pending.
	 */
	private function is_guiding_on_connectors_screen(): bool {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'options-connectors' !== $screen->id ) {
			return false;
		}

		return $this->onboarding->is_setup_pending_for_current_user();
	}

	/**
	 * Returns the AI providers that connect with an API key.
	 *
	 * The Connectors screen saves each key to a site setting, so the script
	 * can tell a provider is connected by watching those settings. A key set
	 * in an environment variable or constant never changes on the screen.
	 *
	 * Providers whose plugin is not active are included too. A new site has
	 * none installed, and the Connectors screen installs a plugin and saves
	 * its key without a reload.
	 *
	 * @since x.x.x
	 *
	 * @return list<array{settingName: string, name: string, isConnected: bool, isFixed: bool}>
	 */
	private function get_api_key_providers(): array {
		$providers = array();

		foreach ( get_ai_connectors( false ) as $connector ) {
			$auth = $connector['authentication'] ?? null;
			if ( ! is_array( $auth ) || 'api_key' !== ( $auth['method'] ?? '' ) ) {
				continue;
			}

			$setting_name = $auth['setting_name'] ?? '';
			if ( ! is_string( $setting_name ) || '' === $setting_name ) {
				continue;
			}

			// A provider whose plugin is not active cannot be connected yet, even if
			// a key from an earlier install is still stored. It stays in the list so
			// the message changes when its plugin is installed here and a key is saved.
			$source = 'none';
			if ( is_connector_plugin_active( $connector ) ) {
				$env_var_name  = $auth['env_var_name'] ?? '';
				$constant_name = $auth['constant_name'] ?? '';
				$source        = get_connector_api_key_source(
					$setting_name,
					is_string( $env_var_name ) ? $env_var_name : '',
					is_string( $constant_name ) ? $constant_name : ''
				);
			}

			$providers[] = array(
				'settingName' => $setting_name,
				'name'        => isset( $connector['name'] ) && is_string( $connector['name'] ) ? $connector['name'] : '',
				'isConnected' => 'none' !== $source,
				'isFixed'     => in_array( $source, array( 'env', 'constant' ), true ),
			);
		}

		return $providers;
	}

	/**
	 * Returns the dismiss URL for the welcome notice.
	 *
	 * @since x.x.x
	 *
	 * @return string The nonce-protected dismiss URL.
	 */
	private function get_dismiss_url(): string {
		return wp_nonce_url(
			add_query_arg( self::DISMISS_QUERY_ARG, '1' ),
			self::DISMISS_NONCE
		);
	}

	/**
	 * Returns the image markup for a Wapuu sprite.
	 *
	 * The sprite is decorative, so it carries an empty alt attribute.
	 *
	 * @since x.x.x
	 *
	 * @param string $pose The sprite's pose.
	 * @param int    $size The rendered size in pixels.
	 * @return string The escaped image markup.
	 */
	private function get_sprite_html( string $pose, int $size = 64 ): string {
		return sprintf(
			'<img class="wpai-guide__wapuu" src="%1$s" alt="" width="%2$d" height="%2$d" />',
			esc_url( Onboarding::get_sprite_url( $pose ) ),
			$size
		);
	}

	/**
	 * Returns the styles for the guide messages.
	 *
	 * @since x.x.x
	 *
	 * @return string The CSS.
	 */
	private function get_styles(): string {
		return '
			.wpai-guide { display: flex; align-items: center; gap: 12px; }
			.wpai-guide__wapuu { flex: none; inline-size: 64px; block-size: 64px; }
			.wpai-guide__body { min-inline-size: 0; max-inline-size: 640px; }
			.wpai-guide__body p { margin-block: 6px; }
			.wpai-guide__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
			.wpai-guide--notice { padding-block: 6px; }
			#wpadminbar .wpai-guide-toolbar > .ab-item {
				display: flex;
				align-items: center;
				gap: 6px;
				background: var(--wp-admin-theme-color, #3858e9);
				color: #fff;
			}
			#wpadminbar .wpai-guide-toolbar > .ab-item:hover,
			#wpadminbar .wpai-guide-toolbar > .ab-item:focus {
				background: var(--wp-admin-theme-color-darker-10, #2145e6);
				color: #fff;
			}
			#wpadminbar .wpai-guide-toolbar .wpai-guide__wapuu { inline-size: 24px; block-size: 24px; }
			#wpadminbar .wpai-guide-toolbar .ab-label { color: inherit; }
		';
	}

	/**
	 * Returns the styles that put Wapuu in core's AI plugin banner on Connectors.
	 *
	 * The banner is about this plugin and sits at the top of the screen, so
	 * Wapuu takes the place of its decoration while setup is pending. If the
	 * banner's markup changes, these rules stop matching and the banner keeps
	 * its own look.
	 *
	 * @since x.x.x
	 *
	 * @return string The CSS.
	 */
	private function get_connectors_banner_styles(): string {
		return sprintf(
			'
			.connectors-page .ai-plugin-callout__decoration {
				background: url("%s") center / contain no-repeat;
			}
			.connectors-page .ai-plugin-callout__decoration > * { display: none; }
		',
			esc_url( Onboarding::get_sprite_url( 'navigating' ) )
		);
	}
}
