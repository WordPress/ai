<?php
/**
 * Integration tests for the plugin consuming the `wordpress/abilities` package.
 *
 * Covers what the plugin itself decides: which package abilities the Custom
 * Abilities experiment registers, the version it hands the package loader, and
 * its own filters. The package's behavior is covered by the package's suite.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities;

use ReflectionProperty;
use WP_Abilities_Registry;
use WP_Ability_Categories_Registry;
use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Gated_Ability;
use WordPress\AI\Experiments\Custom_Abilities\Custom_Abilities;
use WordPress\Abilities\Manifest;
use WordPress\Abilities\Registrar;
use WordPress\Abilities\Support\Features;

/**
 * A third-party gated ability, added through the `wpai_gated_abilities`
 * filter, that needs core objects exposed to the Abilities API.
 *
 * @since x.x.x
 */
final class Test_Consumption_Exposure_Gated_Ability extends Abstract_Gated_Ability {
	/**
	 * {@inheritDoc}
	 */
	public function requires_core_object_exposure(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * A third-party gated ability, added through the `wpai_gated_abilities`
 * filter, that does not need core-object exposure.
 *
 * @since x.x.x
 */
final class Test_Consumption_Simple_Gated_Ability extends Abstract_Gated_Ability {
	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action(
			'wp_abilities_api_init',
			static function (): void {
				if ( wp_has_ability( 'my-plugin/simple-fixture' ) ) {
					return;
				}

				wp_register_ability(
					'my-plugin/simple-fixture',
					array(
						'label'               => 'Third-party simple fixture',
						'description'         => 'Added through the wpai_gated_abilities filter.',
						'category'            => 'site',
						'execute_callback'    => static function () {
							return array( 'ok' => true );
						},
						'permission_callback' => static function (): bool {
							return current_user_can( 'read' );
						},
						'meta'                => array(
							'my-plugin' => true,
						),
					)
				);
			}
		);
	}
}

/**
 * Consumption test case for the Composer-bundled `wordpress/abilities` package.
 *
 * The abilities registry boots once per process and exposes no reset, so each
 * test opens its own registration window: the registry singletons and the
 * Registrar's static bookkeeping are reset through reflection, the experiment's
 * register() runs in an `init` context, and the registry boot fires the hooks.
 *
 * @since x.x.x
 */
class WordpressAbilitiesConsumptionTest extends WP_UnitTestCase {

	/**
	 * Every ability the package manifest (v0.2.0) ships.
	 *
	 * @var list<string>
	 */
	private const PACKAGE_ABILITIES = array(
		'core/get-site-info',
		'core/get-user-info',
		'core/get-environment-info',
		'core/content-query',
		'core/settings-get',
		'core/users-query',
		'core-experimental/content-create',
		'core-experimental/content-update',
		'core-experimental/content-delete',
		'core-experimental/media-query',
		'core-experimental/media-upload',
		'core-experimental/media-update',
		'core-experimental/media-delete',
		'core-experimental/settings-update',
		'core-experimental/user-create',
		'core-experimental/user-update',
		'core-experimental/user-delete',
		'core-experimental/terms-query',
		'core-experimental/term-create',
		'core-experimental/term-update',
		'core-experimental/term-delete',
	);

	/**
	 * The plugin-owned abilities the gated registry keeps after the migration.
	 *
	 * @var list<string>
	 */
	private const PLUGIN_GATED_ABILITIES = array(
		'ai/get-post-terms',
	);

	/**
	 * Tears down test case.
	 *
	 * Leaves a fresh registration window for whichever test runs next. The
	 * hooks queued by the test are restored by the parent.
	 *
	 * @since x.x.x
	 */
	public function tearDown(): void {
		$this->reset_registrations();
		$this->open_fresh_windows();

		delete_option( 'wpai_feature_custom-abilities_enabled' );
		parent::tearDown();
	}

	/**
	 * Tests the experiment registers exactly the package abilities listed here.
	 *
	 * The list is deliberately hard-coded. The experiment registers the whole
	 * package manifest, including abilities that write and delete, so a package
	 * update that adds or renames an ability must fail here and be reviewed
	 * (and the experiment's description and docs updated) before it ships.
	 *
	 * @since x.x.x
	 */
	public function test_experiment_registers_exactly_the_reviewed_package_abilities(): void {
		$this->boot_with_experiment();

		$reviewed = self::PACKAGE_ABILITIES;
		$shipped  = Manifest::names();
		sort( $reviewed );
		sort( $shipped );

		$this->assertSame( $reviewed, $shipped, 'The package manifest changed. Review the new set, then update this list and the experiment docs.' );

		foreach ( array_merge( self::PACKAGE_ABILITIES, self::PLUGIN_GATED_ABILITIES ) as $name ) {
			$this->assertTrue( wp_has_ability( $name ), "$name is not registered." );
		}
	}

