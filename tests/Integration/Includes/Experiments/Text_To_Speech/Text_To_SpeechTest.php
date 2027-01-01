<?php
/**
 * Integration tests for the Text_To_Speech experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\Text_To_Speech
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\Text_To_Speech;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;
use WordPress\AI\Experiments\Text_To_Speech\Job_Manager;
use WordPress\AI\Experiments\Text_To_Speech\Text_To_Speech;

/**
 * Text_To_Speech experiment test case.
 *
 * @since 1.5.0
 */
class Text_To_SpeechTest extends WP_UnitTestCase {

	/**
	 * The experiment under test.
	 *
	 * @var Text_To_Speech
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since 1.5.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment = new Text_To_Speech();
	}

	/**
	 * Test the experiment ID and metadata.
	 *
	 * @since 1.5.0
	 */
	public function test_experiment_metadata(): void {
		$this->assertSame( 'text-to-speech', Text_To_Speech::get_id() );
		$this->assertSame( 'experimental', $this->experiment->get_stability() );
		$this->assertSame( 'text_to_speech_conversion', $this->experiment->get_capability() );
		$this->assertNotEmpty( $this->experiment->get_label() );
		$this->assertNotEmpty( $this->experiment->get_description() );
	}

	/**
	 * Test that the experiment is registered in the default experiment list.
	 *
	 * @since 1.5.0
	 */
	public function test_experiment_is_registered_as_default(): void {
		$classes = apply_filters( 'wpai_default_feature_classes', array() );

		$this->assertArrayHasKey( 'text-to-speech', $classes );
		$this->assertSame( Text_To_Speech::class, $classes['text-to-speech'] );
	}

	/**
	 * Test that register() registers the post meta keys.
	 *
	 * @since 1.5.0
	 */
	public function test_register_registers_post_meta(): void {
		$this->experiment->register();

		$this->assertTrue( registered_meta_key_exists( 'post', Job_Manager::META_DISPLAY ) );
		$this->assertTrue( registered_meta_key_exists( 'post', Job_Manager::META_AUDIO_ID ) );
		$this->assertTrue( registered_meta_key_exists( 'post', Job_Manager::META_STATUS ) );
		$this->assertTrue( registered_meta_key_exists( 'post', Job_Manager::META_ERROR ) );
		$this->assertTrue( registered_meta_key_exists( 'post', Job_Manager::META_UPDATED ) );
	}

	/**
	 * Test that the display toggle defaults to true.
	 *
	 * @since 1.5.0
	 */
	public function test_display_meta_defaults_to_true(): void {
		$this->experiment->register();

		$post_id = self::factory()->post->create();

		$this->assertTrue( (bool) get_post_meta( $post_id, Job_Manager::META_DISPLAY, true ) );
	}

	/**
	 * Test that register() wires the cron hook, REST routes, abilities, and
	 * the content filter.
	 *
	 * @since 1.5.0
	 */
	public function test_register_wires_hooks(): void {
		$this->experiment->register();

		$this->assertNotFalse( has_action( Job_Manager::CRON_HOOK, array( $this->experiment, 'process_chunk' ) ) );
		$this->assertNotFalse( has_filter( 'the_content', array( $this->experiment, 'render_audio_player' ) ) );
		$this->assertNotFalse( has_action( 'wp_abilities_api_init', array( $this->experiment, 'register_abilities' ) ) );
		$this->assertNotFalse( has_action( 'rest_api_init', array( $this->experiment, 'register_rest_routes' ) ) );
		$this->assertNotFalse( has_action( 'wp_enqueue_scripts', array( $this->experiment, 'enqueue_frontend_assets' ) ) );
		$this->assertFalse( has_action( 'enqueue_block_assets', array( $this->experiment, 'enqueue_block_assets' ) ) );
	}

	/**
	 * Test that the editor gets the stylesheet alongside the panel script.
	 *
	 * @since 1.5.0
	 */
	public function test_editor_assets_include_styles(): void {
		set_current_screen( 'post' );

		$this->experiment->enqueue_assets();

		set_current_screen( 'front' );

		$this->assertTrue( wp_style_is( 'ai_text_to_speech', 'enqueued' ) );
	}

