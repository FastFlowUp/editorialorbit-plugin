<?php
/**
 * SCIM queries on `eorb_identity_links` (filters and paging).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * People linked by single sign-on have no SCIM `userName` yet: `userName` filters fall back to
 * their email so the provider can match them before it creates anyone. People SCIM deleted
 * (no SCIM ID, source `scim`) aren't listed.
 */
class ScimLinkRepository extends Repository {

	/**
	 * Filter attribute → column, per type.
	 */
	private const COLUMNS = array(
		'user'  => array(
			'username'     => 'user_name',
			'externalid'   => 'scim_external_id',
			'emails.value' => 'email',
			'active'       => 'active',
			'id'           => 'scim_id',
		),
		'group' => array(
			'displayname' => 'display_name',
			'externalid'  => 'scim_external_id',
			'id'          => 'scim_id',
		),
	);

	/**
	 * Attributes a type may be filtered on.
	 *
	 * @param string $object_type `user` or `group`.
	 * @return array<int, string>
	 */
	public static function filterable( string $object_type ): array {
		return array_keys( self::COLUMNS[ $object_type ] ?? array() );
	}

	/**
	 * IDs of matching rows, paged.
	 *
	 * @param int                                    $connection_id Link connection ID.
	 * @param string                                 $object_type   `user` or `group`.
	 * @param array<int, array{0: string, 1: mixed}> $terms         Parsed filter.
	 * @param int                                    $offset        Offset.
	 * @param int                                    $limit         Limit.
	 * @return array{ids: list<int>, total: int}
	 */
	public function search( int $connection_id, string $object_type, array $terms, int $offset, int $limit ): array {
		$table  = $this->table( 'identity_links' );
		$sql    = 'connection_id = %d AND object_type = %s';
		$params = array( $table, $connection_id, $object_type );
		if ( 'user' === $object_type ) {
			// People SCIM deleted (no SCIM ID, source scim) are gone for the provider.
			$sql .= " AND NOT ( scim_id IS NULL AND source = 'scim' )";
		}
		foreach ( $terms as $term ) {
			$column = self::COLUMNS[ $object_type ][ $term[0] ] ?? null;
			if ( null === $column ) {
				continue;
			}
			if ( 'active' === $column ) {
				$sql     .= ' AND active = %d';
				$params[] = $term[1] ? 1 : 0;
				continue;
			}
			if ( null === $term[1] ) {
				$sql     .= ' AND %i IS NULL';
				$params[] = $column;
				continue;
			}
			if ( 'user_name' === $column ) {
				$sql     .= ' AND ( LOWER(user_name) = LOWER(%s) OR ( user_name IS NULL AND LOWER(email) = LOWER(%s) ) )';
				$params[] = (string) $term[1];
				$params[] = (string) $term[1];
				continue;
			}
			$sql     .= ' AND LOWER(%i) = LOWER(%s)';
			$params[] = $column;
			$params[] = (string) $term[1];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- repository; columns from an allow-list.
		$total = (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $sql, $params ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- repository; columns from an allow-list.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT id FROM %i WHERE ' . $sql . ' ORDER BY id LIMIT %d OFFSET %d', array_merge( $params, array( $limit, $offset ) ) ) );

		return array(
			'ids'   => array_map( 'intval', $ids ),
			'total' => $total,
		);
	}

	/**
	 * A `user` row with this SCIM userName (or, without one, this email), other than `$except`.
	 *
	 * @param int    $connection_id Link connection ID.
	 * @param string $user_name     userName.
	 * @param int    $except        Row to ignore.
	 */
	public function user_name_taken( int $connection_id, string $user_name, int $except = 0 ): bool {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE connection_id = %d AND object_type = \'user\' AND scim_id IS NOT NULL AND LOWER(user_name) = LOWER(%s) AND id <> %d LIMIT 1', $table, $connection_id, $user_name, $except ) );
	}

	/**
	 * A `group` row with this display name or external ID, other than `$except`.
	 *
	 * @param int    $connection_id Link connection ID.
	 * @param string $display_name  displayName.
	 * @param string $external_id   Group key.
	 * @param int    $except        Row to ignore.
	 */
	public function group_taken( int $connection_id, string $display_name, string $external_id, int $except = 0 ): bool {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE connection_id = %d AND object_type = \'group\' AND ( LOWER(display_name) = LOWER(%s) OR external_id = %s ) AND id <> %d LIMIT 1', $table, $connection_id, $display_name, $external_id, $except ) );
	}

	/**
	 * User IDs for SCIM user IDs on a connection.
	 *
	 * @param int                $connection_id Link connection ID.
	 * @param array<int, string> $scim_ids     SCIM IDs.
	 * @return array<string, int> SCIM ID (lower case) => user ID.
	 */
	public function users_by_scim_ids( int $connection_id, array $scim_ids ): array {
		$scim_ids = array_values( array_unique( array_filter( array_map( 'strval', $scim_ids ) ) ) );
		if ( array() === $scim_ids ) {
			return array();
		}
		$table        = $this->table( 'identity_links' );
		$placeholders = implode( ',', array_fill( 0, count( $scim_ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- repository; placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT scim_id, local_id FROM %i WHERE connection_id = %d AND object_type = \'user\' AND scim_id IN (' . $placeholders . ')', array_merge( array( $table, $connection_id ), $scim_ids ) ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ strtolower( (string) $row['scim_id'] ) ] = (int) $row['local_id'];
		}

		return $out;
	}

	/**
	 * SCIM IDs and names of users, for a group's members.
	 *
	 * @param int             $connection_id Link connection ID.
	 * @param array<int, int> $user_ids User IDs.
	 * @return list<array{value: string, display: string}>
	 */
	public function member_refs( int $connection_id, array $user_ids ): array {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		if ( array() === $user_ids ) {
			return array();
		}
		$table        = $this->table( 'identity_links' );
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- repository; placeholders built above.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT scim_id, local_id, display_name, email FROM %i WHERE connection_id = %d AND object_type = \'user\' AND scim_id IS NOT NULL AND local_id IN (' . $placeholders . ') ORDER BY local_id', array_merge( array( $table, $connection_id ), $user_ids ) ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'value'   => (string) $row['scim_id'],
				'display' => (string) ( $row['display_name'] ?? $row['email'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * Groups (SCIM ID and name) a user belongs to on a connection.
	 *
	 * @param int $connection_id Link connection ID.
	 * @param int $user_id       User.
	 * @return list<array{value: string, display: string}>
	 */
	public function groups_of( int $connection_id, int $user_id ): array {
		$table = $this->table( 'identity_links' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT g.scim_id, g.display_name FROM %i m JOIN %i g ON g.connection_id = m.connection_id AND g.object_type = \'group\' AND g.external_id = m.external_id WHERE m.connection_id = %d AND m.object_type = \'member\' AND m.local_id = %d ORDER BY g.display_name', $table, $table, $connection_id, $user_id ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'value'   => (string) $row['scim_id'],
				'display' => (string) $row['display_name'],
			);
		}

		return $out;
	}
}
