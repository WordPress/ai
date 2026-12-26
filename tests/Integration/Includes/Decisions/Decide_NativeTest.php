<?php
/**
 * Tests for decisions made by a decision model.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Decisions
 */

namespace WordPress\AI\Tests\Integration\Includes\Decisions;

use RuntimeException;
use WP_UnitTestCase;
use WordPress\AI\Decisions\Decision_Result;
use WordPress\AI\Logging\AI_Request_Log_Manager;
use WordPress\AI\Logging\AI_Request_Log_Schema;
use WordPress\AI\Logging\Logging_Event_Listener;
use WordPress\AI\Logging\Monthly_Usage;
use WordPress\AI\Logging\Source_Limit_Enforcer;
use WordPress\AI\Logging\Source_Token_Limits;
use WordPress\AI\Logging\Usage_Limit_Monitor;
use WordPress\AI\Tests\fixtures\Fake_Decision_Model;

use function WordPress\AI\decide;

/**
 * Decision model test case.
 *
 * Uses the client's own decision classes if it has them, and otherwise stand-ins.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\decide
 * @covers \WordPress\AI\get_preferred_decision_models
 * @covers \WordPress\AI\Decisions\Decision_Client
 * @covers \WordPress\AI\Logging\Logging_Event_Listener
 * @covers \WordPress\AI\Logging\Source_Limit_Enforcer
 * @covers \WordPress\AI\Logging\Usage_Limit_Monitor
 */
class Decide_NativeTest extends WP_UnitTestCase {

	/**
	 * Slug of the plugin made by create_other_plugin().
	 */
	private const OTHER_PLUGIN = 'wpai-test-other-plugin';

	/**
	 * A question of each type.
	 */
	private const QUESTIONS = array(
		'abusive'   => array(
			'type'             => 'binary',
			'instructions'     => 'Does it attack a person?',
			'falseDescription' => 'It attacks an idea.',
		),
		'sentiment' => array(
			'type'         => 'choice',
			'instructions' => 'What is the tone?',
			'options'      => array( 'positive', 'negative' ),
		),
		'quality'   => array(
			'type'         => 'score',
			'instructions' => 'How useful is it?',
			'levels'       => array( 'Useless', 'Fine', 'Great' ),
		),
	);

	/**
	 * Valid answers to the questions.
	 */
	private const ANSWERS = array(
		'abusive'   => array(
			'type'  => 'binary',
			'value' => 0.9,
		),
		'sentiment' => array(
			'type'          => 'choice',
			'value'         => 'negative',
			'confidence'    => 0.8,
			'probabilities' => array(
				array(
					'value'       => 'positive',
					'probability' => 0.1,
				),
				array(
					'value'       => 'negative',
					'probability' => 0.9,
				),
			),
		),
		'quality'   => array(
			'type'          => 'score',
			'value'         => 1.5,
			'probabilities' => array( 0.0, 0.5, 0.5 ),
		),
	);

	/**
	 * Loads the decision classes.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		class_exists( Fake_Decision_Model::class );
	}

	/**
	 * Set up test case.
	 */
	protected function setUp(): void {
		parent::setUp();

		add_filter( 'wpai_has_ai_credentials', '__return_true' );
		$this->prefer( array( 'fake-provider', 'decision-1' ) );
		$this->install();
	}

