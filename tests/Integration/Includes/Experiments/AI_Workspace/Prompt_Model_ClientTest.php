<?php
/**
 * Integration tests for the AI Workspace model client.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace;

use WP_UnitTestCase;
use WordPress\AI\Experiments\AI_Workspace\Prompt_Model_Client;
use WordPress\AI\Experiments\AI_Workspace\Stream_Driver_Interface;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessagePartChannelEnum;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WordPress\AiClient\Tools\DTO\FunctionResponse;

/**
 * Prompt_Model_Client test case.
 *
 * @since 1.6.0
 *
 * @covers \WordPress\AI\Experiments\AI_Workspace\Prompt_Model_Client
 */
class Prompt_Model_ClientTest extends WP_UnitTestCase {

	/**
	 * Returns a one-message conversation.
	 *
	 * @since 1.6.0
	 *
	 * @return list<\WordPress\AiClient\Messages\DTO\Message> The conversation.
	 */
	private function conversation(): array {
		return array( new Message( MessageRoleEnum::user(), array( new MessagePart( 'Hello' ) ) ) );
	}

	/**
	 * An injected driver that streams answers the round without a buffered request.
	 *
	 * @since 1.6.0
	 */
	public function test_injected_driver_answers_when_it_streams(): void {
		$client   = new Fallback_Recording_Model_Client( new Canned_Stream_Driver() );
		$received = array();

		$result = $client->generate(
			$this->conversation(),
			array(),
			'system',
			static function ( string $text ) use ( &$received ): void {
				$received[] = $text;
			}
		);

		$this->assertInstanceOf( Message::class, $result );
		$this->assertSame( 'streamed reply', $result->getParts()[0]->getText() );
		$this->assertFalse( $client->buffered_was_used );
		$this->assertSame( array( 'streamed reply' ), $received );
	}

	/**
	 * Without a text callback the driver is not consulted.
	 *
	 * @since 1.6.0
	 */
	public function test_injected_driver_is_skipped_without_a_text_callback(): void {
		$client = new Fallback_Recording_Model_Client( new Canned_Stream_Driver() );

		$result = $client->generate( $this->conversation(), array(), 'system' );

		$this->assertInstanceOf( Message::class, $result );
		$this->assertSame( 'buffered reply', $result->getParts()[0]->getText() );
		$this->assertTrue( $client->buffered_was_used );
	}

	/**
	 * Returns a two-turn conversation whose model reply carries a thought part.
	 *
	 * @since 1.6.0
	 *
	 * @param string|null $signature The thought part's signature, or null for none.
	 * @return list<\WordPress\AiClient\Messages\DTO\Message> The conversation.
	 */
	private function conversation_with_thought( ?string $signature ): array {
		return array(
			new Message( MessageRoleEnum::user(), array( new MessagePart( 'Suggest a series.' ) ) ),
			new Message(
				MessageRoleEnum::model(),
				array(
					new MessagePart( 'Private reasoning.', MessagePartChannelEnum::thought(), $signature ),
					new MessagePart( 'Here is a series.' ),
				)
			),
			new Message( MessageRoleEnum::user(), array( new MessagePart( 'Draft it' ) ) ),
		);
	}

	/**
	 * Returns the thought parts in a conversation.
	 *
	 * @since 1.6.0
	 *
	 * @param list<\WordPress\AiClient\Messages\DTO\Message> $messages The conversation.
	 * @return list<\WordPress\AiClient\Messages\DTO\MessagePart> The thought parts.
	 */
	private function thought_parts( array $messages ): array {
		$thoughts = array();

		foreach ( $messages as $message ) {
			foreach ( $message->getParts() as $part ) {
				if ( ! $part->getChannel()->isThought() ) {
					continue;
				}

				$thoughts[] = $part;
			}
		}

		return $thoughts;
	}

	/**
	 * Returns thought signatures that count as no signature.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{0: string|null}> The signatures.
	 */
	public function data_missing_signatures(): array {
		return array(
			'no signature'    => array( null ),
			'empty signature' => array( '' ),
		);
	}

