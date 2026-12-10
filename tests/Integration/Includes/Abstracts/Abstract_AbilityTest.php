<?php
/**
 * Integration tests for the Abstract_Ability class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abstracts
 */

namespace WordPress\AI\Tests\Integration\Includes\Abstracts;

use WP_Error;
use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Ability;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Experiments\Experiment_Category;

/**
 * Test ability implementation for Abstract_Ability tests.
 *
 * @since 0.1.0
 */
class Test_Ability extends Abstract_Ability {
	/**
	 * Returns the category of the ability.
	 *
	 * @since 0.1.0
	 *
	 * @return string The category of the ability.
	 */
	protected function category(): string {
		return 'test-category';
	}

	/**
	 * Returns the input schema of the ability.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed> The input schema of the ability.
	 */
	protected function input_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'test_input' => array(
					'type' => 'string',
				),
			),
		);
	}

	/**
	 * Returns the output schema of the ability.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed> The output schema of the ability.
	 */
	protected function output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'test_output' => array(
					'type' => 'string',
				),
			),
		);
	}

	/**
	 * Executes the ability with the given input arguments.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $input The input arguments to the ability.
	 * @return mixed|\WP_Error The result of the ability execution, or a WP_Error on failure.
	 */
	protected function execute_callback( $input ) {
		return array( 'result' => 'test' );
	}

	/**
	 * Checks whether the current user has permission to execute the ability with the given input arguments.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $input The input arguments to the ability.
	 * @return bool|\WP_Error True if the user has permission, WP_Error otherwise.
	 */
	protected function permission_callback( $input ) {
		return true;
	}

	/**
	 * Returns the meta of the ability.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed> The meta of the ability.
	 */
	protected function meta(): array {
		return array( 'test' => 'meta' );
	}
}

/**
 * Test experiment for Abstract_Ability tests.
 *
 * @since 0.1.0
 */
class Test_Ability_Experiment extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 *
	 * @since 0.1.0
	 */
	public static function get_id(): string {
		return 'test-ability-experiment';
	}

	/**
	 * Loads experiment metadata.
	 *
	 * @since 0.1.0
	 *
	 * @return array{label: string, description: string, category: string} Experiment metadata.
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Test Ability Experiment',
			'description' => 'A test experiment for ability testing',
			'category'    => Experiment_Category::EDITOR,
		);
	}

	/**
	 * Registers the experiment.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		// No-op for testing.
	}
}

/**
 * Abstract_Ability test case.
 *
 * @since 0.1.0
 */
class Abstract_AbilityTest extends WP_UnitTestCase {

	/**
	 * Test experiment instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abstracts\Test_Ability_Experiment
	 */
	private Test_Ability_Experiment $experiment;

	/**
	 * Test ability instance.
	 *
	 * @var \WordPress\AI\Tests\Integration\Includes\Abstracts\Test_Ability
	 */
	private Test_Ability $ability;

	/**
	 * Directory where the Test_Ability class file resides.
	 *
	 * @var string
	 */
	private string $feature_dir;

	/**
	 * Temporary files created during tests, cleaned up in tearDown.
	 *
	 * @var string[]
	 */
	private array $temp_files = array();

	/**
	 * Set up test case.
	 *
	 * @since 0.1.0
	 */
	public function setUp(): void {
		parent::setUp();

		// Set up mock AI credentials so has_ai_credentials() returns true.
		update_option( 'wp_ai_client_provider_credentials', array( 'openai' => 'test-api-key' ) );

		// Mock has_valid_ai_credentials to return true for tests.
		add_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );

		$this->experiment = new Test_Ability_Experiment();
		$this->ability    = new Test_Ability(
			'test-ability',
			array(
				'label'       => $this->experiment->get_label(),
				'description' => $this->experiment->get_description(),
			)
		);

		$reflection        = new \ReflectionClass( $this->ability );
		$file_name         = $reflection->getFileName();
		$this->feature_dir = dirname( $file_name );
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.1.0
	 */
	public function tearDown(): void {
		foreach ( $this->temp_files as $file ) {
			if ( ! file_exists( $file ) ) {
				continue;
			}

			wp_delete_file( $file );
		}
		$this->temp_files = array();

		delete_option( 'wp_ai_client_provider_credentials' );
		remove_filter( 'wpai_pre_has_valid_credentials_check', '__return_true' );
		parent::tearDown();
	}

