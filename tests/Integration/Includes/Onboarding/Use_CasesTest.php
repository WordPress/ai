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
	 * Tests "Write and publish" without an add-on: block labels join it beside
	 * the other things written about a post, the add-on is dropped when its
	 * feature is not registered, and the use case carries Wapuu's suggestion.
	 *
	 * @since 1.6.0
	 */
	public function test_write_and_publish_without_addon(): void {
		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Block_Labels() )
		);

		$all = $use_cases->get_all();

		$this->assertCount( 1, $all );
		$this->assertSame( array( 'write-publish' ), wp_list_pluck( $all, 'id' ) );
		$this->assertSame( array( 'title-generation', 'block-container-label-generation' ), $all[0]['features'], 'Block labels belong to Write and publish.' );
		$this->assertNull( $all[0]['addon'], 'Add-on is dropped without its registered feature.' );
		$this->assertSame( "I'd start with Write and publish.", $all[0]['suggestion'] );
	}

	/**
	 * Tests that an add-on is kept and selectable when its feature is registered,
	 * has a short label, describes what runs on its own with nothing to click,
	 * and that automatic tools are only ever offered as add-ons by default.
	 *
	 * An automatic tool is not a next step, so the guide lists it as a status
	 * instead of pointing to a screen.
	 *
	 * @since 1.6.0
	 */
	public function test_addon_is_selectable_when_registered(): void {
		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Type_Ahead() )
		);

		$all   = $use_cases->get_all();
		$addon = $all[0]['addon'];

		$this->assertSame( 'type-ahead', $addon['id'] );
		$this->assertSame( array( 'type-ahead' ), $addon['features'] );
		$this->assertSame( 'Suggest text as I type', $addon['label'], 'Label should fit beside the Auto badge.' );
		$this->assertSame( 'suggestions as you type', $addon['status'] );
		$this->assertArrayNotHasKey( 'try', $addon );
		$this->assertNotContains( 'type-ahead', $all[0]['features'], 'An automatic tool must not be turned on by the use case itself.' );
		$this->assertSame( array( 'write-publish', 'type-ahead' ), $use_cases->get_selectable_ids() );

		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Type_Ahead(), new Use_Cases_Test_Suggest_Reply() )
		);

		foreach ( $use_cases->get_all() as $use_case ) {
			$this->assertNotContains( 'type-ahead', $use_case['features'] );
			$this->assertNotContains( 'comment-moderation', $use_case['features'] );
		}
	}

	/**
	 * Tests that only use cases with a registered feature are returned, and that
	 * the Workspace is offered as its own use case, after the others.
	 *
	 * @since 1.6.0
	 */
	public function test_workspace_is_offered_as_the_chat_use_case(): void {
		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Suggest_Reply(), new Use_Cases_Test_Workspace() )
		);

		$all = $use_cases->get_all();

		$this->assertSame( array( 'write-publish', 'comments', 'chat' ), wp_list_pluck( $all, 'id' ) );
		$this->assertSame( array( 'title-generation' ), $all[0]['features'] );
		$this->assertSame( array( 'suggest-reply' ), $all[1]['features'] );

		$chat = $all[2];

		$this->assertSame( 'Chat about your site', $chat['label'] );
		$this->assertSame( 'Ask questions in the Workspace, with changes for you to approve', $chat['description'] );
		$this->assertSame( array( 'ai-workspace' ), $chat['features'] );
		$this->assertSame( 'working', $chat['sprite'] );
		$this->assertNull( $chat['addon'] );
		$this->assertSame( '', $chat['suggestion'], 'Wapuu keeps suggesting a use case with a stable Feature.' );
		$this->assertSame( admin_url( 'admin.php?page=ai-workspace' ), $chat['try']['url'] );
		$this->assertSame( 'Open the Workspace', $chat['try']['linkText'] );
	}

	/**
	 * Tests that Content Gap Suggestions joins "Write and publish" only where an
	 * analytics source is connected.
	 *
	 * Its Dashboard widget only appears with one, so the guide would otherwise
	 * count a tool the site owner cannot find.
	 *
	 * @dataProvider data_analytics_source
	 *
	 * @since 1.6.0
	 *
	 * @param bool         $has_source        Whether an analytics source is connected.
	 * @param list<string> $expected_features The expected Write and publish features.
	 */
	public function test_content_gap_suggestions_needs_an_analytics_source( bool $has_source, array $expected_features ): void {
		add_filter(
			'wpai_stats_providers',
			static function () use ( $has_source ): array {
				return $has_source ? array( Use_Cases_Test_Stats_Provider::class ) : array();
			}
		);

		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation(), new Use_Cases_Test_Content_Gap() )
		);

		$this->assertSame( $expected_features, $use_cases->get_all()[0]['features'] );
	}

	/**
	 * Data provider for test_content_gap_suggestions_needs_an_analytics_source.
	 *
	 * @return array<string, array{0: bool, 1: list<string>}>
	 */
	public function data_analytics_source(): array {
		return array(
			'with an analytics source'    => array( true, array( 'title-generation', 'content-gap-suggestions' ) ),
			'without an analytics source' => array( false, array( 'title-generation' ) ),
		);
	}

	/**
	 * Tests that the filter can add a use case, that invalid entries are
	 * dropped, and that a non-array filter result yields no use cases.
	 *
	 * @since 1.6.0
	 */
	public function test_use_cases_filter(): void {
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

		remove_all_filters( 'wpai_onboarding_use_cases' );
		add_filter( 'wpai_onboarding_use_cases', '__return_false' );

		$use_cases = new Use_Cases(
			$this->get_registry( new Use_Cases_Test_Title_Generation() )
		);

		$this->assertSame( array(), $use_cases->get_all(), 'A non-array filter result yields no use cases.' );
		$this->assertSame( array(), $use_cases->get_selectable_ids() );
	}
}
