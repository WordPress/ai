<?php
/**
 * Integration tests for the Markdown_Feeds experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Markdown_Feeds
 */

namespace WordPress\AI\Tests\Integration\Experiments\Markdown_Feeds;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Markdown_Feeds\Markdown_Feeds;

/**
 * Markdown_Feeds experiment test case.
 *
 * @since 1.4.0
 */
class Markdown_FeedsTest extends WP_UnitTestCase {

	/**
	 * Experiment under test.
	 *
	 * @var \WordPress\AI\Experiments\Markdown_Feeds\Markdown_Feeds
	 */
	private $experiment;

	/**
	 * Feed names registered with WordPress before the test ran.
	 *
	 * @var string[]
	 */
	private $feeds;

	/**
	 * Permalink structure in use before the test ran.
	 *
	 * @var string
	 */
	private $permalink_structure;

	/**
	 * Sets up the experiment instance.
	 */
	public function setUp(): void {
		global $wp_rewrite;

		parent::setUp();
		$this->experiment          = new Markdown_Feeds();
		$this->feeds               = $wp_rewrite->feeds;
		$this->permalink_structure = (string) $wp_rewrite->permalink_structure;
	}

	/**
	 * Cleans up request superglobals and rewrite state mutated by tests.
	 */
	public function tearDown(): void {
		global $wp_rewrite;

		unset( $_GET['output_format'], $_SERVER['HTTP_ACCEPT'] );

		$wp_rewrite->feeds = $this->feeds;
		if ( $this->permalink_structure !== (string) $wp_rewrite->permalink_structure ) {
			$this->set_permalink_structure( $this->permalink_structure );
		}

		parent::tearDown();
	}

	/**
	 * Tests experiment identity, metadata, settings fields and preloaded options, and that the
	 * accept_header setting can be saved through the settings endpoint.
	 *
	 * @since 1.5.0
	 */
	public function test_metadata_and_settings(): void {
		$this->assertSame( 'markdown-feeds', Markdown_Feeds::get_id(), 'Experiment ID.' );
		$this->assertSame( 'none', $this->experiment->get_capability(), 'Experiment capability.' );
		$this->assertSame( 'experimental', $this->experiment->get_stability(), 'Experiment stability.' );
		$this->assertNotSame( '', $this->experiment->get_label(), 'Experiment label.' );
		$this->assertSame( array( Markdown_Feeds::FLUSH_FLAG_OPTION ), $this->experiment->get_preloaded_options(), 'The flush flag is preloaded with the feature toggles.' );

		$fields = $this->experiment->get_settings_fields();

		$this->assertCount( 1, $fields, 'One settings field.' );
		$this->assertSame( 'accept_header', $fields[0]['id'], 'The field is accept_header.' );
		$this->assertSame( 'boolean', $fields[0]['type'], 'The field is a boolean.' );
		$this->assertFalse( $fields[0]['default'], 'The field defaults off.' );

		$option = Markdown_Feeds::get_field_option_name( 'accept_header' );

		$this->experiment->register_settings();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new \WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_body_params( array( $option => true ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), 'The settings endpoint accepts the field.' );
		$this->assertTrue( $response->get_data()[ $option ], 'The endpoint returns the saved value.' );
		$this->assertTrue( get_option( $option ), 'The option is saved.' );
	}

	/**
	 * Tests that register() wires the feed and front-end hooks, and that the feed content type is mapped
	 * to text/markdown for the markdown feed and left untouched for other feeds.
	 */
	public function test_register_adds_hooks(): void {
		$this->experiment->register();

		$this->assertNotFalse( has_action( 'do_feed_markdown', array( $this->experiment, 'do_feed_markdown' ) ), 'Feed callback hook.' );
		$this->assertNotFalse( has_action( 'template_redirect', array( $this->experiment, 'handle_template_redirect' ) ), 'Template redirect hook.' );
		$this->assertNotFalse( has_action( 'wp_head', array( $this->experiment, 'add_discovery_links' ) ), 'Discovery links hook.' );
		$this->assertNotFalse( has_filter( 'feed_content_type', array( $this->experiment, 'filter_feed_content_type' ) ), 'Feed content type filter.' );

		$this->assertSame( 'text/markdown', feed_content_type( Markdown_Feeds::FEED_NAME ), 'The Markdown feed is text/markdown.' );
		$this->assertSame( 'application/rss+xml', feed_content_type( 'rss2' ), 'Other feeds are untouched.' );
	}

