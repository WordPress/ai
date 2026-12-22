<?php
/**
 * Registers AI Workspace tool abilities in tests.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures
 */

declare( strict_types=1 );

namespace WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Fixtures;

/**
 * Registers a workspace tool the way the experiment does, without booting it.
 *
 * @since 1.6.0
 */
final class Workspace_Tools {

	/**
	 * Registers a tool's ability, replacing any earlier registration.
	 *
	 * Must run on the `wp_abilities_api_init` hook.
	 *
	 * @since 1.6.0
	 *
	 * @param \WordPress\AI\Abilities\Content\Search_Content|\WordPress\AI\Abilities\Content\Read_Content_Bodies|\WordPress\AI\Abilities\Site\Get_Site_Info|\WordPress\AI\Abilities\Site\Find_Admin_Screens|\WordPress\AI\Abilities\AI_Workspace\Propose_Drafts|\WordPress\AI\Abilities\AI_Workspace\Propose_Template|\WordPress\AI\Abilities\AI_Workspace\Propose_Post_Changes|\WordPress\AI\Abilities\AI_Workspace\Propose_Site_Identity|\WordPress\AI\Abilities\AI_Workspace\Ask_User $tool The tool.
	 */
	public static function register( $tool ): void {
		$args = $tool->get_ability_args();

		if ( null === $args ) {
			return;
		}

		if ( wp_has_ability( $tool::ABILITY ) ) {
			wp_unregister_ability( $tool::ABILITY );
		}

		wp_register_ability( $tool::ABILITY, $args );
	}

	/**
	 * Runs a test with attachments exposed to abilities as in WordPress 7.3.
	 *
	 * @since x.x.x
	 *
	 * @param callable $callback Test to run with attachment exposure enabled.
	 */
	public static function with_exposed_attachments( callable $callback ): void {
		$attachment = get_post_type_object( 'attachment' );
		$had_flag   = property_exists( $attachment, 'show_in_abilities' );
		$previous   = $attachment->show_in_abilities ?? null;

		$attachment->show_in_abilities = true;

		try {
			$callback();
		} finally {
			if ( $had_flag ) {
				$attachment->show_in_abilities = $previous;
			} else {
				unset( $attachment->show_in_abilities );
			}
		}
	}
}
