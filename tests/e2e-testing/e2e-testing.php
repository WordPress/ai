<?php
/**
 * Plugin name: E2E Testing
 * Description: Support plugin for the E2E test suite. Mocks API requests and registers test fixtures, such as a setting and a post type flagged for the Abilities API.
 * Version: 0.1.0
 * Author: WordPress.org Contributors
 * Author URI: https://make.wordpress.org/ai/
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Register a REST endpoint for setting up/tearing down credentials in E2E tests.
add_action( 'rest_api_init', 'ai_e2e_register_credentials_endpoint' );

// Register a REST endpoint for seeding backdated AI request log entries in E2E tests.
add_action( 'rest_api_init', 'ai_e2e_register_request_logs_endpoint' );

// Register a REST endpoint for overriding a feature's minimum content length in E2E tests.
add_action( 'rest_api_init', 'ai_e2e_register_min_content_length_endpoint' );
add_filter( 'wpai_min_content_length', 'ai_e2e_filter_min_content_length', 10, 2 );

// Register REST endpoints for running embedding sync and recording mocked requests in E2E tests.
add_action( 'rest_api_init', 'ai_e2e_register_embeddings_endpoints' );

// Mock the HTTP requests and provide known responses.
add_filter( 'pre_http_request', 'ai_e2e_test_request_mocking', 10, 3 );

// The Available Tools spec checks menu registration, so skip the companion install on that visit.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- E2E test query flag.
if ( isset( $_GET['ai-e2e-skip-mcp-install'] ) ) {
	add_filter( 'pre_option_wpai_mcp_adapter_autoinstall_handled', '__return_true' );
}

// Register a sample setting flagged for the Abilities API, used by the core/settings-get E2E spec
// to verify the ability exposes settings registered by other active plugins.
add_action( 'init', 'ai_e2e_register_sample_setting' );

// Register a sample post type flagged for the Abilities API and seed a published post, used by
// the core/content-query E2E spec to verify the ability exposes content registered by other active plugins.
add_action( 'init', 'ai_e2e_register_sample_post_type', 5 );
add_action( 'init', 'ai_e2e_seed_sample_post', 20 );

// Register a classic editor screen for the WebMCP availability regression test.
add_action( 'init', 'ai_e2e_register_classic_post_type' );

// Abilities Explorer fixtures: two abilities in their own category, one with a custom provider
// label and one that always fails, and an extension column for the Explorer's fields filter.
add_action( 'wp_abilities_api_categories_init', 'ai_e2e_register_explorer_category' );
add_action( 'wp_abilities_api_init', 'ai_e2e_register_explorer_abilities' );
add_action( 'admin_enqueue_scripts', 'ai_e2e_enqueue_explorer_field' );

// Treat Hello Dolly as a Markdown-serving plugin, so the Markdown Feeds conflict notice can be tested.
add_filter( 'wpai_markdown_feeds_conflicting_plugins', 'ai_e2e_markdown_conflicting_plugins' );

// On an editor visit with `?ai-e2e-rank-math`, report Rank Math as the
// active SEO plugin and register a stand-in `rank-math` store.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- E2E test query flag.
if ( isset( $_GET['ai-e2e-rank-math'] ) ) {
	add_filter( 'pre_transient_wpai_active_seo_plugin', 'ai_e2e_fake_rank_math_slug' );
	add_action( 'enqueue_block_editor_assets', 'ai_e2e_enqueue_rank_math_store', 1 );
}

/**
 * Registers REST endpoints for seeding and clearing dummy AI provider credentials.
 *
 * POST /ai-e2e/v1/credentials/seed  — sets a dummy provider API key.
 * POST /ai-e2e/v1/credentials/clear — removes it.
 */
function ai_e2e_register_credentials_endpoint() {
	register_rest_route(
		'ai-e2e/v1',
		'/credentials/seed',
		array(
			'methods'             => 'POST',
			'callback'            => 'ai_e2e_seed_credentials',
			'permission_callback' => static function () {
				return current_user_can( 'manage_options' );
			},
		)
	);

	register_rest_route(
		'ai-e2e/v1',
		'/credentials/clear',
		array(
			'methods'             => 'POST',
			'callback'            => 'ai_e2e_clear_credentials',
			'permission_callback' => static function () {
				return current_user_can( 'manage_options' );
			},
		)
	);
}

