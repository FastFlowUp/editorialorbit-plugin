<?php
/**
 * Which roles a sign-in provider may give (R1004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Auth;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Group rules and the default role never give, change or take away a role that can administer
 * the site. An administrator does that by hand in Users.
 */
final class ProviderRoles {

	/**
	 * Holding any of these makes a role an administrator's.
	 */
	private const ADMIN_CAPS = array(
		'manage_options',
		'create_users',
		'edit_users',
		'promote_users',
		'delete_users',
		'remove_users',
		'activate_plugins',
		'install_plugins',
		'update_plugins',
		'edit_plugins',
		'delete_plugins',
		'switch_themes',
		'install_themes',
		'update_themes',
		'edit_themes',
		'delete_themes',
		'update_core',
		'edit_files',
		'eorb_manage_settings',
		'eorb_manage_integrations',
		'eorb_manage_sso',
		'eorb_manage_sign_in',
	);

	/**
	 * Whether a provider may give a role ('' = no access, always fine).
	 *
	 * @param string $role Role slug.
	 */
	public static function allowed( string $role ): bool {
		if ( '' === $role ) {
			return true;
		}
		$object = get_role( $role );
		if ( null === $object || 'administrator' === $role ) {
			return false;
		}
		foreach ( self::ADMIN_CAPS as $cap ) {
			if ( ! empty( $object->capabilities[ $cap ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a person already administers the site, so sign-in leaves their role alone.
	 *
	 * @param WP_User $user User.
	 */
	public static function is_site_admin( WP_User $user ): bool {
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			return true;
		}
		foreach ( (array) $user->roles as $role ) {
			if ( null !== get_role( (string) $role ) && ! self::allowed( (string) $role ) ) {
				return true;
			}
		}

		return false;
	}
}
