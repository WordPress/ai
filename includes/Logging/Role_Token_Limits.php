<?php
/**
 * Monthly token limits for each user, set by role.
 *
 * @package WordPress\AI\Logging
 */

declare( strict_types=1 );

namespace WordPress\AI\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the monthly token limit each user gets because of their role.
 *
 * Limits are keyed by role slug, such as `author` or `editor`. Each user with the
 * role gets the whole limit to themselves; it is not shared by everyone in the role.
 *
 * @since x.x.x
 */
class Role_Token_Limits extends Token_Limits {

	/**
	 * Option that stores the limits.
	 */
	public const OPTION = 'wpai_role_token_limits';

	/**
	 * {@inheritDoc}
	 */
	protected function get_option_name(): string {
		return self::OPTION;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_valid_key( string $key ): bool {
		return '' !== $key && wp_roles()->is_role( $key );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function filter_limits( array $limits ) {
		/**
		 * Filters the monthly token limit for users in each role.
		 *
		 * Keys are role slugs such as `author` or `editor`. Each user in the role can
		 * use this many tokens a month before their AI requests are blocked. Remove a
		 * key, or set it to 0, for no limit.
		 *
		 * @since x.x.x
		 *
		 * @param array<string, int> $limits Monthly token limits keyed by role slug.
		 */
		return apply_filters( 'wpai_role_token_limits', $limits );
	}

	/**
	 * Gets the monthly token limit for one user.
	 *
	 * A user with several roles gets the highest limit, and no limit at all when any
	 * of their roles has none. Users without a role have no limit.
	 *
	 * @since x.x.x
	 *
	 * @param int $user_id User ID.
	 * @return int Monthly token limit, or 0 when the user has none.
	 */
	public function get_user_limit( int $user_id ): int {
		$user  = $user_id > 0 ? get_userdata( $user_id ) : false;
		$roles = false !== $user ? array_values( (array) $user->roles ) : array();
		$limit = 0;

		if ( array() !== $roles ) {
			$limits = $this->get_limits();

			foreach ( $roles as $role ) {
				if ( ! isset( $limits[ $role ] ) ) {
					$limit = 0;
					break;
				}

				$limit = max( $limit, $limits[ $role ] );
			}
		}

		/**
		 * Filters one user's monthly token limit.
		 *
		 * Use it to give a single user more or fewer tokens than their role allows.
		 * Return 0 for no limit.
		 *
		 * @since x.x.x
		 *
		 * @param int $limit   Monthly token limit from the user's roles, or 0 for none.
		 * @param int $user_id User ID.
		 */
		$limit = apply_filters( 'wpai_user_token_limit', $limit, $user_id );

		return is_numeric( $limit ) ? max( 0, (int) $limit ) : 0;
	}
}