/**
 * Seeds a dummy provider key so has_ai_credentials() returns true.
 *
 * @return \WP_REST_Response
 */
function ai_e2e_seed_credentials() {
	update_option( 'connectors_ai_openai_api_key', 'valid-api-key' );
	return new WP_REST_Response( array( 'seeded' => true ) );
}

/**
 * Removes the dummy provider key so has_ai_credentials() returns false.
 *
 * @return \WP_REST_Response
 */
function ai_e2e_clear_credentials() {
	delete_option( 'connectors_ai_openai_api_key' );
	return new WP_REST_Response( array( 'cleared' => true ) );
}

/**
 * Registers a REST endpoint for overriding a feature's minimum content length.
 *
 * POST /ai-e2e/v1/min-content-length — sets `length` for `feature`, or clears
 * the override when `length` is omitted.
 */
function ai_e2e_register_min_content_length_endpoint() {
	register_rest_route(
		'ai-e2e/v1',
		'/min-content-length',
		array(
			'methods'             => 'POST',
			'callback'            => 'ai_e2e_set_min_content_length',
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'args'                => array(
				'feature' => array(
					'type'     => 'string',
					'required' => true,
				),
				'length'  => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
			),
		)
	);
}

/**
 * Stores or clears a feature's minimum content length override.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function ai_e2e_set_min_content_length( WP_REST_Request $request ) {
	$overrides = (array) get_option( 'ai_e2e_min_content_length', array() );
	$feature   = $request->get_param( 'feature' );

	if ( null === $request->get_param( 'length' ) ) {
		unset( $overrides[ $feature ] );
	} else {
		$overrides[ $feature ] = (int) $request->get_param( 'length' );
	}

	update_option( 'ai_e2e_min_content_length', $overrides );

	return new WP_REST_Response( $overrides );
}

/**
 * Applies any minimum content length override set by an E2E test.
 *
 * @param int    $content_length The minimum content length.
 * @param string $feature_id     The feature identifier.
 * @return int
 */
function ai_e2e_filter_min_content_length( $content_length, $feature_id ) {
	$overrides = (array) get_option( 'ai_e2e_min_content_length', array() );

	return $overrides[ $feature_id ] ?? $content_length;
}

/**
 * Registers REST endpoints for embedding sync and mocked request recording.
 *
 * POST /ai-e2e/v1/embeddings/run-sync     — runs the embedding sync worker once.
 * POST /ai-e2e/v1/mocked-requests/start   — starts recording mocked request URLs.
 * GET  /ai-e2e/v1/mocked-requests         — returns the URLs recorded so far.
 * POST /ai-e2e/v1/mocked-requests/stop    — stops recording and forgets the URLs.
 */
function ai_e2e_register_embeddings_endpoints() {
	$permission = static function () {
		return current_user_can( 'manage_options' );
	};

	register_rest_route(
		'ai-e2e/v1',
		'/embeddings/run-sync',
		array(
			'methods'             => 'POST',
			'callback'            => 'ai_e2e_run_embedding_sync',
			'permission_callback' => $permission,
		)
	);

	register_rest_route(
		'ai-e2e/v1',
		'/mocked-requests/start',
		array(
			'methods'             => 'POST',
			'callback'            => static function () {
				update_option( 'ai_e2e_mocked_requests', array(), false );
				return new WP_REST_Response( array( 'recording' => true ) );
			},
			'permission_callback' => $permission,
		)
	);

	register_rest_route(
		'ai-e2e/v1',
		'/mocked-requests',
		array(
			'methods'             => 'GET',
			'callback'            => static function () {
				return new WP_REST_Response( array_values( (array) get_option( 'ai_e2e_mocked_requests', array() ) ) );
			},
			'permission_callback' => $permission,
		)
	);

	register_rest_route(
		'ai-e2e/v1',
		'/mocked-requests/stop',
		array(
			'methods'             => 'POST',
			'callback'            => static function () {
				delete_option( 'ai_e2e_mocked_requests' );
				return new WP_REST_Response( array( 'recording' => false ) );
			},
			'permission_callback' => $permission,
		)
	);
}

