<?php
/**
 * Integration tests for the Content_Classification Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Content_Classification\Content_Classification;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Content_Classification Ability tests.
 *
 * @since 0.7.0
 */
class Test_Content_Classification_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'content-classification';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Content Classification',
			'description' => 'AI-powered suggestions for post tags and categories.',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 0.7.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Content_Classification Ability test case.
 *
 * @since 0.7.0
 */
class Content_ClassificationTest extends WP_UnitTestCase {

	/**
	 * Content_Classification ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Content_Classification\Content_Classification
	 */
	private $ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Content_Classification_Experiment
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since 0.7.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment = new Test_Content_Classification_Experiment();
		$this->ability    = new Content_Classification(
			'ai/content-classification',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.7.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		remove_all_filters( 'wpai_content_classification_suggestions' );
		remove_all_filters( 'wpai_content_classification_min_confidence' );
		remove_all_filters( 'wpai_content_classification_available_terms' );
		remove_all_filters( 'wpai_content_classification_candidate_pool_size' );
		remove_all_filters( 'wpai_content_classification_prompt' );
		parent::tearDown();
	}

	/**
	 * Test the ability's definition: category, meta and schemas.
	 *
	 * @since 0.7.0
	 */
	public function test_ability_definition() {
		$this->assertEquals( 'ai-experiments', $this->call_method( 'category' ), 'Category should be ai-experiments' );

		$meta = $this->call_method( 'meta' );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );

		$schema = $this->call_method( 'input_schema' );
		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Schema should have properties' );
		$this->assertArrayHasKey( 'content', $schema['properties'], 'Schema should have content property' );
		$this->assertArrayHasKey( 'post_id', $schema['properties'], 'Schema should have post_id property' );
		$this->assertArrayHasKey( 'taxonomy', $schema['properties'], 'Schema should have taxonomy property' );
		$this->assertArrayHasKey( 'strategy', $schema['properties'], 'Schema should have strategy property' );
		$this->assertArrayHasKey( 'max_suggestions', $schema['properties'], 'Schema should have max_suggestions property' );
		$this->assertEquals( 'string', $schema['properties']['taxonomy']['type'], 'Taxonomy should be string type' );
		$this->assertEquals( 'post_tag', $schema['properties']['taxonomy']['default'], 'Taxonomy default should be post_tag' );
		$this->assertEquals( 'string', $schema['properties']['strategy']['type'], 'Strategy should be string type' );
		$this->assertEquals( 'existing_only', $schema['properties']['strategy']['default'], 'Strategy default should be existing_only' );
		$this->assertSame(
			array( 'existing_only', 'allow_new' ),
			$schema['properties']['strategy']['enum'],
			'Strategy should be limited to existing_only and allow_new'
		);
		$this->assertEquals( 'integer', $schema['properties']['max_suggestions']['type'], 'max_suggestions should be integer type' );
		$this->assertEquals( 1, $schema['properties']['max_suggestions']['minimum'], 'max_suggestions minimum should be 1' );
		$this->assertEquals( 10, $schema['properties']['max_suggestions']['maximum'], 'max_suggestions maximum should be 10' );

		$schema = $this->call_method( 'output_schema' );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Schema should have properties' );
		$this->assertArrayHasKey( 'suggestions', $schema['properties'], 'Schema should have suggestions property' );
		$this->assertEquals( 'array', $schema['properties']['suggestions']['type'], 'Suggestions should be array type' );
		$this->assertArrayHasKey( 'items', $schema['properties']['suggestions'], 'Suggestions should have items' );
		$item_props = $schema['properties']['suggestions']['items']['properties'];
		$this->assertArrayHasKey( 'term', $item_props, 'Item should have term property' );
		$this->assertArrayHasKey( 'confidence', $item_props, 'Item should have confidence property' );
		$this->assertArrayHasKey( 'is_new', $item_props, 'Item should have is_new property' );
		$this->assertArrayHasKey( 'parent', $item_props, 'Item should have parent property' );

