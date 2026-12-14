<?php
/**
 * Library state of images, read for AI features (EO-WF-041).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Features;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Reads `eorb_assets_meta` only.
 */
final class ImageStateRepository extends Repository {

	/**
	 * Of these attachments, the ones archived or with expired rights, as a set.
	 *
	 * @param array $ids Attachment IDs.
	 * @phpstan-param list<int> $ids
	 * @return array<int, true>
	 */
	public function unusable( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository; placeholders built above.
		$rows = $this->db->get_col( $this->db->prepare( "SELECT attachment_id FROM %i WHERE attachment_id IN ({$placeholders}) AND (archived_at IS NOT NULL OR (expires_on IS NOT NULL AND expires_on < %s))", ...array_merge( array( $this->table( 'assets_meta' ) ), $ids, array( gmdate( 'Y-m-d' ) ) ) ) );

		return array_fill_keys( array_map( 'intval', $rows ), true );
	}
}
