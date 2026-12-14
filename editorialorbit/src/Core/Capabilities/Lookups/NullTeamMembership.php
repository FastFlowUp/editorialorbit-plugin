<?php
/**
 * Stand-in until the teams repository exists: nobody belongs to any team.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Capabilities\Lookups;

defined( 'ABSPATH' ) || exit;

/**
 * Team assignments grant nothing while this is bound.
 */
final class NullTeamMembership implements TeamMembership {

	/**
	 * No teams yet.
	 *
	 * @param int $user_id User ID.
	 * @param int $team_id Team ID.
	 */
	public function is_member( int $user_id, int $team_id ): bool {
		return false;
	}
}
