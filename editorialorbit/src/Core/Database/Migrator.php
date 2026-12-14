<?php
/**
 * Brings the current site's schema up to Schema::VERSION (EO-CORE-004, data-model.md §9).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database;

use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on admin_init, activation, wp_initialize_site, the network job and `wp editorialorbit db migrate`;
 * never on front-end or REST requests.
 */
class Migrator {

	public const VERSION_OPTION = 'eorb_db_version';
	public const LOCK_OPTION    = 'eorb_db_migration_lock';
	public const LOCK_SECONDS   = 600;

	/**
	 * Creates tables and logs steps.
	 *
	 * @var SchemaRepository
	 */
	private SchemaRepository $schema;

	/**
	 * Data migrations by version, ascending.
	 *
	 * @var array<int, Migration>
	 */
	private array $migrations = array();

	/**
	 * Version this code expects.
	 *
	 * @var int
	 */
	private int $target;

	/**
	 * Build the migrator.
	 *
	 * @param SchemaRepository      $schema     Creates tables and logs steps.
	 * @param array<int, Migration> $migrations Data migrations, any order.
	 * @param int|null              $target     Version to reach; Schema::VERSION when null (tests pass fixtures).
	 */
	public function __construct( SchemaRepository $schema, array $migrations, ?int $target = null ) {
		$this->schema = $schema;
		$this->target = $target ?? Schema::VERSION;

		foreach ( $migrations as $migration ) {
			$this->migrations[ $migration->version() ] = $migration;
		}

		ksort( $this->migrations );
	}

	/**
	 * Version this code expects.
	 */
	public function target_version(): int {
		return $this->target;
	}

	/**
	 * Version recorded for the current site (0 before the first install).
	 */
	public function stored_version(): int {
		return (int) get_option( self::VERSION_OPTION, 0 );
	}

	/**
	 * Whether another request holds a fresh lock.
	 */
	public function is_locked(): bool {
		$held = (int) get_option( self::LOCK_OPTION, 0 );

		return $held > 0 && $held > time() - self::LOCK_SECONDS;
	}

	/**
	 * Migrate when the stored version is older than the code's. Safe to call on every admin request.
	 *
	 * Steps (data-model.md §9): take the lock, dbDelta every table, run each data migration above the
	 * stored version in order, record the version after each step (so a failure never advances past
	 * the failed step), fire `eorb_db_migrated` and log `db.migrated`, release the lock.
	 */
	public function maybe_run(): MigrationResult {
		$from = $this->stored_version();

		if ( $from > $this->target ) {
			return new MigrationResult( MigrationResult::NEWER, $from, $from );
		}

		if ( $from === $this->target ) {
			return new MigrationResult( MigrationResult::CURRENT, $from, $from );
		}

		if ( ! $this->acquire_lock() ) {
			return new MigrationResult( MigrationResult::LOCKED, $from, $from );
		}

		$current = $from;

		try {
			$this->schema->install();

			for ( $version = $from + 1; $version <= $this->target; $version++ ) {
				if ( isset( $this->migrations[ $version ] ) ) {
					$this->migrations[ $version ]->up();
				}

				update_option( self::VERSION_OPTION, $version, true );
				$this->step_done( $current, $version );
				$current = $version;
			}
		} catch ( Throwable $error ) {
			$this->release_lock();
			$this->log_failure( $current, $error );

			return new MigrationResult( MigrationResult::FAILED, $from, $current, $error->getMessage() );
		}

		$this->release_lock();

		return new MigrationResult( MigrationResult::MIGRATED, $from, $current );
	}

	/**
	 * Announce and log one finished step.
	 *
	 * @param int $from Version before the step.
	 * @param int $to   Version after the step.
	 */
	private function step_done( int $from, int $to ): void {
		/**
		 * Fires after each migration step on the current site.
		 *
		 * @param int $from Version before the step.
		 * @param int $to   Version after the step.
		 */
		do_action( 'eorb_db_migrated', $from, $to );

		try {
			$this->schema->log_migrated( $from, $to, $this->source() );
		} catch ( Throwable $error ) {
			// The step itself succeeded; a missing log line must not undo it.
			$this->log_failure( $to, $error );
		}
	}

	/**
	 * Take the lock: a new option, or one older than 10 minutes (taken over).
	 */
	private function acquire_lock(): bool {
		$now = time();

		if ( add_option( self::LOCK_OPTION, $now, '', false ) ) {
			return true;
		}

		if ( $this->is_locked() ) {
			return false;
		}

		update_option( self::LOCK_OPTION, $now, false );

		return true;
	}

	/**
	 * Release the lock.
	 */
	private function release_lock(): void {
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * Where this run comes from, in `eorb_activity.source` terms.
	 */
	private function source(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}

		return wp_doing_cron() ? 'cron' : 'ui';
	}

	/**
	 * Write a failure to the PHP error log; the next admin request retries.
	 *
	 * @param int       $version Version the site stays at.
	 * @param Throwable $error   What went wrong.
	 */
	private function log_failure( int $version, Throwable $error ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a failed schema upgrade must reach the server log.
		error_log( sprintf( 'EditorialOrbit: database migration stopped at version %d: %s', $version, $error->getMessage() ) );
	}
}
