<?php
/**
 * Installs the Approver role and the `eorb_*` capabilities, tops them up on update,
 * and removes them on uninstall.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities;

use WP_Role;

defined( 'ABSPATH' ) || exit;

/**
 * Administrators keep their changes: a capability is only granted with its defaults
 * the first time it appears on the site, that is while no role holds it (EO-CORE-005).
 */
final class RoleInstaller {

	/**
	 * The capability registry.
	 *
	 * @var Capabilities
	 */
	private Capabilities $capabilities;

	/**
	 * Build the installer.
	 *
	 * @param Capabilities $capabilities The capability registry.
	 */
	public function __construct( Capabilities $capabilities ) {
		$this->capabilities = $capabilities;
	}

	/**
	 * Activation: create the Approver role if it's missing, then add new capabilities.
	 * Safe to run again.
	 */
	public function install(): void {
		// Top up first: once the Approver role holds its grants, they would count as known.
		$this->top_up();

		if ( get_role( Capabilities::APPROVER_ROLE ) instanceof WP_Role ) {
			return;
		}

		$role = add_role(
			Capabilities::APPROVER_ROLE,
			__( 'Approver', 'editorialorbit' ),
			Capabilities::approver_base_caps()
		);

		// A role created now gets its own defaults, even for capabilities other roles already hold.
		if ( $role instanceof WP_Role ) {
			foreach ( $this->capabilities->default_grants()[ Capabilities::APPROVER_ROLE ] ?? array() as $cap ) {
				$role->add_cap( $cap );
			}
		}
	}

	/**
	 * Add capabilities that no role holds yet with their default roles. Never removes a grant
	 * and never re-adds one an administrator removed. Runs on activation and on `admin_init`,
	 * so a plugin update that brings new capabilities installs them on the next admin request.
	 *
	 * @return list<string> The capabilities added.
	 */
	public function top_up(): array {
		$this->repair_approver_role();

		$known = $this->known_capabilities();
		$added = array();

		foreach ( $this->capabilities->keys() as $cap ) {
			if ( isset( $known[ $cap ] ) ) {
				continue;
			}

			foreach ( $this->capabilities->roles_for( $cap ) as $role_name ) {
				$role = get_role( $role_name );
				if ( $role instanceof WP_Role ) {
					$role->add_cap( $cap );
				}
			}
			$added[] = $cap;
		}

		return $added;
	}

	/**
	 * Drop the explicit `upload_files => false` that earlier versions stored on the Approver
	 * role. WordPress merges every role a user holds, so that false took uploads away from an
	 * administrator who was also an Approver (R176). Leaving the capability out keeps
	 * Approvers from uploading all the same.
	 */
	public function repair_approver_role(): void {
		$role = get_role( Capabilities::APPROVER_ROLE );

		if ( $role instanceof WP_Role && array_key_exists( 'upload_files', $role->capabilities ) && ! $role->capabilities['upload_files'] ) {
			$role->remove_cap( 'upload_files' );
		}
	}

	/**
	 * Uninstall with "Delete all data": users whose only role is Approver become Subscribers,
	 * other users just lose the Approver role, the role goes, and every `eorb_*` capability is
	 * taken off every role (EO-CORE-005, EO-CORE-011).
	 */
	public function uninstall(): void {
		$users = get_users(
			array(
				'role'   => Capabilities::APPROVER_ROLE,
				'fields' => 'all',
				'number' => -1,
			)
		);

		foreach ( $users as $user ) {
			$others = array_diff( $user->roles, array( Capabilities::APPROVER_ROLE ) );
			if ( array() === $others ) {
				$user->set_role( 'subscriber' );
			} else {
				$user->remove_role( Capabilities::APPROVER_ROLE );
			}
		}

		remove_role( Capabilities::APPROVER_ROLE );

		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( array_keys( $role->capabilities ) as $cap ) {
				if ( str_starts_with( (string) $cap, 'eorb_' ) ) {
					$role->remove_cap( (string) $cap );
				}
			}
		}
	}

	/**
	 * Capabilities any role mentions, granted or explicitly denied.
	 *
	 * @return array<string, true>
	 */
	private function known_capabilities(): array {
		$known = array();
		foreach ( wp_roles()->roles as $role ) {
			foreach ( array_keys( (array) ( $role['capabilities'] ?? array() ) ) as $cap ) {
				$known[ (string) $cap ] = true;
			}
		}

		return $known;
	}
}