	/**
	 * Tear down test case.
	 */
	protected function tearDown(): void {
		if ( is_dir( WP_PLUGIN_DIR . '/' . self::OTHER_PLUGIN ) ) {
			$this->rmdir( WP_PLUGIN_DIR . '/' . self::OTHER_PLUGIN );
			rmdir( WP_PLUGIN_DIR . '/' . self::OTHER_PLUGIN ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		Fake_Provider::uninstall();
		delete_option( 'wpai_request_logs_schema_version' );
		Monthly_Usage::flush();

		parent::tearDown();
	}

	/**
	 * Sets the preferred decision models.
	 *
	 * @param array{string, string} ...$models Provider and model IDs.
	 */
	private function prefer( array ...$models ): void {
		remove_all_filters( 'wpai_preferred_decision_models' );
		add_filter( 'wpai_preferred_decision_models', static fn(): array => $models );
	}

	/**
	 * Gets the ID of the model that answers for the test feature.
	 *
	 * @return string The model ID.
	 */
	private function get_answering_model(): string {
		return decide( 'Hello', self::QUESTIONS, 'my-feature' )->get_model_id();
	}

	/**
	 * Installs a provider with one text model and two decision models.
	 *
	 * @param callable|null $decide What the decision models do. Default gives valid answers.
	 */
	private function install( ?callable $decide = null ): void {
		$decide = $decide ?? static fn(): array => self::ANSWERS;

		Fake_Provider::install(
			array(
				'text-1'     => array( $this, 'answer_with_text' ),
				'decision-1' => $decide,
				'decision-2' => $decide,
			)
		);
	}

	/**
	 * Responds like a text model that refuses every question.
	 *
	 * @return string The JSON.
	 */
	public function answer_with_text(): string {
		$refusal = array(
			'refused' => true,
			'answer'  => 0,
		);

		return (string) wp_json_encode(
			array(
				'q1' => $refusal,
				'q2' => $refusal,
				'q3' => $refusal,
			)
		);
	}

	/**
	 * Saves the provider and model setting of the test feature.
	 *
	 * @param string $provider Provider ID.
	 * @param string $model    Model ID.
	 */
	private function save_model( string $provider, string $model ): void {
		update_option( 'wpai_feature_my-feature_field_developer', compact( 'provider', 'model' ) );
	}

	/**
	 * Creates a log manager with an empty table.
	 *
	 * @return \WordPress\AI\Logging\AI_Request_Log_Manager The manager.
	 */
	private function create_log_manager(): AI_Request_Log_Manager {
		global $wpdb;

		delete_option( 'wpai_request_logs_schema_version' );
		$manager = new AI_Request_Log_Manager();
		$manager->init();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . AI_Request_Log_Schema::TABLE_NAME ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return $manager;
	}

	/**
	 * A chosen decision model is used instead of a text model, and all three question types are answered.
	 */
	public function test_answers_every_question_type(): void {
		$result = decide( array( 'comment' => 'Hello <b>' ), self::QUESTIONS );

		$this->assertInstanceOf( Decision_Result::class, $result );
		$this->assertSame( 0.9, $result->get_answer( 'abusive' )->get_probability() );
		$this->assertSame( 'negative', $result->get_answer( 'sentiment' )->get_choice() );
		$this->assertSame( 0.8, $result->get_answer( 'sentiment' )->get_confidence() );
		$this->assertSame(
			array(
				'positive' => 0.1,
				'negative' => 0.9,
			),
			$result->get_answer( 'sentiment' )->get_probabilities()
		);
		$this->assertSame( 1.5, $result->get_answer( 'quality' )->get_score() );
		$this->assertSame( Decision_Result::METHOD_DECISION_MODEL, $result->get_method() );
		$this->assertFalse( $result->is_uncalibrated() );
		$this->assertSame( 'fake-provider', $result->get_provider_id() );
		$this->assertSame( 'decision-1', $result->get_model_id() );

		$this->assertCount( 1, Fake_Provider::$calls );
		$request = Fake_Provider::$calls[0]['input'];
		$this->assertSame( array( 'comment' => 'Hello <b>' ), $request->getState() );
		$this->assertSame( self::QUESTIONS['abusive'], $request->getQuestions()['abusive']->toArray() );
	}

	/**
	 * A refusal stays a refusal.
	 */
	public function test_refusal_has_no_value(): void {
		$this->install(
			static fn(): array => array_merge(
				self::ANSWERS,
				array(
					'abusive' => array(
						'type'  => 'binary',
						'value' => null,
					),
				)
			)
		);

		$result = decide( 'Hello', self::QUESTIONS );

		$this->assertTrue( $result->get_answer( 'abusive' )->is_refusal() );
		$this->assertFalse( $result->get_answer( 'sentiment' )->is_refusal() );

		$this->expectException( RuntimeException::class );
		$result->get_answer( 'abusive' )->get_probability();
	}

	/**
	 * A decision model that fails or answers wrongly is an error. The text model is not asked instead.
	 *
	 * @dataProvider data_failures
	 *
	 * @param callable $decide What the decision model does.
	 */
	public function test_failure_is_an_error( callable $decide ): void {
		$this->install( $decide );

		$this->assertWPError( decide( 'Hello', self::QUESTIONS ) );
		$this->assertSame( array( 'decision-1' ), wp_list_pluck( Fake_Provider::$calls, 'model' ) );
	}

	/**
	 * Data provider for failures.
	 *
	 * @return array<string, array{0: callable}> Cases.
	 */
	public function data_failures(): array {
		$with = static fn( string $key, $value ): array => array(
			static fn(): array => array_merge(
				self::ANSWERS,
				array(
					$key => array(
						'type'  => self::QUESTIONS[ $key ]['type'],
						'value' => $value,
					),
				)
			),
		);

		return array(
			'provider error'        => array(
				static function (): void {
					throw new RuntimeException( 'The provider is down.' );
				},
			),
			'missing answer'        => array( static fn(): array => array_diff_key( self::ANSWERS, array( 'quality' => true ) ) ),
			'probability above 1'   => $with( 'abusive', 1.5 ),
			'unknown option'        => $with( 'sentiment', 'neutral' ),
			'score above the scale' => $with( 'quality', 2.5 ),
		);
	}

	/**
	 * A decision model that nobody chose is not used, also not when its provider is saved.
	 */
	public function test_decision_models_are_opt_in(): void {
		remove_all_filters( 'wpai_preferred_decision_models' );

		$result = decide( 'Hello', self::QUESTIONS, 'my-feature' );
		$this->assertSame( Decision_Result::METHOD_TEXT_MODEL, $result->get_method() );
		$this->assertSame( 'text-1', $result->get_model_id() );

		$this->save_model( 'fake-provider', '' );
		$this->assertSame( 'text-1', $this->get_answering_model(), 'Saved provider.' );

		$this->save_model( 'fake-provider', 'gone' );
		$this->assertSame( 'text-1', $this->get_answering_model(), 'Saved model that is gone.' );
	}

	/**
	 * The feature's saved model is used, whatever its kind and whatever is preferred.
	 */
	public function test_saved_model_wins(): void {
		$this->save_model( 'fake-provider', 'decision-2' );
		$this->assertSame( 'decision-2', $this->get_answering_model() );

		$this->save_model( 'fake-provider', 'text-1' );
		$this->assertSame( 'text-1', $this->get_answering_model() );
	}

	/**
	 * Preferences that cannot be used are skipped, and no other decision model is used in their place.
	 */
	public function test_unavailable_preferences_are_skipped(): void {
		$unavailable = array(
			array( 'gone-provider', 'decision-1' ),
			array( 'fake-provider', 'decision-gone' ),
			array( 'fake-provider', 'text-1' ),
		);

		$this->prefer( ...array_merge( $unavailable, array( array( 'fake-provider', 'decision-2' ) ) ) );
		$this->assertSame( 'decision-2', $this->get_answering_model() );

		$this->prefer( ...$unavailable );
		$this->assertSame( 'text-1', $this->get_answering_model() );
	}

	/**
	 * Only preferred models of the saved provider are considered.
	 */
	public function test_saved_provider_is_kept(): void {
		Other_Fake_Provider::add( array( 'text-9' => array( $this, 'answer_with_text' ) ) );

		foreach ( array( '', 'gone' ) as $model ) {
			$this->save_model( 'other-fake-provider', $model );
			$this->assertSame( 'text-9', $this->get_answering_model() );

			$this->save_model( 'fake-provider', $model );
			$this->assertSame( 'decision-1', $this->get_answering_model() );
		}
	}

	/**
	 * Core's filter that turns off prompts also turns off decisions, with either kind of model.
	 *
	 * @dataProvider data_operations
	 *
	 * @param string $model Model ID.
	 */
	public function test_prevent_prompt_filter_applies( string $model ): void {
		add_filter( 'wp_ai_client_prevent_prompt', '__return_true' );
		$this->save_model( 'fake-provider', $model );

		$result = decide( 'Hello', self::QUESTIONS, 'my-feature' );

		$this->assertWPError( $result );
		$this->assertSame( 'wpai_decision_prevented', $result->get_error_code() );
		$this->assertSame( array(), Fake_Provider::$calls );
	}

	/**
	 * A decision is logged once, with its token usage.
	 */
	public function test_decision_is_logged(): void {
		$manager = $this->create_log_manager();
		( new Logging_Event_Listener( $manager ) )->register();

		$this->assertNotWPError( decide( 'Hello', self::QUESTIONS ) );

		$rows = $manager->get_logs()['items'];
		$this->assertCount( 1, $rows );
		$this->assertSame( 'fake-provider:decision', $rows[0]['operation'] );
		$this->assertSame( 'decision-1', $rows[0]['model'] );
		$this->assertSame( 90, $rows[0]['tokens_input'] );
	}

	/**
	 * A source over its monthly limit is blocked and logged, with either kind of model.
	 *
	 * @dataProvider data_operations
	 *
	 * @param string $model     Model ID.
	 * @param string $operation The logged operation.
	 */
	public function test_source_limit_blocks_decisions( string $model, string $operation ): void {
		$manager = $this->create_log_manager();
		$limits  = new Source_Token_Limits();
		$this->log_usage( $manager );
		$limits->set_limit( 'plugin:ai', 1000 );
		( new Source_Limit_Enforcer( new Monthly_Usage( $manager ), $manager, $limits, 80 ) )->register();
		add_filter( 'pre_wp_mail', '__return_true' );
		$this->save_model( 'fake-provider', $model );

		$result = decide( 'Hello', self::QUESTIONS, 'my-feature' );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'monthly AI limit', $result->get_error_message() );
		$this->assertSame( array(), Fake_Provider::$calls );

		$rows = $manager->get_logs( array( 'status' => 'error' ) )['items'];
		$this->assertSame( array( $operation ), wp_list_pluck( $rows, 'operation' ) );
		$this->assertSame( $model, $rows[0]['model'] );
	}

	/**
	 * A decision for another plugin counts towards that plugin, not this one.
	 *
	 * @dataProvider data_operations
	 *
	 * @param string $model     Model ID.
	 * @param string $operation The logged operation when blocked.
	 */
	public function test_decision_is_attributed_to_the_calling_plugin( string $model, string $operation ): void {
		$manager = $this->create_log_manager();
		$limits  = new Source_Token_Limits();
		$this->log_usage( $manager );
		$limits->set_limit( 'plugin:ai', 1000 );
		$limits->set_limit( 'plugin:' . self::OTHER_PLUGIN, 1000 );
		( new Logging_Event_Listener( $manager ) )->register();
		( new Source_Limit_Enforcer( new Monthly_Usage( $manager ), $manager, $limits, 80 ) )->register();
		add_filter( 'pre_wp_mail', '__return_true' );
		$this->save_model( 'fake-provider', $model );
		$decide = $this->create_other_plugin();

		$this->assertNotWPError( $decide( 'Hello', self::QUESTIONS, 'my-feature' ), "This plugin's limit does not apply." );
		$row = $manager->get_logs()['items'][0];
		$this->assertSame( $model, $row['model'] );
		$this->assertSame( self::OTHER_PLUGIN, $row['context']['source']['slug'] );

		$this->log_usage( $manager, self::OTHER_PLUGIN );
		$result = $decide( 'Hello', self::QUESTIONS, 'my-feature' );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'monthly AI limit', $result->get_error_message() );
		$this->assertCount( 1, Fake_Provider::$calls );

		$rows = $manager->get_logs( array( 'status' => 'error' ) )['items'];
		$this->assertSame( array( $operation ), wp_list_pluck( $rows, 'operation' ) );
		$this->assertSame( self::OTHER_PLUGIN, $rows[0]['context']['source']['slug'] );
	}

