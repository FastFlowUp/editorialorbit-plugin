<?php
/**
 * Reads and writes `eorb_identity_links`: people, SCIM groups and group memberships.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Identity;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Rows come back as arrays with `attributes` decoded. One `user` row per person per connection
 * is enforced here (data-model.md E3).
 *
 * @phpstan-type LinkRow array{id: int, connection_id: int, object_type: string, external_id: string, scim_id: string|null, scim_external_id: string|null, user_name: string|null, local_id: int, display_name: string|null, email: string|null, source: string, active: int, attributes: array<string, mixed>, last_login_at: string|null, provisioned_at: string|null, deactivated_at: string|null, created_at: string, updated_at: string}
 */
class IdentityLinkRepository extends Repository {

	/**
	 * Writable columns.
	 */
	private const COLUMNS = array( 'connection_id', 'object_type', 'external_id', 'scim_id', 'scim_external_id', 'user_name', 'local_id', 'display_name', 'email', 'source', 'active', 'attributes', 'last_login_at', 'provisioned_at', 'deactivated_at' );

	/**
	 * Decode a row.
	 *
	 * @param array<string, mixed>|null $row Row.
	 * @return LinkRow|null
	 */
	private static function row( $row ): ?array {
		if ( ! is_array( $row ) ) {
			return null;
		}
		$attributes        = is_string( $row['attributes'] ?? null ) ? json_decode( (string) $row['attributes'], true ) : null;
		$row['attributes'] = is_array( $attributes ) ? $attributes : array();
		foreach ( array( 'id', 'connection_id', 'local_id', 'active' ) as $int ) {
			$row[ $int ] = (int) ( $row[ $int ] ?? 0 );
		}

		/**
		 * Decoded row.
		 *
		 * @var LinkRow $row
		 */
		return $row;
	}

	/**
	 * Decode rows.
	 *
	 * @param mixed $rows Rows.
	 * @return list<LinkRow>
	 */
	private static function rows( $rows ): array {
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$decoded = self::row( $row );
			if ( null !== $decoded ) {
				$out[] = $decoded;
			}
		}

