<?php
/**
 * Runs on plugin activation.
 *
 * @package WordPress\AI\Admin
 * @since 0.6.0
 */

declare( strict_types=1 );

namespace WordPress\AI\Admin;

use WordPress\AI\Experiments\Agent_Users\Agent_Account;
use WordPress\AI\Experiments\Agent_Users\Agent_Credentials;
use WordPress\AI\Experiments\Key_Encryption\Key_Encryption;
use WordPress\AI\Onboarding\Onboarding;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Class - Activation.
 *
 * @internal
 *
 * @since 0.6.0
 */
final class Activation {
	/**
	 * Runs on plugin activation.
	 *
	 * @since 0.6.0
	 * @since 1.5.0 Added the `$network_wide` parameter.
	 * @since x.x.x Tells parents which agents need new credentials.
	 *
	 * @param bool|null $network_wide Whether the plugin is being activated for the whole network.
	 *                                WordPress can pass null here, which is treated as false.
	 */
	public static function activation_callback( ?bool $network_wide = false ): void {
		// Check and run any pending upgrades.
		Upgrades::do_upgrades();

		// Schedule the Key Encryption experiment to re-encrypt plaintext keys on the next request.
		Key_Encryption::for_each_site( true === $network_wide, array( Key_Encryption::class, 'flag_resume_migration' ) );

		// Agents written to the database while the plugin was inactive need their safeguards too.
		Agent_Account::refresh_agents_exist_flag();

		// Agent credentials revoked on deactivation have to be created again.
		Agent_Credentials::on_activation( true === $network_wide );

		// Welcome a newly activated site to the Get started guide. A network-wide
		// activation is left alone so the notice does not appear on every site.
		if ( true === $network_wide ) {
			return;
		}

		Onboarding::flag_welcome();
	}
}
