<?php
/**
 * The result of a decision.
 *
 * @package WordPress\AI\Decisions
 */

declare( strict_types=1 );

namespace WordPress\AI\Decisions;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * One answer per question, and the model that gave them.
 *
 * @since x.x.x
 */
final class Decision_Result {

	/**
	 * The answers came from a decision model.
	 */
	public const METHOD_DECISION_MODEL = 'decision_model';

	/**
	 * The answers were written by a text model.
	 */
	public const METHOD_TEXT_MODEL = 'text_model';

	/**
	 * The answers, keyed by question key.
	 *
	 * @var array<string, \WordPress\AI\Decisions\Decision_Answer>
	 */
	private array $answers;

	/**
	 * How the answers were produced.
	 *
	 * @var string
	 */
	private string $method;

	/**
	 * The provider ID.
	 *
	 * @var string
	 */
	private string $provider_id;

	/**
	 * The model ID.
	 *
	 * @var string
	 */
	private string $model_id;

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, \WordPress\AI\Decisions\Decision_Answer> $answers     The answers, keyed by question key.
	 * @param string                                                 $method      One of the METHOD_* constants.
	 * @param string                                                 $provider_id The provider ID.
	 * @param string                                                 $model_id    The model ID.
	 */
	public function __construct( array $answers, string $method, string $provider_id, string $model_id ) {
		$this->answers     = $answers;
		$this->method      = $method;
		$this->provider_id = $provider_id;
		$this->model_id    = $model_id;
	}

	/**
	 * Gets the answer to a question.
	 *
	 * @since x.x.x
	 *
	 * @param string $key The question key.
	 * @return \WordPress\AI\Decisions\Decision_Answer The answer.
	 * @throws \InvalidArgumentException If the question was not asked.
	 */
	public function get_answer( string $key ): Decision_Answer {
		if ( ! isset( $this->answers[ $key ] ) ) {
			throw new InvalidArgumentException( esc_html( sprintf( 'No answer found for question "%s".', $key ) ) );
		}

		return $this->answers[ $key ];
	}

	/**
	 * Gets all answers.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, \WordPress\AI\Decisions\Decision_Answer> The answers, keyed by question key.
	 */
	public function get_answers(): array {
		return $this->answers;
	}

	/**
	 * Gets how the answers were produced.
	 *
	 * @since x.x.x
	 *
	 * @return string One of the METHOD_* constants.
	 */
	public function get_method(): string {
		return $this->method;
	}

	/**
	 * Checks whether the numbers are only text that a text model wrote.
	 *
	 * False means that a decision model reported them, not that they are accurate.
	 *
	 * @since x.x.x
	 *
	 * @return bool True if the numbers are uncalibrated.
	 */
	public function is_uncalibrated(): bool {
		return self::METHOD_DECISION_MODEL !== $this->method;
	}

	/**
	 * Gets the ID of the provider that answered.
	 *
	 * @since x.x.x
	 *
	 * @return string The provider ID.
	 */
	public function get_provider_id(): string {
		return $this->provider_id;
	}

	/**
	 * Gets the ID of the model that answered. A threshold only holds for the model it was tuned on.
	 *
	 * @since x.x.x
	 *
	 * @return string The model ID.
	 */
	public function get_model_id(): string {
		return $this->model_id;
	}

	/**
	 * Gets the result as an array, for storage or logging.
	 *
	 * @since x.x.x
	 *
	 * @return array{answers: array<string, array<string, mixed>>, method: string, uncalibrated: bool, provider: string, model: string} The result.
	 */
	public function to_array(): array {
		return array(
			'answers'      => array_map(
				static fn( Decision_Answer $answer ): array => $answer->to_array(),
				$this->answers
			),
			'method'       => $this->method,
			'uncalibrated' => $this->is_uncalibrated(),
			'provider'     => $this->provider_id,
			'model'        => $this->model_id,
		);
	}
}
