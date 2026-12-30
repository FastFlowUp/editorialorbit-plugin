<?php
/**
 * Reads and writes `eorb_identity_links`: which provider account belongs to which person.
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
 * @phpstan-type LinkRow array{id: int, connection_id: int, object_type: string, external_id: string, local_id: int, display_name: string|null, email: string|null, active: int, attributes: array<string, mixed>, last_login_at: string|null, provisioned_at: string|null, deactivated_at: string|null, created_at: string, updated_at: string}
 */
class IdentityLinkRepository extends Repository {

	/**
	 * Writable columns.
	 */
	private const COLUMNS = array( 'connection_id', 'object_type', 'external_id', 'local_id', 'display_name', 'email', 'active', 'attributes', 'last_login_at', 'provisioned_at', 'deactivated_at' );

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
		$this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE object_type = \'user\' AND local_id = %d', $table, $user_id ) );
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
