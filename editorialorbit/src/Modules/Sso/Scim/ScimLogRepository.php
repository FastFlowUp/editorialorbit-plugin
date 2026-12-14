<?php
/**
 * Reads the provisioning log from `eorb_activity` (EO-SSO-016 "Recent changes").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The log is the Activity log's `scim.*` rows plus the turn-off and hand-over rows that
 * automatic account updates caused, for the last 30 days.
 */
class ScimLogRepository extends Repository {

	/**
	 * Rows, newest first.
	 *
	 * @param array<string, mixed> $filters `refused` (bool|null), `user_id`, `from`, `to` (UTC).
	 * @param int                  $offset  Offset.
	 * @param int                  $limit   Limit.
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public function rows( array $filters, int $offset, int $limit ): array {
		$from   = isset( $filters['from'] ) && is_string( $filters['from'] ) ? $filters['from'] : gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$sql    = "( object_type = 'scim' OR ( action IN ('sso.user_reactivated','sso.tasks_reassigned') AND actor_label = %s ) ) AND created_at >= %s";
		$params = array( $this->table( 'activity' ), 'Automatic account updates', $from );
		if ( isset( $filters['to'] ) && is_string( $filters['to'] ) ) {
			$sql     .= ' AND created_at <= %s';
			$params[] = $filters['to'];
		}
		if ( true === ( $filters['refused'] ?? null ) ) {
			$sql .= " AND action = 'scim.request_refused'";
		} elseif ( false === ( $filters['refused'] ?? null ) ) {
			$sql .= " AND action <> 'scim.request_refused'";
		}
		if ( (int) ( $filters['user_id'] ?? 0 ) > 0 ) {
			$sql     .= " AND object_id = %d AND action NOT LIKE 'scim.group%%' AND action <> 'scim.request_refused'";
			$params[] = (int) $filters['user_id'];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- repository; conditions built from constants.
		$total = (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $sql, $params ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- repository; conditions built from constants.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT id, object_type, object_id, action, meta, created_at FROM %i WHERE ' . $sql . ' ORDER BY id DESC LIMIT %d OFFSET %d', array_merge( $params, array( $limit, $offset ) ) ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$meta        = is_string( $row['meta'] ) ? json_decode( $row['meta'], true ) : null;
			$row['meta'] = is_array( $meta ) ? $meta : array();
			$out[]       = $row;
		}

		return array(
			'rows'  => $out,
			'total' => $total,
		);
	}
}