		return $out;
	}

	/**
	 * One row by ID.
	 *
	 * @param int $id ID.
	 * @return LinkRow|null
	 */
	public function find( int $id ): ?array {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return self::row( $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A ) );
	}

	/**
	 * A person's link by the provider's stable ID.
	 *
	 * @param int    $connection_id Connection.
	 * @param string $external_id   Provider ID.
	 * @return LinkRow|null
	 */
	public function find_user( int $connection_id, string $external_id ): ?array {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return self::row( $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE connection_id = %d AND object_type = \'user\' AND external_id = %s', $table, $connection_id, $external_id ), ARRAY_A ) );
	}

	/**
	 * A WordPress user's link on a connection.
	 *
	 * @param int $connection_id Connection.
	 * @param int $user_id       User.
	 * @return LinkRow|null
	 */
	public function find_user_by_local( int $connection_id, int $user_id ): ?array {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return self::row( $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE connection_id = %d AND object_type = \'user\' AND local_id = %d', $table, $connection_id, $user_id ), ARRAY_A ) );
	}

	/**
	 * Every `user` link of a WordPress user (any connection).
	 *
	 * @param int $user_id User.
	 * @return list<LinkRow>
	 */
	public function user_links_for( int $user_id ): array {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return self::rows( $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE object_type = \'user\' AND local_id = %d ORDER BY id', $table, $user_id ), ARRAY_A ) );
	}

	/**
	 * A row by our SCIM ID.
	 *
	 * @param int    $connection_id Connection.
	 * @param string $object_type   `user` or `group`.
	 * @param string $scim_id       UUID.
	 * @return LinkRow|null
	 */
	public function find_by_scim_id( int $connection_id, string $object_type, string $scim_id ): ?array {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return self::row( $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE connection_id = %d AND object_type = %s AND scim_id = %s', $table, $connection_id, $object_type, $scim_id ), ARRAY_A ) );
	}

	/**
	 * Rows of a type on a connection, filtered by exact column values, paged.
	 *
	 * @param int                  $connection_id Connection.
	 * @param string               $object_type   Type.
	 * @param array<string, mixed> $where         Column => value (`user_name`, `scim_external_id`, `email`, `active`, `display_name`, `external_id`; `scim_only` true = rows with a SCIM ID).
	 * @param int                  $offset        Offset.
	 * @param int                  $limit         Limit.
	 * @return array{rows: list<LinkRow>, total: int}
	 */
	public function search( int $connection_id, string $object_type, array $where, int $offset = 0, int $limit = 100 ): array {
		$table  = $this->table( 'identity_links' );
		$sql    = 'connection_id = %d AND object_type = %s';
		$params = array( $table, $connection_id, $object_type );
		foreach ( $where as $column => $value ) {
			if ( 'scim_only' === $column ) {
				$sql .= $value ? ' AND scim_id IS NOT NULL' : '';
				continue;
			}
			if ( ! in_array( $column, array( 'user_name', 'scim_external_id', 'email', 'active', 'display_name', 'external_id' ), true ) ) {
				continue;
			}
			if ( 'active' === $column ) {
				$sql     .= ' AND active = %d';
				$params[] = $value ? 1 : 0;
				continue;
			}
			// Case-insensitive match (SCIM `userName` and `displayName` are case-insensitive).
			$sql     .= ' AND LOWER(%i) = LOWER(%s)';
			$params[] = $column;
			$params[] = (string) $value;
		}
		$count_sql = 'SELECT COUNT(*) FROM %i WHERE ' . $sql;
		$rows_sql  = 'SELECT * FROM %i WHERE ' . $sql . ' ORDER BY id LIMIT %d OFFSET %d';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- repository; built from literal pieces, columns from an allow-list as %i.
		$total = (int) $this->db->get_var( $this->db->prepare( $count_sql, $params ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- repository; built from literal pieces, columns from an allow-list as %i.
		$rows = $this->db->get_results( $this->db->prepare( $rows_sql, array_merge( $params, array( $limit, $offset ) ) ), ARRAY_A );

		return array(
			'rows'  => self::rows( $rows ),
			'total' => $total,
		);
	}

	/**
	 * Insert a row.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @throws DatabaseException When it fails (e.g. a second `user` row for the same person).
	 */
	public function insert( array $data ): int {
		if ( 'user' === ( $data['object_type'] ?? '' ) && null !== $this->find_user_by_local( (int) $data['connection_id'], (int) ( $data['local_id'] ?? 0 ) ) ) {
			throw new DatabaseException( 'This WordPress user is already linked on this connection.' );
		}
		$now               = $this->now();
		$row               = $this->encode( $data );
		$row['created_at'] = $now;
		$row['updated_at'] = $now;
		$row['source']   ??= 'sso';

		return $this->insert_row( 'identity_links', $row );
	}

	/**
	 * Change columns.
	 *
	 * @param int                  $id   Row.
	 * @param array<string, mixed> $data Columns.
	 */
	public function update( int $id, array $data ): void {
		$row = $this->encode( $data );
		if ( array() === $row ) {
			return;
		}
		$row['updated_at'] = $this->now();
		$this->db->update( $this->table( 'identity_links' ), $row, array( 'id' => $id ) );
	}

	/**
	 * Delete one row.
	 *
	 * @param int $id Row.
	 */
	public function delete( int $id ): void {
		$this->db->delete( $this->table( 'identity_links' ), array( 'id' => $id ) );
	}

	/**
	 * Delete every row of a WordPress user (`deleted_user`).
	 *
	 * @param int $user_id User.
	 */
	public function delete_for_user( int $user_id ): void {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE object_type IN (\'user\',\'member\') AND local_id = %d', $table, $user_id ) );
	}

	/**
	 * Whether SCIM has sent groups for a connection (they then decide a person's groups).
	 *
	 * @param int $connection_id Connection.
	 */
	public function has_groups( int $connection_id ): bool {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE connection_id = %d AND object_type = \'group\' LIMIT 1', $table, $connection_id ) );
	}

	/**
	 * SCIM groups of a connection with their member counts.
	 *
	 * @param int $connection_id Connection.
	 * @return list<array{id: int, scim_id: string|null, external_id: string, display_name: string, members: int}>
	 */
	public function groups_with_counts( int $connection_id ): array {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT g.id, g.scim_id, g.external_id, g.display_name, (SELECT COUNT(*) FROM %i m WHERE m.connection_id = g.connection_id AND m.object_type = \'member\' AND m.external_id = g.external_id) AS members FROM %i g WHERE g.connection_id = %d AND g.object_type = \'group\' ORDER BY g.display_name', $table, $table, $connection_id ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'           => (int) $row['id'],
				'scim_id'      => null === $row['scim_id'] ? null : (string) $row['scim_id'],
				'external_id'  => (string) $row['external_id'],
				'display_name' => (string) $row['display_name'],
				'members'      => (int) $row['members'],
			);
		}

		return $out;
	}

	/**
	 * Member user IDs of a group.
	 *
	 * @param int    $connection_id     Connection.
	 * @param string $group_external_id The group row's `external_id`.
	 * @return list<int>
	 */
	public function member_ids( int $connection_id, string $group_external_id ): array {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT local_id FROM %i WHERE connection_id = %d AND object_type = \'member\' AND external_id = %s ORDER BY local_id', $table, $connection_id, $group_external_id ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * Display names and external IDs of the SCIM groups a user belongs to.
	 *
	 * @param int $connection_id Connection.
	 * @param int $user_id       User.
	 * @return list<string>
	 */
	public function group_names_for_user( int $connection_id, int $user_id ): array {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		$rows  = $this->db->get_results( $this->db->prepare( 'SELECT g.external_id, g.display_name FROM %i m JOIN %i g ON g.connection_id = m.connection_id AND g.object_type = \'group\' AND g.external_id = m.external_id WHERE m.connection_id = %d AND m.object_type = \'member\' AND m.local_id = %d', $table, $table, $connection_id, $user_id ), ARRAY_A );
		$names = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$names[] = (string) $row['display_name'];
			$names[] = (string) $row['external_id'];
		}

		return array_values( array_unique( array_filter( $names ) ) );
	}

	/**
	 * Add members (ignores existing ones).
	 *
	 * @param int             $connection_id     Connection.
	 * @param string          $group_external_id Group.
	 * @param array<int, int> $user_ids          Users.
	 * @return list<int> Users actually added.
	 */
	public function add_members( int $connection_id, string $group_external_id, array $user_ids ): array {
		$existing = $this->member_ids( $connection_id, $group_external_id );
		$added    = array();
		foreach ( array_unique( $user_ids ) as $user_id ) {
			if ( $user_id <= 0 || in_array( $user_id, $existing, true ) ) {
				continue;
			}
			$this->insert(
				array(
					'connection_id' => $connection_id,
					'object_type'   => 'member',
					'external_id'   => $group_external_id,
					'local_id'      => $user_id,
					'source'        => 'scim',
				)
			);
			$added[] = $user_id;
		}

		return $added;
	}

	/**
	 * Remove members.
	 *
	 * @param int             $connection_id     Connection.
	 * @param string          $group_external_id Group.
	 * @param array<int, int> $user_ids          Users; every member when null.
	 * @return list<int> Users actually removed.
	 */
	public function remove_members( int $connection_id, string $group_external_id, ?array $user_ids = null ): array {
		$existing = $this->member_ids( $connection_id, $group_external_id );
		$removed  = null === $user_ids ? $existing : array_values( array_intersect( $existing, $user_ids ) );
		foreach ( $removed as $user_id ) {
			$this->db->delete(
				$this->table( 'identity_links' ),
				array(
					'connection_id' => $connection_id,
					'object_type'   => 'member',
					'external_id'   => $group_external_id,
					'local_id'      => $user_id,
				)
			);
		}

		return $removed;
	}

	/**
	 * Remove every membership row of a user on a connection.
	 *
	 * @param int $connection_id Connection.
	 * @param int $user_id       User.
	 */
	public function remove_user_memberships( int $connection_id, int $user_id ): void {
		$this->db->delete(
			$this->table( 'identity_links' ),
			array(
				'connection_id' => $connection_id,
				'object_type'   => 'member',
				'local_id'      => $user_id,
			)
		);
	}

	/**
	 * Linked people of a connection (or every connection when 0), newest sign-in first.
	 *
	 * @param int $connection_id Connection, or 0.
	 * @return list<LinkRow>
	 */
	public function people( int $connection_id = 0 ): array {
		$table = $this->table( 'identity_links' );
		if ( $connection_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
			return self::rows( $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE connection_id = %d AND object_type = \'user\' ORDER BY last_login_at DESC, id DESC LIMIT 1000', $table, $connection_id ), ARRAY_A ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return self::rows( $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE object_type = \'user\' ORDER BY last_login_at DESC, id DESC LIMIT 1000', $table ), ARRAY_A ) );
	}

	/**
	 * Keep known columns, JSON-encode `attributes`.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return array<string, string|int|float|null>
	 */
	private function encode( array $data ): array {
		$row = array();
		foreach ( $data as $key => $value ) {
			if ( ! in_array( $key, self::COLUMNS, true ) ) {
				continue;
			}
			if ( 'attributes' === $key ) {
				$row[ $key ] = null === $value ? null : (string) wp_json_encode( $value );
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? 1 : 0;
			}
			$row[ $key ] = is_scalar( $value ) || null === $value ? $value : null;
		}

		return $row;
	}
}
