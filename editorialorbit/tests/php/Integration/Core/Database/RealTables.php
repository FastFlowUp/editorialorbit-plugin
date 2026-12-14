<?php
/**
 * Lets schema tests create real tables.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Database;

use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Database\Schema;
use EditorialOrbit\Core\Database\SchemaRepository;

/**
 * The WordPress test case turns CREATE/DROP TABLE into TEMPORARY tables, which SHOW TABLES
 * can't see. Schema tests switch that off and clean up after themselves.
 */
trait RealTables {

	/**
	 * Stop rewriting CREATE/DROP TABLE to temporary tables for this test.
	 */
	protected function use_real_tables(): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Drop the current site's EditorialOrbit tables and forget its schema version.
	 */
	protected function reset_schema(): void {
		( new SchemaRepository() )->drop_tables();
		delete_option( Migrator::VERSION_OPTION );
		delete_option( Migrator::LOCK_OPTION );
	}

	/**
	 * Leave the current site as an installed plugin would: every table and the version, committed.
	 *
	 * DROP/CREATE TABLE commit implicitly, so option changes made after them would otherwise be
	 * rolled back by the test case while the table changes stay; later tests would then see a
	 * version without tables.
	 */
	protected function restore_schema(): void {
		global $wpdb;

		$this->reset_schema();
		( new Migrator( new SchemaRepository(), array() ) )->maybe_run();
		$wpdb->query( 'COMMIT' );
	}

	/**
	 * Unprefixed tables of the core schema (Schema::table_names()) that really exist on the
	 * current site. Tables with their own version option (Redirects, R905; Sites, SSO, Agents)
	 * aren't part of the core schema and are left out.
	 *
	 * @return array<int, string>
	 */
	protected function real_tables(): array {
		global $wpdb;

		$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'eorb_' ) . '%' ) );
		$names = array_map( static fn( $table ) => substr( (string) $table, strlen( $wpdb->prefix ) ), $found );
		$names = array_values( array_intersect( $names, Schema::table_names() ) );
		sort( $names );

		return $names;
	}
}
