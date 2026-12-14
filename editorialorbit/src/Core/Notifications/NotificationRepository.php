<?php
/**
 * SQL for `eorb_notifications` (data-model.md §3.23, R14).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The only SQL for notifications. Rows come back as arrays with `data` decoded.
 *
 * @phpstan-type Row array{id: int, user_id: int, event_type: string, task_id: int|null, object_type: string|null, object_id: int|null, actor_id: int, data: array<string, mixed>, link: string, group_key: string|null, read_at: string|null, email_status: string, emailed_at: string|null, created_at: string}
 */
class NotificationRepository extends Repository {

	public const EMAIL_NONE    = 'none';
	public const EMAIL_QUEUED  = 'queued';
	public const EMAIL_SENT    = 'sent';
	public const EMAIL_SKIPPED = 'skipped';
	public const EMAIL_FAILED  = 'failed';

	/**
	 * Add a notification.
	 *
	 * @param array<string, mixed> $row Columns: user_id, event_type, task_id, object_type, object_id, actor_id, data (array), link, group_key, read_at, email_status.
	 * @return int New ID.
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( array $row ): int {
		$data = array(
			'user_id'      => (int) $row['user_id'],
			'event_type'   => (string) $row['event_type'],
			'task_id'      => isset( $row['task_id'] ) ? (int) $row['task_id'] : null,
			'object_type'  => isset( $row['object_type'] ) ? (string) $row['object_type'] : null,
			'object_id'    => isset( $row['object_id'] ) ? (int) $row['object_id'] : null,
			'actor_id'     => (int) ( $row['actor_id'] ?? 0 ),
			'data'         => Json::encode( is_array( $row['data'] ?? null ) ? $row['data'] : array() ),
			'link'         => (string) ( $row['link'] ?? '' ),
			'group_key'    => isset( $row['group_key'] ) ? (string) $row['group_key'] : null,
			'read_at'      => isset( $row['read_at'] ) ? (string) $row['read_at'] : null,
			'email_status' => (string) ( $row['email_status'] ?? self::EMAIL_NONE ),
			'created_at'   => isset( $row['created_at'] ) ? (string) $row['created_at'] : $this->now(),
		);

		return $this->insert_row( 'notifications', $data );
	}

	/**
	 * One notification.
	 *
	 * @param int $id Notification ID.
	 * @return Row|null
	 */
	public function find( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row read.
		$row = $this->db->get_row(
			$this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table( 'notifications' ), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * A user's notifications, newest first.
	 *
	 * @param int   $user_id     User ID.
	 * @param bool  $unread_only Only unread ones.
	 * @param int   $page        Page, from 1.
	 * @param int   $per_page    Rows per page.
	 * @param array $event_types Only these event types (empty: every type).
	 * @phpstan-param list<string> $event_types
	 * @return list<Row>
	 */
	public function for_user( int $user_id, bool $unread_only, int $page, int $per_page, array $event_types = array() ): array {
		$offset               = max( 0, ( $page - 1 ) * $per_page );
		list( $where, $args ) = $this->user_filter( $user_id, $unread_only, $event_types );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds only placeholders.
		$sql = $this->db->prepare( "SELECT * FROM %i WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", ...array_merge( $args, array( $per_page, $offset ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$rows = $this->db->get_results( (string) $sql, ARRAY_A );

		return array_values( array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * How many notifications a user has.
	 *
	 * @param int   $user_id     User ID.
	 * @param bool  $unread_only Only unread ones.
	 * @param array $event_types Only these event types (empty: every type).
	 * @phpstan-param list<string> $event_types
	 */
	public function count_for_user( int $user_id, bool $unread_only, array $event_types = array() ): int {
		list( $where, $args ) = $this->user_filter( $user_id, $unread_only, $event_types );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds only placeholders.
		$sql = $this->db->prepare( "SELECT COUNT(*) FROM %i WHERE $where", ...$args );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		return (int) $this->db->get_var( (string) $sql );
	}

	/**
	 * The WHERE clause (placeholders only) and its values, table name first, for a user's list.
	 *
	 * @param int   $user_id     User ID.
	 * @param bool  $unread_only Only unread ones.
	 * @param array $event_types Only these event types (empty: every type).
	 * @phpstan-param list<string> $event_types
	 * @return array{0: literal-string, 1: list<int|string>}
	 */
	private function user_filter( int $user_id, bool $unread_only, array $event_types ): array {
		$where = 'user_id = %d';
		$args  = array( $this->table( 'notifications' ), $user_id );
		if ( $unread_only ) {
			$where .= ' AND read_at IS NULL';
		}
		if ( array() !== $event_types ) {
			$where .= ' AND event_type IN (' . implode( ', ', array_fill( 0, count( $event_types ), '%s' ) ) . ')';
			$args   = array_merge( $args, array_values( $event_types ) );
		}

		return array( $where, $args );
	}

	/**
	 * A user's unread count (the bell).
	 *
	 * @param int $user_id User ID.
	 */
	public function unread_count( int $user_id ): int {
		return $this->count_for_user( $user_id, true );
	}

	/**
	 * Mark one of the user's notifications read. Already read ones keep their time.
	 *
	 * @param int $id      Notification ID.
	 * @param int $user_id Owner.
	 * @return bool Whether the row exists and belongs to the user.
	 */
	public function mark_read( int $id, int $user_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row update.
		$this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET read_at = %s WHERE id = %d AND user_id = %d AND read_at IS NULL',
				$this->table( 'notifications' ),
				$this->now(),
				$id,
				$user_id
			)
		);

		$row = $this->find( $id );

		return null !== $row && $row['user_id'] === $user_id;
	}

	/**
	 * Mark every unread notification of the user read.
	 *
	 * @param int $user_id User ID.
	 * @return int Rows changed.
	 */
	public function mark_all_read( int $user_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk update of one user's rows.
		$result = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET read_at = %s WHERE user_id = %d AND read_at IS NULL',
				$this->table( 'notifications' ),
				$this->now(),
				$user_id
			)
		);

		return is_int( $result ) ? $result : 0;
	}

	/**
	 * Notifications waiting for their email in a group, oldest first.
	 *
	 * @param string $group_key `{user_id}:{task_id}`.
	 * @return list<Row>
	 */
	public function queued_in_group( string $group_key ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the job must see the current state.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT * FROM %i WHERE group_key = %s AND email_status = %s ORDER BY id ASC',
				$this->table( 'notifications' ),
				$group_key,
				self::EMAIL_QUEUED
			),
			ARRAY_A
		);

		return array_values( array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Move rows from one email status to another; only rows still in `$from` change, so two
	 * runs can't claim the same rows.
	 *
	 * @param int[]       $ids        Notification IDs.
	 * @param string      $from       Current status.
	 * @param string      $to         New status.
	 * @param string|null $emailed_at Time to record in `emailed_at`, or null to clear it.
	 * @return int Rows changed.
	 */
	public function set_email_status( array $ids, string $from, string $to, ?string $emailed_at = null ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$table        = $this->table( 'notifications' );

		if ( null === $emailed_at ) {
			$sql = $this->db->prepare(
				"UPDATE %i SET email_status = %s, emailed_at = NULL WHERE email_status = %s AND id IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %d per ID.
				$table,
				$to,
				$from,
				...$ids
			);
		} else {
			$sql = $this->db->prepare(
				"UPDATE %i SET email_status = %s, emailed_at = %s WHERE email_status = %s AND id IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %d per ID.
				$table,
				$to,
				$emailed_at,
				$from,
				...$ids
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		$result = $this->db->query( (string) $sql );

		return is_int( $result ) ? $result : 0;
	}

	/**
	 * Turn a database row into typed values.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return Row
	 */
	private static function hydrate( array $row ): array {
		$data = Json::decode_or( is_string( $row['data'] ?? null ) ? $row['data'] : null, array() );

		return array(
			'id'           => (int) $row['id'],
			'user_id'      => (int) $row['user_id'],
			'event_type'   => (string) $row['event_type'],
			'task_id'      => null === $row['task_id'] ? null : (int) $row['task_id'],
			'object_type'  => null === $row['object_type'] ? null : (string) $row['object_type'],
			'object_id'    => null === $row['object_id'] ? null : (int) $row['object_id'],
			'actor_id'     => (int) $row['actor_id'],
			'data'         => is_array( $data ) ? $data : array(),
			'link'         => (string) $row['link'],
			'group_key'    => null === $row['group_key'] ? null : (string) $row['group_key'],
			'read_at'      => null === $row['read_at'] ? null : (string) $row['read_at'],
			'email_status' => (string) $row['email_status'],
			'emailed_at'   => null === $row['emailed_at'] ? null : (string) $row['emailed_at'],
			'created_at'   => (string) $row['created_at'],
		);
	}
}
