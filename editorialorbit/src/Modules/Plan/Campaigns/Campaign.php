<?php
/**
 * One campaign row (`eorb_campaigns`, data-model.md §3.3).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Core\Refs;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable value; the repository builds it, the service changes rows and reads them again.
 * `path` is the materialised path, ancestors then self (`/12/40/`); `depth` is 0 for a
 * top-level campaign and at most 4 (5 levels, EO-PLAN-012).
 */
final class Campaign {

	public const STATUS_ACTIVE    = 'active';
	public const STATUS_COMPLETED = 'completed';

	/**
	 * Deepest allowed `depth` (0-based: 5 levels).
	 */
	public const MAX_DEPTH = 4;

	public const DEFAULT_COLOR = '#3858e9';

	/**
	 * Build the value.
	 *
	 * @param int                                               $id                  ID.
	 * @param int|null                                          $parent_id           Parent campaign.
	 * @param string                                            $path                Materialised path.
	 * @param int                                               $depth               0 = top level.
	 * @param string                                            $title               Title.
	 * @param string                                            $description         Description.
	 * @param string                                            $color               `#rrggbb`.
	 * @param string|null                                       $start_date          `Y-m-d`.
	 * @param string|null                                       $end_date            `Y-m-d`.
	 * @param int|null                                          $owner_id            Owner.
	 * @param string                                            $status              `active` or `completed`.
	 * @param string|null                                       $completed_at        UTC.
	 * @param string                                            $health              `on_track`, `at_risk`, `off_track`.
	 * @param bool                                              $health_manual       Owner override.
	 * @param string|null                                       $health_note         Override note.
	 * @param bool                                              $inherit_from_parent Members and labels follow the parent.
	 * @param array{users: list<int>, roles: list<string>}|null $members   Own members; null = not restricted.
	 * @param int|null                                          $template_id         Template used.
	 * @param int                                               $created_by          Creator.
	 * @param string                                            $created_at          UTC.
	 * @param string                                            $updated_at          UTC.
	 * @param string|null                                       $deleted_at          UTC soft-delete time.
	 * @param string|null                                       $health_updated_at   UTC time the health was last saved.
	 */
	public function __construct(
		public readonly int $id,
		public readonly ?int $parent_id,
		public readonly string $path,
		public readonly int $depth,
		public readonly string $title,
		public readonly string $description,
		public readonly string $color,
		public readonly ?string $start_date,
		public readonly ?string $end_date,
		public readonly ?int $owner_id,
		public readonly string $status,
		public readonly ?string $completed_at,
		public readonly string $health,
		public readonly bool $health_manual,
		public readonly ?string $health_note,
		public readonly bool $inherit_from_parent,
		public readonly ?array $members,
		public readonly ?int $template_id,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly string $updated_at,
		public readonly ?string $deleted_at = null,
		public readonly ?string $health_updated_at = null
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row of `eorb_campaigns`.
	 */
	public static function from_row( array $row ): self {
		$int  = static fn( string $key ): ?int => isset( $row[ $key ] ) && (int) $row[ $key ] > 0 ? (int) $row[ $key ] : null;
		$str  = static fn( string $key ): ?string => isset( $row[ $key ] ) && '' !== (string) $row[ $key ] ? (string) $row[ $key ] : null;
		$date = static fn( string $key ): ?string => isset( $row[ $key ] ) && '' !== (string) $row[ $key ] && '0000-00-00' !== (string) $row[ $key ] ? substr( (string) $row[ $key ], 0, 10 ) : null;

		return new self(
			(int) ( $row['id'] ?? 0 ),
			$int( 'parent_id' ),
			(string) ( $row['path'] ?? '/' ),
			(int) ( $row['depth'] ?? 0 ),
			(string) ( $row['title'] ?? '' ),
			(string) ( $row['description'] ?? '' ),
			(string) ( $row['color'] ?? self::DEFAULT_COLOR ),
			$date( 'start_date' ),
			$date( 'end_date' ),
			$int( 'owner_id' ),
			(string) ( $row['status'] ?? self::STATUS_ACTIVE ),
			$str( 'completed_at' ),
			(string) ( $row['health'] ?? 'on_track' ),
			(bool) (int) ( $row['health_manual'] ?? 0 ),
			$str( 'health_note' ),
			(bool) (int) ( $row['inherit_from_parent'] ?? 1 ),
			self::members_from( $str( 'members' ) ),
			$int( 'template_id' ),
			(int) ( $row['created_by'] ?? 0 ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			$str( 'deleted_at' ),
			$str( 'health_updated_at' )
		);
	}

	/**
	 * Read the `members` JSON.
	 *
	 * @param string|null $json Stored value.
	 * @return array{users: list<int>, roles: list<string>}|null
	 */
	public static function members_from( ?string $json ): ?array {
		$value = Json::decode_or( $json, null );
		if ( ! is_array( $value ) ) {
			return null;
		}

		$users = isset( $value['users'] ) && is_array( $value['users'] ) ? $value['users'] : array();
		$roles = isset( $value['roles'] ) && is_array( $value['roles'] ) ? $value['roles'] : array();

		return array(
			'users' => array_values( array_unique( array_filter( array_map( 'intval', array_filter( $users, 'is_numeric' ) ), static fn( int $id ): bool => $id > 0 ) ) ),
			'roles' => array_values( array_unique( array_map( 'strval', array_filter( $roles, 'is_string' ) ) ) ),
		);
	}

	/**
	 * `CPN-{id}` (EO-PLAN-032).
	 */
	public function ref(): string {
		return Refs::campaign( $this->id );
	}

	/**
	 * IDs of the ancestors, top first (from the path).
	 *
	 * @return list<int>
	 */
	public function ancestor_ids(): array {
		$ids = array_map( 'intval', array_filter( explode( '/', $this->path ), 'is_numeric' ) );
		$ids = array_values( array_filter( $ids, fn( int $id ): bool => $id !== $this->id ) );

		return $ids;
	}

	/**
	 * Whether the campaign is soft-deleted.
	 */
	public function is_deleted(): bool {
		return null !== $this->deleted_at;
	}

	/**
	 * Whether the campaign is completed.
	 */
	public function is_completed(): bool {
		return self::STATUS_COMPLETED === $this->status;
	}
}
