<?php
/**
 * SQL for `eorb_sync_events`: pushes out and webhooks in.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * `direction` `out` (main site → site) or `in` (a webhook or a pulled event). `event_id` is
 * unique: a webhook delivered twice, or pulled after it arrived, is stored once (EO-HUB-004).
 *
 * @phpstan-type SyncEvent array{id: int, site_id: int, target_id: int|null, direction: string, event: string, event_id: string, payload: array<string, mixed>, status: string, attempts: int, error: string|null, created_at: string, processed_at: string|null}
 */
class SyncEventRepository extends Repository {

	/**
	 * Record an event; null when its `event_id` is already stored.
	 *
	 * @param int                  $site_id   Site.
	 * @param int|null             $target_id Target.
	 * @param string               $direction `in` or `out`.
	 * @param string               $event     Event name.
	 * @param string               $event_id  UUID.
	 * @param array<string, mixed> $payload   Payload.
	 * @param string               $status    `pending`, `done`, `failed`, `skipped`.
	 */
	public function record( int $site_id, ?int $target_id, string $direction, string $event, string $event_id, array $payload, string $status = 'pending' ): ?int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$done = $this->db->query(
			(string) $this->db->prepare(
				'INSERT IGNORE INTO %i (site_id, target_id, direction, event, event_id, payload, status, attempts, created_at) VALUES (%d, NULLIF(%d, 0), %s, %s, %s, %s, %s, 0, %s)',
				$this->table( 'sync_events' ),
				$site_id,
				(int) $target_id,
				substr( $direction, 0, 4 ),
				substr( $event, 0, 32 ),
				substr( $event_id, 0, 36 ),
				Json::encode( $payload ),
				$status,
				$this->now()
			)
		);

		return 1 === $done ? (int) $this->db->insert_id : null;
	}

	/**
	 * One event.
	 *
	 * @param int $id ID.
	 * @return SyncEvent|null
	 */
	public function find( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'sync_events' ), $id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Mark an event processed (or failed).
	 *
	 * @param int         $id     ID.
	 * @param string      $status `done`, `failed`, `skipped`.
	 * @param string|null $error  Error.
	 */
	public function finish( int $id, string $status, ?string $error = null ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$this->db->query( (string) $this->db->prepare( 'UPDATE %i SET status = %s, error = %s, attempts = attempts + 1, processed_at = %s WHERE id = %d', $this->table( 'sync_events' ), $status, $error, $this->now(), $id ) );
	}

	/**
	 * The last event received from a site (for `GET /connector/events?since_event_id=`).
	 *
	 * @param int $site_id Site.
	 */
	public function last_in_event_id( int $site_id ): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$id = $this->db->get_var( $this->db->prepare( "SELECT event_id FROM %i WHERE site_id = %d AND direction = 'in' ORDER BY id DESC LIMIT 1", $this->table( 'sync_events' ), $site_id ) );

		return is_string( $id ) && '' !== $id ? $id : null;
	}

	/**
	 * Events of a target, newest first.
	 *
	 * @param int $target_id Target.
	 * @param int $limit     How many.
	 * @return list<SyncEvent>
	 */
	public function for_target( int $target_id, int $limit = 20 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE target_id = %d ORDER BY id DESC LIMIT %d', $this->table( 'sync_events' ), $target_id, $limit ), ARRAY_A );

		return array_values( array_map( array( self::class, 'shape' ), $rows ?? array() ) );
	}

	/**
	 * Typed row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return SyncEvent
	 */
	private static function shape( array $row ): array {
		$payload = Json::decode_or( is_string( $row['payload'] ?? null ) ? $row['payload'] : null, array() );

		return array(
			'id'           => (int) $row['id'],
			'site_id'      => (int) $row['site_id'],
			'target_id'    => isset( $row['target_id'] ) ? (int) $row['target_id'] : null,
			'direction'    => (string) $row['direction'],
			'event'        => (string) $row['event'],
			'event_id'     => (string) $row['event_id'],
			'payload'      => is_array( $payload ) ? $payload : array(),
			'status'       => (string) $row['status'],
			'attempts'     => (int) $row['attempts'],
			'error'        => isset( $row['error'] ) ? (string) $row['error'] : null,
			'created_at'   => (string) $row['created_at'],
			'processed_at' => isset( $row['processed_at'] ) ? (string) $row['processed_at'] : null,
		);
	}
}
