<?php
/**
 * Answers "is this user a member of that team?" for step assignments (R47b).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities\Lookups;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by the teams repository (`eorb_team_members`); bound as TeamMembership::class.
 */
interface TeamMembership {

	/**
	 * Whether the user belongs to the team.
	 *
	 * @param int $user_id User ID.
	 * @param int $team_id Team ID.
	 */
	public function is_member( int $user_id, int $team_id ): bool;
}