	/**
	 * Creates a plugin that makes decisions. It is removed after the test.
	 *
	 * @return callable The plugin's function, with the parameters of decide().
	 */
	private function create_other_plugin(): callable {
		$dir = WP_PLUGIN_DIR . '/' . self::OTHER_PLUGIN;
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/plugin.php', '<?php return static function ( ...$args ) { return \WordPress\AI\decide( ...$args ); };' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return require $dir . '/plugin.php';
	}

	/**
	 * Data provider for the kinds of models.
	 *
	 * @return array<string, array{0: string, 1: string}> Cases.
	 */
	public function data_operations(): array {
		return array(
			'decision model' => array( 'decision-1', 'blocked:decision' ),
			'text model'     => array( 'text-1', 'blocked:text_generation' ),
		);
	}

	/**
	 * The site-wide monthly limit blocks decisions when blocking is on.
	 */
	public function test_site_limit_blocks_decisions(): void {
		$manager = $this->create_log_manager();
		$this->log_usage( $manager );
		( new Usage_Limit_Monitor( new Monthly_Usage( $manager ), 1000, 80 ) )->register();

		$this->assertNotWPError( decide( 'Hello', self::QUESTIONS ) );

		add_filter( 'wpai_usage_limit_block_requests', '__return_true' );
		$this->assertWPError( decide( 'Hello', self::QUESTIONS ) );
		$this->assertCount( 1, Fake_Provider::$calls );
	}

	/**
	 * Logs 1,000 tokens used by a plugin.
	 *
	 * @param \WordPress\AI\Logging\AI_Request_Log_Manager $manager The log manager.
	 * @param string                                       $plugin  Optional. Plugin slug. Default this plugin.
	 */
	private function log_usage( AI_Request_Log_Manager $manager, string $plugin = 'ai' ): void {
		$manager->log(
			array(
				'type'         => 'ai_client',
				'operation'    => 'openai:completions',
				'provider'     => 'openai',
				'tokens_input' => 1000,
				'status'       => 'success',
				'context'      => array(
					'source' => array(
						'type' => 'plugin',
						'slug' => $plugin,
					),
				),
			)
		);
		Monthly_Usage::flush();
	}
}
