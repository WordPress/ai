<?php
/**
 * Integration tests for the Content_Gap_Suggestions Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Content_Gap_Suggestions\Content_Gap_Suggestions;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Stats\Stats_Provider_Interface;

/**
 * Test experiment for Content_Gap_Suggestions Ability tests.
 *
 * @since 1.6.0
 */
class Test_Content_Gap_Suggestions_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'content-gap-suggestions';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Content Gap Suggestions',
			'description' => 'Surfaces new post topic ideas based on search patterns.',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 1.6.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Stats provider whose only term is dropped by the Search_Term_Filter.
 *
 * @since 1.6.0
 */
class Test_Single_Term_Stats_Provider implements Stats_Provider_Interface {

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'test-provider';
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
		// A single-occurrence term is dropped by the Search_Term_Filter.
		return array(
			array(
				'term'  => 'one off query',
				'count' => 1,
			),
		);
	}
}

/**
 * Stats provider that reports no terms.
 *
 * @since 1.6.0
 */
class Test_Empty_Stats_Provider implements Stats_Provider_Interface {

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'empty-provider';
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
		return array();
	}
}

/**
 * Stats provider whose queries fail.
 *
 * @since 1.6.0
 */
class Test_Failing_Stats_Provider implements Stats_Provider_Interface {

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'failing-provider';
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
		return new WP_Error( 'upstream_failure', 'Upstream API failed.' );
	}
}

/**
 * Content_Gap_Suggestions Ability test case.
 *
 * @since 1.6.0
 */
class Content_Gap_SuggestionsTest extends WP_UnitTestCase {

	/**
	 * Content_Gap_Suggestions ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Content_Gap_Suggestions\Content_Gap_Suggestions
	 */
	private $ability;

	/**
	 * Set up test case.
	 *
	 * @since 1.6.0
	 */
	public function setUp(): void {
		parent::setUp();

		$experiment    = new Test_Content_Gap_Suggestions_Experiment();
		$this->ability = new Content_Gap_Suggestions(
			'ai/content-gap-suggestions',
			array(
				'label'       => $experiment->get_label(),
				'description' => $experiment->get_description(),
			)
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		remove_all_filters( 'wpai_stats_providers' );
		remove_all_filters( 'wpai_jetpack_stats_provider_available' );
		parent::tearDown();
	}

	/**
	 * Test that guideline_categories() returns site and copy.
	 *
	 * @since 1.6.0
	 */
	public function test_guideline_categories_returns_site_and_copy(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'guideline_categories' );
		$method->setAccessible( true );

		$this->assertSame( array( 'site', 'copy' ), $method->invoke( $this->ability ) );
	}

	/**
	 * Test that input_schema() returns the expected structure.
	 *
	 * @since 1.6.0
	 */
	public function test_input_schema_returns_expected_structure(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'input_schema' );
		$method->setAccessible( true );

		$schema = $method->invoke( $this->ability );

