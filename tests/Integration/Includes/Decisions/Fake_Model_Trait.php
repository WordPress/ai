<?php
/**
 * What the stub models have in common.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Decisions
 */

namespace WordPress\AI\Tests\Integration\Includes\Decisions;

use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;

/**
 * Implements ModelInterface for a model of a stub provider.
 *
 * phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client API.
 *
 * @since x.x.x
 */
trait Fake_Model_Trait {

	/**
	 * The provider class.
	 *
	 * @var class-string<\WordPress\AI\Tests\Integration\Includes\Decisions\Fake_Provider>
	 */
	private string $provider;

	/**
	 * The model ID.
	 *
	 * @var string
	 */
	private string $id;

	/**
	 * The model configuration.
	 *
	 * @var \WordPress\AiClient\Providers\Models\DTO\ModelConfig
	 */
	private ModelConfig $config;

	public function __construct( string $provider, string $id, ModelConfig $config ) {
		$this->provider = $provider;
		$this->id       = $id;
		$this->config   = $config;
	}

	public function metadata(): ModelMetadata {
		return $this->provider::model_metadata( $this->id );
	}

	public function providerMetadata(): ProviderMetadata {
		return $this->provider::metadata();
	}

	public function setConfig( ModelConfig $config ): void {
		$this->config = $config;
	}

	public function getConfig(): ModelConfig {
		return $this->config;
	}
}
