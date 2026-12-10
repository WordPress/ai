<?php
/**
 * Integration tests for the Ability_Handler class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\Abilities_Explorer
 */

namespace WordPress\AI\Tests\Integration\Experiments\Abilities_Explorer;

use WP_UnitTestCase;
use WordPress\AI\Experiments\Abilities_Explorer\Ability_Handler;

/**
 * Ability_Handler test case.
 *
 * @since 0.2.0
 */
class Ability_HandlerTest extends WP_UnitTestCase {
	/**
	 * Set up test case.
	 *
	 * @since 0.2.0
	 */
	public function setUp(): void {
		parent::setUp();

		// Create admin user for tests.
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.2.0
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Test get_ability returns null, and invoke_ability returns an error, for a non-existent ability.
	 *
	 * @since 0.2.0
	 */
	public function test_nonexistent_ability_is_not_found() {
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$this->assertNull( Ability_Handler::get_ability( 'nonexistent/ability-slug' ), 'get_ability returns null.' );

		$result = Ability_Handler::invoke_ability( 'nonexistent/ability' );

		$this->assertFalse( $result['success'], 'invoke_ability fails.' );
		$this->assertArrayHasKey( 'error', $result, 'invoke_ability returns an error.' );
		$this->assertStringContainsString( 'not found', $result['error'], 'The error says the ability was not found.' );
	}

	/**
	 * Test validate_input handles empty schemas, required fields, and scalar top-level schemas.
	 *
	 * The Abilities API permits non-object input schemas (e.g. a bare
	 * integer). The handler must accept a scalar input value rather than
	 * requiring an array.
	 *
	 * @since 0.2.0
	 * @since 1.1.0 Covers scalar input.
	 */
	public function test_validate_input_checks_required_fields_and_scalar_input() {
		$result = Ability_Handler::validate_input( array(), array( 'foo' => 'bar' ) );
		$this->assertTrue( $result['valid'], 'An empty schema accepts any input.' );
		$this->assertEmpty( $result['errors'], 'An empty schema reports no errors.' );

		$schema = array(
			'required'   => array( 'name', 'email' ),
			'properties' => array(
				'name'  => array( 'type' => 'string' ),
				'email' => array( 'type' => 'string' ),
			),
		);

		$result = Ability_Handler::validate_input( $schema, array( 'name' => 'John' ) );
		$this->assertFalse( $result['valid'], 'A missing required field is invalid.' );
		$this->assertNotEmpty( $result['errors'], 'A missing required field reports an error.' );
		$this->assertStringContainsString( 'email', $result['errors'][0], 'The error names the missing field.' );

		$result = Ability_Handler::validate_input(
			$schema,
			array(
				'name'  => 'John',
				'email' => 'john@example.com',
			)
		);
		$this->assertTrue( $result['valid'], 'All required fields present is valid.' );
		$this->assertEmpty( $result['errors'], 'All required fields present reports no errors.' );

		$result = Ability_Handler::validate_input(
			array(
				'type'        => 'integer',
				'description' => 'The ID of the item to be analysed',
				'required'    => true,
			),
			42
		);
		$this->assertTrue( $result['valid'], 'A scalar input matches a scalar schema.' );
		$this->assertEmpty( $result['errors'], 'A scalar input reports no errors.' );
	}

	/**
	 * Test validate_input validates each JSON Schema type.
	 *
	 * @since 0.2.0
	 * @since 1.0.2 Covers the integer type.
	 */
	public function test_validate_input_validates_types() {
		$cases = array(
			'string'  => array(
				'valid'   => array( 'John' ),
				'invalid' => array( 123 ),
			),
			// Numeric strings are still strings.
			'number'  => array(
				'valid'   => array( 25 ),
				'invalid' => array( '25', 'twenty-five' ),
			),
			'boolean' => array(
				'valid'   => array( true, false ),
				'invalid' => array( 'true' ),
			),
			'array'   => array(
				'valid'   => array( array( 1, 2, 3 ) ),
				'invalid' => array( 'not an array' ),
			),
			// An associative array is treated as an object.
			'object'  => array(
				'valid'   => array( new \stdClass(), array( 'key' => 'value' ) ),
				'invalid' => array( 'not an object' ),
			),
			'integer' => array(
				'valid'   => array( 5 ),
				'invalid' => array( 1.5, '5' ),
			),
		);

		foreach ( $cases as $type => $values ) {
			$schema = array(
				'properties' => array(
					'field' => array( 'type' => $type ),
				),
			);

			foreach ( $values['valid'] as $value ) {
				$result = Ability_Handler::validate_input( $schema, array( 'field' => $value ) );
				$this->assertTrue( $result['valid'], sprintf( '%s should be a valid %s.', wp_json_encode( $value ), $type ) );
			}

			foreach ( $values['invalid'] as $value ) {
				$result = Ability_Handler::validate_input( $schema, array( 'field' => $value ) );
				$this->assertFalse( $result['valid'], sprintf( '%s should not be a valid %s.', wp_json_encode( $value ), $type ) );
			}
		}
	}

	/**
	 * Test validate_input accepts a JSON Schema type list, as the client validator does.
	 *
	 * JSON Schema allows a property to list several types, and a value matching any of them is valid.
	 * A property typed `array( 'string', 'null' )` used to reach a `string`
	 * parameter and throw a TypeError under strict types.
	 *
	 * @since 1.4.0
	 * @since 1.5.0 Covers a type list including null.
	 */
	public function test_validate_input_validates_type_lists() {
		$schema = array(
			'properties' => array(
				'title' => array( 'type' => array( 'string', 'object' ) ),
			),
		);

		$result = Ability_Handler::validate_input( $schema, array( 'title' => 'Hello' ) );
		$this->assertTrue( $result['valid'], 'A string matches string|object.' );

		$result = Ability_Handler::validate_input( $schema, array( 'title' => array( 'raw' => 'Hello' ) ) );
		$this->assertTrue( $result['valid'], 'An object matches string|object.' );

		$result = Ability_Handler::validate_input( $schema, array( 'title' => 42 ) );
		$this->assertFalse( $result['valid'], 'An integer does not match string|object.' );
		$this->assertSame( 'Field "title" should be of type "string, object"', $result['errors'][0] );

		$schema = array(
			'properties' => array(
				'note' => array( 'type' => array( 'string', 'null' ) ),
			),
		);

		$result = Ability_Handler::validate_input( $schema, array( 'note' => 'hello' ) );
		$this->assertTrue( $result['valid'], 'A string matches the first type in the list.' );

		$result = Ability_Handler::validate_input( $schema, array( 'note' => null ) );
		$this->assertTrue( $result['valid'], 'A null matches the second type in the list.' );

		$result = Ability_Handler::validate_input( $schema, array( 'note' => 5 ) );
		$this->assertFalse( $result['valid'], 'An integer matches neither type in the list.' );
		$this->assertSame( array( 'Field "note" should be of type "string, null"' ), $result['errors'] );

		// A single type keeps its original message.
		$single = array(
			'properties' => array(
				'note' => array( 'type' => 'string' ),
			),
		);

		$result = Ability_Handler::validate_input( $single, array( 'note' => 5 ) );
		$this->assertSame( array( 'Field "note" should be of type "string"' ), $result['errors'] );
	}

	/**
	 * Test validate_input validates numeric minimum and maximum constraints, and enum constraints.
	 *
	 * @since 1.0.2
	 */
	public function test_validate_input_validates_constraints() {
		$schema = array(
			'properties' => array(
				'count'    => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 10,
				),
				'strategy' => array(
					'type' => 'string',
					'enum' => array( 'existing_only', 'allow_new' ),
				),
			),
		);

		$result = Ability_Handler::validate_input(
			$schema,
			array(
				'count'    => 5,
				'strategy' => 'existing_only',
			)
		);
		$this->assertTrue( $result['valid'], 'Values within the constraints are valid.' );

		$result = Ability_Handler::validate_input( $schema, array( 'count' => 0 ) );
		$this->assertFalse( $result['valid'], 'A value below the minimum is invalid.' );
		$this->assertStringContainsString( 'at least 1', $result['errors'][0], 'The error names the minimum.' );

		$result = Ability_Handler::validate_input( $schema, array( 'count' => 11 ) );
		$this->assertFalse( $result['valid'], 'A value above the maximum is invalid.' );
		$this->assertStringContainsString( 'at most 10', $result['errors'][0], 'The error names the maximum.' );

		$result = Ability_Handler::validate_input( $schema, array( 'strategy' => 'invalid' ) );
		$this->assertFalse( $result['valid'], 'A value outside the enum is invalid.' );
		$this->assertStringContainsString( 'must be one of', $result['errors'][0], 'The error lists the allowed values.' );
	}

