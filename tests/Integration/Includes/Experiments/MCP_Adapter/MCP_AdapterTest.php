<?php
/**
 * Integration tests for the MCP_Adapter experiment class.
 *
 * @package WordPress\AI\Tests\Integration\Experiments\MCP_Adapter
 */

namespace WordPress\AI\Tests\Integration\Experiments\MCP_Adapter;

use WP_UnitTestCase;
use WordPress\AI\Abilities\AI_Workspace\Ask_User;
use WordPress\AI\Abilities\AI_Workspace\Propose_Drafts;
use WordPress\AI\Abilities\AI_Workspace\Propose_Post_Changes;
use WordPress\AI\Abilities\AI_Workspace\Propose_Site_Identity;
use WordPress\AI\Abilities\AI_Workspace\Propose_Template;
use WordPress\AI\Experiments\Experiment_Category;
use WordPress\AI\Experiments\MCP_Adapter\Exposure_Overrides;
use WordPress\AI\Experiments\MCP_Adapter\MCP_Adapter;
use WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures\Workspace_Tools;

require_once __DIR__ . '/Class_Ability_Fixture.php';

/**
 * MCP_Adapter experiment test case.
 */
class MCP_AdapterTest extends WP_UnitTestCase {
	/**
	 * Experiment under test.
	 *
	 * @var \WordPress\AI\Experiments\MCP_Adapter\MCP_Adapter
	 */
	private MCP_Adapter $experiment;

	/**
	 * {@inheritDoc}
	 */
	public function setUp(): void {
		parent::setUp();
		$this->experiment = new MCP_Adapter();
	}