	/**
	 * Tests the version handed to the package loader in ai.php matches the
	 * bundled package.
	 *
	 * The loader picks the newest registered copy across plugins by that
	 * version string, which is maintained by hand beside the Composer pin.
	 * The registration is read from the loader's internal state because the
	 * test bootstrap serves the classes through Composer's autoloader, so the
	 * loader never arbitrates here.
	 *
	 * @since x.x.x
	 */
	public function test_loader_is_given_the_bundled_package_version(): void {
		$registered = array();
		foreach ( _wordpress_abilities_state( 'candidates-get' ) as $candidate ) {
			if ( 0 === strpos( $candidate['src'], WPAI_PLUGIN_DIR ) ) {
				$registered[] = $candidate['version'];
			}
		}

		$this->assertSame( array( Manifest::VERSION ), $registered );
	}

	/**
	 * Tests the wpai_register_wordpress_abilities opt-out skips the package
	 * while the plugin's gated abilities still register.
	 *
	 * @since x.x.x
	 */
	public function test_register_filter_opt_out_skips_package_keeps_plugin_abilities(): void {
		$this->reset_registrations();
		$this->open_fresh_windows();

		$callback = static function (): bool {
			return false;
		};
		add_filter( 'wpai_register_wordpress_abilities', $callback );

		try {
			$this->register_experiment_only();
			$this->boot_registry();
		} finally {
			remove_filter( 'wpai_register_wordpress_abilities', $callback );
		}

		foreach ( self::PACKAGE_ABILITIES as $name ) {
			$this->assertFalse( wp_has_ability( $name ), "$name must not register with the package registration filtered off." );
		}

		foreach ( self::PLUGIN_GATED_ABILITIES as $name ) {
			$this->assertTrue( wp_has_ability( $name ), "$name must still register while the package registration is skipped." );
		}
	}

	/**
	 * Tests the wpai_wordpress_abilities_args filter's Registrar selection
	 * policy removes a chosen package ability.
	 *
	 * @since x.x.x
	 */
	public function test_args_filter_removes_a_chosen_ability(): void {
		$this->reset_registrations();
		$this->open_fresh_windows();

		$callback = static function (): array {
			return array(
				'filter' => static function ( string $name, array $entry ): bool {
					return 'core-experimental/media-query' !== $name;
				},
			);
		};
		add_filter( 'wpai_wordpress_abilities_args', $callback );

		try {
			$this->boot_with_experiment();
		} finally {
			remove_filter( 'wpai_wordpress_abilities_args', $callback );
		}

		$this->assertFalse( wp_has_ability( 'core-experimental/media-query' ), 'The filtered-out ability must not register.' );
		$this->assertTrue( wp_has_ability( 'core-experimental/media-upload' ), 'Its siblings must register.' );
		$this->assertTrue( wp_has_ability( 'core/content-query' ), 'The core trio must register.' );
	}

	/**
	 * Tests a third-party gated ability added via wpai_gated_abilities still
	 * registers alongside the package set.
	 *
	 * @since x.x.x
	 */
	public function test_third_party_gated_ability_registers_alongside_the_package(): void {
		$this->reset_registrations();
		$this->open_fresh_windows();

		$callback = static function ( array $classes ): array {
			$classes[] = Test_Consumption_Simple_Gated_Ability::class;
			return $classes;
		};
		add_filter( 'wpai_gated_abilities', $callback );

		try {
			$this->boot_with_experiment();
		} finally {
			remove_filter( 'wpai_gated_abilities', $callback );
		}

		$this->assertTrue( wp_has_ability( 'my-plugin/simple-fixture' ), 'The third-party gated ability must register.' );
		$this->assertSame( true, wp_get_ability( 'my-plugin/simple-fixture' )->get_meta()['my-plugin'] ?? null );
		foreach ( self::PACKAGE_ABILITIES as $name ) {
			$this->assertTrue( wp_has_ability( $name ), "$name is not registered." );
		}
	}

