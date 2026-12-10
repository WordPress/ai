<?php
/**
 * Tests for the AI_Capabilities_Widget class.
 *
 * @package WordPress\AI\Tests\Integration\Dashboard
 */

namespace WordPress\AI\Tests\Integration\Dashboard;

use BadMethodCallException;
use ReflectionProperty;
use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Admin\Dashboard\AI_Capabilities_Widget;
use WordPress\AI\Features\Registry;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;

/**
 * Stub feature for capabilities widget tests.
 *
 * @since 0.8.0
 */
class Capabilities_Test_Feature extends Abstract_Feature {

	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'abilities-explorer';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Abilities Explorer',
			'description' => 'Test abilities explorer',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Stub provider with unavailable model metadata for capabilities widget tests.
 *
 * @since 1.0.1
 */
final class Capabilities_Unavailable_Test_Provider {

	/**
	 * Returns stub provider metadata.
	 *
	 * @since 1.0.1
	 */
	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata(
			'test-provider',
			'Test Provider',
			ProviderTypeEnum::cloud(),
			'https://example.com'
		);
	}

	/**
	 * Simulates a provider whose model metadata is unavailable.
	 *
	 * @since 1.0.1
	 *
	 * @throws \BadMethodCallException Always thrown for this stub.
	 */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client provider API.
	public static function modelMetadataDirectory(): void {
		throw new BadMethodCallException( 'Model metadata unavailable.' );
	}
}

/**
 * Stub provider with available model metadata for capabilities widget tests.
 *
 * @since 1.0.1
 */
final class Capabilities_Available_Test_Provider {

	/**
	 * Returns stub provider metadata.
	 *
	 * @since 1.0.1
	 */
	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata(
			'test-provider',
			'Test Provider',
			ProviderTypeEnum::cloud(),
			'https://example.com'
		);
	}

	/**
	 * Returns stub model metadata directory.
	 *
	 * @since 1.0.1
	 */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client provider API.
	public static function modelMetadataDirectory(): Capabilities_Test_Model_Metadata_Directory {
		return new Capabilities_Test_Model_Metadata_Directory();
	}
}

/**
 * Stub model metadata directory for capabilities widget tests.
 *
 * @since 1.0.1
 */
final class Capabilities_Test_Model_Metadata_Directory {

	/**
	 * Lists stub model metadata.
	 *
	 * @since 1.0.1
	 *
	 * @return array<int, \WordPress\AI\Tests\Integration\Dashboard\Capabilities_Test_Model_Metadata>
	 */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client model metadata directory API.
	public function listModelMetadata(): array {
		return array( new Capabilities_Test_Model_Metadata() );
	}
}

/**
 * Stub model metadata for capabilities widget tests.
 *
 * @since 1.0.1
 */
final class Capabilities_Test_Model_Metadata {

	/**
	 * Gets supported capabilities.
	 *
	 * @since 1.0.1
	 *
	 * @return array<int, object{value:string}>
	 */
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the AI client model metadata API.
	public function getSupportedCapabilities(): array {
		return array(
			(object) array(
				'value' => CapabilityEnum::TEXT_GENERATION,
			),
		);
	}
}

/**
 * AI_Capabilities_Widget test case.
 *
 * @since 0.8.0
 */
class AI_Capabilities_WidgetTest extends WP_UnitTestCase {

	/**
	 * Stub provider ID.
	 *
	 * @since 1.0.1
	 *
	 * @var string
	 */
	private const TEST_PROVIDER_ID = 'wpai_capabilities_test_provider';

	/**
	 * Original AI client provider registry map.
	 *
	 * @since 1.0.1
	 *
	 * @var array<string, string>|null
	 */
	private ?array $original_registered_providers = null;

	/**
	 * Tear down after each test.
	 *
	 * @since 0.8.0
	 */
	public function tearDown(): void {
		delete_option( 'wpai_feature_abilities-explorer_enabled' );
		$this->restore_registered_providers();
		parent::tearDown();
	}

	/**
	 * Renders the widget and returns its output.
	 *
	 * @since 0.8.0
	 *
	 * @param \WordPress\AI\Features\Registry $registry Feature registry.
	 * @return string
	 */
	private function render_widget( Registry $registry ): string {
		$widget = new AI_Capabilities_Widget( $registry );

		ob_start();
		$widget->render();
		return (string) ob_get_clean();
	}

	/**
	 * Tests that the widget renders the wrapper div and, when the abilities API
	 * is available, the abilities summary stat cards.
	 *
	 * @since 0.8.0
	 */
	public function test_render_outputs_wrapper_and_stat_cards() {
		$output = $this->render_widget( new Registry() );

		$this->assertStringContainsString(
			'ai-dashboard-capabilities',
			$output,
			'Should render the capabilities wrapper div'
		);

		if ( ! function_exists( 'wp_get_abilities' ) ) {
			$this->markTestSkipped( 'WordPress Abilities API not available.' );
		}

		$this->assertStringContainsString(
			'ai-dashboard-capabilities__stat-card',
			$output,
			'Should render stat cards'
		);
		$this->assertStringContainsString( 'Total Abilities', $output );
		$this->assertStringContainsString( 'Core', $output );
		$this->assertStringContainsString( 'Plugins', $output );
		$this->assertStringContainsString( 'Theme', $output );
	}

