<?php
/**
 * Integration tests for the Image_Import Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Image\Import_Base64_Image as Import;
use WordPress\AI\Abstracts\Abstract_Feature;

/**
 * Test experiment for Image_Import Ability tests.
 *
 * @since 0.2.0
 */
class Test_Image_Import_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'image-import';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Image Import',
			'description' => 'Imports an image into the media library from a base64 encoded string',
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 0.2.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Image_Import Ability test case.
 *
 * @since 0.2.0
 */
class Image_ImportTest extends WP_UnitTestCase {

	/**
	 * Image_Import ability instance.
	 *
	 * @var \WordPress\AI\Abilities\Image\Import_Base64_Image
	 */
	private $ability;

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abilities\Test_Image_Import_Experiment
	 */
	private $experiment;

	/**
	 * Valid base64 encoded 1x1 PNG image for testing.
	 *
	 * @var string
	 */
	private $valid_base64_image = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	/**
	 * Set up test case.
	 *
	 * @since 0.2.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->experiment = new Test_Image_Import_Experiment();
		$this->ability    = new Import(
			'ai/image-import',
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
	 * Test the ability definition: category, schemas and meta.
	 *
	 * @since 0.2.0
	 */
	public function test_ability_definition() {
		$this->assertEquals( 'ai-experiments', $this->invoke( 'category' ), 'Category should be ai-experiments' );

		$schema = $this->invoke( 'input_schema' );
		$this->assertIsArray( $schema, 'Input schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Schema should have properties' );
		$this->assertArrayNotHasKey( 'meta', $schema['properties'], 'Schema should not expose arbitrary meta writes' );
		$this->assertArrayHasKey( 'required', $schema, 'Schema should have required array' );
		$this->assertContains( 'data', $schema['required'], 'Data should be required' );
		$this->assertEquals( 'sanitize_text_field', $schema['properties']['data']['sanitize_callback'], 'Data should use sanitize_text_field' );
		$expected_types = array(
			'data'         => 'string',
			'filename'     => 'string',
			'title'        => 'string',
			'description'  => 'string',
			'alt_text'     => 'string',
			'mime_type'    => 'string',
			'ai_generated' => 'boolean',
		);
		foreach ( $expected_types as $property => $type ) {
			$this->assertArrayHasKey( $property, $schema['properties'], "Schema should have {$property} property" );
			$this->assertEquals( $type, $schema['properties'][ $property ]['type'], "{$property} should be {$type} type" );
		}

		$schema = $this->invoke( 'output_schema' );
		$this->assertIsArray( $schema, 'Output schema should be an array' );
		$this->assertEquals( 'object', $schema['type'], 'Output schema type should be object' );
		$this->assertArrayHasKey( 'properties', $schema, 'Output schema should have properties' );
		$this->assertArrayHasKey( 'image', $schema['properties'], 'Output schema should have image property' );
		$this->assertEquals( 'object', $schema['properties']['image']['type'], 'Image should be object type' );
		$this->assertArrayHasKey( 'properties', $schema['properties']['image'], 'Image should have properties' );
		foreach ( array( 'id', 'url', 'filename', 'title', 'description', 'alt_text' ) as $property ) {
			$this->assertArrayHasKey( $property, $schema['properties']['image']['properties'], "Image should have {$property} property" );
		}

		$meta = $this->invoke( 'meta' );
		$this->assertIsArray( $meta, 'Meta should be an array' );
		$this->assertArrayHasKey( 'show_in_rest', $meta, 'Meta should have show_in_rest' );
		$this->assertTrue( $meta['show_in_rest'], 'show_in_rest should be true' );
	}

	/**
	 * Test that execute_callback() imports an image with default metadata and ignores arbitrary meta input.
	 *
	 * @dataProvider data_mime_types
	 *
	 * @since 0.2.0
	 *
	 * @param string $mime_type MIME type.
	 */
	public function test_execute_callback_imports_with_defaults( string $mime_type ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$result = $this->invoke(
			'execute_callback',
			array(
				'data'      => $this->valid_base64_image,
				'mime_type' => $mime_type,
				'meta'      => array(
					array(
						'key'   => '_wp_attached_file',
						'value' => 'ai-rest-poc-admin-owned-victim.png',
					),
				),
			)
		);

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertArrayHasKey( 'image', $result, 'Result should have image key' );
		$this->assertIsArray( $result['image'], 'Image should be an array' );
		foreach ( array( 'id', 'url', 'filename', 'title', 'description', 'alt_text' ) as $key ) {
			$this->assertArrayHasKey( $key, $result['image'], "Image should have {$key}" );
		}
		$this->assertIsInt( $result['image']['id'], 'Image ID should be an integer' );
		$this->assertGreaterThan( 0, $result['image']['id'], 'Image ID should be greater than 0' );
		$this->assertIsString( $result['image']['url'], 'Image URL should be a string' );
		$this->assertNotEmpty( $result['image']['url'], 'Image URL should not be empty' );
		$this->assertStringStartsWith(
			'ai-generated-image-',
			$result['image']['filename'],
			'Filename should fall back to the ai-generated-image-<timestamp> format when no filename is provided'
		);
		$this->assertNotSame(
			'ai-rest-poc-admin-owned-victim.png',
			get_post_meta( $result['image']['id'], '_wp_attached_file', true ),
			'Arbitrary meta should not be saved from Ability input'
		);
	}

