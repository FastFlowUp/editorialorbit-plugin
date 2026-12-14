<?php
/**
 * SQL for the schema itself: create and upgrade tables, list them, drop them, log migrations.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Works on the current site's tables (`$wpdb->prefix`).
 */
class SchemaRepository extends Repository {

	/**
	 * Create missing tables, columns and keys with dbDelta. dbDelta never drops anything.
	 *
	 * @throws DatabaseException When a table is still missing afterwards.
	 */
	public function install(): void {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$this->db->last_error = '';
		dbDelta( array_values( Schema::tables( $this->db->prefix, $this->db->get_charset_collate() ) ) );

		$missing = $this->missing_tables();

		if ( array() !== $missing ) {
			throw new DatabaseException(
				esc_html( sprintf( 'Tables not created: %s. %s', implode( ', ', $missing ), $this->db->last_error ) )
			);
		}
	}

	/**
	 * Unprefixed names of the schema's tables that exist on this site.
	 *
	 * @return array<int, string>
	 */
	public function existing_tables(): array {
		$prefix = $this->db->prefix;
		$like   = $this->db->esc_like( $prefix . 'eorb_' ) . '%';
		$found  = $this->db->get_col( $this->db->prepare( 'SHOW TABLES LIKE %s', $like ) );
		$names  = array();

		foreach ( $found as $table ) {
			$names[] = substr( (string) $table, strlen( $prefix ) );
		}

		return array_values( array_intersect( Schema::table_names(), $names ) );
	}

	/**
	 * Unprefixed names of the schema's tables that are missing on this site.
	 *
	 * @return array<int, string>
	 */
	public function missing_tables(): array {
		return array_values( array_diff( Schema::table_names(), $this->existing_tables() ) );
	}

	/**
	 * Drop every schema table of this site. Only for the delete-all-data paths (EO-CORE-011).
	 */
	public function drop_tables(): void {
		foreach ( Schema::table_names() as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- delete-all-data path.
			$this->db->query( (string) $this->db->prepare( 'DROP TABLE IF EXISTS %i', $this->db->prefix . $name ) );
		}
	}

	/**
	 * Write the `db.migrated` activity entry for one migration step.
	 *
	 * @param int    $from   Version before the step.
	 * @param int    $to     Version after the step.
	 * @param string $source Activity source: `ui`, `cli` or `cron`.
	 * @throws DatabaseException When the insert fails.
	 */
	public function log_migrated( int $from, int $to, string $source ): void {
		$this->insert_row(
			'activity',
			array(
				'object_type'  => 'setting',
				'object_id'    => 0,
				'action'       => 'db.migrated',
				'actor_id'     => get_current_user_id(),
				'source'       => $source,
				'before_value' => Json::encode( array( 'version' => $from ) ),
				'after_value'  => Json::encode( array( 'version' => $to ) ),
				'created_at'   => $this->now(),
			),
			array( '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
	}
}
