<?php
/**
 * Reads other redirect plugins' tables for the import (EO-CORE-022).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only: `{prefix}redirection_items` (the Redirection plugin) and
 * `{prefix}rank_math_redirections` (Rank Math). Nothing here writes to them.
 */
final class ExternalRedirectsRepository extends Repository {

	public const REDIRECTION = 'redirection_items';
	public const RANK_MATH   = 'rank_math_redirections';

	/**
	 * Whether another plugin's table exists on this site.
	 *
	 * @param string $name Table name without the site prefix.
	 */
	public function has_table( string $name ): bool {
		$table = $this->db->prefix . $name;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check.
		return $table === $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) );
	}

	/**
	 * How many rows another plugin's table holds (0 when it isn't there).
	 *
	 * @param string $name Table name without the site prefix.
	 */
	public function count( string $name ): int {
		if ( ! $this->has_table( $name ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- another plugin's table, read once for a notice.
		return (int) $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i', $this->db->prefix . $name ) );
	}

	/**
	 * Redirection plugin rows, in ID order.
	 *
	 * @param int $limit Most rows.
	 * @return list<array<string, mixed>>
	 */
	public function redirection_rows( int $limit ): array {
		if ( ! $this->has_table( self::REDIRECTION ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- another plugin's table, read once for an import.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i ORDER BY id LIMIT %d', $this->db->prefix . self::REDIRECTION, $limit ), ARRAY_A );

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Rank Math rows that aren't in its trash, in ID order.
	 *
	 * @param int $limit Most rows.
	 * @return list<array<string, mixed>>
	 */
	public function rank_math_rows( int $limit ): array {
		if ( ! $this->has_table( self::RANK_MATH ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- another plugin's table, read once for an import.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM %i WHERE status <> 'trashed' ORDER BY id LIMIT %d", $this->db->prefix . self::RANK_MATH, $limit ), ARRAY_A );

		return is_array( $rows ) ? array_values( $rows ) : array();
	}
}