	/**
	 * Drops an unsigned thought part from the replay, since Anthropic rejects unsigned thinking blocks.
	 *
	 * @dataProvider data_missing_signatures
	 *
	 * @since 1.6.0
	 *
	 * @param string|null $signature The thought part's signature.
	 */
	public function test_unsigned_thought_parts_are_not_replayed( ?string $signature ): void {
		$client = new Fallback_Recording_Model_Client();

		$client->generate( $this->conversation_with_thought( $signature ), array(), 'system' );

		$this->assertCount( 3, $client->sent, 'Every message with content should still be sent.' );
		$this->assertSame( array(), $this->thought_parts( $client->sent ) );
		$this->assertSame( 'Here is a series.', $client->sent[1]->getParts()[0]->getText() );
		$this->assertTrue( $client->sent[1]->getRole()->isModel() );
	}

	/**
	 * A signed thought part is replayed with its signature.
	 *
	 * @since 1.6.0
	 */
	public function test_signed_thought_parts_are_replayed_unchanged(): void {
		$client = new Fallback_Recording_Model_Client();

		$client->generate( $this->conversation_with_thought( 'signature-123' ), array(), 'system' );

		$thoughts = $this->thought_parts( $client->sent );
		$this->assertCount( 1, $thoughts );
		$this->assertSame( 'signature-123', $thoughts[0]->getThoughtSignature() );
		$this->assertSame( 'Private reasoning.', $thoughts[0]->getText() );
	}

	/**
	 * A model message that held only an unsigned thought is dropped rather than sent empty.
	 *
	 * @since 1.6.0
	 */
	public function test_a_model_message_left_empty_is_dropped(): void {
		$messages = array(
			new Message( MessageRoleEnum::user(), array( new MessagePart( 'Hello' ) ) ),
			new Message( MessageRoleEnum::model(), array( new MessagePart( 'Only thinking.', MessagePartChannelEnum::thought() ) ) ),
		);

		$kept = Prompt_Model_Client::without_unsigned_thoughts( $messages );

		$this->assertCount( 1, $kept );
		$this->assertTrue( $kept[0]->getRole()->isUser() );
	}

	/**
	 * Thinking from earlier turns is dropped, while the current turn keeps its own.
	 *
	 * @since 1.7.0
	 */
	public function test_earlier_turn_thoughts_are_dropped_and_current_turn_keeps_them(): void {
		$messages = $this->conversation_with_thought( 'signature-123' );

		$current_kept = Prompt_Model_Client::without_earlier_thoughts( $messages, 0 );
		$this->assertCount( 1, $this->thought_parts( $current_kept ) );

		$earlier_dropped = Prompt_Model_Client::without_earlier_thoughts( $messages, 2 );
		$this->assertCount( 3, $earlier_dropped );
		$this->assertCount( 0, $this->thought_parts( $earlier_dropped ) );
		$this->assertSame( 'Here is a series.', $earlier_dropped[1]->getParts()[0]->getText() );
	}

	/**
	 * An earlier model message that held only thinking is removed entirely.
	 *
	 * @since 1.7.0
	 */
	public function test_earlier_thought_only_message_is_removed(): void {
		$messages = array(
			new Message( MessageRoleEnum::user(), array( new MessagePart( 'Hello' ) ) ),
			new Message( MessageRoleEnum::model(), array( new MessagePart( 'Only thinking.', MessagePartChannelEnum::thought(), 'signature-1' ) ) ),
			new Message( MessageRoleEnum::user(), array( new MessagePart( 'Continue' ) ) ),
		);

		$kept = Prompt_Model_Client::without_earlier_thoughts( $messages, 2 );

		$this->assertCount( 2, $kept );
		$this->assertTrue( $kept[0]->getRole()->isUser() );
		$this->assertTrue( $kept[1]->getRole()->isUser() );
	}

	/**
	 * Returns core timeouts and the timeout a round uses for each.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{0: float, 1: float}> The core timeout and the expected one.
	 */
	public function data_request_timeouts(): array {
		return array(
			'core default is raised'      => array( 30.0, Prompt_Model_Client::REQUEST_TIMEOUT ),
			'longer site timeout is kept' => array( 300.0, 300.0 ),
		);
	}

