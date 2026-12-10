<?php
/**
 * Integration tests for the Caller_Identifier class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Connector_Approval
 */

namespace WordPress\AI\Tests\Integration\Includes\Connector_Approval;

use ReflectionMethod;
use WP_UnitTestCase;
use WordPress\AI\Connector_Approval\Caller_Identifier;

/**
 * Caller_Identifier test case.
 *
 * @since 1.0.1
 */
class Caller_IdentifierTest extends WP_UnitTestCase {
	/**
	 * Resolves a synthetic stack with the private Caller_Identifier resolver.
	 *
	 * @since 1.0.1
	 *
	 * @param array<int, array<string, mixed>> $frames         Synthetic stack frames.
	 * @param list<string>                     $infrastructure Extension keys to treat as infrastructure.
	 * @return array{type: string, basename: string, name: string}|null
	 */
	private function resolve_frames( array $frames, array $infrastructure = array() ): ?array {
		$identifier = new Caller_Identifier();
		$resolve    = new ReflectionMethod( Caller_Identifier::class, 'resolve' );
		$resolve->setAccessible( true );

		$result = $resolve->invoke( $identifier, $frames, $infrastructure );

		return is_array( $result ) ? $result : null;
	}

	/**
	 * Tests how the resolver attributes a synthetic stack: infrastructure frames
	 * (request logging, core, Gutenberg's connectors polyfill, and declared
	 * infrastructure plugins and mu-plugins) are skipped, and the deepest
	 * extension frame is the origin.
	 *
	 * Each case resolves a synthetic stack with a fresh identifier and no
	 * global state, so the cases run in one test.
	 *
	 * @since 1.0.1
	 */
	public function test_resolve(): void {
		$bases = array(
			'plugins'    => WP_PLUGIN_DIR,
			'mu-plugins' => WPMU_PLUGIN_DIR,
			'abspath'    => untrailingslashit( ABSPATH ),
		);

		foreach ( $this->stack_cases() as $label => $case ) {
			[ $frames, $infrastructure, $expected ] = $case;

			$stack = array();
			foreach ( $frames as $frame ) {
				$stack[] = array(
					'file' => $bases[ $frame[0] ] . '/' . $frame[1],
					'line' => $frame[2],
				);
			}

			$result = $this->resolve_frames( $stack, $infrastructure );

			if ( null === $expected ) {
				$this->assertNull( $result, "Expected no origin for case: {$label}." );
				continue;
			}

			$this->assertIsArray( $result, "Expected an origin for case: {$label}." );
			foreach ( $expected as $key => $value ) {
				$this->assertSame( $value, $result[ $key ], "Unexpected {$key} for case: {$label}." );
			}
		}
	}

	/**
	 * Cases for test_resolve.
	 *
	 * Frames are given as base directory key, relative path and line;
	 * infrastructure as extension keys; and the expected result as the fields
	 * to compare, or null for no origin.
	 *
	 * @return array<string, array{0: list<array{0: string, 1: string, 2: int}>, 1: list<string>, 2: array<string, string>|null}>
	 */
	private function stack_cases(): array {
		return array(
			'request logging frames are infrastructure' => array(
				array(
					array( 'plugins', 'ai/includes/Logging/Logging_Http_Transporter.php', 85 ),
					array( 'abspath', 'wp-includes/http.php', 612 ),
					array( 'abspath', 'wp-admin/options-connectors.php', 42 ),
				),
				array(),
				null,
			),
			'deepest extension frame is the origin'     => array(
				array(
					array( 'plugins', 'ai/includes/Logging/Logging_Http_Transporter.php', 85 ),
					array( 'plugins', 'ai/includes/Experiments/Title_Generation/Title_Generation.php', 262 ),
					array( 'abspath', 'wp-includes/class-wp-hook.php', 324 ),
					array( 'plugins', 'consumer-plugin/includes/request-ai.php', 38 ),
				),
				array(),
				array(
					'type'     => Caller_Identifier::TYPE_PLUGIN,
					'basename' => 'consumer-plugin',
				),
			),
			'matching directory names in other plugins' => array(
				array(
					array( 'plugins', 'another-plugin/includes/Settings/Options.php', 21 ),
				),
				array(),
				array(
					'type'     => Caller_Identifier::TYPE_PLUGIN,
					'basename' => 'another-plugin',
				),
			),
			// Core validating a connector key is not attributed to the connector's own provider plugin.
			'infrastructure plugin when core validates a key' => array(
				array(
					array( 'plugins', 'ai-provider-for-test/src/Metadata/ModelMetadataDirectory.php', 69 ),
					array( 'abspath', 'wp-includes/php-ai-client/src/Providers/ProviderRegistry.php', 191 ),
					array( 'abspath', 'wp-includes/connectors.php', 613 ),
				),
				array( 'plugin:ai-provider-for-test' ),
				null,
			),
			'consumer calling through an infrastructure plugin' => array(
				array(
					array( 'plugins', 'ai-provider-for-test/src/Models/TextGenerationModel.php', 42 ),
					array( 'plugins', 'consumer-plugin/includes/request-ai.php', 38 ),
				),
				array( 'plugin:ai-provider-for-test' ),
				array( 'basename' => 'consumer-plugin' ),
			),
			'gutenberg connectors polyfill is core'     => array(
				array(
					array( 'plugins', 'gutenberg/lib/compat/wordpress-7.0/default-connectors.php', 411 ),
				),
				array(),
				null,
			),
			'infrastructure mu-plugin'                  => array(
				array(
					array( 'mu-plugins', 'acme-provider.php', 27 ),
					array( 'abspath', 'wp-includes/connectors.php', 613 ),
				),
				array( 'mu-plugin:acme-provider.php' ),
				null,
			),
			'plugin key does not exempt a same-named mu-plugin' => array(
				array(
					array( 'mu-plugins', 'acme-provider/acme-provider.php', 27 ),
				),
				array( 'plugin:acme-provider' ),
				array( 'type' => Caller_Identifier::TYPE_MU_PLUGIN ),
			),
		);
	}

	/**
	 * Test that extension keys use the plugin's directory slug, not its basename.
	 *
	 * @since 1.4.0
	 */
	public function test_extension_key_uses_plugin_directory_slug() {
		$this->assertSame(
			'plugin:ai-provider-for-test',
			Caller_Identifier::extension_key(
				array(
					'type'     => Caller_Identifier::TYPE_PLUGIN,
					'basename' => 'ai-provider-for-test/plugin.php',
					'name'     => 'AI Provider for Test',
				)
			)
		);
		$this->assertSame(
			'theme:acme-theme',
			Caller_Identifier::extension_key(
				array(
					'type'     => Caller_Identifier::TYPE_THEME,
					'basename' => 'acme-theme',
					'name'     => 'Acme',
				)
			)
		);
	}
}
