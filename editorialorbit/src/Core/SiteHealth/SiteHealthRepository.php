<?php
/**
 * Reads for the Site Health tests and the Info section (EO-CORE-013).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\SiteHealth;

use EditorialOrbit\Core\Database\Repository;
use EditorialOrbit\Core\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. Works on the current site's tables.
 */
class SiteHealthRepository extends Repository {

	/**
	 * Run gate states that let a post be published (data-model.md §3.7).
	 *
	 * @var list<string>
	 */
	public const PASSED_STATES = array( 'passed', 'passed_imported', 'overridden' );

	/**
	 * Activity actions that record a legitimate publish (hooks.md §3.7).
	 *
	 * @var list<string>
	 */
	public const PASSED_ACTIONS = array( 'gate.passed', 'gate.overridden', 'gate.passed_imported' );

	/**
	 * Published gated posts whose task's latest run never passed the gate and was neither
	 * overridden nor imported, with no `gate.*` pass in the Activity log: a raw SQL change
	 * or another bypass of WordPress's save functions (R34b, hooks.md §3.7).
	 *
	 * @param array<int, string> $post_types Gated post types.
	 * @param int                $limit      Most rows (hooks.md: capped at 500).
	 * @return list<array{task_id: int, post_id: int, title: string}>
	 */
	public function published_without_approval( array $post_types, int $limit ): array {
		if ( array() === $post_types || $limit <= 0 ) {
			return array();
		}

		$runs = $this->table( 'workflow_runs' );
		$args = array( $this->table( 'tasks' ), $this->db->posts, $runs, $runs );
		$sql  = 'SELECT t.id AS task_id, p.ID AS post_id, p.post_title AS title FROM %i t'
			. ' INNER JOIN %i p ON p.ID = t.post_id'
			. ' INNER JOIN %i r ON r.id = ( SELECT MAX( r2.id ) FROM %i r2 WHERE r2.task_id = t.id )'
			. " WHERE p.post_status = 'publish'"
			. ' AND p.post_type IN (' . implode( ',', array_fill( 0, count( $post_types ), '%s' ) ) . ')'
			. ' AND r.gate_state NOT IN (' . implode( ',', array_fill( 0, count( self::PASSED_STATES ), '%s' ) ) . ')'
			. ' AND NOT EXISTS ( SELECT 1 FROM %i a WHERE a.task_id = t.id AND a.action IN (' . implode( ',', array_fill( 0, count( self::PASSED_ACTIONS ), '%s' ) ) . ') )'
			. ' ORDER BY t.id ASC LIMIT %d';

		array_push( $args, ...$post_types );
		array_push( $args, ...self::PASSED_STATES );
		$args[] = $this->table( 'activity' );
		array_push( $args, ...self::PASSED_ACTIONS );
		$args[] = $limit;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Site Health must read current state; every value is a placeholder.
		$rows = $this->db->get_results( $this->db->prepare( $sql, ...$args ), ARRAY_A );

		$found = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[] = array(
				'task_id' => (int) $row['task_id'],
				'post_id' => (int) $row['post_id'],
				'title'   => (string) $row['title'],
			);
		}

		return $found;
	}

	/**
	 * Approximate row count of each schema table that exists on this site, from one
	 * `SHOW TABLE STATUS` (no full count of large tables on a support screen).
	 *
	 * @return array<string, int> Unprefixed table name => rows.
	 */
	public function table_rows(): array {
		$prefix = $this->db->prefix;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- support information, read once per Site Health view.
		$rows = $this->db->get_results( $this->db->prepare( 'SHOW TABLE STATUS LIKE %s', $this->db->esc_like( $prefix . 'eorb_' ) . '%' ), ARRAY_A );

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ substr( (string) $row['Name'], strlen( $prefix ) ) ] = (int) $row['Rows'];
		}

		$ordered = array();
		foreach ( Schema::table_names() as $name ) {
			if ( isset( $counts[ $name ] ) ) {
				$ordered[ $name ] = $counts[ $name ];
			}
		}

		return $ordered;
	}
}