	/**
	 * Test that the constructor stores the label and description, and merges meta from the registration args.
	 *
	 * Merging meta lets `wp_register_ability_args` filters adjust meta on class-based abilities.
	 *
	 * @since 0.1.0
	 */
	public function test_constructor_sets_label_description_and_meta() {
		$this->assertSame( 'Test Ability Experiment', $this->ability->get_label(), 'Label should be stored in ability' );

		// Use reflection to test the protected description getter.
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( 'get_description' );
		$method->setAccessible( true );

		$this->assertEquals( $this->experiment->get_description(), $method->invoke( $this->ability ), 'Description should match experiment description' );
		$this->assertEquals( 'A test experiment for ability testing', $method->invoke( $this->ability ), 'Description should be correct' );

		$ability = new Test_Ability(
			'test-ability',
			array(
				'label'       => 'Test',
				'description' => 'Test',
				'meta'        => array( 'mcp' => array( 'public' => false ) ),
			)
		);

		$meta = $ability->get_meta();

		$this->assertSame( 'meta', $meta['test'], 'Meta declared by the class must be kept.' );
		$this->assertFalse( $meta['mcp']['public'], 'Meta from the registration args must be applied.' );
	}

	/**
	 * Creates a temporary system instruction file and registers it for cleanup.
	 *
	 * @param string $filename The filename to create inside the feature directory.
	 * @param string $content  The PHP file content.
	 */
	private function create_system_instruction_file( string $filename, string $content ): void {
		$path               = trailingslashit( $this->feature_dir ) . $filename;
		$this->temp_files[] = $path;
		$result             = @file_put_contents( $path, $content );

		if ( false !== $result ) {
			return;
		}

		$this->fail( sprintf( 'Failed to create system instruction file at path: %s', $path ) );
	}

	/**
	 * Test that constructor requires label.
	 *
	 * @since 0.1.0
	 */
	public function test_constructor_requires_label() {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'The ability properties must contain a `label` string.' );