	/**
	 * Tests that the feed callback renders posts or the site-wide comments, by context.
	 */
	public function test_feed_callback_renders_each_feed_context(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Switch Post',
				'post_content' => '<p>Switch body.</p>',
			)
		);
		self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_author'  => 'Switcher',
				'comment_content' => 'Switch comment.',
			)
		);

		$feeds = new class() extends Markdown_Feeds {
			/**
			 * Headers cannot be sent from a test.
			 */
			protected function send_header( string $header, bool $replace = true ): void {}
		};

		$render = static function () use ( $feeds ): string {
			ob_start();
			$feeds->do_feed_markdown();
			return (string) ob_get_clean();
		};

		$this->go_to( '/?feed=markdown' );
		$posts_feed = $render();

		$this->go_to( '/?feed=markdown&withcomments=1' );
		$site_comments_feed = $render();

		$this->assertStringContainsString( '## Switch Post', $posts_feed );
		$this->assertStringContainsString( 'Switch body.', $posts_feed );
		$this->assertStringNotContainsString( 'Switch comment.', $posts_feed );

		$this->assertStringContainsString( '# Comments for ' . get_bloginfo( 'name' ), $site_comments_feed );
		$this->assertStringContainsString( 'Switch comment.', $site_comments_feed );
		$this->assertStringNotContainsString( 'Switch body.', $site_comments_feed );
	}

	/**
	 * Tests that the Markdown feed of a single post is not a supported URL and answers 404.
	 */
	public function test_singular_markdown_feed_url_is_not_found(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$feeds = new class() extends Markdown_Feeds {
			/**
			 * Recorded header calls.
			 *
			 * @var array<int, array{0: string, 1: bool}>
			 */
			public $sent = array();

			/**
			 * Records instead of sending.
			 *
			 * @param string $header  Header line.
			 * @param bool   $replace Replace flag.
			 */
			protected function send_header( string $header, bool $replace = true ): void {
				$this->sent[] = array( $header, $replace );
			}

			/**
			 * Records instead of removing.
			 *
			 * @param string $name Header name.
			 */
			protected function remove_header( string $name ): void {
				$this->sent[] = array( 'remove:' . $name, true );
			}
		};

		$this->go_to( '/?p=' . $post_id . '&feed=markdown' );
		$this->assertTrue( is_feed() && is_singular(), 'A post feed request is singular and a feed.' );
		$feeds->handle_template_redirect();
		$this->assertTrue( is_404() );
		$this->assertFalse( is_feed() );
		$this->assertContains( array( 'Content-Type: text/html; charset=UTF-8', true ), $feeds->sent, 'The feed content type is replaced by the HTML one.' );
		$this->assertContains( array( 'remove:ETag', true ), $feeds->sent, 'The feed ETag is removed.' );
		$feeds->sent = array();

		// Other feed formats of the post, and the main Markdown feed, are untouched.
		$this->go_to( '/?p=' . $post_id . '&feed=rss2' );
		$feeds->handle_template_redirect();
		$this->assertTrue( is_feed() );
		$this->assertFalse( is_404() );

		$this->go_to( '/?feed=markdown' );
		$feeds->handle_template_redirect();
		$this->assertTrue( is_feed() );
		$this->assertFalse( is_404() );
		$this->assertSame( array(), $feeds->sent, 'Other feed requests send nothing from here.' );
	}

	/**
	 * Tests that the Markdown feed URL of a single post is not redirected before it answers 404.
	 */
	public function test_singular_markdown_feed_url_is_not_redirected(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => 'redirect-check',
			)
		);

		$this->experiment->register();

		$url = get_permalink( $post_id ) . 'feed/markdown/';
		$this->go_to( $url );

		// redirect_canonical() runs on template_redirect before the 404 is set; a 404 at that point would redirect to the post.
		$this->assertNull( redirect_canonical( $url, false ) );
	}

	/**
	 * Tests that Accept negotiation follows the header's preferences.
	 *
	 * The post, option and query are shared; each case only changes the Accept header, which the
	 * negotiation reads without writing any state, so the cases run in one test.
	 */
	public function test_accept_header_negotiation_follows_preferences(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_option( Markdown_Feeds::get_field_option_name( 'accept_header' ), true );

		$this->go_to( get_permalink( $post_id ) );

		foreach ( $this->accept_header_preferences() as $case => [ $accept, $markdown ] ) {
			$_SERVER['HTTP_ACCEPT'] = $accept;

			$this->assertSame( $markdown, null !== $this->experiment->get_singular_markdown(), "Accept header case: {$case}." );
		}
	}

	/**
	 * Accept header values and whether each should serve Markdown.
	 *
	 * @return array<string, array{string, bool}>
	 */
	private function accept_header_preferences(): array {
		return array(
			'markdown only'                             => array( 'text/markdown', true ),
			'x-markdown only'                           => array( 'text/x-markdown', true ),
			'uppercase, spaces and extra params'        => array( 'TEXT/MARKDOWN ; charset=utf-8 ; q = 1', true ),
			'markdown after another type'               => array( 'application/json, text/markdown', true ),
			'markdown above html'                       => array( 'text/html;q=0.1, text/markdown', true ),
			'markdown above a wildcard'                 => array( 'text/markdown;q=0.9, */*;q=0.8', true ),
			'tie, markdown listed first'                => array( 'text/markdown, text/html, */*', true ),
			'exact types beat a wildcard quality'       => array( '*/*, text/html;q=0.2, text/markdown;q=0.9', true ),
			'text wildcard above html'                  => array( 'text/*;q=0.9, text/html;q=0.2', true ),
			'text wildcard tied with explicit markdown' => array( 'text/*, text/markdown', true ),
			'html only'                                 => array( 'text/html', false ),
			'markdown below html'                       => array( 'text/markdown;q=0.9, text/html', false ),
			'tie, html listed first'                    => array( 'text/html, text/markdown', false ),
			'markdown refused'                          => array( 'text/markdown;q=0, text/html;q=0.5', false ),
			'markdown refused, nothing else'            => array( 'text/markdown;q=0', false ),
			'text wildcard above markdown'              => array( 'text/*, text/markdown;q=0.5', false ),
			'text wildcard tied with explicit html'     => array( 'text/*, text/html', false ),
			'any type'                                  => array( '*/*', false ),
			'any text type'                             => array( 'text/*', false ),
			'browser'                                   => array( 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8', false ),
			'empty'                                     => array( '', false ),
		);
	}

	/**
	 * Tests that ?output_format=markdown yields markdown only for a published singular post: it is
	 * ignored on non-singular views, password-protected posts, and private posts for anonymous visitors.
	 */
	public function test_format_param_serves_only_public_singular_posts(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Singular Target',
				'post_status' => 'publish',
			)
		);

		$this->go_to( get_permalink( $post_id ) );
		$_GET['output_format'] = 'markdown';

		$markdown = $this->experiment->get_singular_markdown();

		$this->assertNotNull( $markdown, 'A published post is served as Markdown.' );
		$this->assertStringContainsString( '# Singular Target', $markdown, 'The Markdown document has the post title.' );

		$this->go_to( '/' );
		$_GET['output_format'] = 'markdown';
		$this->assertNull( $this->experiment->get_singular_markdown(), 'The home page is not served as Markdown.' );

		$protected_id = self::factory()->post->create(
			array(
				'post_password' => 'secret',
				'post_status'   => 'publish',
			)
		);
		$this->go_to( get_permalink( $protected_id ) );
		$_GET['output_format'] = 'markdown';
		$this->assertNull( $this->experiment->get_singular_markdown(), 'A password-protected post is never served as Markdown.' );

		wp_set_current_user( 0 );
		$private_id = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$this->go_to( get_permalink( $private_id ) );
		$_GET['output_format'] = 'markdown';
		$this->assertNull( $this->experiment->get_singular_markdown(), 'A private post is not served to anonymous visitors.' );
	}

	/**
	 * Tests that discovery link tags are emitted on singular views, and that the singular link is
	 * suppressed for password-protected posts while the feed link remains.
	 */
	public function test_discovery_links_on_singular(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Singular Target',
				'post_status' => 'publish',
			)
		);
		$this->go_to( get_permalink( $post_id ) );

		ob_start();
		$this->experiment->add_discovery_links();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'type="text/markdown"', $output, 'Links use the Markdown type.' );
		$this->assertStringContainsString( 'output_format=markdown', $output, 'The singular link is emitted.' );
		$this->assertStringContainsString( 'title="Singular Target (Markdown)"', $output, 'The singular link is titled after the post.' );
		$this->assertStringContainsString( esc_url( get_feed_link( Markdown_Feeds::FEED_NAME ) ), $output, 'The feed link is emitted.' );

		$protected_id = self::factory()->post->create(
			array(
				'post_password' => 'secret',
				'post_status'   => 'publish',
			)
		);
		$this->go_to( get_permalink( $protected_id ) );

		ob_start();
		$this->experiment->add_discovery_links();
		$output = ob_get_clean();

		$this->assertStringContainsString( esc_url( get_feed_link( Markdown_Feeds::FEED_NAME ) ), $output, 'The feed link remains on a protected post.' );
		$this->assertStringNotContainsString( 'output_format=markdown', $output, 'The singular link is suppressed on a protected post.' );
	}

	/**
	 * Tests the deferred rewrite-flush flag lifecycle, including the flush scheduled when the experiment's
	 * enabled option changes.
	 */
	public function test_rewrite_flush_flag_lifecycle(): void {
		$this->experiment->schedule_rewrite_flush();
		$this->assertNotFalse( get_option( Markdown_Feeds::FLUSH_FLAG_OPTION ), 'Scheduling sets the flag.' );

		$this->experiment->maybe_flush_rewrite_rules();
		$this->assertFalse( get_option( Markdown_Feeds::FLUSH_FLAG_OPTION ), 'Flushing clears the flag.' );

		$this->experiment->register_settings();
		update_option( 'wpai_feature_markdown-feeds_enabled', true );
		$this->assertNotFalse( get_option( Markdown_Feeds::FLUSH_FLAG_OPTION ), 'Toggling the experiment schedules a flush.' );
	}

	/**
	 * Tells WordPress whether the Markdown feed is registered, as `add_feed()` would.
	 *
	 * @param bool $registered Whether the feed is registered.
	 */
	private function set_feed_registered( bool $registered ): void {
		global $wp_rewrite;

		$wp_rewrite->feeds = array_values( array_diff( $wp_rewrite->feeds, array( Markdown_Feeds::FEED_NAME ) ) );

		if ( ! $registered ) {
			return;
		}

		$wp_rewrite->feeds[] = Markdown_Feeds::FEED_NAME;
	}

	/**
	 * Returns the stored root feed rewrite rule, e.g. `feed/(feed|rdf|rss|rss2|atom)/?$`.
	 */
	private function get_stored_feed_rule(): string {
		$rules = get_option( 'rewrite_rules' );

		return is_array( $rules ) ? (string) array_search( 'index.php?&feed=$matches[1]', $rules, true ) : '';
	}

	/**
	 * Counts how many times the rewrite rules are rebuilt from here on.
	 *
	 * @param int $rebuilds Counter to increment, passed by reference.
	 */
	private function count_rewrite_rule_rebuilds( int &$rebuilds ): void {
		add_filter(
			'rewrite_rules_array',
			static function ( array $rules ) use ( &$rebuilds ): array {
				++$rebuilds;

				return $rules;
			}
		);
	}

	/**
	 * Keeps the Markdown feed out of rebuilt rules, as another plugin's filter could.
	 *
	 * @param array<string, string> $rules Rewrite rules.
	 * @return array<string, string> Rewrite rules without the feed.
	 */
	public function strip_feed_from_rewrite_rules( array $rules ): array {
		$kept = array();

		foreach ( $rules as $regex => $query ) {
			$kept[ str_replace( '|' . Markdown_Feeds::FEED_NAME, '', (string) $regex ) ] = $query;
		}

		return $kept;
	}

	/**
	 * Tests that another feed whose name only starts with the feed name does not hide the missing feed.
	 */
	public function test_feed_with_a_similar_name_does_not_hide_the_missing_feed(): void {
		global $wp_rewrite;

		$this->set_feed_registered( false );
		$wp_rewrite->feeds[] = Markdown_Feeds::FEED_NAME . '-full';
		$this->set_permalink_structure( '/%postname%/' );
		$this->set_feed_registered( true );

		$this->experiment->maybe_flush_rewrite_rules();

		$this->assertSame( 'feed/(feed|rdf|rss|rss2|atom|markdown-full|markdown)/?$', $this->get_stored_feed_rule() );
	}

	/**
	 * Tests that stored rules are left alone when they already list the feed, when a rule from elsewhere
	 * points to the same query, when there is no root feed rule, with plain permalinks (which store no
	 * rules), and while the feed is not registered.
	 *
	 * While the feed is not registered the check returns before it reads the rules, so a rule left
	 * behind for the feed is left alone too. It only matches a URL that answers 404 either way, so it
	 * waits for the next regular flush.
	 *
	 * @dataProvider data_rules_that_are_not_rebuilt
	 *
	 * @param string $scenario Which stored-rules state to set up.
	 */
	public function test_rules_are_not_rebuilt( string $scenario ): void {
		switch ( $scenario ) {
			case 'listed':
				$this->set_feed_registered( true );
				$this->set_permalink_structure( '/%postname%/' );
				break;

			case 'other_rule':
				$this->set_feed_registered( true );
				add_filter(
					'rewrite_rules_array',
					static function ( array $rules ): array {
						return array( 'podcast/(feed|rss2)/?$' => 'index.php?&feed=$matches[1]' ) + $rules;
					}
				);
				$this->set_permalink_structure( '/%postname%/' );
				break;

			case 'no_root_rule':
				$this->set_feed_registered( true );
				add_filter(
					'rewrite_rules_array',
					static function ( array $rules ): array {
						return array_diff( $rules, array( 'index.php?&feed=$matches[1]' ) );
					}
				);
				$this->set_permalink_structure( '/%postname%/' );
				$this->assertSame( '', $this->get_stored_feed_rule(), 'The stored rules have no root feed rule.' );
				break;

			case 'plain_permalinks':
				$this->set_permalink_structure( '' );
				$this->set_feed_registered( true );
				break;

			case 'unregistered':
				$this->set_feed_registered( false );
				$this->set_permalink_structure( '/%postname%/' );
				$this->set_feed_registered( false );
				break;

			case 'unregistered_leftover':
				$this->set_feed_registered( true );
				$this->set_permalink_structure( '/%postname%/' );
				$this->set_feed_registered( false );
				break;
		}

		$rebuilds = 0;
		$this->count_rewrite_rule_rebuilds( $rebuilds );

		$this->experiment->maybe_flush_rewrite_rules();

		$this->assertSame( 0, $rebuilds );
	}

	/**
	 * Data provider for test_rules_are_not_rebuilt().
	 *
	 * @return array<string, array{string}>
	 */
	public function data_rules_that_are_not_rebuilt(): array {
		return array(
			'rules already list the feed'               => array( 'listed' ),
			'another rule points to the feed query'     => array( 'other_rule' ),
			'rules have no root feed rule'              => array( 'no_root_rule' ),
			'plain permalinks'                          => array( 'plain_permalinks' ),
			'feed not registered, rules do not list it' => array( 'unregistered' ),
			'feed not registered, rules still list it'  => array( 'unregistered_leftover' ),
		);
	}

	/**
	 * Tests that a rebuild which does not bring the feed back is not repeated on every request.
	 */
	public function test_rebuild_that_does_not_help_is_not_repeated(): void {
		$this->set_feed_registered( false );
		$this->set_permalink_structure( '/%postname%/' );
		$this->set_feed_registered( true );

		// Something else keeps the feed out of the generated rules.
		add_filter( 'rewrite_rules_array', array( $this, 'strip_feed_from_rewrite_rules' ) );

		$rebuilds = 0;
		$this->count_rewrite_rule_rebuilds( $rebuilds );

		$this->experiment->maybe_flush_rewrite_rules();
		$this->assertSame( 1, $rebuilds );

		$this->experiment->maybe_flush_rewrite_rules();
		$this->experiment->maybe_flush_rewrite_rules();
		$this->assertSame( 1, $rebuilds );

		// A flush scheduled by the toggle does not wait.
		$this->experiment->schedule_rewrite_flush();
		$this->experiment->maybe_flush_rewrite_rules();
		$this->assertSame( 2, $rebuilds );
	}

	/**
	 * Tests that a flush which brings the feed back ends the wait left by a rebuild that did not help.
	 */
	public function test_flush_that_brings_the_feed_back_ends_the_wait(): void {
		$this->set_feed_registered( false );
		$this->set_permalink_structure( '/%postname%/' );
		$this->set_feed_registered( true );

		// A rebuild that does not help starts the wait.
		add_filter( 'rewrite_rules_array', array( $this, 'strip_feed_from_rewrite_rules' ) );
		$this->experiment->maybe_flush_rewrite_rules();
		$this->assertSame( 'feed/(feed|rdf|rss|rss2|atom)/?$', $this->get_stored_feed_rule() );

		// Nothing strips the feed any more, and a flush scheduled by the toggle brings it back.
		remove_filter( 'rewrite_rules_array', array( $this, 'strip_feed_from_rewrite_rules' ) );
		$this->experiment->schedule_rewrite_flush();
		$this->experiment->maybe_flush_rewrite_rules();
		$this->assertSame( 'feed/(feed|rdf|rss|rss2|atom|markdown)/?$', $this->get_stored_feed_rule() );

		// The rules are rebuilt without the feed again. They are repaired without waiting.
		$this->set_feed_registered( false );
		$this->set_permalink_structure( '/%postname%/' );
		$this->set_feed_registered( true );
		$this->experiment->maybe_flush_rewrite_rules();

		$this->assertSame( 'feed/(feed|rdf|rss|rss2|atom|markdown)/?$', $this->get_stored_feed_rule() );
	}

	/**
	 * Tests that rules built while the feed was not registered are rebuilt, and that a rebuild which
	 * brings the feed back does not delay the next one.
	 *
	 * Rules missing the feed are the state after a flush that ran without the experiment loaded, for
	 * example while the plugin was inactive, or when the experiment is enabled by filter.
	 */
	public function test_rules_missing_the_registered_feed_are_rebuilt(): void {
		$this->set_feed_registered( false );
		$this->set_permalink_structure( '/%postname%/' );
		$this->assertSame( 'feed/(feed|rdf|rss|rss2|atom)/?$', $this->get_stored_feed_rule(), 'The stored rules start without the feed.' );

		$this->set_feed_registered( true );
		$this->assertFalse( get_option( Markdown_Feeds::FLUSH_FLAG_OPTION ), 'No flush is scheduled.' );

		$this->experiment->maybe_flush_rewrite_rules();
		$this->assertSame( 'feed/(feed|rdf|rss|rss2|atom|markdown)/?$', $this->get_stored_feed_rule(), 'The first rebuild adds the feed.' );

		// The rules are rebuilt without the feed a second time.
		$this->set_feed_registered( false );
		$this->set_permalink_structure( '/%postname%/' );
		$this->set_feed_registered( true );
		$this->assertSame( 'feed/(feed|rdf|rss|rss2|atom)/?$', $this->get_stored_feed_rule(), 'The stored rules lose the feed again.' );

		$this->experiment->maybe_flush_rewrite_rules();

		$this->assertSame( 'feed/(feed|rdf|rss|rss2|atom|markdown)/?$', $this->get_stored_feed_rule(), 'The next rebuild is not delayed.' );
	}

	/**
	 * Tests that nothing is registered while the experiment is disabled.
	 */
	public function test_disabled_experiment_registers_nothing(): void {
		$this->assertFalse( $this->experiment->is_enabled() );
		$this->assertFalse( has_action( 'do_feed_markdown' ) );
		$this->assertFalse( has_filter( 'feed_content_type', array( $this->experiment, 'filter_feed_content_type' ) ) );
		$this->assertFalse( has_action( 'template_redirect', array( $this->experiment, 'handle_template_redirect' ) ) );
		$this->assertFalse( has_action( 'wp_head', array( $this->experiment, 'add_discovery_links' ) ) );
	}

	/**
	 * Tests that Accept-header negotiation is gated behind the default-off sub-toggle, and that the
	 * Vary: Accept header is emitted (appended) on singular views exactly when negotiation is enabled.
	 */
	public function test_accept_header_respects_sub_toggle_and_varies(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->go_to( get_permalink( $post_id ) );

		$recorder = new class() extends Markdown_Feeds {
			/**
			 * Recorded header calls.
			 *
			 * @var array<int, array{0: string, 1: bool}>
			 */
			public $sent = array();

			/**
			 * Records instead of sending.
			 *
			 * @param string $header  Header line.
			 * @param bool   $replace Replace flag.
			 */
			protected function send_header( string $header, bool $replace = true ): void {
				$this->sent[] = array( $header, $replace );
			}
		};

		// Toggle off (default): Accept header alone must not trigger markdown, and no Vary header is sent.
		$_SERVER['HTTP_ACCEPT'] = 'text/markdown';
		$this->assertNull( $recorder->get_singular_markdown(), 'The Accept header is ignored while the toggle is off.' );
		$recorder->handle_template_redirect();
		$this->assertSame( array(), $recorder->sent, 'No Vary header while the toggle is off.' );

		// Toggle on: Accept header now negotiates markdown.
		update_option( Markdown_Feeds::get_field_option_name( 'accept_header' ), true );
		$this->assertNotNull( $recorder->get_singular_markdown(), 'The Accept header negotiates Markdown while the toggle is on.' );

		// Vary: Accept appended (replace = false). Neither a Markdown Accept header nor
		// ?output_format=markdown is set, so the handler returns before its exit path.
		unset( $_SERVER['HTTP_ACCEPT'] );
		$recorder->handle_template_redirect();
		$this->assertContains( array( 'Vary: Accept', false ), $recorder->sent, 'Vary: Accept is appended while the toggle is on.' );
	}

	/**
	 * Tests that feed requests are never negotiated, a post's comment feed included.
	 */
	public function test_feed_requests_are_not_negotiated(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_option( Markdown_Feeds::get_field_option_name( 'accept_header' ), true );

		$recorder = new class() extends Markdown_Feeds {
			/**
			 * Recorded header calls.
			 *
			 * @var array<int, array{0: string, 1: bool}>
			 */
			public $sent = array();

			/**
			 * Records instead of sending.
			 *
			 * @param string $header  Header line.
			 * @param bool   $replace Replace flag.
			 */
			protected function send_header( string $header, bool $replace = true ): void {
				$this->sent[] = array( $header, $replace );
			}
		};

		$this->go_to( '/?p=' . $post_id . '&feed=rss2' );
		$this->assertTrue( is_singular() && is_feed(), 'A post feed request is singular and a feed.' );

		$_SERVER['HTTP_ACCEPT'] = 'text/markdown';
		$this->assertNull( $recorder->get_singular_markdown() );

		$_GET['output_format'] = 'markdown';
		$this->assertNull( $recorder->get_singular_markdown() );

		$recorder->handle_template_redirect();
		$this->assertSame( array(), $recorder->sent, 'No Vary header and no Markdown response on a feed.' );
	}

	/**
	 * Returns the description defined in the experiment metadata.
	 */
	private function get_metadata_description(): string {
		$method = new \ReflectionMethod( Markdown_Feeds::class, 'load_metadata' );
		$method->setAccessible( true );

		return $method->invoke( $this->experiment )['description'];
	}

	/**
	 * Tests that the description is unchanged when no Markdown-serving plugin is active, and names one when it is.
	 */
	public function test_description_names_active_conflicting_plugin(): void {
		$this->assertSame( $this->get_metadata_description(), $this->experiment->get_description(), 'The description is unchanged without a conflicting plugin.' );

		$active = get_option( 'active_plugins', array() );
		update_option( 'active_plugins', array_merge( $active, array( 'markdown-for-ai-agents/markdown-for-ai-agents.php' ) ) );

		$description = $this->experiment->get_description();

		update_option( 'active_plugins', $active );

		$this->assertStringStartsWith( $this->get_metadata_description(), $description, 'The metadata description is kept.' );
		$this->assertStringContainsString( 'Markdown for AI Agents', $description, 'The conflicting plugin is named.' );
	}
}