	/**
	 * Test get_all_abilities and get_statistics, including that an ability with a custom provider label
	 * in `meta['provider']` is still counted in its Core/Plugin/Theme origin bucket.
	 *
	 * @since 0.2.0
	 * @since 1.3.0 Covers custom provider labels.
	 */
	public function test_get_statistics_counts_abilities_by_origin() {
		global $wp_current_filter;

		$this->assertIsArray( Ability_Handler::get_all_abilities(), 'get_all_abilities returns an array.' );

		$before = Ability_Handler::get_statistics();

		$this->assertIsArray( $before );
		$this->assertArrayHasKey( 'total', $before );
		$this->assertArrayHasKey( 'by_provider', $before );
		$this->assertIsInt( $before['total'] );
		$this->assertIsArray( $before['by_provider'] );
		$this->assertArrayHasKey( 'Core', $before['by_provider'] );
		$this->assertArrayHasKey( 'Plugin', $before['by_provider'] );
		$this->assertArrayHasKey( 'Theme', $before['by_provider'] );

		$slug = 'custom-provider-plugin/stats-ability';

		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.

		try {
			wp_register_ability(
				$slug,
				array(
					'label'               => 'Custom Provider Ability',
					'description'         => 'Test ability with a custom provider label.',
					'category'            => WPAI_DEFAULT_ABILITY_CATEGORY,
					'meta'                => array( 'provider' => 'My Custom Plugin' ),
					'execute_callback'    => '__return_true',
					'permission_callback' => '__return_true',
				)
			);
		} finally {
			array_pop( $wp_current_filter );
		}

		$after = Ability_Handler::get_statistics();

		wp_unregister_ability( $slug );

		$this->assertSame( $before['total'] + 1, $after['total'], 'The custom-provider ability is counted.' );
		$this->assertSame( $before['by_provider']['Plugin'] + 1, $after['by_provider']['Plugin'], 'The custom-provider ability is counted under Plugin.' );
	}