/**
 * Runs the embedding sync worker once, so E2E tests can finish a backfill without WP-Cron.
 *
 * @return WP_REST_Response|WP_Error
 */
function ai_e2e_run_embedding_sync() {
	if ( ! class_exists( '\WordPress\AI\Embeddings\Sync\Embedding_Sync' ) ) {
		return new WP_Error( 'ai_e2e_no_embedding_sync', 'Embedding sync is not available.', array( 'status' => 500 ) );
	}

	\WordPress\AI\Embeddings\Sync\Embedding_Sync::instance()->run_worker();

	return new WP_REST_Response( array( 'ran' => true ) );
}

/**
 * Records a mocked request URL while recording is on.
 *
 * @param string $url The request URL.
 */
function ai_e2e_record_mocked_request( $url ) {
	$recorded = get_option( 'ai_e2e_mocked_requests', false );

	if ( ! is_array( $recorded ) ) {
		return;
	}

	$recorded[] = $url;
	update_option( 'ai_e2e_mocked_requests', $recorded, false );
}

/**
 * Builds a deterministic embedding vector for a text.
 *
 * @param string $text The text to embed.
 * @return list<float> The unit-length vector.
 */
function ai_e2e_embedding_vector( $text ) {
	$topics = array(
		array( 'coffee', 'espresso', 'latte', 'barista' ),
		array( 'travel', 'journey', 'flight', 'passport' ),
		array( 'music', 'guitar', 'song', 'concert' ),
		array( 'garden', 'plant', 'flower', 'soil' ),
		array( 'sport', 'football', 'soccer', 'match' ),
		array( 'recipe', 'cooking', 'baking', 'kitchen' ),
		array( 'technology', 'software', 'computer', 'artificial' ),
	);

	$words  = preg_split( '/[^a-z]+/', strtolower( $text ), -1, PREG_SPLIT_NO_EMPTY );
	$vector = array_fill( 0, count( $topics ) + 1, 0.0 );

	foreach ( $words as $word ) {
		foreach ( $topics as $dimension => $keywords ) {
			foreach ( $keywords as $keyword ) {
				if ( str_starts_with( $word, $keyword ) ) {
					$vector[ $dimension ] += 1.0;
					break 2;
				}
			}
		}
	}

	$vector[ count( $topics ) ] = 0.1;

	$length = sqrt( array_sum( array_map( static fn( $value ) => $value * $value, $vector ) ) );

	return array_map( static fn( $value ) => $value / $length, $vector );
}

/**
 * Builds a mocked OpenAI embeddings response with one vector per input.
 *
 * @param array $parsed_args HTTP request arguments.
 * @return string The JSON response body.
 */
function ai_e2e_embeddings_response( $parsed_args ) {
	$request = json_decode( is_string( $parsed_args['body'] ?? null ) ? $parsed_args['body'] : '', true );
	$inputs  = (array) ( $request['input'] ?? array() );

	$response = json_decode( file_get_contents( __DIR__ . '/responses/OpenAI/embeddings.json' ), true );

	foreach ( array_values( $inputs ) as $index => $input ) {
		$response['data'][] = array(
			'object'    => 'embedding',
			'index'     => $index,
			'embedding' => ai_e2e_embedding_vector( (string) $input ),
		);
	}

	if ( isset( $request['model'] ) ) {
		$response['model'] = $request['model'];
	}

	return wp_json_encode( $response );
}

/**
 * Registers a REST endpoint for seeding AI request log entries.
 *
 * POST /ai-e2e/v1/request-logs/seed — inserts a log entry dated `days_ago` days in the past.
 */
