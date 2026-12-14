<?php
/**
 * A numbered data migration (data-model.md §9, step 4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * `MigrationNNNN*` classes implement this. Tables, columns and keys come from Schema through
 * dbDelta before any migration runs; a migration only moves or fixes data, or makes the rare
 * destructive change with an explicit ALTER TABLE.
 */
interface Migration {

	/**
	 * The schema version this migration brings the site to (the NNNN in the class name).
	 */
	public function version(): int;

	/**
	 * Do the work. Must be idempotent: it may run again after a crash part-way through.
	 */
	public function up(): void;
}
