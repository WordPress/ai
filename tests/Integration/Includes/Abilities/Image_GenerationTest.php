<?php
/**
 * Integration tests for the Image_Generation Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Image\Generate_Image;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Services\Guidelines;
use WordPress\AI\Tests\Integration\Includes\Services\Guidelines_CPT_Helpers;

/**
 * Test experiment for Image_Generation Ability tests.
 *
 * @since 0.2.0
 */
class Test_Image_Generation_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'image-generation';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Image Generation and Editing',
			'description' => 'Generate and edit images using AI',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Image_Generation Ability test case.
 *
 * @since 0.2.0
 */
class Image_GenerationTest extends WP_UnitTestCase {

	use Guidelines_CPT_Helpers;

	/**
	 * Image_Generation ability instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Image_Generation
	 */
	private $ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Image_Generation_Experiment
	 */
	private $experiment;

	/**
	 * Set up test case.
	 *
	 * @since 0.2.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment = new Test_Image_Generation_Experiment();
		$this->ability    = new Generate_Image(
			'ai/image-generation',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);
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
	 * Invokes a protected or private method on the ability.
	 *
	 * @param string $name    Method name.
	 * @param mixed  ...$args Method arguments.
	 * @return mixed Method return value.
	 */
	private function invoke( string $name, ...$args ) {
		$method = ( new \ReflectionClass( $this->ability ) )->getMethod( $name );
		$method->setAccessible( true );

		return $method->invoke( $this->ability, ...$args );
	}

	/**
	 * Test the ability definition: category, guideline categories, schemas and meta.
	 *
	 * @since 0.2.0
	 */
	public function test_ability_definition() {
		$this->assertEquals( 'ai-experiments', $this->invoke( 'category' ), 'Category should be ai-experiments' );
		$this->assertSame( array( 'site', 'images' ), $this->invoke( 'guideline_categories' ), 'Guideline categories should be site and images' );

		$schema = $this->invoke( 'input_schema' );
		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Schema should have properties' );
		$this->assertArrayHasKey( 'prompt', $schema['properties'], 'Schema should have prompt property' );
		$this->assertArrayHasKey( 'required', $schema, 'Schema should have required array' );
		$this->assertContains( 'prompt', $schema['required'], 'Prompt should be required' );
		$this->assertEquals( 'string', $schema['properties']['prompt']['type'], 'Prompt should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['prompt']['sanitize_callback'], 'Prompt should use sanitize_text_field' );
		$this->assertArrayHasKey( 'reference', $schema['properties'], 'Schema should have reference property' );
		$this->assertEquals( 'string', $schema['properties']['reference']['type'], 'reference should be string type' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['reference']['sanitize_callback'], 'reference should use sanitize_text_field' );
		$this->assertNotContains( 'reference', $schema['required'], 'reference should not be required' );

		$schema = $this->invoke( 'output_schema' );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Output schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Output schema should have properties' );
		$this->assertArrayHasKey( 'image', $schema['properties'], 'Output schema should have image property' );
		$image_schema = $schema['properties']['image'];
		$this->assertEquals( 'object', $image_schema['type'], 'Image property should be object type' );
		$this->assertArrayHasKey( 'properties', $image_schema, 'Image should have properties' );
		$this->assertArrayHasKey( 'data', $image_schema['properties'], 'Image should have data property' );
		$this->assertArrayHasKey( 'provider_metadata', $image_schema['properties'], 'Image should have provider_metadata property' );
		$this->assertArrayHasKey( 'model_metadata', $image_schema['properties'], 'Image should have model_metadata property' );

		$meta = $this->invoke( 'meta' );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );
	}

	/**
	 * Test that generate_image() rejects an invalid reference image (bad base64 or a local file path).
	 *
	 * @dataProvider data_invalid_references
	 *
	 * @since 0.2.0
	 *
	 * @param string $reference Reference image value.
	 */
	public function test_generate_image_edit_with_invalid_reference( string $reference ): void {
		if ( 'local-file' === $reference ) {
			$reference = ABSPATH . 'wp-admin/images/wordpress-logo.png';
		}

		$result = $this->invoke( 'generate_image', 'a prompt', $reference );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertEquals( 'invalid_reference', $result->get_error_code(), 'Error code should be invalid_reference' );
	}

