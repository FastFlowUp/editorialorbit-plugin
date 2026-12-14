<?php
/**
 * `wp editorialorbit db migrate` and `wp editorialorbit db status` (EO-CORE-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Cli;

use EditorialOrbit\Core\Database\MigrationResult;
use EditorialOrbit\Core\Database\Migrator;
use EditorialOrbit\Core\Database\Schema;
use EditorialOrbit\Core\Database\SchemaRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades EditorialOrbit's database tables on the current site (use --url on multisite).
 */
final class DbCommand extends Command {

	/**
	 * Runs migrations.
	 *
	 * @var Migrator
	 */
	private Migrator $migrator;

	/**
	 * Reads the site's tables.
	 *
	 * @var SchemaRepository
	 */
	private SchemaRepository $schema;

	/**
	 * Build the command.
	 *
	 * @param Migrator         $migrator Runs migrations.
	 * @param SchemaRepository $schema   Reads the site's tables.
	 */
	public function __construct( Migrator $migrator, SchemaRepository $schema ) {
		$this->migrator = $migrator;
		$this->schema   = $schema;
	}

	/**
	 * Create missing tables and run pending migrations.
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit db migrate
	 *     wp editorialorbit db migrate --url=example.com/site2
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags (none).
	 */
	public function migrate( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );

		$result = $this->migrator->maybe_run();

		switch ( $result->status ) {
			case MigrationResult::MIGRATED:
				$this->success( sprintf( 'Database migrated from version %d to %d.', $result->from, $result->to ) );
				return;
			case MigrationResult::CURRENT:
				$this->success( sprintf( 'Database is up to date (version %d).', $result->to ) );
				return;
			case MigrationResult::NEWER:
				$this->warning( sprintf( 'Database version %d is newer than this plugin (%d). Nothing to do.', $result->from, $this->migrator->target_version() ) );
				return;
			case MigrationResult::LOCKED:
				$this->fail( 'Another migration is running. Try again in a few minutes.' );
				return;
			default:
				$this->fail( sprintf( 'Migration stopped at version %d: %s', $result->to, $result->error ) );
		}
	}

	/**
	 * Show the schema version and which tables exist.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit db status
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );

		$existing = $this->schema->existing_tables();
		$missing  = $this->schema->missing_tables();

		$this->print_items(
			$assoc_args,
			array(
				array(
					'stored_version' => $this->migrator->stored_version(),
					'code_version'   => $this->migrator->target_version(),
					'tables'         => sprintf( '%d of %d', count( $existing ), count( Schema::table_names() ) ),
					'missing'        => implode( ', ', $missing ),
					'locked'         => $this->migrator->is_locked() ? 'yes' : 'no',
				),
			),
			array( 'stored_version', 'code_version', 'tables', 'missing', 'locked' )
		);
	}
}