	/**
	 * Test invoke_ability accepts a scalar input value.
	 *
	 * Abilities may declare a non-object input schema (e.g. a bare integer),
	 * in which case the value passed to execute() is a scalar rather than an
	 * array. The handler must forward the scalar through unchanged.
	 *
	 * @since 1.1.0
	 */
	public function test_invoke_ability_accepts_scalar_input() {
		global $wp_current_filter;

		$slug = 'ai/scalar-input-ability';

		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.

		try {
			wp_register_ability(
				$slug,
				array(
					'label'               => 'Scalar Input Ability',
					'description'         => 'Test ability accepting a bare integer.',
					'category'            => WPAI_DEFAULT_ABILITY_CATEGORY,
					'input_schema'        => array(
						'type'        => 'integer',
						'description' => 'The ID of the item to be analysed',
						'required'    => true,
					),
					'output_schema'       => array( 'type' => 'integer' ),
					'execute_callback'    => static function ( $input ) {
						return $input;
					},
					'permission_callback' => '__return_true',
				)
			);
		} finally {
			array_pop( $wp_current_filter );
		}

		$result = Ability_Handler::invoke_ability( $slug, 42 );

		wp_unregister_ability( $slug );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 42, $result['data'] );
	}

	/**
	 * Test generate_example_input returns an empty array for an empty schema, prefers default and example
	 * values, and generates type-appropriate defaults otherwise.
	 *
	 * @since 0.2.0
	 */
	public function test_generate_example_input() {
		$result = Ability_Handler::generate_example_input( array() );

		$this->assertIsArray( $result, 'An empty schema gives an array.' );
		$this->assertEmpty( $result, 'An empty schema gives an empty array.' );

		$schema = array(
			'properties' => array(
				'name'    => array(
					'type'    => 'string',
					'default' => 'Default Name',
				),
				'email'   => array(
					'type'    => 'string',
					'example' => 'test@example.com',
				),
				'text'    => array( 'type' => 'string' ),
				'count'   => array( 'type' => 'integer' ),
				'amount'  => array( 'type' => 'number' ),
				'active'  => array( 'type' => 'boolean' ),
				'items'   => array( 'type' => 'array' ),
				'options' => array( 'type' => 'object' ),
			),
		);

		$result = Ability_Handler::generate_example_input( $schema );

		$this->assertEquals( 'Default Name', $result['name'], 'Default values are used.' );
		$this->assertEquals( 'test@example.com', $result['email'], 'Example values are used.' );
		$this->assertSame( '', $result['text'], 'Strings default to empty.' );
		$this->assertSame( 0, $result['count'], 'Integers default to zero.' );
		$this->assertSame( 0, $result['amount'], 'Numbers default to zero.' );
		$this->assertSame( false, $result['active'], 'Booleans default to false.' );
		$this->assertSame( array(), $result['items'], 'Arrays default to empty.' );
		$this->assertInstanceOf( \stdClass::class, $result['options'], 'Objects default to an empty object.' );
	}
}
