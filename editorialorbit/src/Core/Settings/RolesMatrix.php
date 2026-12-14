<?php
/**
 * The role × capability matrix behind Settings › Users & roles.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Settings;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\Capabilities;
use EditorialOrbit\Core\Capabilities\RoleInstaller;
use EditorialOrbit\Core\Rest\RestError;
use WP_Role;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors); the screens escape them where they show them.

/**
 * Reads and changes `eorb_*` grants on WordPress roles (EO-SET-003, EO-CORE-005).
 *
 * Lock-out guard (capabilities.md §2): no `eorb_*` capability can be taken from Administrator,
 * and nobody can save a change that takes `eorb_manage_settings` away from themselves.
 * Removing a grant removes the capability from the role (not an explicit deny, which would
 * override another role's grant for users with two roles). Administrator always keeps every
 * capability, so RoleInstaller::top_up() never sees a removed capability as new.
 *
 * @phpstan-type Change array{role: string, cap: string}
 * @phpstan-type Matrix array{roles: list<array{role: string, name: string, caps: array<string, bool>}>, capabilities: list<array{cap: string, label: string, module: string}>}
 */
final class RolesMatrix {

	/**
	 * The capability registry.
	 *
	 * @var Capabilities
	 */
	private Capabilities $capabilities;

	/**
	 * Installs the Approver role when a reset finds it missing.
	 *
	 * @var RoleInstaller
	 */
	private RoleInstaller $installer;

	/**
	 * Module state.
	 *
	 * @var SettingsRegistry
	 */
	private SettingsRegistry $registry;

	/**
	 * Activity log, when available.
	 *
	 * @var ActivityLogger|null
	 */
	private ?ActivityLogger $activity;

	/**
	 * Build the matrix.
	 *
	 * @param Capabilities        $capabilities Capability registry.
	 * @param RoleInstaller       $installer    Role installer.
	 * @param SettingsRegistry    $registry     Module state.
	 * @param ActivityLogger|null $activity     Activity log.
	 */
	public function __construct( Capabilities $capabilities, RoleInstaller $installer, SettingsRegistry $registry, ?ActivityLogger $activity = null ) {
		$this->capabilities = $capabilities;
		$this->installer    = $installer;
		$this->registry     = $registry;
		$this->activity     = $activity;
	}

	/**
	 * Every role with its grants, and the capabilities of modules that are on.
	 * Grants of capabilities from modules that are off stay on the roles and in `caps`.
	 *
	 * @return Matrix
	 */
	public function matrix(): array {
		$keys  = $this->capabilities->keys();
		$roles = array();

		foreach ( wp_roles()->role_objects as $slug => $role ) {
			$caps = array();
			foreach ( $keys as $cap ) {
				$caps[ $cap ] = $role->has_cap( $cap );
			}
			$roles[] = array(
				'role' => (string) $slug,
				'name' => translate_user_role( (string) ( wp_roles()->role_names[ $slug ] ?? $slug ) ),
				'caps' => $caps,
			);
		}

		return array(
			'roles'        => $roles,
			'capabilities' => $this->visible_capabilities(),
		);
	}

	/**
	 * Capabilities of modules that are on, with their labels.
	 *
	 * @return list<array{cap: string, label: string, module: string}>
	 */
	public function visible_capabilities(): array {
		$visible = array();
		foreach ( $this->capabilities->definitions() as $cap => $definition ) {
			if ( $this->registry->module_on( $definition['module'] ) ) {
				$visible[] = array(
					'cap'    => $cap,
					'label'  => $definition['label'],
					'module' => $definition['module'],
				);
			}
		}

		return $visible;
	}

	/**
	 * Apply grants: role => cap => bool. Pairs left out keep their state.
	 *
	 * @param mixed $grants  Submitted grants.
	 * @param int   $user_id Who saves.
	 * @return array{added: list<Change>, removed: list<Change>}
	 * @throws RestError `400 rest_invalid_param` for a bad shape, unknown role or capability; `400 eorb_admin_lockout`.
	 */
	public function change( $grants, int $user_id ): array {
		$wanted = $this->validate( $grants );

		foreach ( $wanted['administrator'] ?? array() as $on ) {
			if ( false === $on ) {
				throw self::lockout();
			}
		}

		if ( $this->would_lock_out( $user_id, $wanted ) ) {
			throw self::lockout();
		}

		return $this->apply( $wanted, $user_id, false );
	}

	/**
	 * Return every role to the default grants (capabilities.md §2). Roles without defaults lose
	 * every `eorb_*` capability; the Approver role is created if it's missing.
	 *
	 * @param int $user_id Who resets.
	 * @return array{added: list<Change>, removed: list<Change>}
	 */
	public function reset( int $user_id ): array {
		if ( ! get_role( Capabilities::APPROVER_ROLE ) instanceof WP_Role ) {
			$this->installer->install();
		}

		$defaults = $this->capabilities->default_grants();
		$wanted   = array();
		foreach ( array_keys( wp_roles()->role_objects ) as $role ) {
			$role = (string) $role;
			foreach ( $this->capabilities->keys() as $cap ) {
				$wanted[ $role ][ $cap ] = in_array( $cap, $defaults[ $role ] ?? array(), true );
			}
		}

		return $this->apply( $wanted, $user_id, true );
	}

