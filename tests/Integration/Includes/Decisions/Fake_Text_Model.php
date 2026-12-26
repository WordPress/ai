<?php
/**
 * A stub text model.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Decisions
 */

namespace WordPress\AI\Tests\Integration\Includes\Decisions;

use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

/**
 * Responds with the text its provider was installed with.
 *
 * @since x.x.x
 */
class Fake_Text_Model implements ModelInterface, TextGenerationModelInterface {
	use Fake_Model_Trait;

	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client API.
	public function generateTextResult( array $prompt ): GenerativeAiResult {
		$text = $this->provider::call( $this->id, $prompt[0]->getParts()[0]->getText(), $this->config );

		return new GenerativeAiResult(
			'result-1',
			array( new Candidate( new ModelMessage( array( new MessagePart( $text ) ) ), FinishReasonEnum::from( Fake_Provider::$finish_reason ) ) ),
			new TokenUsage( 100, 20, 120 ),
			$this->providerMetadata(),
			$this->metadata()
		);
	}
}