	/**
	 * Raises the timeout above core's 30 second default but keeps a longer one a site set.
	 *
	 * @dataProvider data_request_timeouts
	 *
	 * @since 1.6.0
	 *
	 * @param float $core_timeout The timeout core would use.
	 * @param float $expected     The timeout the round should use.
	 */
	public function test_a_round_only_ever_raises_the_timeout( float $core_timeout, float $expected ): void {
		$this->assertSame( $expected, Prompt_Model_Client::request_timeout( $core_timeout ) );
	}

	/**
	 * A round asks for more output tokens than the 4,096 a connector may default to.
	 *
	 * @since 1.6.0
	 */
	public function test_a_round_asks_for_enough_output_tokens(): void {
		$builder = new Recording_Prompt_Builder();
		$client  = new Builder_Exposing_Model_Client();

		$client->prepare( $builder, array( 'ai/search-content' ), 'system' );

		$this->assertSame(
			array(
				array( 'using_model_preference', \WordPress\AI\get_preferred_models_for_text_generation() ),
				array( 'using_system_instruction', array( 'system' ) ),
				array( 'using_max_tokens', array( Prompt_Model_Client::MAX_OUTPUT_TOKENS ) ),
				array( 'using_abilities', array( 'ai/search-content' ) ),
			),
			$builder->calls
		);
	}

	/**
	 * A provider saved for AI Workspace in developer mode applies to its rounds.
	 *
	 * @since x.x.x
	 */
	public function test_a_round_uses_the_provider_saved_for_the_workspace(): void {
		update_option( 'wpai_feature_ai-workspace_field_developer', array( 'provider' => 'google' ) );

		$builder = new Recording_Prompt_Builder();
		$client  = new Builder_Exposing_Model_Client();

		$client->prepare( $builder, array(), 'system' );

		$this->assertSame( array( 'using_provider', array( 'google' ) ), $builder->calls[0] );
		$this->assertSame( 'using_model_preference', $builder->calls[1][0] );
	}

	/**
	 * A site that prefers no text models leaves the model choice to the AI Client.
	 *
	 * @since x.x.x
	 */
	public function test_a_round_skips_model_preference_when_no_models_are_preferred(): void {
		add_filter( 'wpai_preferred_text_models', '__return_empty_array' );

		$builder = new Recording_Prompt_Builder();
		$client  = new Builder_Exposing_Model_Client();

		$client->prepare( $builder, array(), 'system' );

		$this->assertSame(
			array(
				array( 'using_system_instruction', array( 'system' ) ),
				array( 'using_max_tokens', array( Prompt_Model_Client::MAX_OUTPUT_TOKENS ) ),
			),
			$builder->calls
		);
	}

	/**
	 * Returns a function-response part for a call.
	 *
	 * @since x.x.x
	 *
	 * @param string $call_id The call ID.
	 * @return \WordPress\AiClient\Messages\DTO\MessagePart The part.
	 */
	private function result_part( string $call_id ): MessagePart {
		return new MessagePart( new FunctionResponse( $call_id, 'ai__search-content', array( 'wp_tool_result' => array( 'status' => 'success' ) ) ) );
	}

	/**
	 * Returns a conversation whose last message holds the results of a parallel tool call.
	 *
	 * @since x.x.x
	 *
	 * @return list<\WordPress\AiClient\Messages\DTO\Message> The conversation.
	 */
	private function conversation_with_grouped_results(): array {
		return array(
			new Message( MessageRoleEnum::user(), array( new MessagePart( 'What is on this site?' ) ) ),
			new Message(
				MessageRoleEnum::model(),
				array(
					new MessagePart( new FunctionCall( 'call_a', 'ai__search-content', array( 'search' => 'hello' ) ) ),
					new MessagePart( new FunctionCall( 'call_b', 'ai__search-content', array( 'search' => 'world' ) ) ),
				)
			),
			new Message( MessageRoleEnum::user(), array( $this->result_part( 'call_a' ), $this->result_part( 'call_b' ) ) ),
		);
	}

