<?php
/**
 * A stub text model.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Decisions
 */

namespace WordPress\AI\Tests\Integration\Includes\Decisions;

use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

/**
 * Responds with the text, or the message parts, its provider was installed with.
 *
 * phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client API.
 *
 * @since x.x.x
 */
class Fake_Text_Model implements ModelInterface, TextGenerationModelInterface {

	/**
	 * The provider class.
	 *
	 * @var class-string<\WordPress\AI\Tests\Integration\Includes\Decisions\Fake_Provider>
	 */
	protected string $provider;

	/**
	 * The model ID.
	 *
	 * @var string
	 */
	protected string $id;

	/**
	 * The model configuration.
	 *
	 * @var \WordPress\AiClient\Providers\Models\DTO\ModelConfig
	 */
	protected ModelConfig $config;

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

	public function generateTextResult( array $prompt ): GenerativeAiResult {
		$response = $this->provider::call( $this->id, $prompt[0]->getParts()[0]->getText(), $this->config );
		$parts    = is_array( $response ) ? $response : array( new MessagePart( $response ) );

		return new GenerativeAiResult(
			'result-1',
			array( new Candidate( new ModelMessage( $parts ), FinishReasonEnum::from( Fake_Provider::$finish_reason ) ) ),
			new TokenUsage( 100, 20, 120 ),
			$this->providerMetadata(),
			$this->metadata()
		);
	}
}