	/**
	 * Data provider for test_generate_image_edit_with_invalid_reference().
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_invalid_references(): array {
		return array(
			'invalid base64'  => array( 'not-valid-base64!!!!' ),
			'local file path' => array( 'local-file' ),
		);
	}

	/**
	 * Test that execute_callback() returns image data, or a no_results error, for a prompt or an empty prompt.
	 *
	 * @dataProvider data_execute_callback_prompts
	 *
	 * @since 0.2.0
	 *
	 * @param string $prompt Prompt.
	 */
	public function test_execute_callback_generates_image( string $prompt ) {
		try {
			$result = $this->invoke( 'execute_callback', array( 'prompt' => $prompt ) );
		} catch ( \Throwable $e ) {
			$this->markTestSkipped( 'AI client not available in test environment: ' . $e->getMessage() );
			return;
		}

		// Result may be array with image (success) or WP_Error (if AI client unavailable or no results).
		if ( is_wp_error( $result ) ) {
			if ( 'no_results' === $result->get_error_code() ) {
				$this->assertEquals( 'no_results', $result->get_error_code(), 'Error code should be no_results' );
			} else {
				$this->markTestSkipped( 'AI client not available in test environment: ' . $result->get_error_message() );
			}
			return;
		}

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertArrayHasKey( 'image', $result, 'Result should have image key' );
		$this->assertIsArray( $result['image'], 'Result image should be an array' );
		$this->assertArrayHasKey( 'data', $result['image'], 'Result image should have data' );
		$this->assertNotEmpty( $result['image']['data'], 'Result image data should not be empty' );
	}

	/**
	 * Data provider for test_execute_callback_generates_image().
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_execute_callback_prompts(): array {
		return array(
			'prompt'       => array( 'A beautiful sunset over the ocean' ),
			'empty prompt' => array( '' ),
		);
	}

	/**
	 * Test permission_callback() without a post: editors pass, subscribers and logged out users fail.
	 *
	 * @since 0.2.0
	 */
	public function test_permission_callback_without_post() {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->invoke( 'permission_callback', array() ), 'Permission should be granted for user with upload_files capability' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->invoke( 'permission_callback', array() );
		$this->assertInstanceOf( WP_Error::class, $result, 'Subscriber should get WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Subscriber error code should be insufficient_capabilities' );

		wp_set_current_user( 0 );
		$result = $this->invoke( 'permission_callback', array() );
		$this->assertInstanceOf( WP_Error::class, $result, 'Logged out user should get WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Logged out error code should be insufficient_capabilities' );
	}

	/**
	 * Test that the request timeout defaults to 90 and can be filtered per feature.
	 *
	 * @since 1.2.0
	 */
	public function test_request_timeout_defaults_to_90_and_can_be_filtered() {
		$reflection = new \ReflectionClass( Generate_Image::class );
		$method     = $reflection->getMethod( 'get_prompt_builder' );
		$method->setAccessible( true );

		$testable_ability = new Testable_Generate_Image(
			'ai/image-generation',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);

		$result = $method->invoke( $testable_ability, 'A beautiful sunset' );

		$this->assertNotInstanceOf( WP_Error::class, $result, 'Should not return WP_Error' );
		$this->assertSame( 90.0, $this->get_timeout_from_prompt_builder( $result ), 'The default timeout should be 90.' );

		$filter_callback = static function ( $timeout, $feature_id ) {
			if ( 'image-generation' === $feature_id ) {
				return 120.0;
			}
			return $timeout;
		};
		add_filter( 'wpai_default_request_timeout', $filter_callback, 10, 2 );

		$result = $method->invoke( $testable_ability, 'A beautiful sunset' );

		remove_filter( 'wpai_default_request_timeout', $filter_callback );

		$this->assertNotInstanceOf( WP_Error::class, $result, 'Should not return WP_Error with the filter' );
		$this->assertSame( 120.0, $this->get_timeout_from_prompt_builder( $result ), 'The filtered timeout should be 120.' );
	}

