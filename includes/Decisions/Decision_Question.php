<?php
/**
 * A typed question for a decision.
 *
 * @package WordPress\AI\Decisions
 */

declare( strict_types=1 );

namespace WordPress\AI\Decisions;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Validates a question given in the array shape of the PHP AI Client's `DecisionQuestion::fromArray()`.
 *
 * @since x.x.x
 *
 * @see https://github.com/WordPress/php-ai-client/pull/300 The source of the terms, array shapes, and rules used in this namespace.
 *
 * @phpstan-type DecisionQuestionData array{
 *     type: string,
 *     instructions: string,
 *     trueDescription?: string,
 *     falseDescription?: string,
 *     options?: list<array{value: string, description?: string}>,
 *     levels?: list<string>
 * }
 */
final class Decision_Question {

	/**
	 * Asks for the probability that a statement is true.
	 */
	public const TYPE_BINARY = 'binary';

	/**
	 * Asks for one option from a list.
	 */
	public const TYPE_CHOICE = 'choice';

	/**
	 * Asks for a position on a scale.
	 */
	public const TYPE_SCORE = 'score';

	/**
	 * Keys each question type accepts besides `type` and `instructions`.
	 */
	private const TYPE_KEYS = array( // phpcs:ignore SlevomatCodingStandard.Classes.DisallowMultiConstantDefinition.DisallowedMultiConstantDefinition
		self::TYPE_BINARY => array( 'trueDescription', 'falseDescription' ),
		self::TYPE_CHOICE => array( 'options' ),
		self::TYPE_SCORE  => array( 'levels' ),
	);

	/**
	 * The validated question.
	 *
	 * @var array<string, mixed>
	 * @phpstan-var DecisionQuestionData
	 */
	private array $data;

	/**
	 * Constructor.
	 *
	 * @since x.x.x
	 *
	 * @param array<string, mixed> $data The validated question.
	 *
	 * @phpstan-param DecisionQuestionData $data
	 */
	private function __construct( array $data ) {
		$this->data = $data;
	}

	/**
	 * Creates a question from its array shape.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $data The question. See {@see \WordPress\AI\decide()}.
	 * @return self|\WP_Error The question, or a WP_Error describing what is wrong with it.
	 */
	public static function from_array( $data ) {
		if ( ! is_array( $data ) || ! is_string( $data['type'] ?? null ) || ! isset( self::TYPE_KEYS[ $data['type'] ] ) ) {
			return self::invalid( __( 'The question type must be "binary", "choice", or "score".', 'ai' ) );
		}

		$unknown = array_diff( array_keys( $data ), array( 'type', 'instructions' ), self::TYPE_KEYS[ $data['type'] ] );
		if ( array() !== $unknown ) {
			/* translators: 1: Question type. 2: Comma-separated list of array keys. */
			return self::invalid( sprintf( __( 'A question of type "%1$s" does not accept: %2$s.', 'ai' ), $data['type'], implode( ', ', $unknown ) ) );
		}

		if ( ! self::is_text( $data['instructions'] ?? null ) ) {
			return self::invalid( __( 'The question needs instructions.', 'ai' ) );
		}

		if ( self::TYPE_CHOICE === $data['type'] ) {
			$data['options'] = self::normalize_options( $data['options'] ?? null );
			$is_valid        = null !== $data['options'];
		} elseif ( self::TYPE_SCORE === $data['type'] ) {
			$is_valid = self::is_list_of_two( $data['levels'] ?? null ) && array_filter( $data['levels'], array( self::class, 'is_text' ) ) === $data['levels'];
		} else {
			$descriptions = array_intersect_key( $data, array_flip( self::TYPE_KEYS[ self::TYPE_BINARY ] ) );
			$is_valid     = array_filter( $descriptions, array( self::class, 'is_text' ) ) === $descriptions;
		}

		if ( ! $is_valid ) {
			return self::invalid( __( 'Descriptions must be non-empty strings. A choice needs a list of at least two unique options, and a score a list of at least two levels.', 'ai' ) );
		}

		/** @phpstan-var DecisionQuestionData $data */
		return new self( $data );
	}

	/**
	 * Gets the question type.
	 *
	 * @since x.x.x
	 *
	 * @return string One of the TYPE_* constants.
	 */
	public function get_type(): string {
		return $this->data['type'];
	}

	/**
	 * Gets the option values of a choice question.
	 *
	 * @since x.x.x
	 *
	 * @return list<string> The option values, or an empty list for other types.
	 */
	public function get_option_values(): array {
		return array_column( $this->data['options'] ?? array(), 'value' );
	}

	/**
	 * Gets the highest number the answer can be.
	 *
	 * @since x.x.x
	 *
	 * @return int The index of the last level for a score question, otherwise 1.
	 */
	public function get_maximum(): int {
		return isset( $this->data['levels'] ) ? count( $this->data['levels'] ) - 1 : 1;
	}

	/**
	 * Gets the question in the array shape of the PHP AI Client.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, mixed> The question.
	 *
	 * @phpstan-return DecisionQuestionData
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * Converts options given as plain values to arrays, and checks them.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $options The options.
	 * @return list<array{value: string, description?: string}>|null The options, or null if they are invalid.
	 */
	private static function normalize_options( $options ): ?array {
		if ( ! self::is_list_of_two( $options ) ) {
			return null;
		}

		$normalized = array();
		foreach ( $options as $option ) {
			$option      = is_array( $option ) ? $option : array( 'value' => $option );
			$value       = $option['value'] ?? null;
			$description = $option['description'] ?? null;

			if ( ! is_string( $value ) || ! self::is_text( $value ) || ( null !== $description && ! self::is_text( $description ) ) ) {
				return null;
			}

			$normalized[] = null === $description ? array( 'value' => $value ) : array(
				'value'       => $value,
				'description' => (string) $description,
			);
		}

		return count( array_unique( array_column( $normalized, 'value' ) ) ) === count( $normalized ) ? $normalized : null;
	}

	/**
	 * Checks whether a value is a list with at least two items.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $value The value.
	 * @return bool True if it is.
	 *
	 * @phpstan-assert-if-true list<mixed> $value
	 */
	private static function is_list_of_two( $value ): bool {
		return is_array( $value ) && count( $value ) >= 2 && array_values( $value ) === $value;
	}

	/**
	 * Checks whether a value is a non-empty string.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $value The value.
	 * @return bool True if it is.
	 */
	private static function is_text( $value ): bool {
		return is_string( $value ) && '' !== trim( $value );
	}

	/**
	 * Creates the error for an invalid question.
	 *
	 * @since x.x.x
	 *
	 * @param string $message What is wrong.
	 * @return \WP_Error The error.
	 */
	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'wpai_decision_invalid_request', $message );
	}
}
