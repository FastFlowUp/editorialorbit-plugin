<?php
/**
 * Archive and restore assets (EO-LIB-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Archive;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Archived files leave the media modal and the default Media views but keep working where they
 * are used (LIB rule 6): only `archived_at` changes. Permanent delete stays WordPress's own
 * `delete_post` rule.
 */
class ArchiveService {

	public const MAX_IDS = 500;

	/**
	 * Build it.
	 *
	 * @param AssetMetaRepository $assets   Asset meta.
	 * @param ActivityLogger|null $activity Activity log.
	 */
	public function __construct( private AssetMetaRepository $assets, private ?ActivityLogger $activity = null ) {}

	/**
	 * Archive attachments.
	 *
	 * @param array<int, int> $ids     Attachments.
	 * @param int             $user_id Who.
	 * @return int How many changed.
	 */
	public function archive( array $ids, int $user_id ): int {
		$count = 0;
		$rows  = $this->assets->find_many( $ids );
		foreach ( self::attachments( $ids ) as $id ) {
			if ( null !== ( $rows[ $id ]['archived_at'] ?? null ) ) {
				continue;
			}
			$this->assets->upsert(
				$id,
				array(
					'archived_at' => gmdate( 'Y-m-d H:i:s' ),
					'archived_by' => $user_id,
				)
			);
			$this->activity?->log( 'asset.archived', 'attachment', $id, array( 'actor_id' => $user_id ) );
			++$count;
		}

		return $count;
	}

	/**
	 * Restore archived attachments.
	 *
	 * @param array<int, int> $ids     Attachments.
	 * @param int             $user_id Who.
	 * @return int How many changed.
	 */
	public function restore( array $ids, int $user_id ): int {
		$count = 0;
		$rows  = $this->assets->find_many( $ids );
		foreach ( self::attachments( $ids ) as $id ) {
			if ( null === ( $rows[ $id ]['archived_at'] ?? null ) ) {
				continue;
			}
			$this->assets->upsert(
				$id,
				array(
					'archived_at' => null,
					'archived_by' => null,
				)
			);
			$this->activity?->log( 'asset.restored', 'attachment', $id, array( 'actor_id' => $user_id ) );
			++$count;
		}

		return $count;
	}

	/**
	 * Only real attachments, once each.
	 *
	 * @param array<int, int> $ids IDs.
	 * @return list<int>
	 */
	private static function attachments( array $ids ): array {
		return array_values( array_filter( array_unique( array_map( 'intval', $ids ) ), static fn( int $id ): bool => 'attachment' === get_post_type( $id ) ) );
	}
}
