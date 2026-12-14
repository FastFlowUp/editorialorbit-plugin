<?php
/**
 * Issued pairing codes on the main site (connector-protocol.md §3).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Pairing;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * A code's nonce is kept only as its SHA-256, in the option `eorb_site_code_{hash}`
 * (`{site_id, expires}`, not autoloaded) until it is spent or expires. Spending deletes that
 * option with one `DELETE`, so of two requests with the same code exactly one wins (MasterStore
 * requires the check and the write to be atomic); the spent marker `eorb_site_code_used_{hash}`
 * lets a second use answer `eorb_pairing_used` rather than `eorb_pairing_invalid`. purge() drops
 * both after expiry plus a day.
 */
class PairingCodeRepository extends Repository {

	private const PENDING = 'eorb_site_code_';
	private const USED    = 'eorb_site_code_used_';

	/**
	 * Remember an issued code.
	 *
	 * @param string $nonce   Code nonce.
	 * @param int    $expires Unix expiry.
	 * @param int    $site_id Site row.
	 */
	public function add( string $nonce, int $expires, int $site_id ): void {
		update_option(
			self::PENDING . self::hash( $nonce ),
			array(
				'site_id' => $site_id,
				'expires' => $expires,
			),
			false
		);
	}

	/**
	 * A code: `{site_id, expires, used}`, or null when unknown.
	 *
	 * @param string $nonce Code nonce.
	 * @return array{site_id: int, expires: int, used: bool}|null
	 */
	public function find( string $nonce ): ?array {
		$hash = self::hash( $nonce );
		foreach ( array(
			self::PENDING => false,
			self::USED    => true,
		) as $prefix => $used ) {
			wp_cache_delete( $prefix . $hash, 'options' );
			$stored = get_option( $prefix . $hash, null );
			if ( is_array( $stored ) ) {
				return array(
					'site_id' => (int) ( $stored['site_id'] ?? 0 ),
					'expires' => (int) ( $stored['expires'] ?? 0 ),
					'used'    => $used,
				);
			}
		}

		return null;
	}

	/**
	 * Spend a code; false when someone else already did.
	 *
	 * @param string $nonce Code nonce.
	 */
	public function spend( string $nonce ): bool {
		$hash   = self::hash( $nonce );
		$stored = $this->find( $nonce );
		if ( null === $stored || $stored['used'] ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the atomic spend; caches cleared below.
		$deleted = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE option_name = %s', $this->db->options, self::PENDING . $hash ) );
		wp_cache_delete( self::PENDING . $hash, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( 1 !== $deleted ) {
			return false;
		}

		update_option(
			self::USED . $hash,
			array(
				'site_id' => $stored['site_id'],
				'expires' => $stored['expires'],
			),
			false
		);

		return true;
	}

	/**
	 * Forget a site's unspent codes (a new code replaces them, or the site was removed).
	 *
	 * @param int $site_id Site.
	 */
	public function forget_site( int $site_id ): void {
		foreach ( $this->names( self::PENDING ) as $name ) {
			if ( str_starts_with( $name, self::USED ) ) {
				continue;
			}
			$stored = get_option( $name, null );
			if ( is_array( $stored ) && (int) ( $stored['site_id'] ?? 0 ) === $site_id ) {
				delete_option( $name );
			}
		}
	}

	/**
	 * Drop codes and spent markers a day after they expired.
	 *
	 * @param int $now Unix time.
	 * @return int How many.
	 */
	public function purge( int $now ): int {
		$dropped = 0;
		foreach ( $this->names( self::PENDING ) as $name ) {
			$stored = get_option( $name, null );
			if ( ! is_array( $stored ) || (int) ( $stored['expires'] ?? 0 ) + DAY_IN_SECONDS < $now ) {
				delete_option( $name );
				++$dropped;
			}
		}

		return $dropped;
	}

	/**
	 * Option names starting with a prefix.
	 *
	 * @param string $prefix Prefix.
	 * @return list<string>
	 */
	private function names( string $prefix ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- repository; a short list.
		$names = $this->db->get_col( $this->db->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s LIMIT 500', $this->db->options, $this->db->esc_like( $prefix ) . '%' ) );

		return array_values( array_map( 'strval', $names ) );
	}

	/**
	 * Stored form of a nonce.
	 *
	 * @param string $nonce Nonce.
	 */
	private static function hash( string $nonce ): string {
		return hash( 'sha256', $nonce );
	}
}