	/**
	 * Check the shape, roles and capabilities.
	 *
	 * @param mixed $grants Submitted grants.
	 * @return array<string, array<string, bool>>
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function validate( $grants ): array {
		if ( ! is_array( $grants ) ) {
			throw self::invalid( __( 'Send an object of roles, each with capabilities set to true or false.', 'editorialorbit' ) );
		}

		$allowed = array_column( $this->visible_capabilities(), 'cap' );
		$wanted  = array();

		foreach ( $grants as $role => $caps ) {
			$role = (string) $role;
			if ( ! get_role( $role ) instanceof WP_Role ) {
				/* translators: %s: role key. */
				throw self::invalid( sprintf( __( 'There\'s no role "%s".', 'editorialorbit' ), $role ) );
			}
			if ( ! is_array( $caps ) ) {
				throw self::invalid( __( 'Send an object of roles, each with capabilities set to true or false.', 'editorialorbit' ) );
			}
			foreach ( $caps as $cap => $on ) {
				$cap = (string) $cap;
				if ( ! in_array( $cap, $allowed, true ) ) {
					/* translators: %s: capability key. */
					throw self::invalid( sprintf( __( '"%s" can\'t be changed here.', 'editorialorbit' ), $cap ) );
				}
				if ( ! is_bool( $on ) ) {
					throw self::invalid( __( 'Send an object of roles, each with capabilities set to true or false.', 'editorialorbit' ) );
				}
				$wanted[ $role ][ $cap ] = $on;
			}
		}

		return $wanted;
	}

	/**
	 * Whether the change would take `eorb_manage_settings` away from the user saving it.
	 *
	 * @param int                                $user_id User saving.
	 * @param array<string, array<string, bool>> $wanted  Grants.
	 */
	private function would_lock_out( int $user_id, array $wanted ): bool {
		$user = get_userdata( $user_id );
		if ( false === $user || ! user_can( $user, 'eorb_manage_settings' ) ) {
			return false;
		}
		// Site admins hold every `eorb_*` capability through the user_has_cap guard.
		if ( user_can( $user, 'manage_options' ) || is_super_admin( $user_id ) ) {
			return false;
		}
		if ( ! empty( $user->caps['eorb_manage_settings'] ) ) {
			return false;
		}

		foreach ( $user->roles as $role_name ) {
			$role = get_role( $role_name );
			$has  = $wanted[ $role_name ]['eorb_manage_settings'] ?? ( $role instanceof WP_Role && $role->has_cap( 'eorb_manage_settings' ) );
			if ( $has ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Write the grants that differ, log them and report what changed.
	 *
	 * @param array<string, array<string, bool>> $wanted  Grants.
	 * @param int                                $user_id Who saves.
	 * @param bool                               $reset   Whether this is a reset.
	 * @return array{added: list<Change>, removed: list<Change>}
	 */
	private function apply( array $wanted, int $user_id, bool $reset ): array {
		$added   = array();
		$removed = array();

		foreach ( $wanted as $role_name => $caps ) {
			$role = get_role( $role_name );
			if ( ! $role instanceof WP_Role ) {
				continue;
			}
			foreach ( $caps as $cap => $on ) {
				$has = ! empty( $role->capabilities[ $cap ] );
				if ( $on && ! $has ) {
					$role->add_cap( $cap );
					$added[] = array(
						'role' => $role_name,
						'cap'  => $cap,
					);
				} elseif ( ! $on && array_key_exists( $cap, $role->capabilities ) ) {
					$role->remove_cap( $cap );
					if ( $has ) {
						$removed[] = array(
							'role' => $role_name,
							'cap'  => $cap,
						);
					}
				}
			}
		}

		if ( array() !== $added || array() !== $removed ) {
			$meta = array(
				'added'   => $added,
				'removed' => $removed,
			);
			if ( $reset ) {
				$meta['reset'] = true;
			}
			$this->activity?->log(
				'roles.changed',
				'role',
				0,
				array(
					'actor_id' => $user_id,
					'meta'     => $meta,
				)
			);
		}

		return array(
			'added'   => $added,
			'removed' => $removed,
		);
	}

	/**
	 * `400 rest_invalid_param` on `grants`.
	 *
	 * @param string $message Inline message.
	 */
	private static function invalid( string $message ): RestError {
		return new RestError(
			'rest_invalid_param',
			/* translators: %s: comma-separated field names. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), 'grants' ),
			400,
			array( 'params' => array( 'grants' => $message ) )
		);
	}

	/**
	 * `400 eorb_admin_lockout`.
	 */
	private static function lockout(): RestError {
		return new RestError(
			'eorb_admin_lockout',
			__( 'Administrators keep every EditorialOrbit capability, and you can\'t remove your own access to Settings.', 'editorialorbit' ),
			400
		);
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
