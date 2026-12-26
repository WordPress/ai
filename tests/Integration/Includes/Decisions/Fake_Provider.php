<?php
/**
 * A stub AI provider for decision tests.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Decisions
 */

namespace WordPress\AI\Tests\Integration\Includes\Decisions;

use ReflectionProperty;
use WordPress\AI\Tests\fixtures\Fake_Decision_Model;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;

/**
 * A configured provider whose text and decision models give prepared answers.
 *
 * Duck-typed: the registry only calls these static methods.
 *
 * phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client API.
 *
 * @since x.x.x
 */
class Fake_Provider {

	/**
	 * Provider ID the stub is registered under.
	 */
	public const ID = 'fake-provider';

	/**
	 * What each model does when called, keyed by provider ID and model ID.
	 *
	 * Text models return the response text, and decision models the answers.
	 *
	 * @var array<string, array<string, callable>>
	 */
	private static array $models = array();

	/**
	 * The calls made so far.
	 *
	 * @var list<array{model: string, input: mixed, config: \WordPress\AiClient\Providers\Models\DTO\ModelConfig}>
	 */
	public static array $calls = array();

	/**
	 * How the next text response ends.
	 *
	 * @var string
	 */
	public static string $finish_reason = 'stop';

	/**
	 * The registry's provider maps from before install().
	 *
	 * @var array<string, array<string, string>>
	 */
	private static array $saved = array();

	/**
	 * Makes the stub the only registered provider.
	 *
	 * @param array<string, callable> $models What each model does. IDs that start with "decision" are decision models.
	 */
	public static function install( array $models ): void {
		self::$models        = array( static::ID => $models );
		self::$calls         = array();
		self::$finish_reason = 'stop';

		foreach ( self::maps() as $name => $map ) {
			if ( ! isset( self::$saved[ $name ] ) ) {
				self::$saved[ $name ] = $map->getValue( AiClient::defaultRegistry() );
			}
			$map->setValue( AiClient::defaultRegistry(), array() );
		}

		static::add( $models );
	}

	/**
	 * Registers the stub next to the ones already installed.
	 *
	 * @param array<string, callable> $models What each model does.
	 */
	public static function add( array $models ): void {
		self::$models[ static::ID ] = $models;

		$registry = AiClient::defaultRegistry();
		$maps     = self::maps();
		$maps['registeredIdsToClassNames']->setValue( $registry, $maps['registeredIdsToClassNames']->getValue( $registry ) + array( static::ID => static::class ) );
		$maps['registeredClassNamesToIds']->setValue( $registry, $maps['registeredClassNamesToIds']->getValue( $registry ) + array( static::class => static::ID ) );
	}

	/**
	 * Restores the providers registered before install().
	 */
	public static function uninstall(): void {
		foreach ( self::maps() as $name => $map ) {
			if ( isset( self::$saved[ $name ] ) ) {
				$map->setValue( AiClient::defaultRegistry(), self::$saved[ $name ] );
			}
		}
		self::$saved = array();
	}

	/**
	 * Gets accessors for the registry's private provider maps.
	 *
	 * @return array<string, \ReflectionProperty>
	 */
	private static function maps(): array {
		$maps = array();
		foreach ( array( 'registeredIdsToClassNames', 'registeredClassNamesToIds' ) as $name ) {
			$maps[ $name ] = new ReflectionProperty( AiClient::defaultRegistry(), $name );
			$maps[ $name ]->setAccessible( true );
		}

		return $maps;
	}

	/**
	 * Runs a model's callback and records the call.
	 *
	 * @param string                                                $model  Model ID.
	 * @param mixed                                                 $input  What the model received.
	 * @param \WordPress\AiClient\Providers\Models\DTO\ModelConfig $config Model configuration.
	 * @return mixed What the callback returned.
	 */
	public static function call( string $model, $input, ModelConfig $config ) {
		self::$calls[] = compact( 'model', 'input', 'config' );

		return ( self::$models[ static::ID ][ $model ] )( $input );
	}

	/**
	 * Gets the provider metadata.
	 */
	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata( static::ID, 'Fake Provider', ProviderTypeEnum::cloud() );
	}

	/**
	 * Reports the provider as configured.
	 */
	public static function availability(): object {
		return new class() {
			public function isConfigured(): bool {
				return true;
			}
		};
	}

	/**
	 * Lists the installed models.
	 */
	public static function modelMetadataDirectory(): object {
		return new class( array_map( array( static::class, 'model_metadata' ), array_keys( self::$models[ static::ID ] ) ) ) {
			private array $metadata;

			public function __construct( array $metadata ) {
				$this->metadata = $metadata;
			}

			public function listModelMetadata(): array {
				return $this->metadata;
			}
		};
	}

	/**
	 * Describes a model.
	 *
	 * @param string $id Model ID.
	 */
	public static function model_metadata( string $id ): ModelMetadata {
		$input = new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text() ) ) );

		if ( 0 === strpos( $id, 'decision' ) ) {
			$capability = CapabilityEnum::tryFrom( 'decision' );

			// The client's enum does not have the capability yet, so report an object with the same value.
			return null !== $capability
				? new ModelMetadata( $id, $id, array( $capability ), array( $input ) )
				: new class( $id, $id, array(), array( $input ) ) extends ModelMetadata {
					public function getSupportedCapabilities(): array {
						return array( (object) array( 'value' => 'decision' ) );
					}
				};
		}

		return new ModelMetadata(
			$id,
			$id,
			array( CapabilityEnum::textGeneration() ),
			array(
				$input,
				new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::text() ) ) ),
				new SupportedOption( OptionEnum::outputMimeType(), array( 'text/plain', 'application/json' ) ),
				new SupportedOption( OptionEnum::outputSchema() ),
				new SupportedOption( OptionEnum::systemInstruction() ),
			)
		);
	}

	/**
	 * Creates a model.
	 *
	 * @param string                                                     $id     Model ID.
	 * @param \WordPress\AiClient\Providers\Models\DTO\ModelConfig|null $config Model configuration.
	 */
	public static function model( string $id, ?ModelConfig $config = null ): ModelInterface {
		if ( ! isset( self::$models[ static::ID ][ $id ] ) ) {
			throw new \InvalidArgumentException( 'Unknown model.' );
		}

		// Loaded only when needed, because its interface may not exist.
		$class = 0 === strpos( $id, 'decision' ) ? Fake_Decision_Model::class : Fake_Text_Model::class;

		return new $class( static::class, $id, $config ?? new ModelConfig() );
	}
}