function ai_e2e_register_request_logs_endpoint() {
	register_rest_route(
		'ai-e2e/v1',
		'/request-logs/seed',
		array(
			'methods'             => 'POST',
			'callback'            => 'ai_e2e_seed_request_log',
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'args'                => array(
				'days_ago'  => array(
					'type'     => 'integer',
					'minimum'  => 0,
					'required' => true,
				),
				'operation' => array(
					'type'    => 'string',
					'default' => 'e2e:seeded',
				),
			),
		)
	);
}

/**
 * Inserts an AI request log entry with a backdated timestamp.
 *
 * Writes to the table directly because the log manager always stamps
 * entries with the current time.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function ai_e2e_seed_request_log( WP_REST_Request $request ) {
	global $wpdb;

	$days_ago = (int) $request->get_param( 'days_ago' );

	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->prefix . 'wpai_request_logs',
		array(
			'log_id'    => wp_generate_uuid4(),
			'timestamp' => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ),
			'type'      => 'ai_client',
			'operation' => $request->get_param( 'operation' ),
			'status'    => 'success',
		),
		array( '%s', '%s', '%s', '%s', '%s' )
	);

	// Make the summary and filter dropdowns pick up the new entry.
	delete_transient( 'wpai_request_logs_filter_options' );
	foreach ( array( 'minute', 'hour', 'day', 'week', 'month', 'all' ) as $period ) {
		delete_transient( 'wpai_request_logs_summary_' . $period );
	}

	return new WP_REST_Response( array( 'seeded' => (bool) $wpdb->insert_id ) );
}

/**
 * Registers a sample setting exposed to the Abilities API.
 *
 * Used by the core/settings-get E2E spec to verify the ability exposes settings registered
 * by other active plugins.
 */
function ai_e2e_register_sample_setting() {
	register_setting(
		'general',
		'ai_e2e_sample_setting',
		array(
			'type'              => 'string',
			'label'             => 'AI E2E Sample Setting',
			'description'       => 'A sample setting exposed to the Abilities API for end-to-end testing.',
			'show_in_abilities' => true,
			'default'           => 'sample-default',
		)
	);
}

/**
 * Registers a sample post type exposed to the Abilities API.
 *
 * Used by the core/content-query E2E spec to verify the ability exposes content registered
 * by other active plugins.
 */
function ai_e2e_register_sample_post_type() {
	register_post_type(
		'ai_e2e_sample',
		array(
			'label'             => 'AI E2E Sample',
			'public'            => true,
			'show_in_rest'      => true,
			'show_in_abilities' => true,
			'supports'          => array( 'title', 'editor', 'excerpt', 'author' ),
		)
	);
}

/**
 * Seeds a single published post of the sample post type.
 *
 * Runs once after the post type is registered; the core/content-query E2E spec fetches the
 * seeded post by slug to confirm content from another active plugin is exposed.
 */
function ai_e2e_seed_sample_post() {
	if ( get_page_by_path( 'ai-e2e-sample-content', OBJECT, 'ai_e2e_sample' ) ) {
		return;
	}

	wp_insert_post(
		array(
			'post_type'    => 'ai_e2e_sample',
			'post_name'    => 'ai-e2e-sample-content',
			'post_title'   => 'AI E2E Sample Content',
			'post_content' => 'Sample content body for end-to-end testing.',
			'post_status'  => 'publish',
		)
	);
}

// Register a fake Stats_Provider_Interface so the Content Gap Suggestions experiment has search
// pattern data to work with in E2E tests, since Jetpack Stats isn't installed there.
// Guarded on the interface existing since this plugin loads independently of the AI
// plugin's autoloader; if the AI plugin somehow isn't active yet, skip quietly rather
// than fatal.
if ( interface_exists( '\WordPress\AI\Stats\Stats_Provider_Interface' ) ) {
	/**
	 * Fake Stats_Provider_Interface used to give Content Gap Suggestions E2E tests
	 * deterministic search pattern data without needing Jetpack Stats installed.
	 */
	class AI_E2E_Fake_Stats_Provider implements \WordPress\AI\Stats\Stats_Provider_Interface {
		/**
		 * {@inheritDoc}
		 */
		public function get_id(): string {
			return 'ai-e2e-fake-stats';
		}

		/**
		 * {@inheritDoc}
		 */
		public function is_available(): bool {
			return true;
		}

		/**
		 * {@inheritDoc}
		 */
		public function get_search_queries( array $args = array() ) {
			return array(
				array(
					'term'  => 'how to start a vegetable garden',
					'count' => 5,
				),
				array(
					'term'  => 'how to start a vegetable garden',
					'count' => 3,
				),
				array(
					'term'  => 'best low maintenance houseplants',
					'count' => 4,
				),
			);
		}

	}

	add_filter(
		'wpai_stats_providers',
		function ( array $providers ): array {
			$providers[] = AI_E2E_Fake_Stats_Provider::class;
			return $providers;
		}
	);
}

