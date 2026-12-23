<?php
/**
 * Integration tests for the Use_Cases class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Onboarding
 */

namespace WordPress\AI\Tests\Integration\Includes\Onboarding;

use WP_UnitTestCase;
use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Features\Registry;
use WordPress\AI\Onboarding\Use_Cases;
use WordPress\AI\Stats\Stats_Provider_Interface;

/**
 * Base stub feature for the use case tests.
 */
abstract class Use_Cases_Test_Feature extends Abstract_Feature {
	/**
	 * {@inheritDoc}
	 */
	protected function load_metadata(): array {
		return array(
			'label'       => 'Stub ' . static::get_id(),
			'description' => 'A stub feature for the use case tests.',
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {}
}

/**
 * Stub for Title Generation.
 */
class Use_Cases_Test_Title_Generation extends Use_Cases_Test_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'title-generation';
	}
}

/**
 * Stub for Type-ahead Text.
 */
class Use_Cases_Test_Type_Ahead extends Use_Cases_Test_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'type-ahead';
	}
}

/**
 * Stub for Suggest Reply.
 */
class Use_Cases_Test_Suggest_Reply extends Use_Cases_Test_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'suggest-reply';
	}
}

/**
 * Stub for Block Container Label Generation.
 */
class Use_Cases_Test_Block_Labels extends Use_Cases_Test_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'block-container-label-generation';
	}
}

/**
 * Stub for Content Gap Suggestions.
 */
class Use_Cases_Test_Content_Gap extends Use_Cases_Test_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'content-gap-suggestions';
	}
}

/**
 * A connected analytics source, which Content Gap Suggestions needs.
 */
class Use_Cases_Test_Stats_Provider implements Stats_Provider_Interface {
	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return 'use-cases-test-stats';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_search_queries( array $args = array() ) {
		return array();
	}
}

/**
 * Stub for the AI Workspace.
 */
class Use_Cases_Test_Workspace extends Use_Cases_Test_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'ai-workspace';
	}
}

/**
 * Stub for MCP Access.
 */
class Use_Cases_Test_MCP_Adapter extends Use_Cases_Test_Feature {
	/**
	 * {@inheritDoc}
	 */
	public static function get_id(): string {
		return 'mcp-adapter';
	}
}

/**
 * Use_Cases test case.
 *
 * @covers \WordPress\AI\Onboarding\Use_Cases
 * @since 1.6.0
 */
class Use_CasesTest extends WP_UnitTestCase {

	/**
	 * Removes filters added by the tests.
	 *
	 * @since 1.6.0
	 */
	public function tearDown(): void {
		remove_all_filters( 'wpai_onboarding_use_cases' );
		remove_all_filters( 'wpai_stats_providers' );

		parent::tearDown();
	}

	/**
	 * Builds a registry holding the given features.
	 *
	 * @since 1.6.0
	 *
	 * @param \WordPress\AI\Abstracts\Abstract_Feature ...$features The features to register.
	 * @return \WordPress\AI\Features\Registry The registry.
	 */
	private function get_registry( Abstract_Feature ...$features ): Registry {
		$registry = new Registry();

		foreach ( $features as $feature ) {
			$registry->register_feature( $feature );
		}

		return $registry;
	}

