<?php
/**
 * Tests for the Guidelines service class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Services
 */

namespace WordPress\AI\Tests\Integration\Includes\Services;

use WP_UnitTestCase;
use WordPress\AI\Services\Guidelines;

/**
 * Guidelines test case.
 *
 * @since 0.8.0
 */
class Guidelines_Test extends WP_UnitTestCase {

	use Guidelines_CPT_Helpers;

	/**
	 * Service instance.
	 *
	 * @var \WordPress\AI\Services\Guidelines
	 */
	private Guidelines $service;

	/**
	 * Set up test case.
	 *
	 * @since 0.8.0
	 */
	public function setUp(): void {
		parent::setUp();
		Guidelines::reset_cache();
		$this->service = Guidelines::get_instance();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.8.0
	 */
	public function tearDown(): void {
		Guidelines::reset_cache();
		remove_all_filters( 'wpai_use_guidelines' );
		remove_all_filters( 'wpai_max_guideline_length' );

		parent::tearDown();
	}

	/**
	 * Tests that the service is unavailable and returns null when the CPT is not registered.
	 *
	 * @since 0.8.0
	 */
	public function test_is_unavailable_when_cpt_not_registered(): void {
		if ( post_type_exists( Guidelines::POST_TYPE ) ) {
			unregister_post_type( Guidelines::POST_TYPE );
		}
		Guidelines::reset_cache();

		$this->assertFalse(
			$this->service->is_available(),
			'Should return false when the knowledge CPT is not registered'
		);
		$this->assertNull(
			$this->service->get_guidelines(),
			'Should return null when CPT is not registered'
		);
	}

	/**
	 * Tests that get_guidelines() returns null when there is no usable row.
	 *
	 * The Settings → Guidelines page treats the published row as the canonical
	 * one, so anything else is a placeholder the service must not read.
	 *
	 * @since 0.8.0
	 */
	public function test_get_guidelines_returns_null_without_usable_rows(): void {
		$this->register_guidelines_cpt();

		$this->assertNull(
			$this->service->get_guidelines(),
			'Should return null when no guideline row exists'
		);
		$this->assertSame(
			'',
			$this->service->format_for_prompt( array( 'site', 'copy' ) ),
			'Should return empty string when no guidelines exist'
		);

		$this->create_guidelines_post(
			array( 'site' => 'Use a professional tone.' ),
			'draft'
		);

		$this->assertNull(
			$this->service->get_guidelines( 'site' ),
			'Should ignore rows that are not published'
		);

		$this->create_guideline_row( Guidelines::scope_slug( 'copy' ), '' );

		$this->assertNull(
			$this->service->get_guidelines(),
			'Should return null when the row exists but has no content'
		);
	}

	/**
	 * Tests that get_guidelines() returns keyed rows, filters by scope, caches, and formats them for prompts.
	 *
	 * @since 0.8.0
	 */
	public function test_get_guidelines_and_format_for_prompt(): void {
		$this->register_guidelines_cpt();
		$this->create_guidelines_post(
			array(
				'copy' => 'Keep sentences under 25 words.',
				'site' => 'Use a professional tone.',
			)
		);

		$guidelines = $this->service->get_guidelines();

		$this->assertIsArray( $guidelines, 'Should return an array' );
		$this->assertEquals( 'Keep sentences under 25 words.', $guidelines['copy'], 'Should return the copy scope.' );
		$this->assertEquals( 'Use a professional tone.', $guidelines['site'], 'Should return the site scope.' );
		$this->assertEquals( $guidelines, $this->service->get_guidelines(), 'Repeated calls should return the same cached result.' );

		$guidelines = $this->service->get_guidelines( 'copy' );

		$this->assertArrayHasKey( 'copy', $guidelines, 'Scope filter should keep the requested scope.' );
		$this->assertArrayNotHasKey( 'site', $guidelines, 'Scope filter should remove other scopes.' );

		$this->assertNull(
			$this->service->get_guidelines( 'nonexistent' ),
			'Should return null for a nonexistent scope'
		);

		$result = $this->service->format_for_prompt( array( 'site', 'copy', 'images' ) );

		$this->assertStringContainsString( '<guidelines>', $result, 'Prompt should open the guidelines element.' );
		$this->assertStringContainsString( '</guidelines>', $result, 'Prompt should close the guidelines element.' );
		$this->assertStringContainsString( '<site-context>Use a professional tone.</site-context>', $result, 'Prompt should include the site context.' );
		$this->assertStringContainsString( '<copy-guidelines>Keep sentences under 25 words.</copy-guidelines>', $result, 'Prompt should include the copy guidelines.' );
		$this->assertStringNotContainsString( '<image-guidelines>', $result, 'Prompt should skip empty scopes.' );
	}

	/**
	 * Tests block guidelines lookup and their inclusion in prompts.
	 *
	 * `foo/bar-baz` and `foo-bar/baz` would collide if the namespace separator
	 * were encoded as `-`.
	 *
	 * @since 0.8.0
	 */
	public function test_block_guidelines(): void {
		$this->register_guidelines_cpt();
		$this->create_block_guideline( 'core/paragraph', 'Keep paragraphs concise.' );

		$this->assertEquals( 'Keep paragraphs concise.', $this->service->get_block_guidelines( 'core/paragraph' ), 'Should return the block guidelines.' );
		$this->assertStringContainsString(
			'<block-guidelines>Keep paragraphs concise.</block-guidelines>',
			$this->service->format_for_prompt( array( 'site' ), 'core/paragraph' ),
			'Block guidelines alone should still produce a prompt string.'
		);

		$this->create_block_guideline( 'foo/bar-baz', 'First block.' );
		$this->create_block_guideline( 'foo-bar/baz', 'Second block.' );

		$this->assertSame( 'First block.', $this->service->get_block_guidelines( 'foo/bar-baz' ), 'Similar block names should be kept apart (first).' );
		$this->assertSame( 'Second block.', $this->service->get_block_guidelines( 'foo-bar/baz' ), 'Similar block names should be kept apart (second).' );

		$this->create_guidelines_post( array( 'site' => 'Professional tone.' ) );

		$this->assertNull(
			$this->service->get_block_guidelines( 'core/heading' ),
			'Should return null for a block without guidelines'
		);

		$result = $this->service->format_for_prompt( array( 'site' ), 'core/paragraph' );

		$this->assertStringContainsString( '<site-context>Professional tone.</site-context>', $result, 'Prompt should include scope guidelines.' );
		$this->assertStringContainsString( '<block-guidelines>Keep paragraphs concise.</block-guidelines>', $result, 'Prompt should include block guidelines.' );
	}

	/**
	 * Tests that format_for_prompt() truncates long guidelines, and that the
	 * wpai_max_guideline_length filter is applied.
	 *
	 * @since 0.8.0
	 */
	public function test_format_for_prompt_truncates_long_guidelines(): void {
		$this->register_guidelines_cpt();
		$this->create_guidelines_post( array( 'site' => str_repeat( 'a', 6000 ) ) );

		$result = $this->service->format_for_prompt( array( 'site' ) );

		// Default max is 5000 chars per scope.
		preg_match( '/<site-context>(.*?)<\/site-context>/s', $result, $matches );
		$this->assertNotEmpty( $matches, 'Prompt should include the site context.' );
		$this->assertEquals( 5000, mb_strlen( $matches[1], 'UTF-8' ), 'Content should be truncated to the default maximum.' );

		add_filter(
			'wpai_max_guideline_length',
			static function (): int {
				return 100;
			}
		);
		Guidelines::reset_cache();

		$result = $this->service->format_for_prompt( array( 'site' ) );

		preg_match( '/<site-context>(.*?)<\/site-context>/s', $result, $matches );
		$this->assertNotEmpty( $matches, 'Prompt should include the site context with the filter.' );
		$this->assertEquals( 100, mb_strlen( $matches[1], 'UTF-8' ), 'Content should be truncated to the filtered maximum.' );
	}

	/**
	 * Tests that the wpai_use_guidelines filter can disable guidelines.
	 *
	 * @since 0.8.0
	 */
	public function test_wpai_use_guidelines_filter_disables(): void {
		$this->register_guidelines_cpt();
		$this->create_guidelines_post( array( 'site' => 'Professional tone.' ) );
		$this->create_block_guideline( 'core/paragraph', 'Keep paragraphs concise.' );

		add_filter( 'wpai_use_guidelines', '__return_false' );

		$this->assertNull(
			$this->service->get_guidelines(),
			'Should return null when filter disables guidelines'
		);
		$this->assertSame(
			'',
			$this->service->format_for_prompt( array( 'site' ) ),
			'Should return empty string when filter disables guidelines'
		);
		$this->assertNull(
			$this->service->get_block_guidelines( 'core/paragraph' ),
			'Should return null for block guidelines when filter disables guidelines'
		);
	}

	/**
	 * Tests that guideline-typed rows are read when the taxonomy is registered.
	 *
	 * @since 1.4.0
	 */
	public function test_get_guidelines_reads_guideline_typed_rows_when_taxonomy_registered(): void {
		$this->register_guidelines_cpt();
		$this->register_guidelines_taxonomy();
		$this->create_guidelines_post( array( 'site' => 'Professional tone.' ) );

		$guidelines = $this->service->get_guidelines( 'site' );

		$this->assertIsArray( $guidelines, 'Should read rows that carry the guideline term' );
		$this->assertEquals( 'Professional tone.', $guidelines['site'] );
	}

	/**
	 * Tests that rows of other knowledge types are ignored.
	 *
	 * The post type is shared, so a foreign row can hold a `guideline-*` slug.
	 * Such a row must never reach a prompt.
	 *
	 * @since 1.4.0
	 */
	public function test_get_guidelines_ignores_rows_of_other_knowledge_types(): void {
		$this->register_guidelines_cpt();
		$this->register_guidelines_taxonomy();

		$post_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Guidelines::POST_TYPE,
				'post_status'  => 'publish',
				'post_name'    => Guidelines::scope_slug( 'site' ),
				'post_title'   => 'Guideline site',
				'post_content' => 'Not a guideline.',
			)
		);
		wp_set_object_terms( $post_id, 'note', Guidelines::TAXONOMY );
		Guidelines::reset_cache();

		$this->assertNull(
			$this->service->get_guidelines(),
			'Should ignore knowledge rows that are not guideline-typed'
		);
	}
}
