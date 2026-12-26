<?php
/**
 * Answers typed questions with an AI model.
 *
 * @package WordPress\AI\Decisions
 */

declare( strict_types=1 );

namespace WordPress\AI\Decisions;

use Throwable;
use WP_Error;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Builders\DecisionBuilder;
use WordPress\AiClient\Decisions\DTO\DecisionQuestion;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Models\Decision\Contracts\DecisionModelInterface;

use function WordPress\AI\get_feature_developer_model_config;
use function WordPress\AI\get_preferred_decision_models;
use function WordPress\AI\has_ai_credentials;

defined( 'ABSPATH' ) || exit;

/**
 * Uses a decision model when the PHP AI Client and a provider support one, and otherwise a text model.
 *
 * The choice is made before anything is sent. A decision model that fails is an error, not a reason to
 * ask a text model, whose numbers mean something else.
 *
 * @since x.x.x
 */
final class Decision_Client {

	/**
	 * Answers questions about a state. See {@see \WordPress\AI\decide()}.
	 *
	 * @since x.x.x
	 *
	 * @param mixed                $state     The state.
	 * @param array<string, mixed> $questions The questions, keyed by question key.
	 * @param string               $feature   Optional. The ID of the feature whose model setting applies. Default empty string.
	 * @return \WordPress\AI\Decisions\Decision_Result|\WP_Error The result, or a WP_Error on failure.
	 */
	public function decide( $state, array $questions, string $feature = '' ) {
		$state_text = is_array( $state ) ? $this->encode_state( $state ) : $state;

		if ( ! is_string( $state_text ) || '' === trim( $state_text ) ) {
			return new WP_Error( 'wpai_decision_invalid_request', __( 'A decision needs a state: a non-empty string, or a non-empty array of strings, numbers, booleans, null, and arrays.', 'ai' ) );
		}

		$questions = $this->parse_questions( $questions );

		if ( is_wp_error( $questions ) ) {
			return $questions;
		}

		if ( ! wp_supports_ai() || ! has_ai_credentials() ) {
			return new WP_Error( 'wpai_decision_unavailable', __( 'AI is turned off, or no AI provider is connected.', 'ai' ) );
		}

		try {
			$text_decision = new Text_Decision( $state_text, $questions, $feature );
			$builder       = $this->get_decision_builder( $state, $questions, $feature );

			if ( null === $builder ) {
				return $text_decision->decide();
			}

			// Core only applies this filter to prompts, so apply it here to keep it working as an off switch.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, documented in class-wp-ai-client-prompt-builder.php.
			if ( apply_filters( 'wp_ai_client_prevent_prompt', false, clone $text_decision->get_prompt_builder() ) ) {
				return new WP_Error( 'wpai_decision_prevented', __( 'The decision was prevented by a filter.', 'ai' ) );
			}

			return $this->decide_with_model( $builder, $questions );
		} catch ( Throwable $e ) {
			return new WP_Error( 'wpai_decision_failed', $e->getMessage(), array( 'exception_class' => get_class( $e ) ) );
		}
	}

