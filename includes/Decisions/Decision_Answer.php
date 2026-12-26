<?php
/**
 * The answer to one question of a decision.
 *
 * @package WordPress\AI\Decisions
 */

declare( strict_types=1 );

namespace WordPress\AI\Decisions;

use RuntimeException;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A probability, a chosen option, a position on a scale, or a refusal.
 *
 * Mirrors the PHP AI Client's `DecisionAnswer`, including that reading the value of a refusal throws,
 * so a refusal can never be mistaken for a low score.
 *
 * @since x.x.x
 */
final class Decision_Answer {

	/**
	 * How far floating-point error may put a number outside its range.
	 */
	private const TOLERANCE = 1.0E-6;

	/**
	 * The type of the question answered.
	 *
	 * @var string
	 */
	private string $type;

	/**
	 * The answer, or null for a refusal.
	 *
	 * @var float|string|null
	 */
	private $value;

	/**
	 * The model's confidence, if reported.
	 *
	 * @var float|null
	 */
	private ?float $confidence;

	/**
	 * The probability of each option or level, if reported.
	 *
	 * @var array<int|string, float>
	 */
	private array $probabilities;

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param string                   $type          The type of the question answered.
	 * @param float|string|null        $value         The answer, or null for a refusal.
	 * @param float|null               $confidence    The model's confidence.
	 * @param array<int|string, float> $probabilities The probability of each option or level.
	 */
	private function __construct( string $type, $value, ?float $confidence = null, array $probabilities = array() ) {
		$this->type          = $type;
		$this->value         = $value;
		$this->confidence    = $confidence;
		$this->probabilities = $probabilities;
	}

	/**
	 * Creates a refusal.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Decisions\Decision_Question $question The question the model refused to answer.
	 * @return self The refusal.
	 */
	public static function refusal( Decision_Question $question ): self {
		return new self( $question->get_type(), null );
	}

	/**
	 * Creates an answer if the value fits the question.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Decisions\Decision_Question $question      The question.
	 * @param mixed                                     $value         The value the model gave.
	 * @param float|null                                $confidence    Optional. The model's confidence. Default null.
	 * @param array<int|string, float>                  $probabilities Optional. The probability of each option or level. Default empty.
	 * @return self|\WP_Error The answer, or a WP_Error if the value does not fit.
	 */
	public static function create( Decision_Question $question, $value, ?float $confidence = null, array $probabilities = array() ) {
		$type = $question->get_type();

		if ( Decision_Question::TYPE_CHOICE === $type ) {
			if ( ! is_string( $value ) || ! in_array( $value, $question->get_option_values(), true ) ) {
				return new WP_Error( 'wpai_decision_invalid_answer', __( 'The AI model chose an option that does not exist.', 'ai' ) );
			}

			return new self( $type, $value, $confidence, $probabilities );
		}

		$maximum = $question->get_maximum();

		// Written so that NaN, which fails every comparison, is rejected.
		if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! ( $value >= -self::TOLERANCE && $value <= $maximum + self::TOLERANCE ) ) {
			/* translators: %d: Highest allowed number. */
			return new WP_Error( 'wpai_decision_invalid_answer', sprintf( __( 'The AI model did not answer with a number from 0 to %d.', 'ai' ), $maximum ) );
		}

		return new self( $type, min( (float) $maximum, max( 0.0, (float) $value ) ), $confidence, $probabilities );
	}

	/**
	 * Gets the type of the question answered.
	 *
	 * @since x.x.x
	 *
	 * @return string One of the Decision_Question::TYPE_* constants.
	 */
	public function get_type(): string {
		return $this->type;
	}

	/**
	 * Checks whether the model refused to answer. Check this before reading the value.
	 *
	 * @since x.x.x
	 *
	 * @return bool True if the model refused.
	 */
	public function is_refusal(): bool {
		return null === $this->value;
	}

	/**
	 * Gets the probability that the answer to a binary question is yes.
	 *
	 * @since x.x.x
	 *
	 * @return float The probability, from 0 to 1.
	 * @throws \RuntimeException If this is a refusal or the answer to another type of question.
	 */
	public function get_probability(): float {
		return (float) $this->get_value( Decision_Question::TYPE_BINARY );
	}

	/**
	 * Gets the chosen option of a choice question.
	 *
	 * @since x.x.x
	 *
	 * @return string The option value.
	 * @throws \RuntimeException If this is a refusal or the answer to another type of question.
	 */
	public function get_choice(): string {
		return (string) $this->get_value( Decision_Question::TYPE_CHOICE );
	}

	/**
	 * Gets the position on the scale of a score question. It may fall between two levels.
	 *
	 * @since x.x.x
	 *
	 * @return float The position, from 0 for the first level to one less than the number of levels.
	 * @throws \RuntimeException If this is a refusal or the answer to another type of question.
	 */
	public function get_score(): float {
		return (float) $this->get_value( Decision_Question::TYPE_SCORE );
	}

	/**
	 * Gets the confidence a decision model reported for a choice or score.
	 *
	 * Each provider computes it differently, so it is not comparable across providers.
	 *
	 * @since x.x.x
	 *
	 * @return float|null The confidence, from 0 to 1, or null if not reported.
	 */
	public function get_confidence(): ?float {
		return $this->confidence;
	}

	/**
	 * Gets the probabilities a decision model reported for each option or level.
	 *
	 * @since x.x.x
	 *
	 * @return array<int|string, float> Probabilities keyed by option value or level, or an empty array if not reported.
	 */
	public function get_probabilities(): array {
		return $this->probabilities;
	}

	/**
	 * Gets the answer as an array, for storage or logging.
	 *
	 * @since x.x.x
	 *
	 * @return array{type: string, value: float|string|null, confidence: float|null, probabilities: array<int|string, float>} The answer. The value is null for a refusal.
	 */
	public function to_array(): array {
		return array(
			'type'          => $this->type,
			'value'         => $this->value,
			'confidence'    => $this->confidence,
			'probabilities' => $this->probabilities,
		);
	}

	/**
	 * Gets the value of an answer of the expected type.
	 *
	 * @since x.x.x
	 *
	 * @param string $type The expected question type.
	 * @return float|string The value.
	 * @throws \RuntimeException If this is a refusal or the answer to another type of question.
	 */
	private function get_value( string $type ) {
		if ( null === $this->value ) {
			throw new RuntimeException( 'The model refused to answer this question, so the answer has no value.' );
		}

		if ( $type !== $this->type ) {
			throw new RuntimeException( esc_html( sprintf( 'This is the answer to a %1$s question, not a %2$s question.', $this->type, $type ) ) );
		}

		return $this->value;
	}
}