	/**
	 * Describes how the tool results of a sent conversation are spread over its messages.
	 *
	 * @since x.x.x
	 *
	 * @param list<\WordPress\AiClient\Messages\DTO\Message> $messages The sent conversation.
	 * @return list<string> One entry per message holding a tool result, listing its call IDs.
	 */
	private function result_messages( array $messages ): array {
		$shape = array();

		foreach ( $messages as $message ) {
			$ids = array();

			foreach ( $message->getParts() as $part ) {
				$response = $part->getFunctionResponse();

				if ( null === $response ) {
					continue;
				}

				$ids[] = (string) $response->getId();
			}

			if ( array() === $ids ) {
				continue;
			}

			$this->assertTrue( $message->getRole()->isUser(), 'A tool result is sent as a user message.' );
			$shape[] = implode( ',', $ids );
		}

		return $shape;
	}

	/**
	 * The results of a parallel tool call are sent one message each, in call order.
	 *
	 * Workaround for https://github.com/WordPress/ai/issues/1546: the PHP AI Client's
	 * OpenAI-compatible providers reject a message holding more than one function response.
	 *
	 * @since x.x.x
	 */
	public function test_grouped_tool_results_are_sent_one_message_each(): void {
		$client = new Fallback_Recording_Model_Client();

		$client->generate( $this->conversation_with_grouped_results(), array(), 'system' );

		$this->assertCount( 4, $client->sent );
		$this->assertSame( array( 'call_a', 'call_b' ), $this->result_messages( $client->sent ) );
		$this->assertSame( 'What is on this site?', $client->sent[0]->getParts()[0]->getText() );
		$this->assertCount( 2, $client->sent[1]->getParts(), 'The model message keeps both calls.' );
	}

	/**
	 * A streamed round gets the same split conversation as a buffered one.
	 *
	 * @since x.x.x
	 */
	public function test_grouped_tool_results_are_split_before_streaming(): void {
		$driver = new Canned_Stream_Driver();
		$client = new Fallback_Recording_Model_Client( $driver );

		$client->generate( $this->conversation_with_grouped_results(), array(), 'system', static function (): void {} );

		$this->assertFalse( $client->buffered_was_used );
		$this->assertSame( array( 'call_a', 'call_b' ), $this->result_messages( $driver->received ) );
	}

	/**
	 * Grouped results read back from a saved conversation are split too.
	 *
	 * @since x.x.x
	 */
	public function test_saved_grouped_tool_results_are_split(): void {
		$saved = array_map(
			static function ( Message $message ): Message {
				return Message::fromArray( $message->toArray() );
			},
			$this->conversation_with_grouped_results()
		);

		$sent = Prompt_Model_Client::with_one_function_response_per_message( $saved );

		$this->assertSame( array( 'call_a', 'call_b' ), $this->result_messages( $sent ) );
	}

	/**
	 * Returns messages the split leaves alone.
	 *
	 * @since x.x.x
	 *
	 * @return array<string, array{0: \WordPress\AiClient\Messages\DTO\Message}> The messages.
	 */
	public function data_messages_sent_unchanged(): array {
		return array(
			'single tool result'       => array( new Message( MessageRoleEnum::user(), array( $this->result_part( 'call_a' ) ) ) ),
			'plain user text'          => array( new Message( MessageRoleEnum::user(), array( new MessagePart( 'One' ), new MessagePart( 'Two' ) ) ) ),
			'tool result with text'    => array( new Message( MessageRoleEnum::user(), array( $this->result_part( 'call_a' ), new MessagePart( 'Note' ) ) ) ),
			'model message with calls' => array(
				new Message(
					MessageRoleEnum::model(),
					array(
						new MessagePart( new FunctionCall( 'call_a', 'ai__search-content', array() ) ),
						new MessagePart( new FunctionCall( 'call_b', 'ai__search-content', array() ) ),
					)
				),
			),
		);
	}

	/**
	 * Only a user message made entirely of several tool results is split.
	 *
	 * @dataProvider data_messages_sent_unchanged
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AiClient\Messages\DTO\Message $message The message.
	 */
	public function test_other_messages_are_sent_unchanged( Message $message ): void {
		$this->assertSame( array( $message ), Prompt_Model_Client::with_one_function_response_per_message( array( $message ) ) );
	}