		$schema = $this->call_method( 'suggestions_schema' );
		$this->assertEquals( 'object', $schema['type'], 'Suggestions schema type should be object' );
		$this->assertArrayHasKey( 'suggestions', $schema['properties'], 'Suggestions schema should define suggestions' );
		$this->assertEquals( 'array', $schema['properties']['suggestions']['type'], 'Suggestions schema suggestions should be an array' );
		$item_props = $schema['properties']['suggestions']['items']['properties'];
		$this->assertArrayHasKey( 'term', $item_props, 'Suggestions schema items should define term' );
		$this->assertArrayHasKey( 'confidence', $item_props, 'Suggestions schema items should define confidence' );
		$this->assertArrayNotHasKey( 'is_new', $item_props, 'is_new is determined server-side, not by the LLM' );
		$this->assertArrayNotHasKey( 'parent', $item_props, 'parent is determined server-side from existing term hierarchy, not by the LLM' );
		$required = $schema['properties']['suggestions']['items']['required'];
		$this->assertContains( 'term', $required, 'term should be required' );
		$this->assertContains( 'confidence', $required, 'confidence should be required' );
		$this->assertNotContains( 'is_new', $required, 'is_new should not be required' );
		$this->assertNotContains( 'parent', $required, 'parent should not be required so the LLM can omit it' );
	}

	/**
	 * Test the error paths of execute_callback(), including the taxonomy label in messages.
	 *
	 * @since 0.7.0
	 */
	public function test_execute_callback_error_paths() {
		$result = $this->call_method( 'execute_callback', array( array() ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Missing content should return a WP_Error' );
		$this->assertEquals( 'content_not_provided', $result->get_error_code(), 'Error code should be content_not_provided' );

		$result = $this->call_method( 'execute_callback', array( array( 'taxonomy' => 'category' ) ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Missing category content should return a WP_Error' );
		$this->assertSame( 'content_not_provided', $result->get_error_code(), 'Error code should be content_not_provided for category' );
		$this->assertSame(
			'Content is required to generate Category suggestions.',
			$result->get_error_message(),
			'Error message should contain the taxonomy label'
		);

		$result = $this->call_method( 'execute_callback', array( array( 'post_id' => 99999 ) ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Non-existent post should return a WP_Error' );
		$this->assertEquals( 'post_not_found', $result->get_error_code(), 'Error code should be post_not_found' );

		$result = $this->call_method(
			'execute_callback',
			array(
				array(
					'content'  => 'Test content for taxonomy suggestions.',
					'taxonomy' => 'nonexistent_taxonomy',
				),
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result, 'Invalid taxonomy should return a WP_Error' );
		$this->assertEquals( 'invalid_taxonomy', $result->get_error_code(), 'Error code should be invalid_taxonomy' );

		// A partial mock lets generate_suggestions() return nothing without calling a provider.
		$mock = $this->getMockBuilder( Content_Classification::class )
			->setConstructorArgs(
				array(
					'ai/content-classification',
					array(
						'label'       => $this->experiment->get_label(),
						'description' => $this->experiment->get_description(),
					),
				)
			)
			->onlyMethods( array( 'generate_suggestions' ) )
			->getMock();
		$mock->method( 'generate_suggestions' )->willReturn( array() );

		$result = $this->call_method(
			'execute_callback',
			array(
				array(
					'taxonomy' => 'category',
					'content'  => 'Some content that the model finds nothing to suggest for.',
				),
			),
			$mock
		);
		$this->assertInstanceOf( WP_Error::class, $result, 'No suggestions should return a WP_Error' );
		$this->assertSame( 'no_results', $result->get_error_code(), 'Error code should be no_results' );
		$this->assertSame(
			'No Category suggestions were generated.',
			$result->get_error_message(),
			'no_results error message should contain the taxonomy label'
		);
	}

	/**
	 * Test that the system instruction and taxonomy descriptor carry the category and tag branches.
	 *
	 * @since 1.3.0
	 */
	public function test_system_instruction_and_taxonomy_descriptor(): void {
		$instruction = $this->ability->get_system_instruction();

		$this->assertStringContainsString( 'When `kind="category"`', $instruction, 'Instruction should have a category branch' );
		$this->assertStringContainsString( 'broad, thematic', $instruction, 'Category branch should ask for broad themes' );
		$this->assertStringContainsString( 'hierarchy', $instruction, 'Category branch should mention hierarchy' );
		$this->assertStringContainsString( 'When `kind="tag"`', $instruction, 'Instruction should have a tag branch' );
		$this->assertStringContainsString( 'specific, descriptive', $instruction, 'Tag branch should ask for specific tags' );
		// The instruction must call out the generic-tag noise that the
		// baseline eval flagged as the main FP source.
		$this->assertStringContainsString( 'Tutorial', $instruction, 'Tag branch should call out generic Tutorial tags' );
		$this->assertStringContainsString( 'Guide', $instruction, 'Tag branch should call out generic Guide tags' );

		$descriptor = (string) $this->call_method( 'build_taxonomy_descriptor', array( 'category' ) );
		$this->assertStringContainsString( 'name="category"', $descriptor, 'Category descriptor name' );
		$this->assertStringContainsString( 'kind="category"', $descriptor, 'Category descriptor kind' );
		$this->assertStringContainsString( 'hierarchical="true"', $descriptor, 'Category descriptor hierarchical flag' );
		$this->assertStringContainsString( 'label="Categories"', $descriptor, 'Category descriptor label' );

		$descriptor = (string) $this->call_method( 'build_taxonomy_descriptor', array( 'post_tag' ) );
		$this->assertStringContainsString( 'name="post_tag"', $descriptor, 'Tag descriptor name' );
		$this->assertStringContainsString( 'kind="tag"', $descriptor, 'Tag descriptor kind' );
		$this->assertStringContainsString( 'hierarchical="false"', $descriptor, 'Tag descriptor hierarchical flag' );
		$this->assertStringContainsString( 'label="Tags"', $descriptor, 'Tag descriptor label' );

		// execute_callback() rejects unknown taxonomies first; this guards the helper itself.
		$this->assertSame( '', (string) $this->call_method( 'build_taxonomy_descriptor', array( 'made_up_tax_xyz' ) ), 'Unknown taxonomy should yield an empty descriptor' );
		$this->assertSame( '', (string) $this->call_method( 'build_taxonomy_descriptor', array( '' ) ), 'Empty taxonomy should yield an empty descriptor' );

		register_taxonomy(
			'wpai_cc_test_tax',
			'post',
			array(
				'hierarchical' => true,
				'label'        => 'Test Topics',
				'description'  => 'Editorial themes used to organize site content.',
			)
		);

		try {
			$descriptor = (string) $this->call_method( 'build_taxonomy_descriptor', array( 'wpai_cc_test_tax' ) );

			$this->assertStringContainsString( 'label="Test Topics"', $descriptor, 'Custom descriptor label' );
			$this->assertStringContainsString( 'kind="category"', $descriptor, 'Custom descriptor kind' );
			$this->assertStringContainsString( 'hierarchical="true"', $descriptor, 'Custom descriptor hierarchical flag' );
			$this->assertStringContainsString( 'Editorial themes used to organize site content.', $descriptor, 'Custom descriptor should include the description' );
		} finally {
			unregister_taxonomy( 'wpai_cc_test_tax' );
		}
	}

	/**
	 * Test that parse_suggestions() parses, sorts, limits and clamps suggestions.
	 *
	 * @since 0.7.0
	 */
	public function test_parse_suggestions_parses_sorts_limits_and_clamps() {
		$response = '{"suggestions": [{"term": "development", "confidence": 0.9}, {"term": "plugins", "confidence": 0.8}]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'post_tag', 5 );
		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertCount( 2, $result, 'Should have 2 suggestions' );
		$this->assertEquals( 'development', $result[0]['term'], 'First suggestion should be development' );
		$this->assertTrue( $result[0]['is_new'], 'Term should be marked as new in allow_new strategy' );
		$this->assertTrue( $result[1]['is_new'], 'Term should be marked as new in allow_new strategy' );

		$result = $this->parse( 'This is not valid JSON', 'allow_new', array(), 'post_tag', 5 );
		$this->assertInstanceOf( WP_Error::class, $result, 'Invalid JSON should return a WP_Error' );
		$this->assertEquals( 'invalid_response', $result->get_error_code(), 'Error code should be invalid_response' );

		$response = '{"suggestions": [
			{"term": "a", "confidence": 0.9, "is_new": false},
			{"term": "b", "confidence": 0.8, "is_new": false},
			{"term": "c", "confidence": 0.7, "is_new": false},
			{"term": "d", "confidence": 0.6, "is_new": false},
			{"term": "e", "confidence": 0.5, "is_new": false}
		]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'post_tag', 3 );
		$this->assertIsArray( $result, 'Limited result should be an array' );
		$this->assertCount( 3, $result, 'Should be limited to 3 suggestions' );
		$this->assertEquals( 'a', $result[0]['term'], 'First suggestion should be highest confidence' );

		// Disable the relevance floor so sort order and the lower clamp are observable.
		add_filter( 'wpai_content_classification_min_confidence', static fn() => 0.0 );

		$response = '{"suggestions": [
			{"term": "low", "confidence": 0.3, "is_new": true},
			{"term": "high", "confidence": 0.95, "is_new": true},
			{"term": "mid", "confidence": 0.6, "is_new": true}
		]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'post_tag', 10 );
		$this->assertEquals( 'high', $result[0]['term'], 'First should be highest confidence' );
		$this->assertEquals( 'mid', $result[1]['term'], 'Second should be mid confidence' );
		$this->assertEquals( 'low', $result[2]['term'], 'Third should be lowest confidence' );

		$response = '{"suggestions": [
			{"term": "over", "confidence": 1.5, "is_new": true},
			{"term": "under", "confidence": -0.5, "is_new": true}
		]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'post_tag', 10 );
		$this->assertEquals( 1.0, $result[0]['confidence'], 'Confidence above 1 should be clamped to 1.0' );
		$this->assertEquals( 0.0, $result[1]['confidence'], 'Confidence below 0 should be clamped to 0.0' );
	}

	/**
	 * Test the parse_suggestions() confidence floor: default, missing confidence, filter and clamp.
	 *
	 * The floor is `Content_Classification::MIN_CONFIDENCE` (0.6 by default).
	 * Suggestions at-or-above pass; below are dropped before sort and slice.
	 *
	 * @since 1.3.0
	 */
	public function test_parse_suggestions_confidence_floor() {
		$response = '{"suggestions": [
			{"term": "above", "confidence": 0.9},
			{"term": "at-floor", "confidence": 0.6},
			{"term": "below", "confidence": 0.59},
			{"term": "well-below", "confidence": 0.5}
		]}';
		$terms    = wp_list_pluck( $this->parse( $response, 'allow_new', array(), 'post_tag', 10 ), 'term' );
		$this->assertContains( 'above', $terms, 'A suggestion above the floor should pass' );
		$this->assertContains( 'at-floor', $terms, 'A suggestion at the floor should pass' );
		$this->assertNotContains( 'below', $terms, 'A suggestion just below the floor should be dropped' );
		$this->assertNotContains( 'well-below', $terms, 'A suggestion well below the floor should be dropped' );

		// A missing confidence defaults to 0.5, which is below the default floor.
		$missing = '{"suggestions": [{"term": "test", "is_new": true}]}';
		$this->assertSame( array(), $this->parse( $missing, 'allow_new', array(), 'post_tag', 10 ), 'A suggestion with missing confidence should be dropped at the default floor.' );

		$captured = array();
		add_filter(
			'wpai_content_classification_min_confidence',
			static function ( $value, $taxonomy, $strategy ) use ( &$captured ) {
				$captured = compact( 'value', 'taxonomy', 'strategy' );
				return $value;
			},
			10,
			3
		);
		$this->parse( '{"suggestions": [ {"term": "x", "confidence": 0.9} ]}', 'allow_new', array(), 'category', 10 );
		$this->assertSame( Content_Classification::MIN_CONFIDENCE, $captured['value'], 'The floor filter should receive the default value' );
		$this->assertSame( 'category', $captured['taxonomy'], 'The floor filter should receive the taxonomy' );
		$this->assertSame( 'allow_new', $captured['strategy'], 'The floor filter should receive the strategy' );
		remove_all_filters( 'wpai_content_classification_min_confidence' );

		add_filter( 'wpai_content_classification_min_confidence', static fn() => 0.0 );
		$result = $this->parse( $missing, 'allow_new', array(), 'post_tag', 10 );
		$this->assertEquals( 0.5, $result[0]['confidence'], 'Missing confidence should default to 0.5' );
		remove_all_filters( 'wpai_content_classification_min_confidence' );

		// Lower the floor to 0.3 so a 0.5 suggestion survives.
		add_filter( 'wpai_content_classification_min_confidence', static fn() => 0.3 );
		$response = '{"suggestions": [
			{"term": "low", "confidence": 0.5},
			{"term": "very-low", "confidence": 0.2}
		]}';
		$terms    = wp_list_pluck( $this->parse( $response, 'allow_new', array(), 'post_tag', 10 ), 'term' );
		$this->assertContains( 'low', $terms, 'A 0.5 suggestion should survive when the floor is lowered to 0.3.' );
		$this->assertNotContains( 'very-low', $terms, 'A 0.2 suggestion should still be dropped at floor 0.3.' );
		remove_all_filters( 'wpai_content_classification_min_confidence' );

		// A filter return >1.0 would otherwise drop every suggestion. The clamp
		// pulls it back to 1.0, which still drops 0.99 but stops short of
		// disabling the system.
		add_filter( 'wpai_content_classification_min_confidence', static fn() => 99.0 );
		$response = '{"suggestions": [
			{"term": "perfect", "confidence": 1.0},
			{"term": "almost", "confidence": 0.99}
		]}';
		$terms    = wp_list_pluck( $this->parse( $response, 'allow_new', array(), 'post_tag', 10 ), 'term' );
		$this->assertContains( 'perfect', $terms, 'A 1.0 suggestion should pass a clamped floor' );
		$this->assertNotContains( 'almost', $terms, 'A 0.99 suggestion should be dropped at a clamped floor' );
	}

	/**
	 * Test that parse_suggestions() skips items without a usable string term.
	 *
	 * @since 0.7.0
	 */
	public function test_parse_suggestions_validates_terms() {
		$response = '{"suggestions": [
			{"term": "valid", "confidence": 0.9, "is_new": true},
			{"confidence": 0.8, "is_new": true},
			{"term": "", "confidence": 0.7, "is_new": true},
			"not an object",
			{"term": "also valid", "confidence": 0.6, "is_new": true}
		]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'post_tag', 10 );
		$this->assertCount( 2, $result, 'Should only have 2 valid suggestions' );
		$this->assertEquals( 'valid', $result[0]['term'], 'First valid term should be kept' );
		$this->assertEquals( 'also valid', $result[1]['term'], 'Second valid term should be kept' );

		$response = '{"suggestions": [
			{"term": 2024, "confidence": 0.95},
			{"term": "valid", "confidence": 0.9},
			{"term": ["nested"], "confidence": 0.85},
			{"term": true, "confidence": 0.8},
			{"term": 1.5, "confidence": 0.75},
			{"term": "also valid", "confidence": 0.7}
		]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'post_tag', 10 );
		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertCount( 2, $result, 'Should only have the 2 string terms' );
		$this->assertSame( 'valid', $result[0]['term'], 'First string term should be kept' );
		$this->assertSame( 'also valid', $result[1]['term'], 'Second string term should be kept' );

		$response = '{"suggestions": [{"term": "<b></b>", "confidence": 0.9}, {"term": "Sports", "confidence": 0.8}]}';
		$this->assertSame( array( 'Sports' ), wp_list_pluck( $this->parse( $response, 'allow_new', array(), 'post_tag', 10 ), 'term' ), 'A term empty after sanitizing should be skipped' );

		$response = '{"suggestions": [{"term": "A < B", "confidence": 0.9}]}';
		$this->assertSame( array( 'A < B' ), wp_list_pluck( $this->parse( $response, 'allow_new', array(), 'post_tag', 10 ), 'term' ), 'A "<" encoded by sanitize_text_field() should be kept' );
	}

	/**
	 * Test how parse_suggestions() handles the parent field.
	 *
	 * @since 0.7.0
	 */
	public function test_parse_suggestions_parent_handling() {
		$response = '{"suggestions": [
			{"term": "Machine Learning", "confidence": 0.9, "parent": "Technology"},
			{"term": "Finance", "confidence": 0.8}
		]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'category', 10 );
		$this->assertArrayHasKey( 'parent', $result[0], 'First suggestion should have parent key' );
		$this->assertEquals( 'Technology', $result[0]['parent'], 'Parent should be Technology' );
		$this->assertArrayNotHasKey( 'parent', $result[1], 'Second suggestion should not have parent key' );

		$response = '{"suggestions": [{"term": "Machine Learning", "confidence": 0.9, "parent": "Technology"}]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'post_tag', 10 );
		$this->assertArrayNotHasKey( 'parent', $result[0], 'Parent should be stripped for non-hierarchical taxonomy' );

		$response = '{"suggestions": [{"term": "Machine Learning", "confidence": 0.9, "parent": "category"}]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'category', 10 );
		$this->assertArrayNotHasKey( 'parent', $result[0], 'Parent should be stripped when it matches the taxonomy slug' );

		$response = '{"suggestions": [
			{"term": "numeric parent", "confidence": 0.9, "parent": 2024},
			{"term": "array parent", "confidence": 0.8, "parent": ["nested"]},
			{"term": "string parent", "confidence": 0.7, "parent": "Technology"}
		]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'category', 10 );
		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertCount( 3, $result, 'All 3 suggestions should be kept' );
		$this->assertArrayNotHasKey( 'parent', $result[0], 'A numeric parent should be ignored' );
		$this->assertArrayNotHasKey( 'parent', $result[1], 'An array parent should be ignored' );
		$this->assertSame( 'Technology', $result[2]['parent'], 'A string parent should be kept' );
	}

	/**
	 * Test that parse_suggestions() matches existing terms (case, entities, non-ASCII) and sets is_new.
	 *
	 * @since 0.7.0
	 */
	public function test_parse_suggestions_matches_existing_terms() {
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Tech',
			)
		);
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'php',
			)
		);
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'javascript',
			)
		);
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Новости',
			)
		);
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Éducation',
			)
		);
		// WordPress stores this name as "News &amp; Events".
		$this->factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'News & Events',
			)
		);

		// The AI says "tech" is new, but it exists in the DB as "Tech".
		$result = $this->parse( '{"suggestions": [{"term": "tech", "confidence": 0.9, "is_new": true}]}', 'existing_only', array(), 'post_tag', 10 );
		$this->assertFalse( $result[0]['is_new'], 'Should be false because "Tech" exists (case-insensitive match)' );
		$this->assertEquals( 'Tech', $result[0]['term'], 'Should use the original capitalized term name from the existing terms list' );

		foreach ( array( 'allow_new', 'existing_only' ) as $strategy ) {
			$result = $this->parse( '{"suggestions": [{"term": "tech", "confidence": 0.8}, {"term": "Tech", "confidence": 0.9}]}', $strategy, array(), 'post_tag', 10 );
			$this->assertSame(
				array(
					array(
						'term'       => 'Tech',
						'confidence' => 0.9,
						'is_new'     => false,
					),
				),
				$result,
				"Case variants of an existing term should collapse to it under {$strategy}"
			);
		}

		$response = '{"suggestions": [
			{"term": "php", "confidence": 0.9, "is_new": true},
			{"term": "brand new term", "confidence": 0.85, "is_new": true},
			{"term": "javascript", "confidence": 0.8, "is_new": true}
		]}';
		$result   = $this->parse( $response, 'existing_only', array(), 'post_tag', 10 );
		$this->assertCount( 2, $result, 'existing_only should only include existing terms' );
		$this->assertEquals( 'php', $result[0]['term'], 'First existing term should be php' );
		$this->assertEquals( 'javascript', $result[1]['term'], 'Second existing term should be javascript' );
		$this->assertFalse( $result[0]['is_new'], 'php should not be new' );
		$this->assertFalse( $result[1]['is_new'], 'javascript should not be new' );

		$result = $this->parse( '{"suggestions": [{"term": "News & Events", "confidence": 0.9}]}', 'existing_only', array(), 'category', 10 );
		$this->assertCount( 1, $result, 'The existing ampersand term should not be dropped' );
		$this->assertSame( 'News & Events', $result[0]['term'], 'The ampersand term should be decoded' );
		$this->assertFalse( $result[0]['is_new'], 'The ampersand term should not be new' );

		$response = '{"suggestions": [{"term": "News &amp; Events", "confidence": 0.9}, {"term": "Q&amp;A", "confidence": 0.8}]}';
		$result   = $this->parse( $response, 'existing_only', array(), 'category', 10 );
		$this->assertCount( 1, $result, 'An entity-encoded existing term should match' );
		$this->assertSame( 'News & Events', $result[0]['term'], 'An entity-encoded term should be decoded' );
		$this->assertFalse( $result[0]['is_new'], 'An entity-encoded existing term should not be new' );
		$result = $this->parse( $response, 'allow_new', array(), 'category', 10 );
		$this->assertSame( array( 'News & Events', 'Q&A' ), wp_list_pluck( $result, 'term' ), 'Entity-encoded new terms should be decoded' );

		$response = '{"suggestions": [{"term": "новости", "confidence": 0.9}, {"term": "éducation", "confidence": 0.8}]}';
		$result   = $this->parse( $response, 'existing_only', array(), 'post_tag', 10 );
		$this->assertSame( array( 'Новости', 'Éducation' ), wp_list_pluck( $result, 'term' ), 'Non-ASCII terms should match case-insensitively' );
		$this->assertFalse( $result[0]['is_new'], 'Новости should not be new' );
		$this->assertFalse( $result[1]['is_new'], 'Éducation should not be new' );
	}

	/**
	 * Test that parse_suggestions() filters assigned terms and dedupes case variants of new terms.
	 *
	 * @since 0.7.0
	 */
	public function test_parse_suggestions_filters_assigned_terms_and_dedupes_new_terms() {
		$response = '{"suggestions": [
			{"term": "php", "confidence": 0.9, "is_new": true},
			{"term": "javascript", "confidence": 0.8, "is_new": true},
			{"term": "python", "confidence": 0.7, "is_new": true}
		]}';
		$result   = $this->parse( $response, 'allow_new', array( 'PHP' ), 'post_tag', 10 );
		$this->assertCount( 2, $result, 'Should exclude assigned term' );
		$this->assertEquals( 'javascript', $result[0]['term'], 'javascript should remain' );
		$this->assertEquals( 'python', $result[1]['term'], 'python should remain' );

		// Assigned names come from wp_get_object_terms(), which returns the stored form.
		$response = '{"suggestions": [{"term": "News & Events", "confidence": 0.9}, {"term": "Sports", "confidence": 0.8}]}';
		$result   = $this->parse( $response, 'allow_new', array( 'News &amp; Events' ), 'category', 10 );
		$this->assertSame( array( 'Sports' ), wp_list_pluck( $result, 'term' ), 'An entity-encoded assigned term should be filtered' );

		$response = '{"suggestions": [{"term": "machine learning", "confidence": 0.7}, {"term": "Machine Learning", "confidence": 0.9}]}';
		$result   = $this->parse( $response, 'allow_new', array(), 'post_tag', 10 );
		$this->assertCount( 1, $result, 'Case variants of a new term should collapse' );
		$this->assertSame( 'Machine Learning', $result[0]['term'], 'The highest-confidence variant should win' );
		$this->assertTrue( $result[0]['is_new'], 'The deduped term should be new' );
	}

	/**
	 * Test that get_existing_terms() returns the names of the requested terms that exist.
	 *
	 * @since 0.7.0
	 */
	public function test_get_existing_terms() {
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'PHP',
			)
		);
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'JavaScript',
			)
		);
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Python',
			)
		);

		$result = $this->call_method( 'get_existing_terms', array( 'post_tag', array( 'php', 'JavaScript', 'Ruby' ) ) );

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertContains( 'PHP', $result, 'PHP should be found case-insensitively' );
		$this->assertContains( 'JavaScript', $result, 'JavaScript should be found' );
		$this->assertNotContains( 'Python', $result, 'Terms that were not requested should not be loaded' );
		$this->assertSame( array(), $this->call_method( 'get_existing_terms', array( 'post_tag', array() ) ), 'No names should load no terms' );

		$result = $this->call_method( 'get_existing_terms', array( 'nonexistent_taxonomy', array( 'PHP' ) ) );
		$this->assertIsArray( $result, 'Invalid taxonomy result should be an array' );
		$this->assertEmpty( $result, 'Invalid taxonomy should return no terms' );
	}

	/**
	 * Test get_top_terms(): results, limit, invalid taxonomy and the candidate-pool-size filter.
	 *
	 * @since 0.7.0
	 */
	public function test_get_top_terms() {
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'TopTerm',
			)
		);
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'AnotherTerm',
			)
		);
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'ThirdTerm',
			)
		);

		$result = $this->call_method( 'get_top_terms', array( 'post_tag' ) );
		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertContains( 'TopTerm', $result, 'TopTerm should be returned' );
		$this->assertContains( 'AnotherTerm', $result, 'AnotherTerm should be returned' );

		$result = $this->call_method( 'get_top_terms', array( 'post_tag', 2 ) );
		$this->assertIsArray( $result, 'Limited result should be an array' );
		$this->assertCount( 2, $result, 'Should be limited to 2 terms' );

		$result = $this->call_method( 'get_top_terms', array( 'nonexistent_taxonomy' ) );
		$this->assertIsArray( $result, 'Invalid taxonomy result should be an array' );
		$this->assertEmpty( $result, 'Invalid taxonomy should return no terms' );

		$captured = array();
		add_filter(
			'wpai_content_classification_candidate_pool_size',
			static function ( $limit, $taxonomy ) use ( &$captured ) {
				$captured = compact( 'limit', 'taxonomy' );
				return 1;
			},
			10,
			2
		);
		$terms = $this->call_method( 'get_top_terms', array( 'post_tag' ) );
		$this->assertSame( 100, $captured['limit'], 'Filter should receive the default limit of 100.' );
		$this->assertSame( 'post_tag', $captured['taxonomy'], 'Filter should receive the taxonomy.' );
		$this->assertCount( 1, $terms, 'Returned pool should honor the filtered limit.' );
		remove_all_filters( 'wpai_content_classification_candidate_pool_size' );

		// A 0 limit must fall back to the bounded default rather than being
		// passed to get_terms() (where 0 means "no limit").
		add_filter( 'wpai_content_classification_candidate_pool_size', static fn () => 0 );
		$terms = $this->call_method( 'get_top_terms', array( 'post_tag' ) );
		$this->assertContains( 'TopTerm', $terms, 'A non-positive pool size should fall back to the default' );
		$this->assertContains( 'AnotherTerm', $terms, 'A non-positive pool size should still return every term' );
	}

	/**
	 * Test permission_callback() capability checks and their error messages.
	 *
	 * @since 0.7.0
	 */
	public function test_permission_callback_capabilities() {
		$post_id = $this->factory->post->create(
			array(
				'post_content' => 'Test content',
				'post_status'  => 'publish',
			)
		);

		wp_set_current_user( 0 );
		$result = $this->call_method( 'permission_callback', array( array() ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Logged-out users should be denied' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Logged-out error code' );
		foreach ( array( array(), array( 'taxonomy' => 42 ) ) as $args ) {
			$result = $this->call_method( 'permission_callback', array( $args ) );
			$this->assertInstanceOf( WP_Error::class, $result, 'Logged-out users should be denied whatever the taxonomy arg' );
			$this->assertSame( 'insufficient_capabilities', $result->get_error_code(), 'Logged-out error code whatever the taxonomy arg' );
			$this->assertSame(
				'You do not have permission to generate Tag suggestions.',
				$result->get_error_message(),
				'Error message should use Tag as the default taxonomy label'
			);
		}

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->call_method( 'permission_callback', array( array() ) ), 'Permission should be granted for user with edit_posts capability' );
		$this->assertTrue( $this->call_method( 'permission_callback', array( array( 'post_id' => $post_id ) ) ), 'Permission should be granted for user with edit_post capability' );
		$result = $this->call_method( 'permission_callback', array( array( 'post_id' => 99999 ) ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Non-existent post should be denied' );
		$this->assertEquals( 'post_not_found', $result->get_error_code(), 'Error code should be post_not_found' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->call_method( 'permission_callback', array( array() ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Users without edit_posts should be denied' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Error code without edit_posts' );
		$result = $this->call_method( 'permission_callback', array( array( 'post_id' => $post_id ) ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Users without edit_post should be denied' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Error code without edit_post' );
		$result = $this->call_method(
			'permission_callback',
			array(
				array(
					'post_id'  => $post_id,
					'taxonomy' => 'category',
				),
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result, 'Users without edit_post should be denied category suggestions' );
		$this->assertSame( 'insufficient_capabilities', $result->get_error_code(), 'Error code without edit_post for category suggestions' );
		$this->assertSame(
			'You do not have permission to generate Category suggestions for this post.',
			$result->get_error_message(),
			'Per-post permission error should contain the taxonomy label'
		);

		register_post_type(
			'test_no_rest',
			array(
				'public'       => true,
				'show_in_rest' => false,
			)
		);
		$no_rest_post = $this->factory->post->create(
			array(
				'post_content' => 'Test content',
				'post_type'    => 'test_no_rest',
				'post_status'  => 'publish',
			)
		);
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( $this->call_method( 'permission_callback', array( array( 'post_id' => $no_rest_post ) ) ), 'Permission should be denied for post type without show_in_rest' );
		unregister_post_type( 'test_no_rest' );
	}

	/**
	 * Test that permission_callback() validates the requested taxonomy.
	 *
	 * @since 1.5.0
	 */
	public function test_permission_callback_validates_taxonomy() {
		register_taxonomy(
			'wpai_cc_private_tax',
			'post',
			array(
				'public'       => false,
				'show_in_rest' => false,
			)
		);
		register_taxonomy(
			'wpai_cc_admin_tax',
			'post',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'labels'       => array(
					'singular_name' => 'Internal Client',
				),
				'capabilities' => array(
					'assign_terms' => 'manage_options',
				),
			)
		);

		try {
			wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
			$result = $this->call_method( 'permission_callback', array( array( 'taxonomy' => 'wpai_cc_private_tax' ) ) );
			$this->assertInstanceOf( WP_Error::class, $result, 'A taxonomy without show_in_rest should be rejected' );
			$this->assertEquals( 'invalid_taxonomy', $result->get_error_code(), 'Error code for a non-REST taxonomy' );
			$this->assertTrue(
				$this->call_method( 'permission_callback', array( array( 'taxonomy' => 'wpai_cc_admin_tax' ) ) ),
				'Permission should be granted for a user who can assign the terms'
			);

			wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
			$result = $this->call_method( 'permission_callback', array( array( 'taxonomy' => 'made_up_tax_xyz' ) ) );
			$this->assertInstanceOf( WP_Error::class, $result, 'A nonexistent taxonomy should be rejected' );
			$this->assertEquals( 'invalid_taxonomy', $result->get_error_code(), 'Error code for a nonexistent taxonomy' );

			$page_id = $this->factory->post->create(
				array(
					'post_type'    => 'page',
					'post_content' => 'Test content',
					'post_status'  => 'publish',
				)
			);
			$result  = $this->call_method(
				'permission_callback',
				array(
					array(
						'post_id'  => $page_id,
						'taxonomy' => 'post_tag',
					),
				)
			);
			$this->assertInstanceOf( WP_Error::class, $result, 'A taxonomy not registered for the post type should be rejected' );
			$this->assertEquals( 'invalid_taxonomy', $result->get_error_code(), 'Error code for a taxonomy not registered for the post type' );
			$this->assertStringNotContainsString( 'post_tag', $result->get_error_message(), 'The error should not reveal the taxonomy name' );

			wp_set_current_user( $this->factory->user->create( array( 'role' => 'contributor' ) ) );
			$result = $this->call_method( 'permission_callback', array( array( 'taxonomy' => 'wpai_cc_admin_tax' ) ) );
			$this->assertInstanceOf( WP_Error::class, $result, 'A taxonomy the user cannot assign should be rejected' );
			$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Error code for an unassignable taxonomy' );
			$this->assertStringNotContainsString( 'Internal Client', $result->get_error_message(), 'The error should not reveal the taxonomy label' );
		} finally {
			unregister_taxonomy( 'wpai_cc_private_tax' );
			unregister_taxonomy( 'wpai_cc_admin_tax' );
		}
	}

	/**
	 * Test the prompt built for each strategy: assigned terms, available terms and entity encoding.
	 *
	 * Each call fails at the AI client, but the prompt filter fires before that.
	 *
	 * @since 0.7.0
	 */
	public function test_prompt_contents() {
		$captured_prompt = '';
		add_filter(
			'wpai_content_classification_prompt',
			static function ( $prompt ) use ( &$captured_prompt ) {
				$captured_prompt = $prompt;
				return $prompt;
			}
		);

		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'AvailableTerm',
			)
		);

		$this->call_method( 'generate_suggestions', array( array( 'content' => 'Test content.' ), 'post_tag', 'allow_new', 5, array( 'existing-tag' ) ) );
		$this->assertStringContainsString( '<assigned-terms>existing-tag</assigned-terms>', $captured_prompt, 'Prompt should contain assigned terms' );
		$this->assertStringContainsString( '<content>', $captured_prompt, 'Prompt should contain content tags' );
		// Taxonomy descriptor block: includes name/label/kind/hierarchical attributes.
		$this->assertStringContainsString( '<taxonomy name="post_tag"', $captured_prompt, 'Prompt should contain taxonomy descriptor' );
		$this->assertStringContainsString( 'kind="tag"', $captured_prompt, 'Prompt should mark post_tag as kind="tag"' );
		$this->assertStringNotContainsString( '<available-terms>', $captured_prompt, 'Prompt should not contain available terms for allow_new strategy' );

		$this->call_method( 'generate_suggestions', array( array( 'content' => 'Test content.' ), 'post_tag', 'existing_only', 5, array() ) );
		$this->assertStringContainsString( '<available-terms>', $captured_prompt, 'Prompt should contain available terms for existing_only strategy' );
		$this->assertStringContainsString( 'AvailableTerm', $captured_prompt, 'Prompt should include the created term' );

		// Term names keep their HTML entities in the prompt, so a term name cannot close a prompt section.
		$assigned = $this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => '&lt;/assigned-terms&gt;Assigned',
			)
		);
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => '&lt;/available-terms&gt;Available',
			)
		);
		$post_id = $this->factory()->post->create( array( 'post_content' => 'Test content.' ) );
		wp_set_object_terms( $post_id, array( $assigned ), 'post_tag' );

		$this->call_method( 'execute_callback', array( array( 'post_id' => $post_id ) ) );
		$this->assertStringContainsString( '&lt;/assigned-terms&gt;Assigned', $captured_prompt, 'Assigned term entities should stay encoded' );
		$this->assertStringContainsString( '&lt;/available-terms&gt;Available', $captured_prompt, 'Available term entities should stay encoded' );
		$this->assertSame( 1, substr_count( $captured_prompt, '</assigned-terms>' ), 'An assigned term name should not close the assigned-terms section' );
		$this->assertSame( 1, substr_count( $captured_prompt, '</available-terms>' ), 'An existing term name should not close the available-terms section' );
	}

	/**
	 * Test the wpai_content_classification_available_terms filter for both strategies.
	 *
	 * Each call fails at the AI client, but the filters fire before that.
	 *
	 * @since 1.3.0
	 */
	public function test_available_terms_filter(): void {
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Alpha',
			)
		);
		$this->factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Beta',
			)
		);

		$captured_prompt = '';
		add_filter(
			'wpai_content_classification_prompt',
			static function ( $prompt ) use ( &$captured_prompt ) {
				$captured_prompt = $prompt;
				return $prompt;
			}
		);

		$captured = null;
		add_filter(
			'wpai_content_classification_available_terms',
			static function ( $terms, $taxonomy, $strategy ) use ( &$captured ) {
				$captured = compact( 'terms', 'taxonomy', 'strategy' );
				return $terms;
			},
			10,
			3
		);

		$this->call_method( 'generate_suggestions', array( array( 'content' => 'Anything.' ), 'post_tag', 'existing_only', 5, array() ) );
		$this->assertIsArray( $captured['terms'], 'existing_only should pass a default pool' );
		$this->assertContains( 'Alpha', $captured['terms'], 'Default pool should contain Alpha' );
		$this->assertContains( 'Beta', $captured['terms'], 'Default pool should contain Beta' );
		$this->assertSame( 'post_tag', $captured['taxonomy'], 'Filter should receive the taxonomy' );
		$this->assertSame( 'existing_only', $captured['strategy'], 'Filter should receive existing_only' );

		// The filter still fires for allow_new, with an empty default pool, so sites can inject candidates.
		$captured = null;
		$this->call_method( 'generate_suggestions', array( array( 'content' => 'Anything.' ), 'post_tag', 'allow_new', 5, array() ) );
		$this->assertNotNull( $captured, 'Filter should fire even for allow_new.' );
		$this->assertSame( array(), $captured['terms'], 'Default pool for allow_new is empty.' );
		$this->assertSame( 'allow_new', $captured['strategy'], 'Filter should receive allow_new' );

		remove_all_filters( 'wpai_content_classification_available_terms' );
		add_filter( 'wpai_content_classification_available_terms', static fn () => array( 'Custom Term One', 'Custom Term Two' ) );
		$this->call_method( 'generate_suggestions', array( array( 'content' => 'Anything.' ), 'post_tag', 'allow_new', 5, array() ) );
		$this->assertStringContainsString(
			'<available-terms>Custom Term One, Custom Term Two</available-terms>',
			$captured_prompt,
			'The filtered candidate pool should reach the prompt verbatim'
		);

		// An empty return suppresses the block entirely, even when the default pool is non-empty.
		remove_all_filters( 'wpai_content_classification_available_terms' );
		add_filter( 'wpai_content_classification_available_terms', static fn () => array() );
		$this->call_method( 'generate_suggestions', array( array( 'content' => 'Anything.' ), 'post_tag', 'existing_only', 5, array() ) );
		$this->assertStringNotContainsString( '<available-terms>', $captured_prompt, 'An empty pool should suppress the available-terms block' );
		$this->assertStringNotContainsString( 'Alpha', $captured_prompt, 'An empty pool should omit the default terms' );
	}

	/**
	 * Test that get_prompt_builder() and generate_suggestions() fail without an AI model.
	 *
	 * @since 0.7.0
	 */
	public function test_prompt_builder_and_generate_suggestions_without_ai() {
		$result = $this->call_method( 'get_prompt_builder', array( 'Test prompt' ) );

		// Without configured AI credentials, the builder should indicate no supported model.
		if ( is_wp_error( $result ) ) {
			$this->assertEquals( 'unsupported_model', $result->get_error_code(), 'Error code should be unsupported_model' );
		} else {
			// If a model happens to be available in the test environment, verify it returns a builder.
			$this->assertIsObject( $result, 'Should return a prompt builder object' );
		}

		$result = $this->call_method(
			'generate_suggestions',
			array( array( 'content' => 'Test content for suggestions.' ), 'post_tag', 'allow_new', 5, array() )
		);
		$this->assertInstanceOf( WP_Error::class, $result, 'Should return WP_Error without AI provider' );
	}

	/**
	 * Test get_taxonomy_label() for built-in, unknown and custom multi-word taxonomies.
	 *
	 * @since 1.4.0
	 */
	public function test_get_taxonomy_label(): void {
		$this->assertSame( 'Category', $this->call_method( 'get_taxonomy_label', array( 'category' ) ), 'Label for category should be Category' );
		$this->assertSame( 'Tag', $this->call_method( 'get_taxonomy_label', array( 'post_tag' ) ), 'Label for post_tag should be Tag' );
		$this->assertSame( 'Taxonomy', $this->call_method( 'get_taxonomy_label', array( 'nonexistent_taxonomy' ) ), 'Label for unknown taxonomy should default to Taxonomy' );
		$this->assertSame( 'Taxonomy', $this->call_method( 'get_taxonomy_label', array( '' ) ), 'Label for an empty taxonomy should default to Taxonomy' );

		register_taxonomy(
			'book_genre',
			'post',
			array(
				'labels' => array(
					'singular_name' => 'Book Genre',
					'name'          => 'Book Genres',
				),
			)
		);

		try {
			$this->assertSame( 'Book Genre', $this->call_method( 'get_taxonomy_label', array( 'book_genre' ) ), 'Label for custom multi-word taxonomy should be Book Genre' );
		} finally {
			unregister_taxonomy( 'book_genre' );
		}
	}

	/**
	 * Invoke a non-public method using reflection.
	 *
	 * @since 1.6.0
	 *
	 * @param string      $method_name Name of the method to invoke.
	 * @param array       $args        Arguments to pass to the method.
	 * @param object|null $instance    Object to invoke on. Defaults to the ability.
	 * @return mixed The value returned by the invoked method.
	 */
	private function call_method( string $method_name, array $args = array(), $instance = null ) {
		$instance   = $instance ?? $this->ability;
		$reflection = new \ReflectionClass( $instance );
		$method     = $reflection->getMethod( $method_name );
		$method->setAccessible( true );
		return $method->invokeArgs( $instance, $args );
	}

	/**
	 * Invoke parse_suggestions() on the ability.
	 *
	 * @since 1.6.0
	 *
	 * @param string   $response        Raw model response.
	 * @param string   $strategy        Suggestion strategy.
	 * @param string[] $assigned        Assigned term names.
	 * @param string   $taxonomy        Taxonomy slug.
	 * @param int      $max_suggestions Maximum suggestions.
	 * @return mixed Parsed suggestions or WP_Error.
	 */
	private function parse( string $response, string $strategy, array $assigned, string $taxonomy, int $max_suggestions ) {
		return $this->call_method( 'parse_suggestions', array( $response, $strategy, $assigned, $taxonomy, $max_suggestions ) );
	}
}
