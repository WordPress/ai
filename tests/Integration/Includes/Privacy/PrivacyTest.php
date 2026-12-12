<?php
/**
 * Integration tests for the privacy integration.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Privacy
 */

namespace WordPress\AI\Tests\Integration\Includes\Privacy;

use WP_UnitTestCase;
use WordPress\AI\Privacy\Privacy;

/**
 * Privacy test case.
 *
 * @since x.x.x
 *
 * @covers \WordPress\AI\Privacy\Privacy
 */
class PrivacyTest extends WP_UnitTestCase {

	/**
	 * Tests that the suggested text does not depend on which experiments are enabled.
	 *
	 * @since x.x.x
	 */
	public function test_policy_content_is_independent_of_experiment_state(): void {
		$privacy = new Privacy();
		$before  = $privacy->get_privacy_policy_content();

		update_option( 'wpai_feature_ai-request-logging_enabled', true );
		update_option( 'wpai_feature_comment-moderation_enabled', true );

		$this->assertSame( $before, $privacy->get_privacy_policy_content() );
	}

	/**
	 * Tests that the Comments privacy policy section covers draft checks.
	 *
	 * @since x.x.x
	 */
	public function test_comments_policy_content_covers_draft_checks(): void {
		$privacy = new Privacy();
		$content = $privacy->get_privacy_policy_content();

		$this->assertStringContainsString( 'draft check', $content );
		$this->assertStringContainsString( 'even if you later change or do not submit it', $content );
	}
}