	/**
	 * Tests a third-party gated ability that asks for core-object exposure
	 * gets the package polyfills, even with the package abilities filtered off.
	 *
	 * The polyfill files load once per process, so the load is observed on the
	 * package's own record of it, cleared for the test and restored after.
	 *
	 * @since x.x.x
	 */
	public function test_third_party_exposure_need_loads_the_package_polyfills(): void {
		$loaded = new ReflectionProperty( Features::class, 'loaded' );
		$loaded->setAccessible( true );
		$original = $loaded->getValue();
		$loaded->setValue( null, array() );

		$gated = static function ( array $classes ): array {
			$classes[] = Test_Consumption_Exposure_Gated_Ability::class;
			return $classes;
		};
		add_filter( 'wpai_gated_abilities', $gated );
		add_filter( 'wpai_register_wordpress_abilities', '__return_false' );

		try {
			$this->register_experiment_only();
			$requested = array_keys( $loaded->getValue() );
		} finally {
			$loaded->setValue( null, $original );
		}

		$this->assertSame( array( 'show_in_abilities', 'setting_show_in_abilities' ), $requested );
	}

	/**
	 * Enables the Custom Abilities experiment and runs its registration flow
	 * in a fresh window: experiment gates on, hooks queued, the registry
	 * booted, everything settled.
	 *
	 * @since x.x.x
	 */
	private function boot_with_experiment(): void {
		$this->reset_registrations();
		$this->open_fresh_windows();
		$this->register_experiment_only();
		$this->boot_registry();
	}

	/**
	 * Enables the experiment and calls its register() in the production-like
	 * `init` context (the feature Loader's init:15 window), only.
	 *
	 * The registry is not booted here; the queued hooks register when a boot
	 * fires the actions.
	 *
	 * @since x.x.x
	 */
	private function register_experiment_only(): void {
		update_option( 'wpai_feature_custom-abilities_enabled', true );

		global $wp_current_filter;
		$wp_current_filter[] = 'init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the production feature-loader context.

		try {
			( new Custom_Abilities() )->register();
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/**
	 * Boots the abilities registry, which fires the categories action and then
	 * the abilities action exactly once — the production boot the queued
	 * registrations ride on.
	 *
	 * @since x.x.x
	 */
	private function boot_registry(): void {
		WP_Abilities_Registry::get_instance();
	}

	/**
	 * Resets the Registrar's static registration bookkeeping.
	 *
	 * The Registrar's statics are process-wide: a fresh registration window
	 * needs them cleared, as the package's own RegistrarTest does. Only test
	 * code may reopen a registration window.
	 *
	 * @since x.x.x
	 */
	private function reset_registrations(): void {
		$hooked                  = new ReflectionProperty( Registrar::class, 'hooked' );
		$categories_hooked       = new ReflectionProperty( Registrar::class, 'categories_hooked' );
		$preload_hooked          = new ReflectionProperty( Registrar::class, 'preload_hooked' );
		$registered              = new ReflectionProperty( Registrar::class, 'registered' );
		$deferred                = new ReflectionProperty( Registrar::class, 'deferred' );
		$preloads                = new ReflectionProperty( Registrar::class, 'preloads' );
		// PHP 7.4/8.0 still require an explicit accessibility grant for
		// private (static) properties; on 8.1+ this is a no-op.
		$hooked->setAccessible( true );
		$categories_hooked->setAccessible( true );
		$preload_hooked->setAccessible( true );
		$registered->setAccessible( true );
		$deferred->setAccessible( true );
		$preloads->setAccessible( true );
		$hooked->setValue( null, false );
		$categories_hooked->setValue( null, false );
		$preload_hooked->setValue( null, false );
		$registered->setValue( null, array() );
		$deferred->setValue( null, array() );
		$preloads->setValue( null, array() );

	}

	/**
	 * Opens fresh registration windows: registry singletons reset, fired-action
	 * counters cleared.
	 *
	 * Mirrors the package's own RegistrarTest window replay; only test code may
	 * reopen a registration window.
	 *
	 * @since x.x.x
	 */
	private function open_fresh_windows(): void {
		$instance = new ReflectionProperty( WP_Abilities_Registry::class, 'instance' );
		// PHP 7.4/8.0 still require an explicit accessibility grant for
		// private (static) properties; on 8.1+ this is a no-op.
		$instance->setAccessible( true );
		$instance->setValue( null, null );

		$categories_instance = new ReflectionProperty( WP_Ability_Categories_Registry::class, 'instance' );
		$categories_instance->setAccessible( true );
		$categories_instance->setValue( null, null );

		$GLOBALS['wp_actions']['wp_abilities_api_init']            = 0;
		$GLOBALS['wp_actions']['wp_abilities_api_categories_init'] = 0;
	}
}