	/**
	 * The timeout raise is removed once the round's request is built.
	 *
	 * @since 1.6.0
	 */
	public function test_the_raise_does_not_outlive_the_round(): void {
		( new Prompt_Model_Client() )->generate( $this->conversation(), array(), 'system' );

		$this->assertFalse( has_filter( 'wp_ai_client_default_request_timeout', array( Prompt_Model_Client::class, 'request_timeout' ) ) );
	}
}

/**
 * A model client whose buffered reply is canned.
 *
 * @since 1.6.0
 */
class Fallback_Recording_Model_Client extends Prompt_Model_Client {

	/**
	 * Whether the buffered path ran.
	 *
	 * @var bool
	 */
	public $buffered_was_used = false;

	/**
	 * The conversation the buffered path received.
	 *
	 * @var list<\WordPress\AiClient\Messages\DTO\Message>
	 */
	public $sent = array();

	/**
	 * {@inheritDoc}
	 *
	 * @param list<\WordPress\AiClient\Messages\DTO\Message> $messages           The conversation.
	 * @param list<string>                                   $ability_names      Declared abilities.
	 * @param string                                         $system_instruction The system instruction.
	 * @return \WordPress\AiClient\Messages\DTO\Message The reply.
	 */
	protected function generate_buffered( array $messages, array $ability_names, string $system_instruction ) {
		$this->buffered_was_used = true;
		$this->sent              = $messages;

		return new Message( MessageRoleEnum::model(), array( new MessagePart( 'buffered reply' ) ) );
	}
}

/**
 * A driver that streams a canned reply, standing in for a host that can stream.
 *
 * @since 1.6.0
 */
class Canned_Stream_Driver implements Stream_Driver_Interface {

	/**
	 * The conversation the driver received.
	 *
	 * @var list<\WordPress\AiClient\Messages\DTO\Message>
	 */
	public $received = array();

	/**
	 * {@inheritDoc}
	 *
	 * @param list<\WordPress\AiClient\Messages\DTO\Message> $messages           The conversation.
	 * @param list<string>                                   $ability_names      Declared abilities.
	 * @param string                                         $system_instruction The system instruction.
	 * @param callable                                       $on_text            Text delta callback.
	 * @return \WordPress\AiClient\Messages\DTO\Message The streamed reply.
	 */
	public function stream( array $messages, array $ability_names, string $system_instruction, callable $on_text ): ?Message {
		$this->received = $messages;

		$on_text( 'streamed reply' );

		return new Message( MessageRoleEnum::model(), array( new MessagePart( 'streamed reply' ) ) );
	}
}

/**
 * A prompt builder stand-in that records the settings applied to it.
 *
 * @since 1.6.0
 */
class Recording_Prompt_Builder extends \WP_AI_Client_Prompt_Builder {

	/**
	 * The calls made, as method name and arguments.
	 *
	 * @var list<array{0: string, 1: array<int, mixed>}>
	 */
	public $calls = array();

	/**
	 * Skips the core builder's setup; every call is only recorded.
	 */
	public function __construct() {
		// Intentionally does not call the parent constructor.
	}

	/**
	 * Records the declared abilities; core declares this method rather than routing it through __call().
	 *
	 * @param string|\WP_Ability ...$abilities The abilities.
	 * @return self The builder.
	 */
	public function using_abilities( ...$abilities ): self {
		return $this->__call( 'using_abilities', $abilities );
	}

	/**
	 * Records a builder call.
	 *
	 * @param string            $name      The method.
	 * @param array<int, mixed> $arguments The arguments.
	 * @return self The builder.
	 */
	public function __call( string $name, array $arguments ): self {
		$this->calls[] = array( $name, $arguments );

		return $this;
	}
}

/**
 * Exposes the client's builder setup to the test.
 *
 * @since 1.6.0
 */
class Builder_Exposing_Model_Client extends Prompt_Model_Client {

	/**
	 * Applies a round's settings to a builder.
	 *
	 * @param object       $builder            The builder.
	 * @param list<string> $ability_names      The abilities.
	 * @param string       $system_instruction The system instruction.
	 * @return object The builder.
	 */
	public function prepare( $builder, array $ability_names, string $system_instruction ) {
		return $this->prepare_builder( $builder, $ability_names, $system_instruction );
	}
}