		// Attempting to construct without a label should fail because.
		new Test_Ability( 'test-ability', array() );
	}

	/**
	 * Test that get_system_instruction() returns an empty string without a file, and that the
	 * wpai_system_instruction filter receives the ability name and can modify the instruction.
	 *
	 * @since 0.7.0
	 */
	public function test_get_system_instruction_default_and_filter() {
		$this->assertSame( '', $this->ability->get_system_instruction(), 'System instruction should be empty when no file exists' );

		$filter_callback = static function ( $instruction, $name ) {
			return sprintf( '%sability:%s Appended by filter.', $instruction, $name );
		};

		add_filter( 'wpai_system_instruction', $filter_callback, 10, 2 );

		$result = $this->ability->get_system_instruction();

		remove_filter( 'wpai_system_instruction', $filter_callback, 10 );

		$this->assertSame( 'ability:test-ability Appended by filter.', $result, 'Filter output should encode the ability name and modify the instruction' );
	}

	/**
	 * Test that get_system_instruction() loads a file, with or without data, on every call.
	 *
	 * Regression: the implementation used to use require_once for explicit filenames, which returns
	 * true (not the file's return value) on subsequent calls, causing the method to silently return
	 * an empty string.
	 *
	 * @since 0.1.0
	 */
	public function test_get_system_instruction_from_file() {
		$this->create_system_instruction_file(
			'test-system-instruction.php',
			<<<'PHP'
<?php
// Process the length variable if provided.
$length_desc = 'medium length';
if ( isset( $length ) ) {
	if ( 'short' === $length ) {
		$length_desc = 'short length';
	} elseif ( 'long' === $length ) {
		$length_desc = 'long length';
	}
}

// phpcs:ignore Squiz.PHP.Heredoc.NotAllowed
return <<<INSTRUCTION
You are a test assistant. The length is {$length_desc} and the tone is {$tone}. Max words: {$max_words}.
INSTRUCTION;
PHP
		);

		$data = array(
			'length'    => 'short',
			'tone'      => 'professional',
			'max_words' => 100,
		);

		$system_instruction = $this->ability->get_system_instruction( 'test-system-instruction.php', $data );

		$this->assertStringContainsString( 'short length', $system_instruction, 'System instruction should contain processed length value' );
		$this->assertStringContainsString( 'professional', $system_instruction, 'System instruction should contain tone value' );
		$this->assertStringContainsString( '100', $system_instruction, 'System instruction should contain max_words value' );

		$this->create_system_instruction_file(
			'test-system-instruction-simple.php',
			<<<'PHP'
<?php
// phpcs:ignore Squiz.PHP.Heredoc.NotAllowed
return <<<INSTRUCTION
You are a test assistant without data variables.
INSTRUCTION;
PHP
		);

		$first_result = $this->ability->get_system_instruction( 'test-system-instruction-simple.php' );

		$this->assertStringContainsString( 'test assistant', $first_result, 'System instruction should load without data' );
		$this->assertSame( $first_result, $this->ability->get_system_instruction( 'test-system-instruction-simple.php' ), 'Consecutive calls should return the same instruction' );
		$this->assertSame( $first_result, $this->ability->get_system_instruction( 'test-system-instruction-simple.php', array() ), 'An empty data array should load the same instruction' );
	}

	/**
	 * Test that the ensure_*_generation_supported() helpers return a WP_Error when unsupported,
	 * and the builder when supported.
	 *
	 * The stub builder reports the opposite support for the other capability, so a helper that
	 * checks the wrong capability fails both assertions.
	 *
	 * @since 0.7.0
	 *
	 * @dataProvider data_ensure_generation_supported
	 *
	 * @param string $method_name The protected helper to call.
	 * @param bool   $is_text     Whether the helper checks text (true) or image (false) support.
	 */
	public function test_ensure_generation_supported( string $method_name, bool $is_text ): void {
		$reflection = new \ReflectionClass( $this->ability );
		$method     = $reflection->getMethod( $method_name );
		$method->setAccessible( true );

		$make_builder = static function ( bool $text_supported, bool $image_supported ) {
			return new class( $text_supported, $image_supported ) {
				/**
				 * Whether text generation is supported.
				 *
				 * @var bool
				 */
				private bool $text_supported;

				/**
				 * Whether image generation is supported.
				 *
				 * @var bool
				 */
				private bool $image_supported;

				/**
				 * Constructor.
				 *
				 * @param bool $text_supported  Whether text generation is supported.
				 * @param bool $image_supported Whether image generation is supported.
				 */
				public function __construct( bool $text_supported, bool $image_supported ) {
					$this->text_supported  = $text_supported;
					$this->image_supported = $image_supported;
				}

				/**
				 * @return bool
				 */
				public function is_supported_for_text_generation(): bool {
					return $this->text_supported;
				}

				/**
				 * @return bool
				 */
				public function is_supported_for_image_generation(): bool {
					return $this->image_supported;
				}
			};
		};

		// The checked capability is unsupported; the other one is supported.
		$result = $method->invoke( $this->ability, $make_builder( ! $is_text, $is_text ), 'Capability missing.' );

		$this->assertInstanceOf( WP_Error::class, $result, 'Should return WP_Error when unsupported' );
		$this->assertSame( 'unsupported_model', $result->get_error_code(), 'Error code should be unsupported_model' );
		$this->assertSame( 'Capability missing.', $result->get_error_message(), 'Message should be passed through' );

		// The checked capability is supported; the other one is unsupported.
		$prompt_builder = $make_builder( $is_text, ! $is_text );

		$this->assertSame( $prompt_builder, $method->invoke( $this->ability, $prompt_builder, 'unused' ), 'Should return the same builder instance when supported' );
	}

	/**
	 * Data provider for test_ensure_generation_supported().
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{string, bool}> Test cases.
	 */
	public function data_ensure_generation_supported(): array {
		return array(
			'text generation'  => array( 'ensure_text_generation_supported', true ),
			'image generation' => array( 'ensure_image_generation_supported', false ),
		);
	}
}