	/**
	 * Encodes an array state as JSON.
	 *
	 * @since x.x.x
	 *
	 * @param array<mixed> $state The state.
	 * @return string|null The JSON, or null if the state is empty or holds something else than plain values.
	 */
	private function encode_state( array $state ): ?string {
		$has_objects = false;
		array_walk_recursive(
			$state,
			static function ( $value ) use ( &$has_objects ): void {
				$has_objects = $has_objects || is_object( $value );
			}
		);

		$json = array() === $state || $has_objects ? false : wp_json_encode( $state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		return false === $json ? null : $json;
	}

	/**
	 * Validates the questions.
	 *
	 * @since x.x.x
	 *
	 * @param array<int|string, mixed> $questions The questions, keyed by question key.
	 * @return array<string, \WordPress\AI\Decisions\Decision_Question>|\WP_Error The questions, or a WP_Error if one is invalid.
	 */
	private function parse_questions( array $questions ) {
		$parsed = array();

		foreach ( $questions as $key => $data ) {
			// PHP turns keys like "1" into integers, so those could not be looked up by name.
			if ( ! is_string( $key ) || '' === trim( $key ) ) {
				return new WP_Error( 'wpai_decision_invalid_request', __( 'Question keys must be non-empty, non-integer strings.', 'ai' ) );
			}

			$question = Decision_Question::from_array( $data );

			if ( is_wp_error( $question ) ) {
				$question->add_data( array( 'question' => $key ) );

				return $question;
			}

			$parsed[ $key ] = $question;
		}

		return array() !== $parsed ? $parsed : new WP_Error( 'wpai_decision_invalid_request', __( 'A decision needs at least one question.', 'ai' ) );
	}

	/**
	 * Gets a builder for a decision model, if the client and a provider support one.
	 *
	 * Follows the same order as text generation: the feature's model, then its provider, then the preferred models.
	 *
	 * @since x.x.x
	 *
	 * @param string|array<mixed>                                      $state     The state.
	 * @param array<string, \WordPress\AI\Decisions\Decision_Question> $questions The questions, keyed by question key.
	 * @param string                                                   $feature   The feature ID.
	 * @return \WordPress\AiClient\Builders\DecisionBuilder|null The builder, or null to use a text model.
	 */
	private function get_decision_builder( $state, array $questions, string $feature ): ?DecisionBuilder {
		// Not part of the PHP AI Client yet: https://github.com/WordPress/php-ai-client/pull/300.
		if ( ! class_exists( DecisionBuilder::class ) ) {
			return null;
		}

		$registry = AiClient::defaultRegistry();
		$builder  = new DecisionBuilder( $registry, $state, AiClient::getEventDispatcher() );

		// Core sets the default timeout with the same filter for the builders it wraps.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, documented in class-wp-ai-client-builder.php.
		$timeout = apply_filters( 'wp_ai_client_default_request_timeout', 30.0, DecisionBuilder::class );
		$builder->usingRequestOptions( RequestOptions::fromArray( array( RequestOptions::KEY_TIMEOUT => (float) $timeout ) ) );

		foreach ( $questions as $key => $question ) {
			$builder->withQuestion( $key, DecisionQuestion::fromArray( $question->to_array() ) );
		}

		$config = get_feature_developer_model_config( $feature );

		if ( $config['provider'] && $config['model'] ) {
			try {
				$model = $registry->getProviderModel( $config['provider'], $config['model'] );

				return $model instanceof DecisionModelInterface ? $builder->usingModel( $model ) : null;
			} catch ( Throwable $e ) {
				// Saved model unavailable: keep the saved provider, like set_provider_model_preference().
				unset( $e );
			}
		}

		if ( $config['provider'] ) {
			if ( ! $this->provider_has_decision_model( $config['provider'] ) ) {
				return null;
			}

			$builder->usingProvider( $config['provider'] );
		}

		$preferred_models = get_preferred_decision_models();

		if ( array() !== $preferred_models ) {
			$builder->usingModelPreference( ...$preferred_models );
		}

		return $builder->isSupported() ? $builder : null;
	}

	/**
	 * Checks whether a provider is configured and lists a decision model.
	 *
	 * Needed because `DecisionBuilder::isSupported()` looks at every provider, even after `usingProvider()`.
	 *
	 * @since x.x.x
	 *
	 * @param string $provider The provider ID.
	 * @return bool True if it does.
	 */
	private function provider_has_decision_model( string $provider ): bool {
		$registry = AiClient::defaultRegistry();

		if ( ! $registry->hasProvider( $provider ) || ! $registry->isProviderConfigured( $provider ) ) {
			return false;
		}

		$provider_class = $registry->getProviderClassName( $provider );

		foreach ( $provider_class::modelMetadataDirectory()->listModelMetadata() as $model ) {
			foreach ( $model->getSupportedCapabilities() as $capability ) {
				if ( 'decision' === $capability->value ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Asks a decision model.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AiClient\Builders\DecisionBuilder             $builder   The builder.
	 * @param array<string, \WordPress\AI\Decisions\Decision_Question> $questions The questions, keyed by question key.
	 * @return \WordPress\AI\Decisions\Decision_Result|\WP_Error The result, or a WP_Error if an answer is invalid.
	 */
	private function decide_with_model( DecisionBuilder $builder, array $questions ) {
		$result  = $builder->decideResult();
		$answers = array();

		foreach ( $questions as $key => $question ) {
			$native = $result->getAnswer( $key );

			if ( $native->isRefusal() ) {
				$answers[ $key ] = Decision_Answer::refusal( $question );
				continue;
			}

			$value = $native->toArray()['value'];

			$answer = Decision_Answer::create( $question, $value, $native->getConfidence(), $native->getProbabilities() );

			if ( is_wp_error( $answer ) ) {
				$answer->add_data( array( 'question' => $key ) );

				return $answer;
			}

			$answers[ $key ] = $answer;
		}

		return new Decision_Result( $answers, Decision_Result::METHOD_DECISION_MODEL, $result->getProviderMetadata()->getId(), $result->getModelMetadata()->getId() );
	}
}
