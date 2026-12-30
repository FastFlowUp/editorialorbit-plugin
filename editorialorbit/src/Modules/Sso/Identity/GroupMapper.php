<?php
/**
 * Group rules → role and teams (EO-SSO-006).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Identity;

use EditorialOrbit\Core\Auth\ProviderRoles;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Sso\Connections\Connection;
use EditorialOrbit\Modules\Sso\SsoSettings;
use EditorialOrbit\Modules\Sso\Support\SsoLog;
use Throwable;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The first matching rule gives the role; every matching rule adds its teams. A rule's group
 * matches a group's display name or ID, case-insensitively. Teams the rules added are recorded
 * on the identity link (`attributes.sso_team_ids`) so later changes remove only those: teams
 * added by hand stay. The emergency admin is never changed (SSO rule 3), and rules never give,
 * change or take away a role that can administer the site (ProviderRoles, R1004).
 */
class GroupMapper {

	/**
	 * Teams.
	 *
	 * @var TeamRepository
	 */
	private TeamRepository $teams;

	/**
	 * Links.
	 *
	 * @var IdentityLinkRepository
	 */
	private IdentityLinkRepository $links;

	/**
	 * Settings.
	 *
	 * @var SsoSettings
	 */
	private SsoSettings $settings;

	/**
	 * Log.
	 *
	 * @var SsoLog
	 */
	private SsoLog $log;

	/**
	 * Build.
	 *
	 * @param TeamRepository         $teams    Teams.
	 * @param IdentityLinkRepository $links    Links.
	 * @param SsoSettings            $settings Settings.
	 * @param SsoLog                 $log      Log.
	 */
	public function __construct( TeamRepository $teams, IdentityLinkRepository $links, SsoSettings $settings, SsoLog $log ) {
		$this->teams    = $teams;
		$this->links    = $links;
		$this->settings = $settings;
		$this->log      = $log;
	}

	/**
	 * What the rules give for a set of groups (no writes).
	 *
	 * @param Connection         $connection Connection.
	 * @param array<int, string> $groups     Group names or IDs.
	 * @param WP_User|null       $user       The user, when known (for the filter).
	 * @return array{role: string, matched: list<string>, team_ids: list<int>, missing_team_ids: list<int>, by_rule: bool}
	 */
	public function map( Connection $connection, array $groups, ?WP_User $user = null ): array {
		$lower    = array_map( 'strtolower', $groups );
		$role     = null;
		$matched  = array();
		$team_ids = array();
		$missing  = array();

		foreach ( $connection->group_rules() as $rule ) {
			if ( ! in_array( strtolower( $rule['group'] ), $lower, true ) ) {
				continue;
			}
			$matched[] = $rule['group'];
			if ( null === $role && '' !== $rule['role'] && ProviderRoles::allowed( $rule['role'] ) ) {
				$role = $rule['role'];
			}
			foreach ( $rule['team_ids'] as $team_id ) {
				if ( null === $this->teams->find( $team_id ) ) {
					$missing[] = $team_id;
					continue;
				}
				$team_ids[] = $team_id;
			}
		}

		$by_rule = null !== $role;
		$role    = $role ?? $connection->default_role();
		if ( null !== $user ) {
			/**
			 * Filters the role group rules give a person.
			 *
			 * @param string       $role   Role slug ('' = no role).
			 * @param array<int, string> $groups Groups.
			 * @param WP_User      $user   User.
			 */
			/**
			 * Filtered role, checked below.
			 *
			 * @var mixed $filtered
			 */
			$filtered = apply_filters( 'eorb_sso_role_for_user', $role, $groups, $user );
			$role     = is_string( $filtered ) ? $filtered : $role;
		}
		if ( ! ProviderRoles::allowed( $role ) ) {
			$role = ProviderRoles::allowed( $connection->default_role() ) ? $connection->default_role() : '';
		}
		if ( null !== $user && ProviderRoles::is_site_admin( $user ) ) {
			$role = (string) ( array_values( (array) $user->roles )[0] ?? '' );
		}

		return array(
			'role'             => $role,
			'matched'          => $matched,
			'team_ids'         => array_values( array_unique( $team_ids ) ),
			'missing_team_ids' => array_values( array_unique( $missing ) ),
			'by_rule'          => $by_rule,
		);
	}

	/**
	 * Apply the rules to a linked user: role (when `sync_roles` or `$force_role`) and teams.
	 *
	 * @param Connection           $connection Connection.
	 * @param int                  $user_id    User.
	 * @param array<int, string>   $groups     Effective groups.
	 * @param bool                 $force_role Set the role even when Keep roles in sync is off (new accounts, reactivation).
	 * @param array<string, mixed> $log_args Extra log args (`actor_label`).
	 * @return bool Whether anything changed.
	 */
	public function apply( Connection $connection, int $user_id, array $groups, bool $force_role = false, array $log_args = array() ): bool {
		if ( $this->settings->is_emergency_admin( $user_id ) ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( false === $user || \EditorialOrbit\Modules\Sso\Login\SignInFinisher::is_turned_off( $user_id ) ) {
			return false;
		}

		$result      = $this->map( $connection, $groups, $user );
		$roles_now   = array_values( (array) $user->roles );
		$teams_now   = $this->teams->team_ids_for_user( $user_id );
		$link        = $this->links->find_user_by_local( $connection->link_id(), $user_id );
		$attributes  = null === $link ? array() : $link['attributes'];
		$managed     = array_map( 'intval', (array) ( $attributes['sso_team_ids'] ?? array() ) );
		$role_change = ! ProviderRoles::is_site_admin( $user ) && ( $force_role || $connection->sync_roles() ) && ( '' === $result['role'] ? array() : array( $result['role'] ) ) !== $roles_now;

		if ( $role_change ) {
			$user->set_role( $result['role'] );
		}

		$added = array();
		foreach ( $result['team_ids'] as $team_id ) {
			if ( $this->teams->is_member( $user_id, $team_id ) ) {
				continue;
			}
			try {
				$this->teams->add_members( $team_id, array( $user_id ), 0 );
				$added[] = $team_id;
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}
		$removed = array_values( array_diff( $managed, $result['team_ids'] ) );
		foreach ( $removed as $team_id ) {
			$this->teams->remove_members( $team_id, array( $user_id ) );
		}
		$new_managed = array_values( array_unique( array_merge( array_intersect( $managed, $result['team_ids'] ), $added ) ) );
		if ( null !== $link && $new_managed !== $managed ) {
			$attributes['sso_team_ids'] = $new_managed;
			$this->links->update( $link['id'], array( 'attributes' => $attributes ) );
		}

		if ( ! $role_change && array() === $added && array() === $removed ) {
			return false;
		}

		$this->log->log(
			'sso.role_changed',
			$user_id,
			array(
				'connection' => $connection->slug(),
				'groups'     => $result['matched'],
			),
			array_merge(
				array(
					'object_type' => 'sso',
					'before'      => array(
						'roles' => $roles_now,
						'teams' => $teams_now,
					),
					'after'       => array(
						'roles' => '' === $result['role'] ? array() : array( $result['role'] ),
						'teams' => $this->teams->team_ids_for_user( $user_id ),
					),
				),
				$log_args
			)
		);

		return true;
	}
}
