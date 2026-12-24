<?php
/**
 * Category template selection.
 *
 * @package WordPress\AI\Tests
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\Topic_Pages;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Topic_Pages\Template;

class TemplateTest extends WP_UnitTestCase {

	private int $term_id;
	private string $stylesheet;

	public function setUp(): void {
		parent::setUp();
		$this->stylesheet = get_stylesheet();
		switch_theme( 'twentytwentyfive' );
		$this->term_id = self::factory()->category->create();
		self::factory()->post->create_many(
			5,
			array(
				'post_status'   => 'publish',
				'post_category' => array( $this->term_id ),
			)
		);
		$this->go_to( get_category_link( $this->term_id ) );
	}

	public function tearDown(): void {
		unregister_block_template( 'ai//' . Template::SLUG );
		switch_theme( $this->stylesheet );
		parent::tearDown();
	}

	public function test_preset_keeps_theme_layout_and_adds_each_section_once(): void {
		$template = new Template();
		$template->register();
		$preset = get_block_template( get_stylesheet() . '//' . Template::SLUG );
		$this->assertNotNull( $preset );

		foreach ( array( 'summary', 'overview', 'timeline' ) as $section ) {
			$this->assertSame( 1, substr_count( $preset->content, '<!-- wp:ai/topic-' . $section ) );
		}

		$this->assertStringContainsString( '"slug":"header"', $preset->content );
		$this->assertStringContainsString( '"slug":"footer"', $preset->content );
		$this->assertStringContainsString( 'wp:query', $preset->content );
		$this->assertSame( Template::SLUG . '.php', $template->hierarchy( array( 'category.php', 'archive.php' ) )[0] );
	}

	public function test_specific_category_template_wins_over_the_preset(): void {
		$term = get_term( $this->term_id );
		$id   = self::factory()->post->create(
			array(
				'post_type'    => 'wp_template',
				'post_status'  => 'publish',
				'post_name'    => 'category-' . $term->slug,
				'post_content' => '<!-- wp:paragraph --><p>Custom category.</p><!-- /wp:paragraph -->',
			)
		);
		wp_set_object_terms( $id, get_stylesheet(), 'wp_theme' );
		$original = array( 'category-' . $term->slug . '.php', 'category.php' );
		$this->assertSame( $original, ( new Template() )->hierarchy( $original ) );
	}

	public function test_category_below_five_keeps_the_normal_archive(): void {
		$posts = ( new \WP_Query(
			array(
				'category'       => $this->term_id,
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		) )->posts;
		wp_delete_post( $posts[0]->ID, true );
		$original = array( 'category.php', 'archive.php' );
		$this->assertSame( $original, ( new Template() )->hierarchy( $original ) );
	}

	public function test_editor_link_requires_site_editor_access_and_an_eligible_category(): void {
		$template = new Template();
		$term     = get_term( $this->term_id );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectOutputString( '' );
		$template->render_editor_link( $term );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$template->render_editor_link( get_term( self::factory()->category->create() ) );
		switch_theme( 'twentytwentyone' );
		$template->render_editor_link( $term );
	}

	public function test_editor_link_prefers_the_slug_template_over_the_numeric_fallback(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$template = new Template();
		$term     = get_term( $this->term_id );

		foreach ( array( $term->term_id, $term->slug ) as $suffix ) {
			$slug = 'category-' . $suffix;
			$id   = self::factory()->post->create(
				array(
					'post_type'   => 'wp_template',
					'post_status' => 'publish',
					'post_name'   => $slug,
				)
			);
			wp_set_object_terms( $id, get_stylesheet(), 'wp_theme' );
			ob_start();
			$template->render_editor_link( $term );
			$html = ob_get_clean();
			$this->assertStringContainsString( rawurlencode( '/wp_template/' . get_stylesheet() . '//' . $slug ), $html );
		}
	}

	public function test_rest_creation_prefills_only_new_empty_eligible_category_templates(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$template = new Template();
		$template->register();
		add_filter( 'rest_pre_insert_wp_template', array( $template, 'prepare_new_template' ), 10, 2 );
		$term = get_term( $this->term_id );

		try {
			$request = new \WP_REST_Request( 'POST', '/wp/v2/templates' );
			$request->set_body_params(
				array(
					'slug'  => 'category-' . $term->slug,
					'title' => 'Native category template',
				)
			);
			$response = rest_do_request( $request );
			$this->assertSame( 201, $response->get_status() );
			$data = $response->get_data();
			$this->assertStringContainsString( '"slug":"header"', $data['content']['raw'] );
			$this->assertStringContainsString( '"slug":"footer"', $data['content']['raw'] );
			$this->assertStringContainsString( 'wp:query', $data['content']['raw'] );
			foreach ( array( 'summary', 'overview', 'timeline' ) as $section ) {
				$this->assertSame( 1, substr_count( $data['content']['raw'], '<!-- wp:ai/topic-' . $section ) );
			}

			// Clearing an existing template must remain an intentional user edit.
			$update = new \WP_REST_Request( 'POST', '/wp/v2/templates/' . $data['id'] );
			$update->set_body_params( array( 'content' => '' ) );
			$this->assertSame( '', rest_do_request( $update )->get_data()['content']['raw'] );

			// Explicit content is preserved, including on numeric category templates.
			$request->set_body_params(
				array(
					'slug'    => 'category-' . $this->term_id,
					'content' => '<!-- wp:paragraph --><p>Custom.</p><!-- /wp:paragraph -->',
				)
			);
			$this->assertSame( $request['content'], rest_do_request( $request )->get_data()['content']['raw'] );

			$empty_term = get_term( self::factory()->category->create() );
			foreach ( array( 'category-' . $empty_term->slug, 'category', 'tag-example' ) as $slug ) {
				$request->set_body_params(
					array(
						'slug'    => $slug,
						'title'   => 'Empty template',
						'content' => '',
					)
				);
				$this->assertSame( '', rest_do_request( $request )->get_data()['content']['raw'] );
			}

			$long_slug = str_repeat( 'a', 192 );
			wp_update_term( $this->term_id, 'category', array( 'slug' => $long_slug ) );
			$request->set_body_params(
				array(
					'slug'  => 'category-' . $long_slug,
					'title' => 'Overlong category template',
				)
			);
			$too_long = rest_do_request( $request );
			$this->assertSame( 400, $too_long->get_status() );
			$this->assertSame( 'topic_template_slug_too_long', $too_long->get_data()['code'] );
		} finally {
			remove_filter( 'rest_pre_insert_wp_template', array( $template, 'prepare_new_template' ), 10, 2 );
		}
	}
}
