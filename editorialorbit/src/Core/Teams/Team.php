<?php
/**
 * A team: an EditorialOrbit group of people, not a WordPress role (R47b, EO-SET-016).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Teams;

defined( 'ABSPATH' ) || exit;

/**
 * One row of `eorb_teams` with its member IDs (`eorb_team_members`). Membership grants no capability.
 */
final class Team {

	/**
	 * Build the team.
	 *
	 * @param int         $id          Team ID.
	 * @param string      $name        Name, 1–100 characters, unique.
	 * @param string      $slug        `sanitize_title( name )`, kept on rename.
	 * @param string      $description Optional description.
	 * @param int         $created_by  User who created it.
	 * @param string      $created_at  UTC datetime.
	 * @param string      $updated_at  UTC datetime.
	 * @param string|null $deleted_at  UTC datetime of the soft delete.
	 * @param int[]       $member_ids  Member user IDs.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $slug,
		public readonly string $description,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $deleted_at = null,
		public readonly array $member_ids = array()
	) {
	}

	/**
	 * Whether the team was deleted.
	 */
	public function is_deleted(): bool {
		return null !== $this->deleted_at;
	}
}