		$this->assertSame( 'object', $schema['type'] );
		$this->assertArrayHasKey( 'limit', $schema['properties'] );
	}

	/**
	 * Test that output_schema() returns the expected structure.
	 *
	 * @since 1.6.0
	 */
	public function test_output_schema_returns_expected_structure(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'output_schema' );
		$method->setAccessible( true );

		$schema = $method->invoke( $this->ability );

		$this->assertSame( 'object', $schema['type'] );
		$this->assertArrayHasKey( 'suggestions', $schema['properties'] );
	}

	/**
	 * Test that meta() reports show_in_rest.
	 *
	 * @since 1.6.0
	 */
	public function test_meta_returns_expected_structure(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'meta' );
		$method->setAccessible( true );

		$this->assertSame( array( 'show_in_rest' => true ), $method->invoke( $this->ability ) );
	}

	/**
	 * Test that suggestions_schema() omits additionalProperties.
	 *
	 * Google's Gemini structured-output schema (a restricted OpenAPI subset)
	 * has no `additionalProperties` field at all - sending it causes a 400
	 * "Cannot find field" error at the `generation_config.response_schema`
	 * level. This guards against reintroducing it.
	 *
	 * @since 1.6.0
	 */
	public function test_suggestions_schema_omits_additional_properties(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'suggestions_schema' );
		$method->setAccessible( true );

		$schema = $method->invoke( $this->ability );

		$this->assertArrayNotHasKey( 'additionalProperties', $schema );
		$this->assertArrayNotHasKey(
			'additionalProperties',
			$schema['properties']['suggestions']['items']
		);
	}

	/**
	 * Test that suggestions_schema() returns the expected structure.
	 *
	 * @since 1.6.0
	 */
	public function test_suggestions_schema_returns_expected_structure(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'suggestions_schema' );
		$method->setAccessible( true );

		$schema = $method->invoke( $this->ability );

		$this->assertSame( 'object', $schema['type'] );
		$this->assertSame( array( 'suggestions' ), $schema['required'] );

		$items = $schema['properties']['suggestions']['items'];
		$this->assertSame( array( 'title', 'outline' ), $items['required'] );
		$this->assertArrayHasKey( 'title', $items['properties'] );
		$this->assertArrayHasKey( 'outline', $items['properties'] );
	}

	/**
	 * Test that permission_callback() denies users without manage_options.
	 *
	 * @since 1.6.0
	 */
	public function test_permission_callback_denies_without_manage_options(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );

		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->ability, array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'insufficient_capabilities', $result->get_error_code() );
	}

	/**
	 * Test that permission_callback() allows users with manage_options.
	 *
	 * @since 1.6.0
	 */
	public function test_permission_callback_allows_with_manage_options(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'permission_callback' );
		$method->setAccessible( true );

		$this->assertTrue( $method->invoke( $this->ability, array() ) );
	}

	/**
	 * Test that execute_callback() errors when no Stats_Provider_Interface is available.
	 *
	 * No analytics plugin is installed in the test environment, so the
	 * default registry state (no available provider) is exercised here.
	 *
	 * @since 1.6.0
	 */
	public function test_execute_callback_errors_without_stats_provider(): void {
		add_filter( 'wpai_jetpack_stats_provider_available', '__return_false' );

		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->ability, array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'no_stats_provider', $result->get_error_code() );
	}

	/**
	 * Test that execute_callback() returns an empty list when the available
	 * provider has no query data that survives filtering.
	 *
	 * @since 1.6.0
	 */
	public function test_execute_callback_returns_empty_suggestions_when_no_patterns_survive(): void {
		add_filter(
			'wpai_stats_providers',
			static function () {
				return array(
					Test_Single_Term_Stats_Provider::class,
				);
			}
		);

		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->ability, array() );

		$this->assertSame( array(), $result['suggestions'] );
		$this->assertStringContainsString( '1 search term was found', $result['message'] );
	}

	/**
	 * Test that execute_callback() explains an empty result when the provider reports no terms.
	 *
	 * @since 1.6.0
	 */
	public function test_execute_callback_explains_when_provider_has_no_terms(): void {
		add_filter(
			'wpai_stats_providers',
			static function () {
				return array(
					Test_Empty_Stats_Provider::class,
				);
			}
		);

		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->ability, array() );

		$this->assertSame( array(), $result['suggestions'] );
		$this->assertStringContainsString( 'did not report any search terms', $result['message'] );
	}

	/**
	 * Test that execute_callback() surfaces a Stats_Provider_Interface error.
	 *
	 * @since 1.6.0
	 */
	public function test_execute_callback_surfaces_stats_provider_error(): void {
		add_filter(
			'wpai_stats_providers',
			static function () {
				return array(
					Test_Failing_Stats_Provider::class,
				);
			}
		);

		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'execute_callback' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->ability, array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'upstream_failure', $result->get_error_code() );
	}

	/**
	 * Test that parse_suggestions() parses valid JSON and sanitizes fields.
	 *
	 * @since 1.6.0
	 */
	public function test_parse_suggestions_with_valid_json(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'parse_suggestions' );
		$method->setAccessible( true );

		$response = '{"suggestions": [{"title": "A Great Title", "outline": "- point one\n- point two"}]}';

		$result = $method->invoke( $this->ability, $response, 5 );

		$this->assertCount( 1, $result );
		$this->assertSame( 'A Great Title', $result[0]['title'] );
		$this->assertStringContainsString( 'point one', $result[0]['outline'] );
	}

	/**
	 * Test that parse_suggestions() returns a WP_Error for invalid JSON.
	 *
	 * @since 1.6.0
	 */
	public function test_parse_suggestions_with_invalid_json(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'parse_suggestions' );
		$method->setAccessible( true );

		$result = $method->invoke( $this->ability, 'not json', 5 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_response', $result->get_error_code() );
	}

	/**
	 * Test that parse_suggestions() limits results.
	 *
	 * @since 1.6.0
	 */
	public function test_parse_suggestions_limits_results(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'parse_suggestions' );
		$method->setAccessible( true );

		$response = wp_json_encode(
			array(
				'suggestions' => array(
					array(
						'title'   => 'One',
						'outline' => '- a',
					),
					array(
						'title'   => 'Two',
						'outline' => '- b',
					),
					array(
						'title'   => 'Three',
						'outline' => '- c',
					),
				),
			)
		);

		$result = $method->invoke( $this->ability, $response, 2 );

		$this->assertCount( 2, $result );
	}

	/**
	 * Test that parse_suggestions() skips entries missing required fields.
	 *
	 * @since 1.6.0
	 */
	public function test_parse_suggestions_skips_incomplete_entries(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'parse_suggestions' );
		$method->setAccessible( true );

		$response = wp_json_encode(
			array(
				'suggestions' => array(
					array( 'title' => 'Missing outline' ),
					array(
						'title'   => 'Complete',
						'outline' => '- a',
					),
				),
			)
		);

		$result = $method->invoke( $this->ability, $response, 5 );

		$this->assertCount( 1, $result );
		$this->assertSame( 'Complete', $result[0]['title'] );
	}

	/**
	 * Test that parse_suggestions() keeps percentages such as "%100" in the title and outline.
	 *
	 * @since 1.6.0
	 */
	public function test_parse_suggestions_keeps_percent_signs(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'parse_suggestions' );
		$method->setAccessible( true );

		$response = wp_json_encode(
			array(
				'suggestions' => array(
					array(
						'title'   => '%100 pamuk tişört rehberi',
						'outline' => "- Kumaş %100 pamuk\n- %50 indirim",
					),
				),
			)
		);

		$result = $method->invoke( $this->ability, $response, 5 );

		$this->assertCount( 1, $result );
		$this->assertSame( '%100 pamuk tişört rehberi', $result[0]['title'] );
		$this->assertSame( "- Kumaş %100 pamuk\n- %50 indirim", $result[0]['outline'] );
	}

	/**
	 * Test that parse_suggestions() skips entries whose title or outline is not a string.
	 *
	 * @since 1.6.0
	 */
	public function test_parse_suggestions_skips_non_string_fields(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'parse_suggestions' );
		$method->setAccessible( true );

		$response = wp_json_encode(
			array(
				'suggestions' => array(
					array(
						'title'   => array( 'Nested title' ),
						'outline' => '- a',
					),
					array(
						'title'   => 'Nested outline',
						'outline' => array( '- b' ),
					),
					array(
						'title'   => 'Complete',
						'outline' => '- c',
					),
				),
			)
		);

		$result = $method->invoke( $this->ability, $response, 5 );

		$this->assertSame(
			array(
				array(
					'title'   => 'Complete',
					'outline' => '- c',
				),
			),
			$result
		);
	}

	/**
	 * Test that generate_suggestions() returns a WP_Error without a configured AI provider.
	 *
	 * @since 1.6.0
	 */
	public function test_generate_suggestions_returns_error_without_ai(): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'generate_suggestions' );
		$method->setAccessible( true );

		$result = $method->invoke(
			$this->ability,
			array(
				array(
					'pattern' => 'vegetable garden',
					'count'   => 5,
				),
			),
			3
		);

		$this->assertInstanceOf( WP_Error::class, $result );
	}

	/**
	 * Test that the prompt filter receives the aggregated patterns.
	 *
	 * @since 1.6.0
	 */
	public function test_generate_suggestions_passes_patterns_to_prompt_filter(): void {
		$captured = null;

		add_filter(
			'wpai_content_gap_suggestions_prompt',
			static function ( $prompt ) use ( &$captured ) {
				$captured = $prompt;
				return $prompt;
			}
		);

		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'generate_suggestions' );
		$method->setAccessible( true );
		$method->invoke(
			$this->ability,
			array(
				array(
					'pattern' => 'vegetable garden',
					'count'   => 5,
				),
			),
			3
		);

		remove_all_filters( 'wpai_content_gap_suggestions_prompt' );

		$this->assertStringContainsString( '<search-patterns>', (string) $captured );
		$this->assertStringContainsString( 'vegetable garden (seen 5 times)', (string) $captured );
	}

	/**
	 * Test that the system instruction loads.
	 *
	 * @since 1.6.0
	 */
	public function test_system_instruction_is_loaded(): void {
		$this->assertStringContainsString( 'editorial strategist', $this->ability->get_system_instruction() );
	}
}
