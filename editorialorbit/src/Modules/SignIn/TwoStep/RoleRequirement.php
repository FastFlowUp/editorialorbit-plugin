<?php
/**
 * Two-step required for chosen roles, with a grace period (auth.md §5.5, EO-AUTH-019).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

use EditorialOrbit\Core\Auth\AuthSettings;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The rule applies when any of a person's roles is in `two_step.required_roles`. Grace starts at
 * the first sign-in after the rule and lasts `two_step.grace_days`; after it, set-up comes before
 * any wp-admin page. The emergency admin is never blocked (EO-AUTH-009).
 */
class RoleRequirement {

	/**
	 * Settings.
	 *
	 * @var AuthSettings
	 */
	private AuthSettings $settings;

	/**
	 * Two-step data.
	 *
	 * @var TwoStepStore
	 */
	private TwoStepStore $store;

	/**
	 * Build it.
	 *
	 * @param AuthSettings $settings Settings.
	 * @param TwoStepStore $store    Two-step data.
	 */
	public function __construct( AuthSettings $settings, TwoStepStore $store ) {
		$this->settings = $settings;
		$this->store    = $store;
	}

	/**
	 * Whether the person's role requires two-step.
	 *
	 * @param WP_User $user The person.
	 */
	public function applies( WP_User $user ): bool {
		$required = $this->settings->two_step_required_roles();

		return array() !== $required && array() !== array_intersect( $required, (array) $user->roles );
	}

	/**
	 * Whether the person still has to set it up.
	 *
	 * @param WP_User $user The person.
	 */
	public function pending( WP_User $user ): bool {
		return $this->applies( $user ) && ! $this->store->is_enabled( $user->ID );
	}

	/**
	 * Whole days of grace left (0 when over or not started yet and grace is 0).
	 *
	 * @param WP_User $user The person.
	 */
	public function days_left( WP_User $user ): int {
		$grace   = $this->settings->two_step_grace_days();
		$started = $this->store->grace_started( $user->ID );
		if ( 0 === $started ) {
			return $grace;
		}
		$left = $started + $grace * DAY_IN_SECONDS - $this->store->now();

		return $left <= 0 ? 0 : (int) ceil( $left / DAY_IN_SECONDS );
	}

	/**
	 * Whether the grace period is over (set-up is required before wp-admin).
	 *
	 * @param WP_User $user The person.
	 */
	public function overdue( WP_User $user ): bool {
		if ( ! $this->pending( $user ) || $this->is_emergency_admin( $user ) ) {
			return false;
		}
		$started = $this->store->grace_started( $user->ID );
		if ( 0 === $started ) {
			return 0 === $this->settings->two_step_grace_days();
		}

		return $this->store->now() >= $started + $this->settings->two_step_grace_days() * DAY_IN_SECONDS;
	}

	/**
	 * Start the grace period at sign-in when the rule applies.
	 *
	 * @param WP_User $user The person.
	 */
	public function on_sign_in( WP_User $user ): void {
		if ( $this->pending( $user ) ) {
			$this->store->start_grace( $user->ID );
		}
	}

	/**
	 * Whether the person is the emergency admin.
	 *
	 * @param WP_User $user The person.
	 */
	public function is_emergency_admin( WP_User $user ): bool {
		$id = $this->settings->emergency_admin_id();

		return $id > 0 && $id === $user->ID;
	}

	/**
	 * People in the required roles and how many have two-step on, per role ("12 of 15 Editors").
	 *
	 * @param list<string>|null $roles Roles, or null for the required ones.
	 * @return array<string, array{total: int, on: int}>
	 */
	public function counts( ?array $roles = null ): array {
		$out = array();
		foreach ( $roles ?? $this->settings->two_step_required_roles() as $role ) {
			$ids = get_users(
				array(
					'role'   => $role,
					'fields' => 'ID',
					'number' => 2000,
				)
			);
			$on  = 0;
			foreach ( $ids as $id ) {
				if ( $this->store->is_enabled( (int) $id ) ) {
					++$on;
				}
			}
			$out[ $role ] = array(
				'total' => count( $ids ),
				'on'    => $on,
			);
		}

		return $out;
	}
}