	/**
	 * Data provider for test_execute_callback_imports_with_defaults().
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_mime_types(): array {
		return array(
			'png'  => array( 'image/png' ),
			'jpeg' => array( 'image/jpeg' ),
		);
	}

	/**
	 * Test that execute_callback() saves custom metadata and attaches the image to the given post.
	 *
	 * @since 0.2.0
	 */
	public function test_execute_callback_with_custom_metadata_and_post() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $user_id );

		$draft_id = self::factory()->post->create(
			array(
				'post_author' => $user_id,
				'post_status' => 'draft',
			)
		);

		$result = $this->invoke(
			'execute_callback',
			array(
				'data'         => $this->valid_base64_image,
				'filename'     => 'custom-test-image',
				'title'        => 'Custom Test Image',
				'description'  => 'This is a custom test image description',
				'alt_text'     => 'Custom Test Image Alt Text',
				'mime_type'    => 'image/png',
				'ai_generated' => true,
				'post_id'      => $draft_id,
			)
		);

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertArrayHasKey( 'image', $result, 'Result should have image key' );
		$this->assertEquals( 'Custom Test Image', $result['image']['title'], 'Image title should match custom title' );
		$this->assertStringStartsWith( 'custom-test-image', $result['image']['filename'], 'Image filename should match custom filename' );
		$this->assertEquals( 'This is a custom test image description', $result['image']['description'], 'Image description should match custom description' );
		$this->assertEquals( 'Custom Test Image Alt Text', $result['image']['alt_text'], 'Image alt text should match custom alt text' );

		$attachment = get_post( $result['image']['id'] );
		$this->assertEquals( 'Custom Test Image', $attachment->post_title, 'Attachment title should match' );
		$this->assertEquals( 'This is a custom test image description', $attachment->post_content, 'Attachment description should match' );
		$this->assertEquals( 'Custom Test Image Alt Text', get_post_meta( $result['image']['id'], '_wp_attachment_image_alt', true ), 'Attachment alt text should match' );
		$this->assertSame( '1', get_post_meta( $result['image']['id'], 'wpai_generated', true ), 'AI-generated flag should be saved' );
		$this->assertSame( $draft_id, $attachment->post_parent, 'Attachment should be attached to the draft' );
	}

	/**
	 * Test that the wpai_generated_image_filename filter can override the filename, and that its return value is sanitized.
	 *
	 * @since 1.5.0
	 */
	public function test_execute_callback_filename_filter() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$captured_filename = null;
		$captured_args     = null;

		$filter = static function ( $filename, $args ) use ( &$captured_filename, &$captured_args ) {
			$captured_filename = $filename;
			$captured_args     = $args;
			return 'filtered-image-name';
		};

		add_filter( 'wpai_generated_image_filename', $filter, 10, 2 );
		try {
			$result = $this->invoke(
				'execute_callback',
				array(
					'data'      => $this->valid_base64_image,
					'filename'  => 'original-filename',
					'mime_type' => 'image/png',
				)
			);
		} finally {
			remove_filter( 'wpai_generated_image_filename', $filter, 10 );
		}

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertSame( 'original-filename', $captured_filename, 'Filter should receive the base filename without extension' );
		$this->assertStringStartsWith( 'filtered-image-name', $result['image']['filename'], 'Filter should be able to override the final filename' );
		$this->assertStringEndsWith( '.png', $result['image']['filename'], 'Extension should be appended after the filter runs' );
		$this->assertIsArray( $captured_args, 'Filter should receive args as second parameter' );
		$this->assertSame( 'original-filename', $captured_args['filename'], 'Filter args should expose the original filename' );
		$this->assertSame( 'image/png', $captured_args['mime_type'], 'Filter args should expose the MIME type' );

		$filter = static function () {
			return '../../etc/passwd';
		};

		add_filter( 'wpai_generated_image_filename', $filter );
		try {
			$result = $this->invoke(
				'execute_callback',
				array(
					'data'      => $this->valid_base64_image,
					'mime_type' => 'image/png',
				)
			);
		} finally {
			remove_filter( 'wpai_generated_image_filename', $filter );
		}

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertStringNotContainsString( '/', $result['image']['filename'], 'Slashes should be stripped from a filter-returned filename' );
		$this->assertStringNotContainsString( '..', $result['image']['filename'], 'Path traversal sequences should be stripped from a filter-returned filename' );
		$this->assertStringEndsWith( '.png', $result['image']['filename'], 'Extension should still be appended after sanitization' );
	}

	/**
	 * Test that execute_callback() rejects invalid base64, a local file path, or missing data.
	 *
	 * @dataProvider data_invalid_data
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $input         Ability input.
	 * @param string|null          $expected_code Expected error code, or null to only check for WP_Error.
	 */
	public function test_execute_callback_with_invalid_data( array $input, ?string $expected_code ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		if ( isset( $input['data'] ) && 'local-file' === $input['data'] ) {
			$input['data'] = ABSPATH . 'wp-admin/images/wordpress-logo.png';
		}

		$result = $this->invoke( 'execute_callback', $input );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		if ( null === $expected_code ) {
			return;
		}

		$this->assertEquals( $expected_code, $result->get_error_code(), 'Unexpected error code' );
	}

	/**
	 * Data provider for test_execute_callback_with_invalid_data().
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string|null}>
	 */
	public function data_invalid_data(): array {
		return array(
			'invalid base64'  => array( array( 'data' => 'invalid-base64-data!!!' ), 'invalid_data' ),
			'local file path' => array(
				array(
					'data'      => 'local-file',
					'mime_type' => 'image/png',
				),
				'invalid_data',
			),
			'no data'         => array( array(), null ),
		);
	}

	/**
	 * Test that execute_callback() does not import a local file path made up solely of base64 characters.
	 *
	 * @since 1.5.0
	 */
	public function test_execute_callback_with_base64_like_local_file_path() {
		$path = get_temp_dir() . 'wpaiimporttest';

		if ( ! preg_match( '#^[a-z0-9+/]+$#i', $path ) ) {
			$this->markTestSkipped( 'The temp directory path contains non-base64 characters.' );
		}

		copy( ABSPATH . 'wp-admin/images/wordpress-logo.png', $path );

		// Create a user with upload_files capability.
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		$attachment_args = array(
			'post_type'   => 'attachment',
			'post_status' => 'any',
			'fields'      => 'ids',
		);

		$attachments_before = count( get_posts( $attachment_args ) );

		$input = array(
			'data'      => $path,
			'mime_type' => 'image/png',
		);

		$result = $this->invoke( 'execute_callback', $input );

		wp_delete_file( $path );

		$this->assertInstanceOf( WP_Error::class, $result, 'Result should be WP_Error' );
		$this->assertSame( $attachments_before, count( get_posts( $attachment_args ) ), 'No attachment should be created' );
	}

	/**
	 * Test permission_callback(): upload_files is required, and a post_id must be editable by the user.
	 *
	 * @since 0.2.0
	 */
	public function test_permission_callback() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$result = $this->invoke( 'permission_callback', array() );
		$this->assertInstanceOf( WP_Error::class, $result, 'Subscriber should get WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Subscriber error code should be insufficient_capabilities' );

		wp_set_current_user( 0 );
		$result = $this->invoke( 'permission_callback', array() );
		$this->assertInstanceOf( WP_Error::class, $result, 'Logged out user should get WP_Error' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Logged out error code should be insufficient_capabilities' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->invoke( 'permission_callback', array() ), 'Permission should be granted for user with upload_files capability' );

		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$other_id  = self::factory()->user->create( array( 'role' => 'author' ) );

		$own_draft   = self::factory()->post->create(
			array(
				'post_author' => $author_id,
				'post_status' => 'draft',
			)
		);
		$other_draft = self::factory()->post->create(
			array(
				'post_author' => $other_id,
				'post_status' => 'draft',
			)
		);

		wp_set_current_user( $author_id );

		$this->assertTrue( $this->invoke( 'permission_callback', array() ), 'Omitting post_id should be allowed' );
		$this->assertTrue( $this->invoke( 'permission_callback', array( 'post_id' => $own_draft ) ), 'Attaching to own draft should be allowed' );

		$result = $this->invoke( 'permission_callback', array( 'post_id' => $other_draft ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Attaching to another user\'s draft should be denied' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Other user\'s draft error code should be insufficient_capabilities' );

		$result = $this->invoke( 'permission_callback', array( 'post_id' => PHP_INT_MAX ) );
		$this->assertInstanceOf( WP_Error::class, $result, 'Attaching to a non-existent post should be denied' );
		$this->assertEquals( 'insufficient_capabilities', $result->get_error_code(), 'Non-existent post error code should be insufficient_capabilities' );
	}
}
