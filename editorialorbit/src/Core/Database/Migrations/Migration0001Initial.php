<?php
/**
 * Version 1: the 46 free Stage 1 tables, numbered 1–48 (EO-CORE-004, R74).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database\Migrations;

use EditorialOrbit\Core\Database\DatabaseException;
use EditorialOrbit\Core\Database\Migration;
use EditorialOrbit\Core\Database\SchemaRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The tables themselves are created from Schema by dbDelta before this runs; version 1 has no
 * data to move. up() confirms every table is there, so the version is never recorded for a
 * site whose tables could not be created.
 */
final class Migration0001Initial implements Migration {

	/**
	 * Reads the site's tables.
	 *
	 * @var SchemaRepository
	 */
	private SchemaRepository $schema;

	/**
	 * Build the migration.
	 *
	 * @param SchemaRepository $schema Reads the site's tables.
	 */
	public function __construct( SchemaRepository $schema ) {
		$this->schema = $schema;
	}

	/**
	 * Schema version 1.
	 */
	public function version(): int {
		return 1;
	}

	/**
	 * Check every table of the initial schema exists.
	 *
	 * @throws DatabaseException When a table is missing.
	 */
	public function up(): void {
		$missing = $this->schema->missing_tables();

		if ( array() !== $missing ) {
			throw new DatabaseException( esc_html( 'Initial tables missing: ' . implode( ', ', $missing ) ) );
		}
	}
}
