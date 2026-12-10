<?php
/**
 * Integration tests for the AI Workspace admin page's prompt seed.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Experiments\AI_Workspace;

use WP_UnitTestCase;
use WordPress\AI\Experiments\AI_Workspace\Admin_Page;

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
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		unset( $_GET[ Admin_Page::PROMPT_QUERY_ARG ], $_GET[ Admin_Page::POST_QUERY_ARG ] );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		$this->reset_enqueue_registries();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * A query is cut to the cap and reduced to plain text, one with no usable text gives no seed, and the
	 * prompt wins over a post handoff when both are present.
	 *
	 * Each `seed_for()` call resets the script registries and clears the query it set, so the steps start
	 * from the same state.
	 *
	 * @since 1.6.0
	 */
	public function test_prompt_seed_is_capped_plain_text_absent_or_preferred_over_a_post() {
		$seed = $this->seed_for( array( Admin_Page::PROMPT_QUERY_ARG => str_repeat( 'é', 2000 ) ) );

		$this->assertSame( 500, mb_strlen( $seed['prompt'] ), 'A 2,000-character query is cut to 500 characters.' );
		$this->assertSame( str_repeat( 'é', 500 ), $seed['prompt'], 'The cut keeps the first 500 characters.' );

		$seed = $this->seed_for( array( Admin_Page::PROMPT_QUERY_ARG => "<script>alert(1)</script>posts with <b>no</b>\nfeatured image" ) );

		$this->assertSame( 'posts with no featured image', $seed['prompt'], 'A query with markup arrives as plain text on one line.' );

		foreach ( array( '', "   \n\t ", '<b></b>', array( 'one', 'two' ) ) as $query ) {
			$this->assertNull( $this->seed_for( array( Admin_Page::PROMPT_QUERY_ARG => $query ) ), sprintf( 'Query %s must give no seed.', wp_json_encode( $query ) ) );
		}

		$post_id = $this->factory->post->create( array( 'post_title' => 'A handed-off post' ) );

		$seed = $this->seed_for(
			array(
				Admin_Page::POST_QUERY_ARG   => (string) $post_id,
				Admin_Page::PROMPT_QUERY_ARG => 'list my drafts',
			)
		);

		$this->assertSame( 'prompt', $seed['status'], 'The prompt wins over a post handoff.' );
		$this->assertSame( 'list my drafts', $seed['prompt'] );
		$this->assertSame( 0, $seed['postId'] );
		$this->assertSame( '', $seed['title'] );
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