	/**
	 * Test that the front end loads the stylesheet on a post that renders
	 * the player.
	 *
	 * @since 1.5.0
	 */
	public function test_frontend_styles_enqueued_when_player_renders(): void {
		list( $post_id ) = $this->create_post_with_audio();

		$this->go_to( get_permalink( $post_id ) );
		$this->experiment->enqueue_frontend_assets();

		$this->assertTrue( wp_style_is( 'ai_text_to_speech', 'enqueued' ) );
	}

	/**
	 * Test that the front end skips the stylesheet wherever no player renders.
	 *
	 * @since 1.5.0
	 */
	public function test_frontend_styles_skipped_without_player(): void {
		list( $hidden_id ) = $this->create_post_with_audio();
		update_post_meta( $hidden_id, Job_Manager::META_DISPLAY, false );

		list( $protected_id ) = $this->create_post_with_audio( array( 'post_password' => 'secret' ) );

		$cases = array(
			'post without audio'  => get_permalink( self::factory()->post->create() ),
			'display toggled off' => get_permalink( $hidden_id ),
			'password required'   => get_permalink( $protected_id ),
			'home page'           => home_url( '/' ),
		);

		foreach ( $cases as $case => $url ) {
			wp_dequeue_style( 'ai_text_to_speech' );

			$this->go_to( $url );
			$this->experiment->enqueue_frontend_assets();

			$this->assertFalse( wp_style_is( 'ai_text_to_speech', 'enqueued' ), $case );
		}
	}

	/**
	 * Test that the voice settings field is exposed.
	 *
	 * @since 1.5.0
	 */
	public function test_settings_fields_include_voice(): void {
		$fields = $this->experiment->get_settings_fields();

		$this->assertCount( 1, $fields );
		$this->assertSame( 'voice', $fields[0]['id'] );
		$this->assertSame( 'text', $fields[0]['type'] );

		// No provider declares its voices, so the field is free text with help.
		$this->assertArrayNotHasKey( 'elements', $fields[0] );
		$this->assertNotEmpty( $fields[0]['description'] );
	}

	/**
	 * Test that the voice field becomes a select without help text when voices are declared.
	 *
	 * @since 1.5.0
	 */
	public function test_settings_fields_voice_select_when_voices_declared(): void {
		$filter = static function (): array {
			return array( 'alloy', 'nova' );
		};
		add_filter( 'wpai_tts_supported_voices', $filter );

		$fields = $this->experiment->get_settings_fields();

		remove_filter( 'wpai_tts_supported_voices', $filter );

		$this->assertNotEmpty( $fields[0]['elements'] );
		$this->assertArrayNotHasKey( 'description', $fields[0] );
	}

	/**
	 * Creates a post with a fake audio attachment and TTS meta.
	 *
	 * @since 1.5.0
	 *
	 * @param array<string, mixed> $post_args Optional. Extra post arguments. Default empty.
	 * @return array{0: int, 1: int} The post ID and attachment ID.
	 */
	private function create_post_with_audio( array $post_args = array() ): array {
		$post_id = self::factory()->post->create( array_merge( array( 'post_content' => 'Hello world content.' ), $post_args ) );

		$attachment_id = self::factory()->attachment->create_object(
			array(
				'file'           => 'post-audio-' . $post_id . '.mp3',
				'post_parent'    => $post_id,
				'post_mime_type' => 'audio/mpeg',
			)
		);

		update_post_meta( $post_id, Job_Manager::META_AUDIO_ID, $attachment_id );

		return array( $post_id, $attachment_id );
	}

	/**
	 * Simulates the main loop on the singular view of the given post.
	 *
	 * @since 1.5.0
	 *
	 * @param int $post_id The post ID.
	 */
	private function enter_singular_loop( int $post_id ): void {
		$this->go_to( get_permalink( $post_id ) );

		global $wp_query;
		$wp_query->the_post();
	}

