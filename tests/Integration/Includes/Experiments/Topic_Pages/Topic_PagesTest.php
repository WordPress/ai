<?php
/**
 * Topic Pages integration tests.
 *
 * @package WordPress\AI\Tests
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\Topic_Pages;

use WP_UnitTestCase;
use WordPress\AI\Abilities\Topic_Overview\Topic_Overview;
use WordPress\AI\Admin\Uninstall;
use WordPress\AI\Experiments\Topic_Pages\Controller;
use WordPress\AI\Experiments\Topic_Pages\Sources;
use WordPress\AI\Experiments\Topic_Pages\Store;
use WordPress\AI\Experiments\Topic_Pages\Topic_Pages;

class Topic_PagesTest extends WP_UnitTestCase {

	private int $term_id;
	/**
	 * Seeded category posts.
	 *
	 * @var list<int>
	 */
	private array $posts;

	public function setUp(): void {
		parent::setUp();
		$this->term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$this->posts   = self::factory()->post->create_many(
			5,
			array(
				'post_status'   => 'publish',
				'post_category' => array( $this->term_id ),
			)
		);
	}

	private function summary_version( string $text = 'Coverage' ): array {
		return array(
			'content'    => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->',
			'source_ids' => $this->posts,
		);
	}

	private function overview_version( string $text = 'Reviewed coverage', ?int $source_id = null ): array {
		$id   = $source_id ?? $this->posts[0];
		$link = '<cite class="wpai-topic-citation">Sources: <a data-wpai-source-id="' . $id . '" href="' . get_permalink( $id ) . '">Source</a></cite>';

		return array(
			'content'    => str_repeat( '<!-- wp:paragraph --><p>' . $text . ' ' . $link . '</p><!-- /wp:paragraph -->', 2 ),
			'source_ids' => $this->posts,
		);
	}

	public function test_source_selection_hierarchy_bounds_and_eligibility(): void {
		$many = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$many[] = self::factory()->post->create(
				array(
					'post_status'   => 'publish',
					'post_category' => array( $this->term_id ),
					'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '2020-01-01' ) + $i * MONTH_IN_SECONDS ),
					'post_content'  => str_repeat( 'Reported coverage. ', 500 ),
				)
			);
		}

		$sources = new Sources();
		$sample  = $sources->sample( $this->term_id, 10 );
		$this->assertLessThanOrEqual( 10, count( $sample ) );
		$this->assertCount( count( array_unique( $sample ) ), $sample );

		$summary_records = $sources->collect( $this->term_id, 'summary' );
		$this->assertIsArray( $summary_records );
		$this->assertCount( 5, $summary_records );
		$this->assertSame( $this->posts, array_column( $summary_records, 'id' ) );

		$overview_records = $sources->collect( $this->term_id, 'overview' );
		$this->assertIsArray( $overview_records );
		$this->assertLessThanOrEqual( 20, count( $overview_records ) );
		$this->assertLessThanOrEqual( 60000, array_sum( array_map( 'strlen', array_column( $overview_records, 'content' ) ) ) );

		$parent = self::factory()->category->create();
		wp_update_term( $this->term_id, 'category', array( 'parent' => $parent ) );
		$this->assertTrue( $sources->eligible( $parent ) );
		$this->assertTrue( $sources->is_public_source( $this->posts[0], get_term( $parent ) ) );

		$sources->sample( $parent, 10 );
		wp_update_post(
			array(
				'ID'            => $this->posts[0],
				'post_password' => 'secret',
			)
		);
		$this->assertNotContains( $this->posts[0], $sources->sample( $this->term_id, 10 ) );
		Sources::invalidate( array( $this->term_id ), 'category' );
		$this->assertFalse( get_transient( 'wpai_topic_sample_' . $parent . '_10' ) );
		wp_update_post(
			array(
				'ID'            => $this->posts[0],
				'post_password' => '',
			)
		);

		$below = self::factory()->category->create();
		self::factory()->post->create_many(
			4,
			array(
				'post_status'   => 'publish',
				'post_category' => array( $below ),
			)
		);
		$pw_post = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_password' => 'secret',
				'post_category' => array( $below ),
			)
		);
		$this->assertWPError( $sources->collect( $below ) );
		wp_delete_post( $pw_post, true );

		register_post_type(
			'topic_private',
			array(
				'public'     => false,
				'taxonomies' => array( 'category' ),
			)
		);
		self::factory()->post->create(
			array(
				'post_type'     => 'topic_private',
				'post_status'   => 'publish',
				'post_category' => array( $this->term_id ),
			)
		);
		$filter = static fn() => array( 'post', 'topic_private' );
		add_filter( 'wpai_topic_pages_post_types', $filter );
		try {
			$this->assertSame( 30, $sources->query( get_term( $this->term_id ), 1 )->found_posts );
		} finally {
			remove_filter( 'wpai_topic_pages_post_types', $filter );
			unregister_post_type( 'topic_private' );
		}
	}

	public function test_draft_publish_discard_and_conflict_lifecycle(): void {
		$store = new Store();
		$state = $store->save_generated( $this->term_id, 'summary', $this->summary_version( 'First summary' ), '' );
		$this->assertIsArray( $state );
		$state = $store->save_generated( $this->term_id, 'overview', $this->overview_version( 'First overview' ), $state['revision'] );
		$this->assertIsArray( $state );
		$this->assertSame( '', $store->render( $this->term_id, 'summary' ) );
		$this->assertSame( '', $store->render( $this->term_id, 'overview' ) );

		$old   = $state['revision'];
		$state = $store->change( $this->term_id, 'save', 'summary', $state['revision'] );
		$this->assertIsArray( $state );
		$this->assertStringContainsString( 'First summary', $store->render( $this->term_id, 'summary' ) );
		$this->assertSame( '', $store->render( $this->term_id, 'overview' ) );
		$this->assertNotNull( $state['sections']['overview']['draft'] );
		$this->assertWPError( $store->change( $this->term_id, 'save', 'summary', $old ) );

		// Replacement previews stay private until published, and discard keeps published text.
		$state = $store->save_generated( $this->term_id, 'summary', $this->summary_version( 'Replacement' ), $state['revision'] );
		$this->assertStringContainsString( 'First summary', $store->render( $this->term_id, 'summary' ) );
		$this->assertStringNotContainsString( 'Replacement', $store->render( $this->term_id, 'summary' ) );

		$state = $store->change( $this->term_id, 'discard', 'summary', $state['revision'] );
		$this->assertNull( $state['sections']['summary']['draft'] );
		$this->assertStringContainsString( 'First summary', $store->render( $this->term_id, 'summary' ) );
		$this->assertWPError( $store->change( $this->term_id, 'save', 'summary', $state['revision'] ) );
	}

	public function test_only_term_managers_can_access_editorial_state(): void {
		$controller    = new Controller();
		$request       = new \WP_REST_Request( 'GET', '/ai/v1/topic-pages/' . $this->term_id );
		$request['id'] = $this->term_id;

		foreach ( array( 'subscriber', 'author', 'editor', 'administrator' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( in_array( $role, array( 'editor', 'administrator' ), true ), $controller->permission( $request ), $role );
		}

		$user = wp_get_current_user();
		$user->add_cap( 'manage_categories', false );
		$this->assertTrue( current_user_can( 'edit_theme_options' ) );
		$this->assertFalse( $controller->permission( $request ) );

		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Initialize WordPress routes for the permission check.
		do_action( 'rest_api_init', rest_get_server() );
		try {
			$this->assertSame( 403, rest_do_request( $request )->get_status() );
			wp_set_current_user( 0 );
			$invalid       = new \WP_REST_Request( 'GET', '/ai/v1/topic-pages/0' );
			$invalid['id'] = 0;
			$this->assertSame( 401, rest_do_request( $invalid )->get_status() );
		} finally {
			remove_action( 'rest_api_init', array( $controller, 'register_routes' ) );
		}
	}

	public function test_rest_update_validates_payload_and_eligibility(): void {
		$store = new Store();
		$state = $store->save_generated( $this->term_id, 'summary', $this->summary_version( 'Safe preview' ), '' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		update_option( 'wpai_feature_topic-pages_enabled', true );

		$feature            = new Topic_Pages();
		$controller         = new Controller();
		$registered_by_test = false;

		if ( ! wp_has_ability( 'ai/topic-overview' ) ) {
			global $wp_current_filter;
			$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Initialize ability in test context.
			$feature->register_abilities();
			array_pop( $wp_current_filter );
			$registered_by_test = true;
		}

		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Initialize REST routes in integration tests.
		do_action( 'rest_api_init', rest_get_server() );

		try {
			$save = new \WP_REST_Request( 'POST', '/ai/v1/topic-pages/' . $this->term_id );
			$save->set_body_params(
				array(
					'action'   => 'save',
					'section'  => 'summary',
					'revision' => $state['revision'],
					'content'  => '<script>Injected</script>',
				)
			);
			$this->assertSame( 200, rest_do_request( $save )->get_status() );
			$this->assertStringContainsString( 'Safe preview', $store->render( $this->term_id, 'summary' ) );
			$this->assertStringNotContainsString( 'Injected', $store->render( $this->term_id, 'summary' ) );

			$missing = new \WP_REST_Request( 'POST', '/ai/v1/topic-pages/' . $this->term_id );
			$missing->set_body_params(
				array(
					'action'   => 'save',
					'section'  => 'summary',
					'revision' => $store->get( $this->term_id )['revision'],
				)
			);
			$missing_response = rest_do_request( $missing );
			$this->assertSame( 400, $missing_response->get_status() );
			$this->assertSame( 'topic_no_draft', $missing_response->get_data()['code'] );

			foreach ( array( 'all', 'invalid' ) as $bad_section ) {
				$bad = new \WP_REST_Request( 'POST', '/ai/v1/topic-pages/' . $this->term_id );
				$bad->set_body_params(
					array(
						'action'   => 'generate',
						'section'  => $bad_section,
						'revision' => '',
					)
				);
				$this->assertSame( 400, rest_do_request( $bad )->get_status() );
			}

			wp_update_post(
				array(
					'ID'          => $this->posts[0],
					'post_status' => 'draft',
				)
			);
			$below = new \WP_REST_Request( 'POST', '/ai/v1/topic-pages/' . $this->term_id );
			$below->set_body_params(
				array(
					'action'   => 'generate',
					'section'  => 'summary',
					'revision' => $store->get( $this->term_id )['revision'],
				)
			);
			$below_response = rest_do_request( $below );
			$this->assertSame( 400, $below_response->get_status() );
			$this->assertSame( 'topic_below_minimum', $below_response->get_data()['code'] );
		} finally {
			remove_action( 'rest_api_init', array( $controller, 'register_routes' ) );
			if ( $registered_by_test ) {
				wp_unregister_ability( 'ai/topic-overview' );
			}
		}
	}

	public function test_content_structure_and_citation_validation(): void {
		$store = new Store();
		foreach ( array(
			array( 'summary', '<!-- wp:shortcode -->[private-data]<!-- /wp:shortcode -->', $this->posts ),
			array( 'summary', '<!-- wp:paragraph --><p><a href="https://unrelated.example/">Bad</a></p><!-- /wp:paragraph -->', $this->posts ),
			array( 'summary', str_repeat( '<!-- wp:paragraph --><p>Two paragraphs.</p><!-- /wp:paragraph -->', 2 ), $this->posts ),
			array( 'overview', str_repeat( '<!-- wp:paragraph --><p>Uncited claim.</p><!-- /wp:paragraph -->', 2 ), $this->posts ),
			array( 'overview', '<!-- wp:paragraph --><p>One paragraph. <a data-wpai-source-id="' . $this->posts[0] . '" href="' . get_permalink( $this->posts[0] ) . '">Source</a></p><!-- /wp:paragraph -->', $this->posts ),
			array( 'overview', $this->overview_version()['content'], array( $this->posts[1] ) ),
		) as [ $section, $content, $source_ids ] ) {
			$this->assertWPError(
				$store->save_generated(
					$this->term_id,
					$section,
					array(
						'content'    => $content,
						'source_ids' => $source_ids,
					),
					''
				)
			);
		}

		// Valid attributes survive and summary omits citations while tracking sources.
		$styled            = $this->overview_version( 'Quoted content' );
		$styled['content'] = '<!-- wp:paragraph {"fontSize":"small"} --><p class="has-small-font-size">First <cite class="wpai-topic-citation"><a data-wpai-source-id="' . $this->posts[0] . '" href="' . get_permalink( $this->posts[0] ) . '">Source</a></cite></p><!-- /wp:paragraph -->' .
			'<!-- wp:paragraph {"fontSize":"small"} --><p class="has-small-font-size">Second <cite class="wpai-topic-citation"><a data-wpai-source-id="' . $this->posts[1] . '" href="' . get_permalink( $this->posts[1] ) . '">Source</a></cite></p><!-- /wp:paragraph -->';
		$state             = $store->save_generated( $this->term_id, 'overview', $styled, '' );
		$state             = $store->change( $this->term_id, 'save', 'overview', $state['revision'] );
		$this->assertStringContainsString( 'has-small-font-size', $store->render( $this->term_id, 'overview' ) );
		$this->assertStringContainsString( '<cite', $store->render( $this->term_id, 'overview' ) );

		$ability = new Topic_Overview(
			'ai/topic-overview',
			array(
				'label'       => 'Topic overview',
				'description' => 'Topic overview',
			)
		);
		$prepare = new \ReflectionMethod( $ability, 'prepare_sections' );
		$prepare->setAccessible( true );
		$sources = ( new Sources() )->collect( $this->term_id );
		$payload = array(
			'summary'  => array(
				array(
					'text'       => '<script>alert(1)</script> A supported claim.',
					'source_ids' => array( $this->posts[0] ),
				),
			),
			'overview' => array(
				array(
					'text'       => '<script>alert(1)</script> First overview point.',
					'source_ids' => array( $this->posts[0] ),
				),
				array(
					'text'       => 'Second overview point.',
					'source_ids' => array( $this->posts[1] ),
				),
			),
		);
		$result  = $prepare->invoke( $ability, $payload, array( 'summary', 'overview' ), $sources );
		$this->assertIsArray( $result );
		$this->assertStringNotContainsString( '<script>', $result['summary']['content'] );
		$this->assertStringNotContainsString( '<a', $result['summary']['content'] );
		$this->assertStringContainsString( esc_url( (string) get_permalink( $this->posts[0] ) ), $result['overview']['content'] );
		$payload['summary'][0]['source_ids'] = array( 99999999 );
		$this->assertWPError( $prepare->invoke( $ability, $payload, array( 'summary' ), $sources ) );
	}

	/**
	 * Keeps approved content hidden when withdrawn, tracks permalinks, and blocks invalid replacements.
	 *
	 * @dataProvider invalid_draft_cases
	 */
	public function test_source_changes_hide_withdrawn_content_follow_permalinks_and_block_invalid_drafts( string $section, bool $cite_extra ): void {
		$store                   = new Store();
		$approved                = 'overview' === $section ? $this->overview_version( 'Approved text.' ) : $this->summary_version( 'Approved text.' );
		$approved['fingerprint'] = Sources::fingerprint( ( new Sources() )->collect( $this->term_id, $section ) );
		$state                   = $store->save_generated( $this->term_id, $section, $approved, '' );
		$state                   = $store->change( $this->term_id, 'save', $section, $state['revision'] );
		$this->assertSame( array(), $store->state( $this->term_id )['stale'] );
		$extra = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_category' => array( $this->term_id ),
			)
		);

		$draft = $approved;
		unset( $draft['fingerprint'] );
		$draft['source_ids'][] = $extra;
		$draft['content']      = str_replace( 'Approved text.', 'Pending replacement.', $draft['content'] );
		if ( $cite_extra ) {
			$draft['content'] = str_replace( 'data-wpai-source-id="' . $this->posts[0] . '"', 'data-wpai-source-id="' . $extra . '"', $draft['content'] );
		}
		$state = $store->save_generated( $this->term_id, $section, $draft, $state['revision'] );
		$this->assertTrue( $store->state( $this->term_id )['sections'][ $section ]['can_publish'] );

		wp_update_post(
			array(
				'ID'          => $extra,
				'post_status' => 'private',
			)
		);
		$review = $store->state( $this->term_id )['sections'][ $section ];
		$this->assertFalse( $review['can_publish'] );
		$this->assertNotEmpty( $review['publish_error'] );
		$this->assertSame( '', $review['draft']['preview_html'] );
		$this->assertStringContainsString( 'Approved text.', $review['approved']['preview_html'] );
		$this->assertWPError( $store->change( $this->term_id, 'save', $section, $state['revision'] ) );
		$this->assertNotWPError( $store->change( $this->term_id, 'discard', $section, $state['revision'] ) );

		// Withdrawing an approved source hides the section; permalink updates stay live.
		$old_permalinks = (string) get_option( 'permalink_structure' );
		try {
			$this->set_permalink_structure( '/%postname%/' );
			wp_update_post(
				array(
					'ID'        => $this->posts[0],
					'post_name' => 'updated-topic-source',
				)
			);
			if ( 'overview' === $section ) {
				$this->assertStringContainsString( '/updated-topic-source/', $store->render( $this->term_id, 'overview' ) );
			}
		} finally {
			$this->set_permalink_structure( $old_permalinks );
		}

		wp_update_post(
			array(
				'ID'           => $this->posts[0],
				'post_content' => 'Updated reporting.',
			)
		);
		$this->assertContains( $section, $store->state( $this->term_id )['stale'] );
		wp_update_post(
			array(
				'ID'          => $this->posts[0],
				'post_status' => 'private',
			)
		);
		$this->assertSame( '', $store->render( $this->term_id, $section ) );
		wp_update_post(
			array(
				'ID'          => $this->posts[0],
				'post_status' => 'publish',
			)
		);
		wp_set_post_terms( $this->posts[0], array(), 'category' );
		$this->assertSame( '', $store->render( $this->term_id, $section ) );
	}

	public function invalid_draft_cases(): array {
		return array(
			'summary context'          => array( 'summary', false ),
			'uncited overview context' => array( 'overview', false ),
			'overview citation'        => array( 'overview', true ),
		);
	}

	public function test_archive_blocks_timeline_and_filtered_taxonomy(): void {
		$other       = self::factory()->category->create();
		$other_posts = self::factory()->post->create_many(
			5,
			array(
				'post_status'   => 'publish',
				'post_category' => array( $other ),
				'post_title'    => 'Space report',
			)
		);
		foreach ( $this->posts as $id ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'Garden report',
				)
			);
		}
		$store = new Store();
		foreach ( array( array( $this->term_id, $this->posts, 'Garden' ), array( $other, $other_posts, 'Space' ) ) as [ $id, $sources, $label ] ) {
			$state = $store->save_generated(
				$id,
				'summary',
				array(
					'content'    => '<!-- wp:paragraph --><p>' . $label . ' summary</p><!-- /wp:paragraph -->',
					'source_ids' => $sources,
				),
				''
			);
			$state = $store->change( $id, 'save', 'summary', $state['revision'] );
			$link  = '<a data-wpai-source-id="' . $sources[0] . '" href="' . get_permalink( $sources[0] ) . '">Source</a>';
			$state = $store->save_generated(
				$id,
				'overview',
				array(
					'content'    => str_repeat( '<!-- wp:paragraph --><p>' . $label . ' overview ' . $link . '</p><!-- /wp:paragraph -->', 2 ),
					'source_ids' => $sources,
				),
				$state['revision']
			);
			$this->assertNotWPError( $store->change( $id, 'save', 'overview', $state['revision'] ) );
		}

		register_taxonomy(
			'topic_subject',
			'post',
			array(
				'public'       => true,
				'show_in_rest' => true,
			)
		);
		$filter = static fn() => array( 'category', 'topic_subject' );
		add_filter( 'wpai_topic_pages_taxonomies', $filter );
		( new Topic_Pages() )->register();

		try {
			$this->go_to( get_term_link( $this->term_id ) );
			foreach ( Store::ALL_SECTIONS as $section ) {
				$html = do_blocks( '<!-- wp:ai/topic-' . $section . ' {"termId":' . $other . '} /-->' );
				$this->assertStringContainsString( 'Garden', $html );
				$this->assertStringNotContainsString( 'Space', $html );
			}
			$this->assertStringNotContainsString( 'Garden summary', term_description( $this->term_id ) );

			$this->go_to( get_permalink( $this->posts[0] ) );
			$this->assertSame( '', do_blocks( '<!-- wp:ai/topic-summary {"termId":' . $this->term_id . '} /-->' ) );

			$request       = new \WP_REST_Request( 'GET', '/ai/v1/topic-pages/' . $this->term_id );
			$request['id'] = $this->term_id;
			$this->assertStringContainsString( get_permalink( $this->posts[0] ), ( new Controller() )->read( $request )['timeline'] );

			$subject_id = self::factory()->term->create( array( 'taxonomy' => 'topic_subject' ) );
			foreach ( $this->posts as $post_id ) {
				wp_set_object_terms( $post_id, $subject_id, 'topic_subject' );
			}
			$subject_state = $store->save_generated( $subject_id, 'summary', $this->summary_version( 'Subject summary' ), '' );
			$this->assertNotWPError( $store->change( $subject_id, 'save', 'summary', $subject_state['revision'] ) );
			$this->go_to( get_term_link( $subject_id ) );
			$this->assertStringContainsString( 'Subject summary', do_blocks( '<!-- wp:ai/topic-summary /-->' ) );
		} finally {
			remove_filter( 'wpai_topic_pages_taxonomies', $filter );
			unregister_taxonomy( 'topic_subject' );
			foreach ( Store::ALL_SECTIONS as $section ) {
				unregister_block_type( 'ai/topic-' . $section );
			}
		}
	}

	public function test_uninstall_removes_only_owned_topic_metadata(): void {
		$store = new Store();
		$store->save_generated( $this->term_id, 'summary', $this->summary_version(), '' );
		update_term_meta( $this->term_id, 'unrelated_data', 'Keep this' );
		$method = new \ReflectionMethod( Uninstall::class, 'delete_meta' );
		$method->setAccessible( true );
		$method->invoke( null );
		$this->assertSame( '', get_term_meta( $this->term_id, Store::META_KEY, true ) );
		$this->assertSame( 'Keep this', get_term_meta( $this->term_id, 'unrelated_data', true ) );
	}
}
