<?php
/**
 * Integration tests for the gated abilities registry.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities\Gated
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities\Gated;

use RuntimeException;
use WP_UnitTestCase;
use WordPress\AI\Abilities\Gated\Gated_Abilities;
use WordPress\AI\Abilities\Gated\Post_Utilities;
use WordPress\AI\Abstracts\Abstract_Gated_Ability;

/**
 * A valid gated ability used to exercise the registry filter.
 *
 * @since 1.3.0
 */
final class Test_Valid_Gated_Ability extends Abstract_Gated_Ability {
	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * A gated ability whose constructor throws, used to exercise the registry's
 * instantiation guard.
 *
 * @since 1.3.0
 */
final class Test_Throwing_Gated_Ability extends Abstract_Gated_Ability {
	/**
	 * Throws on construction.
	 *
	 * @throws \RuntimeException Always.
	 */
	public function __construct() {
		throw new RuntimeException( 'Cannot instantiate.' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Gated_Abilities registry test case.
 *
 * @since 1.3.0
 */
class Gated_AbilitiesTest extends WP_UnitTestCase {

	/**
	 * Returns the classes get_all() instantiates while the given wpai_gated_abilities filter is hooked.
	 *
	 * @param callable $callback Filter callback.
	 * @return array<string> The instantiated classes.
	 */
	private function get_all_classes_with_filter( callable $callback ): array {
		add_filter( 'wpai_gated_abilities', $callback );
		$classes = array_map( 'get_class', Gated_Abilities::get_all() );
		remove_filter( 'wpai_gated_abilities', $callback );

		return $classes;
	}

	/**
	 * Tests that get_all() returns the default gated ability instances, with the expected core-object-exposure need.
	 *
	 * @since 1.3.0
	 */
	public function test_get_all_returns_default_gated_abilities(): void {
		$abilities = Gated_Abilities::get_all();

		$this->assertCount( 1, $abilities, 'There should be one default gated ability.' );

		$exposure = array();
		foreach ( $abilities as $ability ) {
			$this->assertInstanceOf( Abstract_Gated_Ability::class, $ability, 'Each ability should be a gated ability.' );
			$exposure[ get_class( $ability ) ] = $ability->requires_core_object_exposure();
		}

		$this->assertContains( Post_Utilities::class, array_map( 'get_class', $abilities ), 'Post utilities should be a default gated ability.' );
		$this->assertFalse( $exposure[ Post_Utilities::class ], 'post utilities do not depend on core-object exposure.' );
	}

	/**
	 * Tests that the wpai_gated_abilities filter can add and remove plugin-local gated abilities,
	 * and that duplicate classes are only instantiated once.
	 *
	 * The filter can no longer remove or replace the core-facing package abilities — there are
	 * no package classes in the registry anymore.
	 *
	 * @since 1.3.0
	 */
	public function test_filter_can_add_remove_and_dedupe_gated_abilities(): void {
		$classes = $this->get_all_classes_with_filter(
			static function ( array $classes ): array {
				$classes[] = Test_Valid_Gated_Ability::class;
				return $classes;
			}
		);
		$this->assertContains( Test_Valid_Gated_Ability::class, $classes, 'The filter should add a gated ability.' );
		$this->assertCount( 2, $classes, 'The added ability should be in addition to the default.' );

		$classes = $this->get_all_classes_with_filter(
			static function ( array $classes ): array {
				return array_values(
					array_filter(
						$classes,
						static fn( string $class ): bool => Post_Utilities::class !== $class
					)
				);
			}
		);
		$this->assertNotContains( Post_Utilities::class, $classes, 'The filter should remove a gated ability.' );
		$this->assertCount( 0, $classes, 'No abilities should remain after removal.' );

		$classes = $this->get_all_classes_with_filter(
			static function ( array $classes ): array {
				$classes[] = Post_Utilities::class;
				return $classes;
			}
		);
		$this->assertCount( 1, $classes, 'Duplicate classes should be instantiated once.' );
		$this->assertCount( 1, array_keys( $classes, Post_Utilities::class, true ), 'Post utilities should appear once.' );
	}

	/**
	 * Tests that invalid entries are skipped: non-strings, classes not extending Abstract_Gated_Ability,
	 * and abilities which fail to instantiate.
	 *
	 * @dataProvider data_invalid_entries
	 *
	 * @since 1.3.0
	 *
	 * @param mixed $entry The invalid entry.
	 */
	public function test_get_all_skips_invalid_entries( $entry ): void {
		$this->setExpectedIncorrectUsage( 'WordPress\AI\Abilities\Gated\Gated_Abilities::get_all' );

		$callback = static function () use ( $entry ): array {
			return array( $entry );
		};

		add_filter( 'wpai_gated_abilities', $callback );
		$abilities = Gated_Abilities::get_all();
		remove_filter( 'wpai_gated_abilities', $callback );

		$this->assertSame( array(), $abilities );
	}

	/**
	 * Data provider for test_get_all_skips_invalid_entries().
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function data_invalid_entries(): array {
		return array(
			'non-string entry'     => array( 123 ),
			'not a gated ability'  => array( \stdClass::class ),
			'uninstantiable class' => array( Test_Throwing_Gated_Ability::class ),
		);
	}
}
