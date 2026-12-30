<?php
/**
 * `wp editorialorbit import` (importer-bundle.md §2.1, EO-IMP-004, M2-T15).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Cli;

use EditorialOrbit\Core\Cli\Command;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Import\Bundle\Entities;
use EditorialOrbit\Modules\Import\ImportRun;
use EditorialOrbit\Modules\Import\ImportService;
use WP_CLI;
use WP_CLI\Utils;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Imports an EditorialOrbit Importer bundle.
 */
final class ImportCommand extends Command {

	/**
	 * Build the command.
	 *
	 * @param callable(): ImportService $service Lazy service.
	 */
	public function __construct( private $service ) {
	}

	/**
	 * Import a bundle written by the EditorialOrbit Importer.
	 *
	 * Validates the bundle, then imports labels, fields, the users map, teams, workflows,
	 * campaigns, files, tasks and posts, editor content, links, briefs, comments, publishing
	 * destinations and history, in that order. An interrupted run of the same bundle resumes
	 * where it stopped. Exits with 1 when anything failed.
	 *
	 * The user that owns the import comes from WP-CLI's global `--user=<id|login|email>`, which
	 * is required. It isn't declared below: a command argument named like a global one makes
	 * WP-CLI warn on every command it runs.
	 *
	 * ## OPTIONS
	 *
	 * <bundle>
	 * : Path to bundle.zip.
	 *
	 * [--dry-run]
	 * : Validate and plan only; write nothing.
	 *
	 * [--overwrite]
	 * : Let the source win over records edited on this site since the last import.
	 *
	 * [--keep-bundle]
	 * : Keep the unpacked bundle after the import.
	 *
	 * [--only=<entities>]
	 * : Comma-separated entities to import (labels, fields, users, teams, workflows, campaigns, tasks, history, briefs, comments, assets).
	 *
	 * [--batch=<n>]
	 * : Records per batch (files always go 25 at a time).
	 * ---
	 * default: 100
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp editorialorbit import bundle.zip --user=admin --dry-run
	 *     wp editorialorbit import bundle.zip --user=admin
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$bundle = (string) ( $args[0] ?? '' );
		// `--user` is WP-CLI's global option: it sets the current user before the command runs.
		// The `user` key is kept for callers that invoke the command directly.
		$user = isset( $assoc_args['user'] ) ? self::user( (string) $assoc_args['user'] ) : ( get_current_user_id() > 0 ? wp_get_current_user() : null );
		if ( null === $user ) {
			$this->fail( __( 'Choose the user that owns this import', 'editorialorbit' ) . ' (--user=<id|login|email>).' );
			return;
		}
		if ( '' === $bundle || ! is_readable( $bundle ) ) {
			/* translators: %s: file path. */
			$this->fail( sprintf( __( 'Can\'t read the bundle %s.', 'editorialorbit' ), $bundle ) );
			return;
		}

		$only = array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args['only'] ?? '' ) ) ) ) );
		foreach ( $only as $entity ) {
			if ( ! Entities::is_entity( $entity ) ) {
				/* translators: %s: entity name. */
				$this->fail( sprintf( __( 'Unknown entity "%s" in --only.', 'editorialorbit' ), $entity ) );
				return;
			}
		}

		$previous = get_current_user_id();
		wp_set_current_user( $user->ID );
		try {
			$this->import( $bundle, $user, $only, $assoc_args );
		} finally {
			wp_set_current_user( $previous );
		}
	}

	/**
	 * Make (or resume) the run and drive it to its end.
	 *
	 * @param string                $bundle     Bundle path.
	 * @param WP_User               $user       Who it runs as.
	 * @param string[]              $only       Entities to import (all when empty).
	 * @param array<string, string> $assoc_args Options.
	 */
	private function import( string $bundle, WP_User $user, array $only, array $assoc_args ): void {
		$service = ( $this->service )();
		try {
			$made = $service->create_cli(
				$bundle,
				$user->ID,
				array(
					'dry_run'     => Utils\get_flag_value( $assoc_args, 'dry-run', false ),
					'overwrite'   => Utils\get_flag_value( $assoc_args, 'overwrite', false ),
					'keep_bundle' => Utils\get_flag_value( $assoc_args, 'keep-bundle', false ),
					'only'        => $only,
					'batch'       => (int) ( $assoc_args['batch'] ?? 100 ),
				)
			);
		} catch ( RestError $error ) {
			$this->fail( $error->getMessage() );
			return;
		}

		$run = $made['run'];
		if ( $made['resumed'] ) {
			/* translators: %d: import run ID. */
			WP_CLI::log( sprintf( __( 'Resuming import %d from where it stopped.', 'editorialorbit' ), $run->id ) );
		}

		WP_CLI::log( __( 'Validating…', 'editorialorbit' ) );
		$run = $service->runner()->prepare( $run );

		$progress = new CliProgress();
		$on_phase = static function ( string $phase ) use ( $progress ): void {
			$progress->finish();
			/* translators: %s: phase name, e.g. tasks. */
			WP_CLI::log( sprintf( __( 'Importing %s…', 'editorialorbit' ), $phase ) );
		};
		$on_batch = static function ( string $phase, int $done, int $total ) use ( $progress ): void {
			$progress->tick( $phase, $done, $total );
		};

		if ( ! $run->is_finished() ) {
			if ( $run->dry_run ) {
				WP_CLI::log( __( 'Planning (test run, nothing is written)…', 'editorialorbit' ) );
			}
			$run = $service->runner()->advance( $run, 0.0, $on_batch, $on_phase );
		}
		$progress->finish();

		$this->summarise( $run );
	}

	/**
	 * Print totals and the report path (in the run's own private folder); exit 1 when anything
	 * failed.
	 *
	 * @param ImportRun $run Finished run.
	 */
	private function summarise( ImportRun $run ): void {
		$rows = array();
		foreach ( $run->totals as $entity => $row ) {
			$rows[] = array(
				'entity'    => (string) $entity,
				'created'   => (int) ( $row['created'] ?? 0 ),
				'updated'   => (int) ( $row['updated'] ?? 0 ),
				'skipped'   => (int) ( $row['skipped'] ?? 0 ),
				'failed'    => (int) ( $row['failed'] ?? 0 ),
				'conflicts' => (int) ( $row['conflicts'] ?? 0 ),
			);
		}
		if ( array() !== $rows ) {
			Utils\format_items( 'table', $rows, array( 'entity', 'created', 'updated', 'skipped', 'failed', 'conflicts' ) );
		}

		$report = $run->report_path;
		if ( null !== $report ) {
			/* translators: %s: file path. */
			WP_CLI::log( sprintf( __( 'Report: %s', 'editorialorbit' ), $report ) );
		}

		$failed = 0;
		foreach ( $rows as $row ) {
			$failed += $row['failed'];
		}
		if ( ImportRun::DONE !== $run->status ) {
			$this->fail( (string) ( $run->error ?? __( 'The import didn\'t finish.', 'editorialorbit' ) ) );
			return;
		}
		if ( $failed > 0 ) {
			/* translators: %d: number of records that failed. */
			$this->fail( sprintf( _n( '%d record couldn\'t be imported. See the report.', '%d records couldn\'t be imported. See the report.', $failed, 'editorialorbit' ), $failed ) );
			return;
		}
		$this->success( $run->dry_run ? __( 'Test run finished. Nothing was written.', 'editorialorbit' ) : __( 'Import finished.', 'editorialorbit' ) );
	}

	/**
	 * A user by ID, login or email.
	 *
	 * @param string $value Value.
	 */
	private static function user( string $value ): ?WP_User {
		if ( '' === $value ) {
			return null;
		}
		$user = is_numeric( $value ) ? get_user_by( 'id', (int) $value ) : ( is_email( $value ) ? get_user_by( 'email', $value ) : get_user_by( 'login', $value ) );

		return $user instanceof WP_User ? $user : null;
	}
}
