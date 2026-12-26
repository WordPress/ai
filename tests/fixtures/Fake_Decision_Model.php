<?php
/**
 * A stub decision model.
 *
 * Kept outside tests/Integration, because PHPUnit loads every file there, and loading this one defines the
 * decision classes for the rest of the run.
 *
 * @package WordPress\AI\Tests
 */

namespace WordPress\AI\Tests\fixtures;

use WordPress\AI\Tests\Integration\Includes\Decisions\Fake_Model_Trait;
use WordPress\AiClient\Builders\DecisionBuilder;
use WordPress\AiClient\Decisions\DTO\DecisionRequest;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\Decision\Contracts\DecisionModelInterface;
use WordPress\AiClient\Results\DTO\DecisionAnswer;
use WordPress\AiClient\Results\DTO\DecisionResult;
use WordPress\AiClient\Results\DTO\TokenUsage;

if ( ! class_exists( DecisionBuilder::class ) ) {
	require_once __DIR__ . '/ai-client-decisions.php';
}

/**
 * Responds with the answers its provider was installed with.
 *
 * @since x.x.x
 */
class Fake_Decision_Model implements ModelInterface, DecisionModelInterface {
	use Fake_Model_Trait;

	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client API.
	public function decideResult( DecisionRequest $request ): DecisionResult {
		return new DecisionResult(
			'result-1',
			array_map( array( DecisionAnswer::class, 'fromArray' ), $this->provider::call( $this->id, $request, $this->config ) ),
			new TokenUsage( 90, 0, 90 ),
			$this->providerMetadata(),
			$this->metadata()
		);
	}
}