	/**
	 * Test that the player is prepended on the singular view when enabled.
	 *
	 * @since 1.5.0
	 */
	public function test_player_renders_on_singular_view(): void {
		list( $post_id ) = $this->create_post_with_audio();

		$this->experiment->register();
		$this->enter_singular_loop( $post_id );

		$output = $this->experiment->render_audio_player( 'CONTENT' );

		$this->assertStringContainsString( 'wpai-tts-player', $output );
		$this->assertStringContainsString( '<audio controls', $output );
		// Player comes before the content.
		$this->assertLessThan( strpos( $output, 'CONTENT' ), strpos( $output, 'wpai-tts-player' ) );
	}

	/**
	 * Test that the excerpt generated from the content on the singular view
	 * leaves out the player, while the content keeps it.
	 *
	 * @since 1.6.0
	 */
	public function test_player_left_out_of_generated_excerpt(): void {
		list( $post_id ) = $this->create_post_with_audio(
			array(
				'post_content' => 'Tomatoes are ripe today.',
				'post_excerpt' => '',
			)
		);

		$this->experiment->register();
		$this->enter_singular_loop( $post_id );

		$this->assertSame( 'Tomatoes are ripe today.', get_the_excerpt() );
		$this->assertStringContainsString( 'wpai-tts-player', apply_filters( 'the_content', 'CONTENT' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
	}

	/**
	 * Test that the player is suppressed when the display toggle is off.
	 *
	 * @since 1.5.0
	 */
	public function test_player_hidden_when_display_toggle_off(): void {
		list( $post_id ) = $this->create_post_with_audio();
		update_post_meta( $post_id, Job_Manager::META_DISPLAY, false );

		$this->experiment->register();
		$this->enter_singular_loop( $post_id );

		$this->assertSame( 'CONTENT', $this->experiment->render_audio_player( 'CONTENT' ) );
	}

	/**
	 * Test that the player is not rendered without an audio attachment.
	 *
	 * @since 1.5.0
	 */
	public function test_player_hidden_without_audio(): void {
		$post_id = self::factory()->post->create();

		$this->experiment->register();
		$this->enter_singular_loop( $post_id );

		$this->assertSame( 'CONTENT', $this->experiment->render_audio_player( 'CONTENT' ) );
	}

	/**
	 * Test that the player is not rendered outside the main loop, so REST
	 * responses and server-side AI context never contain player markup.
	 *
	 * @since 1.5.0
	 */
	public function test_player_hidden_outside_the_loop(): void {
		list( $post_id ) = $this->create_post_with_audio();

		$this->experiment->register();
		// No go_to()/the_post(): not a singular main-query loop.

		$this->assertSame( 'CONTENT', $this->experiment->render_audio_player( 'CONTENT' ) );
	}

	/**
	 * Test that the player is not rendered for a password-protected post
	 * whose password has not been entered.
	 *
	 * @since 1.5.0
	 */
	public function test_player_hidden_when_password_required(): void {
		list( $post_id ) = $this->create_post_with_audio( array( 'post_password' => 'secret' ) );

		$this->experiment->register();
		$this->enter_singular_loop( $post_id );

		$this->assertSame( 'CONTENT', $this->experiment->render_audio_player( 'CONTENT' ) );
	}

	/**
	 * Test that users who can edit an unpublished post see its player, so
	 * they can check it before publishing.
	 *
	 * @since 1.5.0
	 */
	public function test_player_renders_on_draft_for_editor(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		list( $post_id ) = $this->create_post_with_audio( array( 'post_status' => 'draft' ) );

		$this->experiment->register();
		$this->enter_singular_loop( $post_id );

		$this->assertStringContainsString( 'wpai-tts-player', $this->experiment->render_audio_player( 'CONTENT' ) );
	}

	/**
	 * Test that a private post's player is shown to users who can edit it,
	 * but not to other readers, since the audio file itself is public.
	 *
	 * @since 1.5.0
	 */
	public function test_private_post_player_only_for_editors(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		list( $post_id ) = $this->create_post_with_audio( array( 'post_status' => 'private' ) );

		$this->experiment->register();
		$this->enter_singular_loop( $post_id );

		$this->assertStringContainsString( 'wpai-tts-player', $this->experiment->render_audio_player( 'CONTENT' ) );

		// A reader who may see private posts but not edit this one.
		$reader_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $reader_id )->add_cap( 'read_private_posts' );
		wp_set_current_user( $reader_id );

		$this->enter_singular_loop( $post_id );

		$this->assertSame( $post_id, get_the_ID() );
		$this->assertSame( 'CONTENT', $this->experiment->render_audio_player( 'CONTENT' ) );
	}

	/**
	 * Test that adding or removing a post's password hides or restores its
	 * audio for visitors.
	 *
	 * @since 1.5.0
	 */
	public function test_password_change_syncs_audio_visibility(): void {
		list( $post_id, $attachment_id ) = $this->create_post_with_audio();

		$this->experiment->register();

		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_password' => 'secret',
			)
		);
		$this->assertSame( 'private', get_post( $attachment_id )->post_status );

		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_password' => '',
			)
		);
		$this->assertSame( 'inherit', get_post( $attachment_id )->post_status );
	}

	/**
	 * Test that the wpai_tts_player_markup filter can replace the markup.
	 *
	 * @since 1.5.0
	 */
	public function test_player_markup_is_filterable(): void {
		list( $post_id ) = $this->create_post_with_audio();

		add_filter(
			'wpai_tts_player_markup',
			static function () {
				return '<p>CUSTOM PLAYER</p>';
			}
		);

		$this->experiment->register();
		$this->enter_singular_loop( $post_id );

		$this->assertSame( '<p>CUSTOM PLAYER</p>CONTENT', $this->experiment->render_audio_player( 'CONTENT' ) );
	}

	/**
	 * Test that the display toggle saves over REST with and without custom fields support.
	 *
	 * @since x.x.x
	 *
	 * @dataProvider data_display_toggle_params
	 *
	 * @param list<string>         $supports The features the post type supports.
	 * @param array<string, mixed> $params   The request parameters.
	 */
	public function test_display_toggle_saves_over_rest( array $supports, array $params ): void {
		global $wp_rest_server;

		register_post_type(
			'wpai_tts_cpt',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'supports'     => $supports,
			)
		);
		$this->experiment->register();

		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		do_action( 'rest_api_init', $wp_rest_server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		[ $post_id ] = $this->create_post_with_audio( array( 'post_type' => 'wpai_tts_cpt' ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/wpai_tts_cpt/' . $post_id );
		$request->set_body_params( $params );

		add_filter( 'auth_post_meta_' . Job_Manager::META_DISPLAY, '__return_false' );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );

		remove_filter( 'auth_post_meta_' . Job_Manager::META_DISPLAY, '__return_false' );
		$data = rest_do_request( $request )->get_data();

		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		unset( $GLOBALS['wp_rest_additional_fields']['wpai_tts_cpt'] );

		$this->assertSame( $params, array_intersect_key( $data, $params ) );
		$this->assertSame( ! isset( $data['meta'] ), isset( $data[ Job_Manager::META_DISPLAY ] ) );

		$this->enter_singular_loop( $post_id );
		$this->assertSame( 'Content', $this->experiment->render_audio_player( 'Content' ) );

		unregister_post_type( 'wpai_tts_cpt' );
	}

	/**
	 * Data provider.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, array{0: list<string>, 1: array<string, mixed>}>
	 */
	public static function data_display_toggle_params(): array {
		return array(
			'with custom fields'    => array( array( 'editor', 'custom-fields' ), array( 'meta' => array( Job_Manager::META_DISPLAY => false ) ) ),
			'without custom fields' => array( array( 'editor' ), array( Job_Manager::META_DISPLAY => false ) ),
		);
	}
}