/**
 * Registers a post type that uses the classic editor because it has no REST support.
 */
function ai_e2e_register_classic_post_type() {
	register_post_type(
		'ai_e2e_classic',
		array(
			'label'        => 'AI E2E Classic',
			'public'       => true,
			'show_in_rest' => false,
			'supports'     => array( 'title', 'editor' ),
		)
	);
}

/**
 * Registers the Abilities Explorer fixtures' category.
 *
 * The label carries an ampersand so the spec can check it renders as text.
 */
function ai_e2e_register_explorer_category() {
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}

	wp_register_ability_category(
		'ai-e2e-fixtures',
		array(
			'label'       => 'E2E Fixtures & Friends',
			'description' => 'Abilities registered by the E2E Testing plugin.',
		)
	);
}

/**
 * Registers the Abilities Explorer fixture abilities.
 *
 * `ai-e2e/acme-provider` has the custom provider label "Acme", for the provider
 * filter. `ai-e2e/failing-fixture` always returns an error, for the test
 * runner's error panel.
 */
function ai_e2e_register_explorer_abilities() {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	$permission = static function () {
		return current_user_can( 'manage_options' );
	};

	wp_register_ability(
		'ai-e2e/acme-provider',
		array(
			'label'               => 'Acme Provider Fixture',
			'description'         => 'An E2E fixture ability whose provider is the custom label "Acme".',
			'category'            => 'ai-e2e-fixtures',
			'execute_callback'    => static function () {
				return array( 'ok' => true );
			},
			'permission_callback' => $permission,
			'meta'                => array(
				'provider' => 'Acme',
			),
		)
	);

	wp_register_ability(
		'ai-e2e/failing-fixture',
		array(
			'label'               => 'Failing Fixture',
			'description'         => 'An E2E fixture ability that always returns an error.',
			'category'            => 'ai-e2e-fixtures',
			'execute_callback'    => static function () {
				return new WP_Error( 'ai_e2e_fixture_failed', 'The fixture failed on purpose.', array( 'reason' => 'e2e' ) );
			},
			'permission_callback' => $permission,
		)
	);
}

/**
 * Adds the "Slug length" extension column when the Explorer is opened with `e2e_fields` set.
 *
 * @param string $hook_suffix The current admin page.
 */
function ai_e2e_enqueue_explorer_field( $hook_suffix ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test fixture switch.
	if ( 'tools_page_ai-abilities-explorer' !== $hook_suffix || ! isset( $_GET['e2e_fields'] ) ) {
		return;
	}

	wp_enqueue_script(
		'ai-e2e-abilities-explorer-field',
		plugins_url( 'abilities-explorer-field.js', __FILE__ ),
		array( 'wp-hooks' ),
		'0.1.0',
		true
	);
}

/**
 * Reports Rank Math as the active SEO plugin, through the detection cache.
 *
 * @return string The Rank Math slug used by SEO_Integration.
 */
function ai_e2e_fake_rank_math_slug() {
	return 'rank-math';
}

/**
 * Enqueues the stand-in `rank-math` store before the editor scripts that read it.
 */
function ai_e2e_enqueue_rank_math_store() {
	wp_enqueue_script(
		'ai-e2e-rank-math-store',
		plugins_url( 'rank-math-store.js', __FILE__ ),
		array( 'wp-data' ),
		'0.1.0',
		false
	);
}

