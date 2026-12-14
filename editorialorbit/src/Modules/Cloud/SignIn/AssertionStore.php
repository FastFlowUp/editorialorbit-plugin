<?php
/**
 * Sign-in broker assertions already used (M8-T22, EO-CLD-031; R683).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Cloud\SignIn;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * One option per used assertion id (`eorb_cloud_jti_{hash}` = its expiry), written with
 * add_option(), which inserts only when the name is new, so two requests with the same assertion
 * can't both win. Expired ones are deleted from time to time.
 */
class AssertionStore extends Repository {

	public const PREFIX = 'eorb_cloud_jti_';

	/**
	 * Use an assertion id once: false when it was used before.
	 *
	 * @param string $jti        Assertion id.
	 * @param int    $expires_at Its expiry.
	 */
	public function claim( string $jti, int $expires_at ): bool {
		if ( 0 === wp_rand( 0, 19 ) ) {
			$this->prune();
		}

		return add_option( self::PREFIX . substr( hash( 'sha256', $jti ), 0, 40 ), (string) $expires_at, '', false );
	}

	/**
	 * Delete ids whose assertion expired more than ten minutes ago.
	 */
	public function prune(): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- housekeeping of short-lived rows.
		$deleted = $this->db->query( (string) $this->db->prepare( 'DELETE FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d', $this->db->options, $this->db->esc_like( self::PREFIX ) . '%', time() - 600 ) );

		return is_int( $deleted ) ? $deleted : 0;
	}
}
