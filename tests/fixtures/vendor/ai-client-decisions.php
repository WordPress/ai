<?php
/**
 * Minimal stand-ins for the decision classes proposed for the PHP AI Client.
 *
 * They cover only what this plugin calls, with the names and signatures of
 * https://github.com/WordPress/php-ai-client/pull/300 at c78a57c, and are used by the tests and PHPStan.
 * They are in a "vendor" directory so that, like the real classes, they are not taken for the source of a request.
 * Load them only when the client does not have the real classes. Delete them once it always does.
 *
 * phpcs:disable
 */

namespace WordPress\AiClient\Decisions\DTO {

	class DecisionQuestion {
		/** @var array<string, mixed> */
		private array $data;

		/** @param array<string, mixed> $data */
		final private function __construct( array $data ) {
			$this->data = $data;
		}

		/** @param array<string, mixed> $array */
		public static function fromArray( array $array ): self {
			return new self( $array );
		}

		/** @return array<string, mixed> */
		public function toArray(): array {
			return $this->data;
		}
	}

	class DecisionRequest {
		/** @var string|array<mixed> */
		private $state;

		/** @var array<string, DecisionQuestion> */
		private array $questions;

		/**
		 * @param string|array<mixed>             $state
		 * @param array<string, DecisionQuestion> $questions
		 */
		public function __construct( $state, array $questions ) {
			$this->state     = $state;
			$this->questions = $questions;
		}

		/** @return string|array<mixed> */
		public function getState() {
			return $this->state;
		}

		/** @return array<string, DecisionQuestion> */
		public function getQuestions(): array {
			return $this->questions;
		}
	}
}

namespace WordPress\AiClient\Results\DTO {

	use WordPress\AiClient\Common\Exception\InvalidArgumentException;
	use WordPress\AiClient\Providers\DTO\ProviderMetadata;
	use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;

	class DecisionAnswer {
		/** @var array<string, mixed> */
		private array $data;

		/** @param array<string, mixed> $data */
		final private function __construct( array $data ) {
			$this->data = $data;
		}

		/** @param array<string, mixed> $array */
		public static function fromArray( array $array ): self {
			return new self( $array );
		}

		public function isRefusal(): bool {
			return null === $this->data['value'];
		}

		public function getConfidence(): ?float {
			return $this->data['confidence'] ?? null;
		}

		/** @return array<float> */
		public function getProbabilities(): array {
			$probabilities = $this->data['probabilities'] ?? array();

			return is_array( $probabilities[0] ?? null ) ? array_column( $probabilities, 'probability', 'value' ) : $probabilities;
		}

		/** @return array{type: string, value: float|string|null} */
		public function toArray(): array {
			return $this->data;
		}
	}

	class DecisionResult {
		/** @var array<string, DecisionAnswer> */
		private array $answers;

		private TokenUsage $tokenUsage;

		private ProviderMetadata $providerMetadata;

		private ModelMetadata $modelMetadata;

		/** @param array<string, DecisionAnswer> $answers */
		public function __construct( string $id, array $answers, TokenUsage $tokenUsage, ProviderMetadata $providerMetadata, ModelMetadata $modelMetadata ) {
			$this->answers          = $answers;
			$this->tokenUsage       = $tokenUsage;
			$this->providerMetadata = $providerMetadata;
			$this->modelMetadata    = $modelMetadata;
		}

		public function getAnswer( string $questionKey ): DecisionAnswer {
			if ( ! isset( $this->answers[ $questionKey ] ) ) {
				throw new InvalidArgumentException( "No answer found for question \"$questionKey\"." );
			}

			return $this->answers[ $questionKey ];
		}

		public function getTokenUsage(): TokenUsage {
			return $this->tokenUsage;
		}

		public function getProviderMetadata(): ProviderMetadata {
			return $this->providerMetadata;
		}

		public function getModelMetadata(): ModelMetadata {
			return $this->modelMetadata;
		}
	}
}

namespace WordPress\AiClient\Providers\Models\Decision\Contracts {

	use WordPress\AiClient\Decisions\DTO\DecisionRequest;
	use WordPress\AiClient\Results\DTO\DecisionResult;

	interface DecisionModelInterface {
		public function decideResult( DecisionRequest $request ): DecisionResult;
	}
}

namespace WordPress\AiClient\Events {

	use WordPress\AiClient\Decisions\DTO\DecisionRequest;
	use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
	use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
	use WordPress\AiClient\Results\DTO\DecisionResult;

	class BeforeDecideEvent {
		private ModelInterface $model;

		/** @var CapabilityEnum */
		private $capability;

		/** @param CapabilityEnum $capability */
		public function __construct( DecisionRequest $request, ModelInterface $model, $capability ) {
			$this->model      = $model;
			$this->capability = $capability;
		}

		public function getModel(): ModelInterface {
			return $this->model;
		}

		/** @return CapabilityEnum */
		public function getCapability() {
			return $this->capability;
		}
	}

	class AfterDecideEvent {
		private ModelInterface $model;

		private DecisionResult $result;

		/** @param CapabilityEnum $capability */
		public function __construct( DecisionRequest $request, ModelInterface $model, $capability, DecisionResult $result ) {
			$this->model  = $model;
			$this->result = $result;
		}

		public function getModel(): ModelInterface {
			return $this->model;
		}

		public function getResult(): DecisionResult {
			return $this->result;
		}
	}
}

namespace WordPress\AiClient\Builders {

	use WordPress\AiClient\Decisions\DTO\DecisionQuestion;
	use WordPress\AiClient\Decisions\DTO\DecisionRequest;
	use WordPress\AiClient\Events\AfterDecideEvent;
	use WordPress\AiClient\Events\BeforeDecideEvent;
	use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
	use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
	use WordPress\AiClient\Providers\ProviderRegistry;
	use WordPress\AiClient\Results\DTO\DecisionResult;

	class DecisionBuilder {
		/** @var string|array<mixed> */
		private $state;

		/** @var object|null */
		private $eventDispatcher;

		/** @var array<string, DecisionQuestion> */
		private array $questions = array();

		private ModelInterface $model;

		/**
		 * @param string|array<mixed> $state
		 * @param object|null         $eventDispatcher
		 */
		public function __construct( ProviderRegistry $registry, $state = null, $eventDispatcher = null ) {
			$this->state           = $state;
			$this->eventDispatcher = $eventDispatcher;
		}

		public function withQuestion( string $key, DecisionQuestion $question ): self {
			$this->questions[ $key ] = $question;

			return $this;
		}

		public function usingModel( ModelInterface $model ): self {
			$this->model = $model;

			return $this;
		}

		public function usingRequestOptions( RequestOptions $requestOptions ): self {
			return $this;
		}

		public function decideResult(): DecisionResult {
			$request = new DecisionRequest( $this->state, $this->questions );

			$this->eventDispatcher->dispatch( new BeforeDecideEvent( $request, $this->model, 'decision' ) );
			$result = $this->model->decideResult( $request );
			$this->eventDispatcher->dispatch( new AfterDecideEvent( $request, $this->model, 'decision', $result ) );

			return $result;
		}
	}
}
