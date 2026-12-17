<?php
/**
 * Integration tests for the AI Workspace admin page's prompt seed.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Experiments\AI_Workspace;

use WP_UnitTestCase;
use WordPress\AI\Experiments\AI_Workspace\Admin_Page;
use WordPress\AI\Experiments\AI_Workspace\REST\Context_Controller;
use WordPress\AI\Experiments\AI_Workspace\Tool_Selector;

/**
 * Admin_Page prompt seed test case.
 *
 * @since 1.6.0
 */
class Admin_PageTest extends WP_UnitTestCase {

	/**
	 * Set up test case.
	 *
	 * @since 1.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		get_post_type_object( 'post' )->show_in_abilities = true;
		get_post_type_object( 'page' )->show_in_abilities = true;
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		unregister_post_type( 'wpai_hidden' );

		foreach ( array( 'post', 'page' ) as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( ! $object ) {
				continue;
			}

			// Unsetting a property WP 7.2 declares leaves it uninitialized, so restore the default.
			if ( property_exists( \WP_Post_Type::class, 'show_in_abilities' ) ) {
				$object->show_in_abilities = true;
			} else {
				unset( $object->show_in_abilities );
			}
		}

		unset( $_GET[ Admin_Page::PROMPT_QUERY_ARG ], $_GET[ Admin_Page::POST_QUERY_ARG ] );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		$this->reset_enqueue_registries();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * A 2,000-character query is cut to 500 characters.
	 *
	 * @since 1.6.0
	 */
	public function test_prompt_seed_is_cut_to_the_cap() {
		$seed = $this->seed_for( array( Admin_Page::PROMPT_QUERY_ARG => str_repeat( 'é', 2000 ) ) );

		$this->assertSame( 500, mb_strlen( $seed['prompt'] ) );
		$this->assertSame( str_repeat( 'é', 500 ), $seed['prompt'] );
	}

	/**
	 * A query with markup arrives as plain text on one line.
	 *
	 * @since 1.6.0
	 */
	public function test_prompt_seed_is_plain_text() {
		$seed = $this->seed_for( array( Admin_Page::PROMPT_QUERY_ARG => "<script>alert(1)</script>posts with <b>no</b>\nfeatured image" ) );

		$this->assertSame( 'posts with no featured image', $seed['prompt'] );
	}

	/**
	 * An empty or whitespace query gives no seed.
	 *
	 * @since 1.6.0
	 */
	public function test_empty_or_whitespace_prompt_gives_no_seed() {
		foreach ( array( '', "   \n\t ", '<b></b>' ) as $query ) {
			$this->assertNull( $this->seed_for( array( Admin_Page::PROMPT_QUERY_ARG => $query ) ), sprintf( 'Query %s must give no seed.', wp_json_encode( $query ) ) );
		}
	}

	/**
	 * A query that is not a string gives no seed.
	 *
	 * @since 1.6.0
	 */
	public function test_non_string_prompt_gives_no_seed() {
		$this->assertNull( $this->seed_for( array( Admin_Page::PROMPT_QUERY_ARG => array( 'one', 'two' ) ) ) );
	}

	/**
	 * The prompt wins over a post handoff when both are present.
	 *
	 * @since 1.6.0
	 */
	public function test_prompt_seed_takes_precedence_over_a_post_seed() {
		$post_id = $this->factory->post->create( array( 'post_title' => 'A handed-off post' ) );

		$seed = $this->seed_for(
			array(
				Admin_Page::POST_QUERY_ARG   => (string) $post_id,
				Admin_Page::PROMPT_QUERY_ARG => 'list my drafts',
			)
		);

		$this->assertSame( 'prompt', $seed['status'] );
		$this->assertSame( 'list my drafts', $seed['prompt'] );
		$this->assertSame( 0, $seed['postId'] );
		$this->assertSame( '', $seed['title'] );
	}

	/**
	 * A post of a type outside the abilities surface is not handed over, even if the user can read it.
	 *
	 * @since x.x.x
	 */
	public function test_seed_unavailable_for_type_without_show_in_abilities() {
		register_post_type( 'wpai_hidden', array( 'public' => true ) );
		$post_id = $this->factory->post->create(
			array(
				'post_type'  => 'wpai_hidden',
				'post_title' => 'Hidden type',
			)
		);

		$seed = $this->seed_for( array( Admin_Page::POST_QUERY_ARG => (string) $post_id ) );

		$this->assertSame( 'unavailable', $seed['status'] );
		$this->assertSame( $post_id, $seed['postId'] );
		$this->assertSame( '', $seed['title'] );
		$this->assertSame( '', $seed['postType'] );
	}

	/**
	 * The page data says whether the chat may add context posts.
	 *
	 * @since x.x.x
	 */
	public function test_page_data_reports_can_add_context() {
		$this->reset_enqueue_registries();
		( new Admin_Page() )->enqueue_assets();

		$data    = (string) wp_scripts()->get_data( 'ai_workspace', 'data' );
		$start   = strpos( $data, '{' );
		$end     = strrpos( $data, '}' );
		$decoded = json_decode( substr( $data, (int) $start, (int) $end - (int) $start + 1 ), true );

		$this->assertIsArray( $decoded );
		$this->assertArrayHasKey( 'canAddContext', $decoded );
		// Top-level scalars are localized as strings: "1" or "".
		$this->assertSame( ( new Tool_Selector() )->can_read_context(), (bool) $decoded['canAddContext'] );
		$this->assertSame( Context_Controller::CONTEXT_ROUTE, $decoded['rest']['routes']['context'] );
	}

	/**
	 * Runs the workspace enqueue with the given query arguments and returns the seed.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $query The query arguments.
	 * @return array<string, mixed>|null The decoded seed.
	 */
	private function seed_for( array $query ): ?array {
		$this->reset_enqueue_registries();

		foreach ( $query as $key => $value ) {
			$_GET[ $key ] = $value;
		}

		( new Admin_Page() )->enqueue_assets();

		foreach ( array_keys( $query ) as $key ) {
			unset( $_GET[ $key ] );
		}

		$data  = (string) wp_scripts()->get_data( 'ai_workspace', 'data' );
		$start = strpos( $data, '{' );
		$end   = strrpos( $data, '}' );

		$this->assertNotFalse( $start );
		$this->assertNotFalse( $end );

		$decoded = json_decode( substr( $data, (int) $start, (int) $end - (int) $start + 1 ), true );

		$this->assertIsArray( $decoded );
		$this->assertArrayHasKey( 'seed', $decoded );

		return $decoded['seed'];
	}

	/**
	 * Resets the script and style registries, which otherwise outlive a test.
	 *
	 * @since 1.6.0
	 */
	private function reset_enqueue_registries(): void {
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Resetting the enqueue registries between tests.
		$GLOBALS['wp_styles']  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Resetting the enqueue registries between tests.
	}
}
