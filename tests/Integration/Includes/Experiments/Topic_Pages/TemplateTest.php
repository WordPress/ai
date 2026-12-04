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

	public function test_preset_adds_missing_blocks_without_duplicating_existing_ones(): void {
		$id = self::factory()->post->create(
			array(
				'post_type'    => 'wp_template',
				'post_status'  => 'publish',
				'post_name'    => 'category',
				'post_content' => '<!-- wp:query-title {"type":"archive"} /--><!-- wp:ai/topic-summary /--><!-- wp:query /-->',
			)
		);
		wp_set_object_terms( $id, get_stylesheet(), 'wp_theme' );
		( new Template() )->register();
		$preset = get_block_template( get_stylesheet() . '//' . Template::SLUG );

		foreach ( array( 'summary', 'overview', 'timeline' ) as $section ) {
			$this->assertSame( 1, substr_count( $preset->content, '<!-- wp:ai/topic-' . $section ) );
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

			// Explicit content is preserved, including when a numeric term template is created.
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
		} finally {
			remove_filter( 'rest_pre_insert_wp_template', array( $template, 'prepare_new_template' ), 10, 2 );
		}
	}

	/**
	 * Preserves encoded term slugs and rejects template names WordPress would truncate.
	 *
	 * @since x.x.x
	 */
	public function test_template_creation_handles_encoded_and_overlong_slugs(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$template = new Template();
		$template->register();
		add_filter( 'rest_pre_insert_wp_template', array( $template, 'prepare_new_template' ), 10, 2 );
		try {
			foreach ( array( 'caf%c3%a9', str_repeat( 'a', 191 ), str_repeat( 'a', 192 ), str_repeat( '庭', 22 ) ) as $slug ) {
				wp_update_term( $this->term_id, 'category', array( 'slug' => $slug ) );
				$request = new \WP_REST_Request( 'POST', '/wp/v2/templates' );
				$request->set_body_params(
					array(
						'slug'  => 'category-' . $slug,
						'title' => 'Category template',
					)
				);
				$response = rest_do_request( $request );
				if ( strlen( 'category-' . sanitize_title( $slug ) ) > 200 ) {
					$this->assertSame( 400, $response->get_status() );
					$this->assertSame( 'topic_template_slug_too_long', $response->get_data()['code'] );
					$this->assertNull( get_block_template( get_stylesheet() . '//category-' . $slug ) );
				} else {
					$this->assertSame( 201, $response->get_status() );
					$this->assertStringContainsString( 'wp:ai/topic-summary', $response->get_data()['content']['raw'] );
					wp_delete_post( (int) $response->get_data()['wp_id'], true );
				}
			}
		} finally {
			remove_filter( 'rest_pre_insert_wp_template', array( $template, 'prepare_new_template' ), 10, 2 );
		}
	}
}