	/**
	 * Test that get_prompt_builder() appends the guidelines to the prompt as plain text.
	 *
	 * @since 1.5.0
	 */
	public function test_prompt_builder_appends_guidelines_as_plain_text() {
		$this->register_guidelines_cpt();
		$this->create_guidelines_post(
			array(
				'site'   => 'Professional tone.',
				'images' => 'Bright, natural light.',
			)
		);
		Guidelines::reset_cache();

		$reflection = new \ReflectionClass( Generate_Image::class );
		$method     = $reflection->getMethod( 'get_prompt_builder' );
		$method->setAccessible( true );

		$testable_ability = new Testable_Generate_Image(
			'ai/image-generation',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);

		try {
			$result = $method->invoke( $testable_ability, 'A beautiful sunset' );
			$prompt = $this->get_prompt_text_from_prompt_builder( $result );

			$this->assertStringContainsString( "represent the site's editorial standards", $prompt );
			$this->assertStringContainsString( '<image-guidelines>Bright, natural light.</image-guidelines>', $prompt );
		} finally {
			Guidelines::reset_cache();
		}
	}

	/**
	 * Helper method to extract the prompt text from a WP_AI_Client_Prompt_Builder.
	 *
	 * @since 1.5.0
	 *
	 * @param \WP_AI_Client_Prompt_Builder $builder The prompt builder.
	 * @return string The text of all message parts.
	 */
	private function get_prompt_text_from_prompt_builder( $builder ): string {
		$text = '';
		foreach ( $this->get_property_value( $this->get_property_value( $builder, 'builder' ), 'messages' ) as $message ) {
			foreach ( $message->getParts() as $part ) {
				$text .= (string) $part->getText();
			}
		}

		return $text;
	}

	/**
	 * Helper method to extract the request options timeout value from a WP_AI_Client_Prompt_Builder.
	 *
	 * Since WordPress 7.2, the wrapped SDK builder is declared on the `WP_AI_Client_Builder`
	 * base class, and the SDK builder keeps the request options on its model resolver.
	 *
	 * @since 1.2.0
	 * @since 1.5.0 Supports the builder layout in WordPress 7.2.
	 *
	 * @param \WP_AI_Client_Prompt_Builder $builder The prompt builder.
	 * @return float|null The timeout value, or null.
	 */
	private function get_timeout_from_prompt_builder( $builder ): ?float {
		$sdk_builder       = $this->get_property_value( $builder, 'builder' );
		$resolver_property = $this->find_property( $sdk_builder, 'modelResolver' );
		$options_holder    = $resolver_property ? $resolver_property->getValue( $sdk_builder ) : $sdk_builder;
		$request_options   = $this->get_property_value( $options_holder, 'requestOptions' );

		return $request_options ? $request_options->getTimeout() : null;
	}

	/**
	 * Finds a property on an object's class or its parent classes.
	 *
	 * Private properties of a parent class are not visible through the child class reflection.
	 *
	 * @since 1.5.0
	 *
	 * @param object $instance The object.
	 * @param string $name     The property name.
	 * @return \ReflectionProperty|null The property, or null if no class declares it.
	 */
	private function find_property( object $instance, string $name ): ?\ReflectionProperty {
		$reflection = new \ReflectionClass( $instance );

		while ( $reflection ) {
			if ( $reflection->hasProperty( $name ) ) {
				$property = $reflection->getProperty( $name );
				$property->setAccessible( true );

				return $property;
			}

			$reflection = $reflection->getParentClass();
		}

		return null;
	}

	/**
	 * Reads a property value from an object, including private and inherited properties.
	 *
	 * @since 1.5.0
	 *
	 * @param object $instance The object.
	 * @param string $name     The property name.
	 * @return mixed The property value.
	 */
	private function get_property_value( object $instance, string $name ) {
		$property = $this->find_property( $instance, $name );

		$this->assertNotNull( $property, sprintf( 'Property %s should exist on %s or a parent class.', $name, get_class( $instance ) ) );

		return $property->getValue( $instance );
	}
}

/**
 * Testable subclass of Generate_Image that bypasses support checks.
 *
 * @since 1.2.0
 */
class Testable_Generate_Image extends Generate_Image {
	/**
	 * {@inheritDoc}
	 *
	 * @since 1.2.0
	 */
	protected function ensure_image_generation_supported( $prompt_builder, string $message ) {
		return $prompt_builder;
	}
}