	/**
	 * Tests that the Abilities Explorer link is hidden when the feature is
	 * disabled and shown when it is enabled.
	 *
	 * @since 0.8.0
	 */
	public function test_abilities_explorer_link_follows_feature_state() {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			$this->markTestSkipped( 'WordPress Abilities API not available.' );
		}

		$this->assertStringNotContainsString(
			'ai-abilities-explorer',
			$this->render_widget( $this->make_abilities_explorer_registry() ),
			'Should not link to Abilities Explorer when disabled'
		);

		update_option( 'wpai_feature_abilities-explorer_enabled', true );

		// Abstract_Feature::is_enabled() caches per instance, so the enabled
		// state needs a fresh feature rather than the one rendered above.
		$this->assertStringContainsString(
			'ai-abilities-explorer',
			$this->render_widget( $this->make_abilities_explorer_registry() ),
			'Should link to Abilities Explorer'
		);
	}

	/**
	 * Builds a registry holding a new Abilities Explorer stub feature.
	 *
	 * @since 1.6.0
	 *
	 * @return \WordPress\AI\Features\Registry
	 */
	private function make_abilities_explorer_registry(): Registry {
		$registry = new Registry();
		$registry->register_feature( new Capabilities_Test_Feature() );
		return $registry;
	}

	/**
	 * Tests that the provider capabilities section renders for a provider with
	 * model metadata, and is hidden when no provider row can render.
	 *
	 * @since 0.8.0
	 */
	public function test_render_provider_capabilities() {
		if ( ! class_exists( AiClient::class ) ) {
			$this->markTestSkipped( 'AiClient not available.' );
		}

		$this->replace_registered_providers(
			array(
				self::TEST_PROVIDER_ID => Capabilities_Available_Test_Provider::class,
			)
		);

		$output = $this->render_widget( new Registry() );

		$this->assertStringContainsString(
			'Provider Capabilities',
			$output,
			'Should render the Provider Capabilities heading'
		);
		$this->assertStringContainsString(
			'ai-dashboard-capabilities__cap-tag',
			$output,
			'Should render capability tags'
		);

		$this->replace_registered_providers(
			array(
				self::TEST_PROVIDER_ID => Capabilities_Unavailable_Test_Provider::class,
			)
		);

		$output = $this->render_widget( new Registry() );

		$this->assertStringNotContainsString(
			'Provider Capabilities',
			$output,
			'Should not render an empty Provider Capabilities section.'
		);
		$this->assertStringNotContainsString(
			'ai-dashboard-capabilities__providers',
			$output,
			'Should not render an empty providers container.'
		);
	}

	/**
	 * Tests that capability labels are human-readable.
	 *
	 * @since 0.8.0
	 */
	public function test_capability_labels_are_human_readable() {
		if ( ! class_exists( AiClient::class ) ) {
			$this->markTestSkipped( 'AiClient not available.' );
		}

		$registry     = AiClient::defaultRegistry();
		$provider_ids = $registry->getRegisteredProviderIds();

		if ( empty( $provider_ids ) ) {
			$this->markTestSkipped( 'No AI providers registered.' );
		}

		$registry = new Registry();
		$widget   = new AI_Capabilities_Widget( $registry );

		ob_start();
		$widget->render();
		$output = ob_get_clean();

		// Should contain human-readable labels, not raw enum values.
		$this->assertStringNotContainsString(
			'text_generation',
			$output,
			'Should not show raw enum values'
		);
	}

	/**
	 * Replaces registered providers in the AI client registry for a test.
	 *
	 * @since 1.0.1
	 *
	 * @param array<string, string> $providers Registered provider IDs to class names.
	 */
	private function replace_registered_providers( array $providers ): void {
		$property = $this->get_registered_providers_property();

		if ( null === $this->original_registered_providers ) {
			$this->original_registered_providers = (array) $property->getValue( AiClient::defaultRegistry() );
		}

		$property->setValue( AiClient::defaultRegistry(), $providers );
	}

	/**
	 * Restores registered providers in the AI client registry.
	 *
	 * @since 1.0.1
	 */
	private function restore_registered_providers(): void {
		if ( null === $this->original_registered_providers || ! class_exists( AiClient::class ) ) {
			return;
		}

		$this->get_registered_providers_property()->setValue(
			AiClient::defaultRegistry(),
			$this->original_registered_providers
		);
		$this->original_registered_providers = null;
	}

	/**
	 * Returns the registered providers registry property.
	 *
	 * @since 1.0.1
	 */
	private function get_registered_providers_property(): ReflectionProperty {
		$property = new ReflectionProperty( AiClient::defaultRegistry(), 'registeredIdsToClassNames' );
		$property->setAccessible( true );
		return $property;
	}
}
