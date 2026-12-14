<?php
/**
 * Provisioning keys (`eorb_scim_tokens`, EO-SSO-016).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Scim;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Modules\Sso\Support\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * A key is `eorb_scim_` + 40 random letters and digits (≈238 bits). Only its HMAC-SHA256 with a
 * derived site key and its last 4 characters are stored; the value is shown once.
 *
 * @phpstan-type TokenRow array{id: int, connection_id: int, name: string|null, token_hash: string, last4: string, created_by: int, created_at: string, last_used_at: string|null, last_used_ip: string|null, revoked_at: string|null, revoked_by: int}
 */
class ScimTokenRepository extends Repository {

	public const PREFIX     = 'eorb_scim_';
	public const MAX_ACTIVE = 2;

	/**
	 * A new random key.
	 */
	public static function new_key(): string {
		$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		$key      = '';
		for ( $i = 0; $i < 40; $i++ ) {
			$key .= $alphabet[ random_int( 0, 61 ) ];
		}

		return self::PREFIX . $key;
	}

	/**
	 * The stored hash of a key.
	 *
	 * @param string $key Key.
	 */
	public static function hash( string $key ): string {
		return Keys::hmac( $key, Keys::INFO_SCIM );
	}

	/**
	 * Decode a row.
	 *
	 * @param mixed $row Row.
	 * @return TokenRow|null
	 */
	private static function row( $row ): ?array {
		if ( ! is_array( $row ) ) {
			return null;
		}
		foreach ( array( 'id', 'connection_id', 'created_by', 'revoked_by' ) as $int ) {
			$row[ $int ] = (int) ( $row[ $int ] ?? 0 );
		}

		/**
		 * Decoded row.
		 *
		 * @var TokenRow $row
		 */
		return $row;
	}

	/**
	 * Create a key; returns the row ID and the key (shown once).
	 *
	 * @param int    $connection_id Connection.
	 * @param string $name          Name.
	 * @param int    $created_by    Who.
	 * @return array{id: int, key: string, last4: string}
	 */
	public function create( int $connection_id, string $name, int $created_by ): array {
		$key = self::new_key();
		$id  = $this->insert_row(
			'scim_tokens',
			array(
				'connection_id' => $connection_id,
				'name'          => '' !== $name ? substr( $name, 0, 100 ) : null,
				'token_hash'    => self::hash( $key ),
				'last4'         => substr( $key, -4 ),
				'created_by'    => $created_by,
				'created_at'    => $this->now(),
			)
		);

		return array(
			'id'    => $id,
			'key'   => $key,
			'last4' => substr( $key, -4 ),
		);
	}

	/**
	 * The live row for a presented key, or null.
	 *
	 * @param string $key Key.
	 * @return TokenRow|null
	 */
	public function find_live_by_key( string $key ): ?array {
		if ( ! str_starts_with( $key, self::PREFIX ) || 50 !== strlen( $key ) ) {
			return null;
		}
		$hash  = self::hash( $key );
		$table = $this->table( 'scim_tokens' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository; keys must be checked live.
		$row = self::row( $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE token_hash = %s AND revoked_at IS NULL', $table, $hash ), ARRAY_A ) );

		return null !== $row && hash_equals( $row['token_hash'], $hash ) ? $row : null;
	}

	/**
	 * One row by ID.
	 *
	 * @param int $id ID.
	 * @return TokenRow|null
	 */
	public function find( int $id ): ?array {
		$table = $this->table( 'scim_tokens' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		return self::row( $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A ) );
	}

	/**
	 * Live keys of a connection.
	 *
	 * @param int $connection_id Connection.
	 * @return list<TokenRow>
	 */
	public function live_for( int $connection_id ): array {
		$table = $this->table( 'scim_tokens' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- repository.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE connection_id = %d AND revoked_at IS NULL ORDER BY id', $table, $connection_id ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$decoded = self::row( $row );
			if ( null !== $decoded ) {
				$out[] = $decoded;
			}
		}

		return $out;
	}

	/**
	 * Remove (revoke) a key at once.
	 *
	 * @param int $id ID.
	 * @param int $by Who.
	 */
	public function revoke( int $id, int $by ): void {
		$this->db->update(
			$this->table( 'scim_tokens' ),
			array(
				'revoked_at' => $this->now(),
				'revoked_by' => $by,
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Delete a key row (temporary keys of the address check).
	 *
	 * @param int $id ID.
	 */
	public function delete( int $id ): void {
		$this->db->delete( $this->table( 'scim_tokens' ), array( 'id' => $id ) );
	}

	/**
	 * Record use, at most once a minute per key.
	 *
	 * @param array<string, mixed> $row Token row.
	 * @param string               $ip  IP address.
	 * @return bool Whether it was written.
	 */
	public function touch( array $row, string $ip ): bool {
		$last = isset( $row['last_used_at'] ) && is_string( $row['last_used_at'] ) ? strtotime( $row['last_used_at'] . ' UTC' ) : false;
		if ( false !== $last && time() - $last < MINUTE_IN_SECONDS ) {
			return false;
		}
		$this->db->update(
			$this->table( 'scim_tokens' ),
			array(
				'last_used_at' => $this->now(),
				'last_used_ip' => '' !== $ip ? $ip : null,
			),
			array( 'id' => (int) $row['id'] )
		);

		return true;
	}
}