	/**
	 * {@inheritDoc}
	 */
	public function tearDown(): void {
		$this->reset_exposure_state();
		remove_all_filters( 'wp_register_ability_args' );

		$post = get_post_type_object( 'post' );
		if ( $post && ! property_exists( \WP_Post_Type::class, 'show_in_abilities' ) ) {
			unset( $post->show_in_abilities );
		}
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Clears saved overrides, stashed registration defaults and test abilities, so one test
	 * can register the same ability under several scenarios.
	 */
	private function reset_exposure_state(): void {
		delete_option( Exposure_Overrides::OPTION_NAME );
		$defaults = new \ReflectionProperty( Exposure_Overrides::class, 'registration_defaults' );
		$defaults->setAccessible( true );
		$defaults->setValue( null, array() );

		foreach ( array( 'ai-test/mcp-exposure', 'ai/mcp-test-class', 'ai/mcp-test-deprecated', Propose_Drafts::ABILITY, Propose_Template::ABILITY, Propose_Post_Changes::ABILITY, Propose_Site_Identity::ABILITY, Ask_User::ABILITY ) as $name ) {
			if ( ! wp_has_ability( $name ) ) {
				continue;
			}

			wp_unregister_ability( $name );
		}
	}

	/**
	 * Registers a test ability with the given meta.
	 *
	 * @param array<string, mixed> $meta Ability meta.
	 * @param string               $name Ability name.
	 */
	private function register_test_ability( array $meta = array(), string $name = 'ai-test/mcp-exposure' ): void {
		global $wp_current_filter;

		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.

		try {
			wp_register_ability(
				$name,
				array(
					'label'               => 'MCP exposure test ability',
					'description'         => 'Test ability for MCP exposure overrides.',
					'category'            => WPAI_DEFAULT_ABILITY_CATEGORY,
					'execute_callback'    => '__return_true',
					'permission_callback' => '__return_true',
					'meta'                => $meta,
				)
			);
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/**
	 * Tests the experiment id and metadata, that register() hooks the exposure filter and
	 * REST routes, and that the admin menu page is registered for admins.
	 */
	public function test_experiment_metadata_and_registration(): void {
		// Tests the experiment id.
		$this->assertSame( 'mcp-adapter', MCP_Adapter::get_id() );

		// Tests the experiment metadata.
		$this->assertNotEmpty( $this->experiment->get_label() );
		$this->assertNotEmpty( $this->experiment->get_description() );
		$this->assertSame( Experiment_Category::ADMIN, $this->experiment->get_category() );

		// Tests that register() hooks the exposure filter and REST routes.
		$this->experiment->register();

		$this->assertNotFalse(
			has_filter( 'wp_register_ability_args', array( Exposure_Overrides::class, 'filter_ability_args' ) ),
			'Should hook wp_register_ability_args to apply exposure overrides.'
		);
		$this->assertNotFalse(
			has_action( 'rest_api_init', array( $this->experiment, 'register_rest_routes' ) ),
			'Should register REST routes.'
		);

		// Tests that the admin menu page is registered for admins.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->experiment->register();
		do_action( 'admin_menu' );

		$this->assertNotEmpty(
			menu_page_url( 'ai-mcp-access', false ),
			'MCP Access admin page should be registered under Tools.'
		);
	}

	/**
	 * Tests that a saved override hides an otherwise public ability (stashing the
	 * registration-time default) or exposes a private one, that abilities without an override
	 * keep their meta untouched, and that stored overrides for the adapter's own abilities
	 * are ignored.
	 */
	public function test_overrides_apply_to_registered_abilities(): void {
		// Tests that a saved override hides an otherwise public ability.
		update_option( Exposure_Overrides::OPTION_NAME, array( 'ai-test/mcp-exposure' => false ) );
		$this->experiment->register();

		$this->register_test_ability( array( 'public' => true ) );

		$ability = wp_get_ability( 'ai-test/mcp-exposure' );
		$meta    = $ability->get_meta();

		$this->assertFalse( $meta['mcp']['public'], 'Override should force meta.mcp.public to false.' );
		$this->assertTrue(
			Exposure_Overrides::get_registration_default( 'ai-test/mcp-exposure' ),
			'The pre-override exposure default should be recoverable.'
		);

		$this->reset_exposure_state();

		// Tests that a saved override exposes an otherwise private ability.
		update_option( Exposure_Overrides::OPTION_NAME, array( 'ai-test/mcp-exposure' => true ) );
		$this->experiment->register();

		$this->register_test_ability();

		$ability = wp_get_ability( 'ai-test/mcp-exposure' );
		$meta    = $ability->get_meta();

		$this->assertTrue( $meta['mcp']['public'], 'Override should force meta.mcp.public to true.' );

		$this->reset_exposure_state();

		// Tests that abilities without an override keep their meta untouched.
		$this->experiment->register();

		$this->register_test_ability( array( 'public' => true ) );

		$ability = wp_get_ability( 'ai-test/mcp-exposure' );
		$meta    = $ability->get_meta();

		$this->assertArrayNotHasKey( 'mcp', $meta, 'Without an override the mcp meta key should not be injected.' );

		$this->reset_exposure_state();

		// Tests that stored overrides for the adapter's own abilities are ignored.
		update_option( Exposure_Overrides::OPTION_NAME, array( 'mcp-adapter/discover-abilities' => false ) );

		$this->assertSame(
			array(),
			Exposure_Overrides::get_overrides(),
			'Stale overrides for the adapter namespace must never be applied.'
		);
	}

	/**
	 * Tests that the plugin's own abilities are exposed by default while the experiment is on,
	 * that an override reaches abilities registered through ability_class, and that a
	 * deprecated ability is never exposed, even with an override.
	 */
	public function test_plugin_and_class_based_abilities(): void {
		// Tests that the plugin's own abilities are exposed by default while the experiment is on.
		$this->experiment->register();

		Class_Ability_Fixture::register( 'ai/mcp-test-class' );

		$meta = wp_get_ability( 'ai/mcp-test-class' )->get_meta();

		$this->assertTrue( $meta['mcp']['public'], 'AI plugin abilities should be exposed by default.' );
		$this->assertTrue( Exposure_Overrides::get_registration_default( 'ai/mcp-test-class' ) );

		$this->reset_exposure_state();

		// Tests that an override reaches abilities registered through ability_class.
		update_option( Exposure_Overrides::OPTION_NAME, array( 'ai/mcp-test-class' => false ) );
		$this->experiment->register();

		Class_Ability_Fixture::register(
			'ai/mcp-test-class',
			array(
				'mcp' => array(
					'public' => true,
					'type'   => 'tool',
				),
			)
		);

		$meta = wp_get_ability( 'ai/mcp-test-class' )->get_meta();

		$this->assertFalse( $meta['mcp']['public'], 'The override must reach abilities that declare meta in their class.' );
		$this->assertSame( 'tool', $meta['mcp']['type'], 'Other mcp meta keys declared by the class must survive.' );
		$this->assertTrue( Exposure_Overrides::get_registration_default( 'ai/mcp-test-class' ), 'The screen must report the exposed default, not the overridden value.' );

		$this->reset_exposure_state();

		// Tests that a deprecated ability is never exposed, even with an override.
		update_option( Exposure_Overrides::OPTION_NAME, array( 'ai/mcp-test-deprecated' => true ) );
		$this->experiment->register();

		$this->register_test_ability(
			array(
				'public'     => true,
				'deprecated' => array(
					'since'       => '1.4.0',
					'replacement' => 'ai/mcp-test-class',
				),
			),
			'ai/mcp-test-deprecated'
		);

		$meta = wp_get_ability( 'ai/mcp-test-deprecated' )->get_meta();

		$this->assertFalse( $meta['mcp']['public'], 'Deprecated aliases duplicate their replacement and must stay hidden.' );
	}

	/**
	 * Registers the workspace-only abilities as the workspace experiment would.
	 */
	private function register_workspace_only_abilities(): void {
		global $wp_current_filter;

		// The proposal ability registers only while a post type is exposed to abilities.
		get_post_type_object( 'post' )->show_in_abilities = true;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$wp_current_filter[] = 'wp_abilities_api_categories_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			( new Propose_Drafts() )->register_category();
		} finally {
			array_pop( $wp_current_filter );
		}

		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Faking the action context to register within it.
		try {
			Workspace_Tools::register( new Propose_Drafts() );
			Workspace_Tools::register( new Propose_Template() );
			Workspace_Tools::register( new Propose_Post_Changes() );
			Workspace_Tools::register( new Propose_Site_Identity() );
			Workspace_Tools::register( new Ask_User() );
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/**
	 * Tests that the abilities which only work inside a workspace turn are not offered over MCP.
	 */
	public function test_workspace_only_abilities_are_hidden_from_mcp() {
		$this->experiment->register();
		$this->register_workspace_only_abilities();

		foreach ( array( Propose_Drafts::ABILITY, Propose_Template::ABILITY, Propose_Post_Changes::ABILITY, Propose_Site_Identity::ABILITY, Ask_User::ABILITY ) as $name ) {
			$this->assertFalse( wp_get_ability( $name )->get_meta()['mcp']['public'], $name . ' must not be offered over MCP.' );
		}
	}
}