	/**
	 * Tests that only use cases with a registered feature are returned.
	 *
	 * @since 1.6.0
	 */
	public function test_get_all_keeps_use_cases_with_registered_features(): void {
		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Suggest_Reply() )
		);

		$all = $use_cases->get_all();

		$this->assertSame( array( 'write-publish', 'comments' ), wp_list_pluck( $all, 'id' ) );
		$this->assertSame( array( 'title-generation' ), $all[0]['features'] );
		$this->assertSame( array( 'suggest-reply' ), $all[1]['features'] );
	}

	/**
	 * Tests that an add-on is dropped when its feature is not registered.
	 *
	 * @since 1.6.0
	 */
	public function test_get_all_drops_addon_without_registered_feature(): void {
		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation() )
		);

		$all = $use_cases->get_all();

		$this->assertCount( 1, $all );
		$this->assertNull( $all[0]['addon'] );
	}

	/**
	 * Tests that an add-on is kept, and selectable, when its feature is registered.
	 *
	 * @since 1.6.0
	 */
	public function test_addon_is_selectable_when_registered(): void {
		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Type_Ahead() )
		);

		$all = $use_cases->get_all();

		$this->assertSame( 'type-ahead', $all[0]['addon']['id'] );
		$this->assertSame( array( 'type-ahead' ), $all[0]['addon']['features'] );
		$this->assertNotContains( 'type-ahead', $all[0]['features'], 'An automatic tool must not be turned on by the use case itself.' );
		$this->assertSame( array( 'write-publish', 'type-ahead' ), $use_cases->get_selectable_ids() );
	}

	/**
	 * Tests that a use case carries the words Wapuu uses to suggest it.
	 *
	 * @since 1.6.0
	 */
	public function test_use_case_carries_a_suggestion(): void {
		$use_cases = new Use_Cases( $this->get_registry( new Use_Cases_Test_Title_Generation() ) );

		$this->assertSame( "I'd start with Write and publish.", $use_cases->get_all()[0]['suggestion'] );
	}

	/**
	 * Tests that the add-on labels are short enough to share a line with the Auto badge.
	 *
	 * @since 1.6.0
	 */
	public function test_addon_label_is_short(): void {
		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Type_Ahead() )
		);

		$this->assertSame( 'Suggest text as I type', $use_cases->get_all()[0]['addon']['label'] );
	}

	/**
	 * Tests that an add-on describes what runs on its own, and has nothing to click.
	 *
	 * An automatic tool is not a next step, so the guide lists it as a status
	 * instead of pointing to a screen.
	 *
	 * @since 1.6.0
	 */
	public function test_addon_carries_a_status_and_no_try_pointer(): void {
		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Type_Ahead() )
		);

		$addon = $use_cases->get_all()[0]['addon'];

		$this->assertSame( 'suggestions as you type', $addon['status'] );
		$this->assertArrayNotHasKey( 'try', $addon );
	}

	/**
	 * Tests that the automatic tools are only ever offered as add-ons by default.
	 *
	 * @since 1.6.0
	 */
	public function test_default_use_cases_keep_automatic_tools_as_addons(): void {
		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Type_Ahead(), new Use_Cases_Test_Suggest_Reply() )
		);

		foreach ( $use_cases->get_all() as $use_case ) {
			$this->assertNotContains( 'type-ahead', $use_case['features'] );
			$this->assertNotContains( 'comment-moderation', $use_case['features'] );
		}
	}

	/**
	 * Tests that block labels come with "Write and publish", beside the other things written about a post.
	 *
	 * @since 1.6.0
	 */
	public function test_block_labels_are_part_of_write_and_publish(): void {
		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Block_Labels() )
		);

		$all = $use_cases->get_all();

		$this->assertSame( array( 'write-publish' ), wp_list_pluck( $all, 'id' ) );
		$this->assertSame( array( 'title-generation', 'block-container-label-generation' ), $all[0]['features'] );
	}

	/**
	 * Tests that Content Gap Suggestions comes with "Write and publish" where an analytics source is connected.
	 *
	 * @since 1.6.0
	 */
	public function test_content_gap_suggestions_joins_write_and_publish_with_an_analytics_source(): void {
		add_filter(
			'wpai_stats_providers',
			static function (): array {
				return array( Use_Cases_Test_Stats_Provider::class );
			}
		);

		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Content_Gap() )
		);

		$this->assertSame( array( 'title-generation', 'content-gap-suggestions' ), $use_cases->get_all()[0]['features'] );
	}

	/**
	 * Tests that Content Gap Suggestions is left out where no analytics source is connected.
	 *
	 * Its Dashboard widget only appears with one, so the guide would otherwise
	 * count a tool the site owner cannot find.
	 *
	 * @since 1.6.0
	 */
	public function test_content_gap_suggestions_is_left_out_without_an_analytics_source(): void {
		add_filter( 'wpai_stats_providers', '__return_empty_array' );

		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Content_Gap() )
		);

		$this->assertSame( array( 'title-generation' ), $use_cases->get_all()[0]['features'] );
	}

	/**
	 * Tests that the Workspace is offered as its own use case, after the others.
	 *
	 * @since 1.6.0
	 */
	public function test_workspace_is_offered_as_the_chat_use_case(): void {
		$use_cases = new Use_Cases(
			$this->get_registry(
				new Use_Cases_Test_Title_Generation(),
				new Use_Cases_Test_Suggest_Reply(),
				new Use_Cases_Test_Workspace(),
				new Use_Cases_Test_MCP_Adapter()
			)
		);

		$all = $use_cases->get_all();

		$this->assertSame( array( 'write-publish', 'comments', 'chat' ), wp_list_pluck( $all, 'id' ) );

		$chat = $all[2];

		$this->assertSame( 'Chat about your site', $chat['label'] );
		$this->assertSame( 'Ask questions in the Workspace, with changes for you to approve. Also turns on MCP Access, which installs the MCP Adapter plugin where possible and exposes your enabled abilities to AI agents.', $chat['description'] );
		$this->assertSame( array( 'ai-workspace', 'mcp-adapter' ), $chat['features'] );
		$this->assertSame( 'working', $chat['sprite'] );
		$this->assertNull( $chat['addon'] );
		$this->assertSame( '', $chat['suggestion'], 'Wapuu keeps suggesting a use case with a stable Feature.' );
		$this->assertSame( admin_url( 'admin.php?page=ai-workspace' ), $chat['try']['url'] );
		$this->assertSame( 'Open the Workspace', $chat['try']['linkText'] );
	}

	/**
	 * Tests that the filter can add a use case and that invalid entries are dropped.
	 *
	 * @since 1.6.0
	 */
	public function test_filter_can_add_use_cases_and_invalid_entries_are_dropped(): void {
		add_filter(
			'wpai_onboarding_use_cases',
			static function ( array $use_cases ): array {
				$use_cases[] = array(
					'id'       => 'custom',
					'label'    => 'Custom',
					'features' => array( 'suggest-reply', 'not-registered' ),
				);
				$use_cases[] = array(
					'id'       => 'custom',
					'label'    => 'Duplicate',
					'features' => array( 'suggest-reply' ),
				);
				$use_cases[] = array(
					'id'       => 'empty',
					'label'    => 'No registered features',
					'features' => array( 'not-registered' ),
				);
				$use_cases[] = 'not-an-array';

				return $use_cases;
			}
		);

		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Suggest_Reply() )
		);

		$all = $use_cases->get_all();

		$this->assertSame( array( 'comments', 'custom' ), wp_list_pluck( $all, 'id' ) );
		$this->assertSame( 'Custom', $all[1]['label'] );
		$this->assertSame( array( 'suggest-reply' ), $all[1]['features'] );
		$this->assertNull( $all[1]['try'] );
	}

	/**
	 * Tests that a non-array filter result yields no use cases.
	 *
	 * @since 1.6.0
	 */
	public function test_non_array_filter_result_returns_no_use_cases(): void {
		add_filter( 'wpai_onboarding_use_cases', '__return_false' );

		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation() )
		);

		$this->assertSame( array(), $use_cases->get_all() );
		$this->assertSame( array(), $use_cases->get_selectable_ids() );
	}
}