/**
 * Mock the HTTP requests and provide known responses.
 *
 * @param mixed  $preempt     Whether to preempt an HTTP request's return value.
 * @param array  $parsed_args HTTP request arguments.
 * @param string $url         The request URL.
 * @return array|bool The response.
 */
function ai_e2e_test_request_mocking( $preempt, $parsed_args, $url ) {
	// Respect a block/response already set by an earlier `pre_http_request`
	// filter (e.g. Connector Approval's Http_Guard), instead of unconditionally
	// overwriting it with a canned mock response.
	if ( false !== $preempt ) {
		return $preempt;
	}

	$response = '';

	// Mock the OpenAI models API response.
	if ( str_contains( $url, 'https://api.openai.com/v1/models' ) ) {
		// Handle invalid API key.
		if (
			isset( $parsed_args['headers']['Authorization'] ) &&
			str_contains( $parsed_args['headers']['Authorization'], 'invalid-api-key' )
		) {
			return $preempt;
		}

		$response = file_get_contents( __DIR__ . '/responses/OpenAI/models.json' );
	}

	// Mock the Google models API response.
	if ( str_contains( $url, 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000' ) ) {
		// Handle invalid API key.
		if (
			isset( $parsed_args['headers']['X-Goog-Api-Key'] ) &&
			str_contains( $parsed_args['headers']['X-Goog-Api-Key'], 'invalid-api-key' )
		) {
			return $preempt;
		}

		$response = file_get_contents( __DIR__ . '/responses/Google/models.json' );
	}

	// Mock the Google Imagen API response.
	if ( str_contains( $url, 'https://generativelanguage.googleapis.com/v1beta/models/imagen-4.0-generate-001:predict' ) ) {
		$response = file_get_contents( __DIR__ . '/responses/Google/imagen.json' );
	}

	// Mock the Google Gemini image API response.
	if ( str_contains( $url, 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-image-preview:generateContent' ) ) {
		$response = file_get_contents( __DIR__ . '/responses/Google/gemini-image.json' );
	}

	// Mock the OpenAI responses API response.
	if ( str_contains( $url, 'https://api.openai.com/v1/responses' ) ) {
		$body = $parsed_args['body'] ?? '';

		// Route editorial-notes and editorial-updates requests to their own fixture.
		if ( is_string( $body ) && str_contains( $body, 'Category guidance by block type' ) ) {
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/editorial-notes-responses.json' );
		} elseif ( is_string( $body ) && str_contains( $body, 'You are an editorial assistant for WordPress. Your task is to update a single block' ) ) {
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/editorial-updates-responses.json' );
		} elseif ( is_string( $body ) && str_contains( $body, 'content taxonomy assistant' ) ) {
			// Route content-classification requests to their own fixture.
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/content-classification-responses.json' );
		} elseif ( is_string( $body ) && str_contains( $body, 'inline ghost text suggestions' ) ) {
			// Route type-ahead text requests to their own fixture.
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/type-ahead-responses.json' );
		} elseif ( is_string( $body ) && str_contains( $body, 'editorial strategist helping a site owner decide what to write next' ) ) {
			// Route content-gap-suggestions requests to their own fixture.
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/content-gap-suggestions-responses.json' );
		} elseif ( is_string( $body ) && str_contains( $body, 'permalink slug suggestions' ) ) {
			// Route slug-generation requests to their own fixture.
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/slug-generation-responses.json' );

			// A post titled "Non-Latin slug test" gets suggestions in other scripts.
			if ( str_contains( $body, 'Non-Latin slug test' ) ) {
				$response = str_replace(
					array( '\\"ai-content-creation-web\\"', '\\"seo-slug-blogging-tools\\"' ),
					array( '\\"новости-дня\\"', '\\"今日のニュース\\"' ),
					$response
				);
			}
		} elseif ( is_string( $body ) && str_contains( $body, 'explains what changed between two revisions' ) ) {
			// Route revision-change-summary requests to their own fixture.
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/revision-change-summary-responses.json' );
		} elseif ( is_string( $body ) && str_contains( $body, 'comment moderation assistant' ) ) {
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/comment-moderation-responses.json' );

			// Dynamically adjust response based on comment content for E2E variety.
			// We look for specific phrases from the E2E test to avoid matching the system prompt.
			// Each replacement is scoped to its JSON key so it cannot collide with an
			// unrelated number elsewhere in the fixture, or with a value another
			// replacement in the same batch just wrote.
			$search = array(
				'\"toxicity_score\":0.95',
				'\"sentiment\":\"negative\"',
				'\"value_score\":0.15',
			);

			if ( str_contains( $body, 'This plugin did not work for me.' ) ) {
				$response = str_replace( $search[0], '\\"toxicity_score\\":0.1', $response );
			} elseif ( str_contains( $body, 'This is a positive comment' ) ) {
				$response = str_replace(
					$search,
					array(
						'\"toxicity_score\":0.1',
						'\"sentiment\":\"positive\"',
						'\"value_score\":0.9',
					),
					$response
				);
			} elseif ( str_contains( $body, 'This is a neutral comment' ) ) {
				$response = str_replace(
					$search,
					array(
						'\"toxicity_score\":0.5',
						'\"sentiment\":\"neutral\"',
						'\"value_score\":0.5',
					),
					$response
				);
			}
		} else {
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/responses.json' );
		}
	}

	// Mock the OpenAI completions API response.
	if ( str_contains( $url, 'https://api.openai.com/v1/chat/completions' ) ) {
		$body = $parsed_args['body'] ?? '';

		// Route editorial-notes and editorial-updates requests to their own fixture.
		if ( is_string( $body ) && str_contains( $body, 'Category guidance by block type' ) ) {
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/editorial-notes-completions.json' );
		} elseif ( is_string( $body ) && str_contains( $body, 'You are an editorial assistant for WordPress. Your task is to update a single block' ) ) {
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/editorial-updates-completions.json' );
		} elseif ( is_string( $body ) && str_contains( $body, 'content taxonomy assistant' ) ) {
			// Route content-classification requests to their own fixture.
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/content-classification-completions.json' );
		} elseif ( is_string( $body ) && str_contains( $body, 'editorial strategist helping a site owner decide what to write next' ) ) {
			// Route content-gap-suggestions requests to their own fixture.
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/content-gap-suggestions-completions.json' );
		} elseif ( is_string( $body ) && str_contains( $body, 'permalink slug suggestions' ) ) {
			// Route slug-generation requests to their own fixture.
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/slug-generation-completions.json' );

			// A post titled "Non-Latin slug test" gets suggestions in other scripts.
			if ( str_contains( $body, 'Non-Latin slug test' ) ) {
				$response = str_replace(
					array( '\\"ai-content-creation-web\\"', '\\"seo-slug-blogging-tools\\"' ),
					array( '\\"новости-дня\\"', '\\"今日のニュース\\"' ),
					$response
				);
			}
		} else {
			$response = file_get_contents( __DIR__ . '/responses/OpenAI/completions.json' );
		}
	}

	// Mock the OpenAI images API response.
	if ( str_contains( $url, 'https://api.openai.com/v1/images/generations' ) ) {
		$response = file_get_contents( __DIR__ . '/responses/OpenAI/image.json' );
	}

	// Mock the OpenAI embeddings API response, one deterministic vector per input.
	if ( str_contains( $url, 'https://api.openai.com/v1/embeddings' ) ) {
		$response = ai_e2e_embeddings_response( $parsed_args );
	}

	if ( ! empty( $response ) ) {
		ai_e2e_record_mocked_request( $url );

		return array(
			'headers'     => array(),
			'cookies'     => array(),
			'filename'    => null,
			'response'    => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'status_code' => 200,
			'success'     => 1,
			'body'        => $response,
		);
	}

	// Return the original response if the URL is not a known request.
	return $preempt;
}

/**
 * Adds Hello Dolly to the plugins that also serve Markdown.
 *
 * @param array<string, string> $plugins Map of plugin file to plugin name.
 * @return array<string, string>
 */
function ai_e2e_markdown_conflicting_plugins( array $plugins ): array {
	$plugins['hello.php'] = 'Hello Dolly';
	return $plugins;
}
