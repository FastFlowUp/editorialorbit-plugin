<?php
/**
 * Base class for every repository: the only place SQL is written (codebase.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database;

use EditorialOrbit\Support\Dates;
use Throwable;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Table names, inserts with error checks, transactions and the UTC clock.
 *
 * Table names are built on each call from `$wpdb->prefix`, so a repository follows
 * switch_to_blog() on multisite.
 */
abstract class Repository {

	/**
	 * The WordPress database object.
	 *
	 * @var wpdb
	 */
	protected wpdb $db;

	/**
	 * Build the repository.
	 *
	 * @param wpdb|null $db Database object; the global `$wpdb` when null.
	 */
	public function __construct( ?wpdb $db = null ) {
		global $wpdb;

		$this->db = $db ?? $wpdb;
	}

	/**
	 * Full table name for the current site, e.g. `table( 'tasks' )` → `wp_eorb_tasks`.
	 *
	 * @param string $name Table name without the `{prefix}eorb_` part.
	 */
	protected function table( string $name ): string {
		return $this->db->prefix . 'eorb_' . $name;
	}

	/**
	 * Now, in UTC, in the database format.
	 */
	protected function now(): string {
		return Dates::now_utc();
	}

	/**
	 * Insert one row and return its auto-increment ID (0 for tables without one).
	 *
	 * @param string                               $table  Table name without the `{prefix}eorb_` part.
	 * @param array<string, string|int|float|null> $data   Column => value.
	 * @param array<int, string>|null              $format Formats for `$wpdb->insert()`; guessed when null.
	 * @throws DatabaseException When the insert fails.
	 */
	protected function insert_row( string $table, array $data, ?array $format = null ): int {
		$result = $this->db->insert( $this->table( $table ), $data, $format );

		if ( false === $result ) {
			throw new DatabaseException( esc_html( sprintf( 'Insert into %s failed: %s', $table, $this->db->last_error ) ) );
		}

		return (int) $this->db->insert_id;
	}

	/**
	 * Run work inside a transaction: commit when it returns, roll back and rethrow when it throws.
	 *
	 * @template T
	 * @param callable(): T $work The work.
	 * @return T
	 * @throws Throwable Whatever the work throws, after the rollback.
	 */
	protected function transaction( callable $work ) {
		$this->db->query( 'START TRANSACTION' );

		try {
			$result = $work();
		} catch ( Throwable $error ) {
			$this->db->query( 'ROLLBACK' );
			throw $error;
		}

		$this->db->query( 'COMMIT' );

		return $result;
	}
}
