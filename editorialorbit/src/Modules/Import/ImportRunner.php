<?php
/**
 * The import pipeline: unpack, validate, plan, import in batches, report (importer-bundle.md
 * §2.3; M2-T09…T16).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

defined( 'ABSPATH' ) || exit;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldService;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Briefs\BriefRepository;
use EditorialOrbit\Modules\Import\Bundle\Bundle;
use EditorialOrbit\Modules\Import\Bundle\BundleException;
use EditorialOrbit\Modules\Import\Bundle\BundleReader;
use EditorialOrbit\Modules\Import\Bundle\BundleValidator;
use EditorialOrbit\Modules\Import\Bundle\Issue;
use EditorialOrbit\Modules\Import\Importers\AssetsImporter;
use EditorialOrbit\Modules\Import\Importers\BriefsImporter;
use EditorialOrbit\Modules\Import\Importers\CampaignFilesImporter;
use EditorialOrbit\Modules\Import\Importers\CampaignsImporter;
use EditorialOrbit\Modules\Import\Importers\CommentsImporter;
use EditorialOrbit\Modules\Import\Importers\DestinationsImporter;
use EditorialOrbit\Modules\Import\Importers\FieldsImporter;
use EditorialOrbit\Modules\Import\Importers\HistoryImporter;
use EditorialOrbit\Modules\Import\Importers\Importer;
use EditorialOrbit\Modules\Import\Importers\LabelsImporter;
use EditorialOrbit\Modules\Import\Importers\TaskLinksImporter;
use EditorialOrbit\Modules\Import\Importers\TasksImporter;
use EditorialOrbit\Modules\Import\Importers\TeamsImporter;
use EditorialOrbit\Modules\Import\Importers\UsersImporter;
use EditorialOrbit\Modules\Import\Importers\WorkflowsImporter;
use EditorialOrbit\Modules\Plan\Attachments\AttachmentRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Comments\CommentRepository;
use EditorialOrbit\Modules\Plan\Links\TaskLinkRepository;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Watchers\WatcherRepository;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Support\Dates;
use Throwable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Both WP-CLI (synchronously) and the `eorb_import_run` job (batches under 30 s) drive the
 * same steps:
 *
 * 1. prepare(): unpack into `{run}/bundle/` (zip-slip checks) and validate. Any error → the
 *    run fails with a report and nothing is written (EO-IMP-001).
 * 2. advance(): a dry run plans every record and finishes (EO-IMP-008); a real run imports
 *    phase by phase in dependency order, 100 records a batch (25 files), storing the checkpoint
 *    after each batch so an interrupted run resumes (EO-IMP-004).
 * 3. finish(): `report.json` + `report.html`, totals, `import.finished`.
 *
 * While it writes, every activity entry gets `source = import` and no notification is sent
 * (IMP rule 7).
 */
class ImportRunner {

	/**
	 * Default batch sizes.
	 */
	public const BATCH        = 100;
	public const ASSETS_BATCH = 25;

	/**
	 * Phases in dependency order (importer-bundle.md §2.3 step 4; R441).
	 */
	public const PHASES = array( 'labels', 'fields', 'users', 'teams', 'workflows', 'campaigns', 'assets', 'campaign_files', 'tasks', 'task_links', 'briefs', 'comments', 'publish_targets', 'history' );

	/**
	 * Phase → the bundle entities that switch it on under `--only`.
	 */
	private const ONLY = array(
		'campaign_files'  => array( 'campaigns', 'assets' ),
		'task_links'      => array( 'tasks' ),
		'publish_targets' => array( 'tasks' ),
	);

	/**
	 * Lock lifetime in seconds.
	 */
	private const LOCK_SECONDS = 120;

	/**
	 * Build the runner.
	 *
	 * @param ImportRunRepository $runs      Runs.
	 * @param IdMap               $map       ID map.
	 * @param ImportStorage       $storage   Folders.
	 * @param ReportWriter        $writer    Reports.
	 * @param Container           $container Services.
	 */
	public function __construct(
		private ImportRunRepository $runs,
		private IdMap $map,
		private ImportStorage $storage,
		private ReportWriter $writer,
		private Container $container
	) {
	}

	/**
	 * The unpacked bundle folder of a run.
	 *
	 * @param ImportRun $run Run.
	 */
	public static function bundle_dir( ImportRun $run ): string {
		return $run->dir() . '/bundle';
	}

	/**
	 * The state file of a run.
	 *
	 * @param ImportRun $run Run.
	 */
	public static function state_path( ImportRun $run ): string {
		return '' === $run->dir() ? '' : $run->dir() . '/state.json';
	}

	/**
	 * Unpack and validate. Returns the run as it is now (`failed`, `importing`, or `done` for
	 * a dry run that failed nothing).
	 *
	 * @param ImportRun $run Run in `validating`.
	 * @throws BundleException Caught here; an unsafe bundle fails the run.
	 */
	public function prepare( ImportRun $run ): ImportRun {
		if ( ImportRun::VALIDATING !== $run->status ) {
			return $run;
		}

		$report = ImportReport::load( self::state_path( $run ) );
		$this->runs->update(
			$run->id,
			array(
				'started_at' => $run->started_at ?? Dates::now_utc(),
			)
		);

		try {
			$dir = self::bundle_dir( $run );
			if ( ! is_file( $dir . '/manifest.json' ) ) {
				if ( null === $run->bundle_path || ! is_file( $run->bundle_path ) ) {
					throw new BundleException( 'missing_file', __( 'The bundle file is missing.', 'editorialorbit' ) );
				}
				( new BundleReader() )->unpack( $run->bundle_path, $dir );
			}
		} catch ( BundleException $error ) {
			$this->storage->delete( self::bundle_dir( $run ) );
			$report->set_validation( array( ( new Issue( basename( (string) $run->bundle_path ), null, $error->getMessage(), $error->error_code ) )->to_array() ), array() );
			return $this->fail( $run, $report, $error->getMessage() );
		}

		$bundle = new Bundle( self::bundle_dir( $run ) );
		$result = ( new BundleValidator( BundleValidator::default_schema_dir(), $this->map ) )->validate( $bundle );
		$report->set_validation(
			array_map( static fn( Issue $issue ): array => $issue->to_array(), $result['errors'] ),
			array_map( static fn( Issue $issue ): array => $issue->to_array(), $result['warnings'] )
		);

		$manifest = $result['manifest'];
		$changes  = array();
		if ( is_array( $manifest ) ) {
			$report->set_source_warnings( (array) ( $manifest['warnings'] ?? array() ) );
			$changes = array(
				'schema_version'  => substr( (string) ( $manifest['bundle_schema_version'] ?? '' ), 0, 10 ),
				'source_platform' => $bundle->platform(),
				'source_tenant'   => mb_substr( (string) ( $manifest['source']['tenant'] ?? '' ), 0, 191 ),
			);
			$this->runs->update( $run->id, $changes );
		}

		if ( array() !== $result['errors'] ) {
			$first = $result['errors'][0];
			return $this->fail( $run, $report, BundleValidator::newer_message() === $first->reason ? $first->reason : __( 'The bundle didn\'t pass its checks. Nothing was imported.', 'editorialorbit' ) );
		}

		$missing = $this->missing_modules( $bundle );
		if ( null !== $missing ) {
			return $this->fail( $run, $report, $missing );
		}

		$report->save( self::state_path( $run ) );
		$this->runs->update_if( $run->id, array( ImportRun::VALIDATING ), array( 'status' => $run->dry_run ? ImportRun::VALIDATED : ImportRun::IMPORTING ) );

		$fresh = $this->runs->find( $run->id ) ?? $run;
		if ( ! $fresh->dry_run && ImportRun::IMPORTING === $fresh->status ) {
			$this->activity( 'import.started', $fresh );
		}

		return $fresh;
	}

	/**
	 * Why the site can't take this bundle (Plan and Workflows off), or null (TC-IMP-004e).
	 *
	 * @param Bundle $bundle Bundle.
	 */
	private function missing_modules( Bundle $bundle ): ?string {
		$needs_tasks = array() !== $bundle->files( 'tasks' ) && array() !== $bundle->records( 'tasks' );
		if ( $needs_tasks && ( ! $this->container->has( TaskRepository::class ) || ! $this->container->has( WorkflowRepository::class ) ) ) {
			return __( 'Turn on Plan and Workflows in Settings › Modules to import tasks. Nothing was imported.', 'editorialorbit' );
		}

		return null;
	}

	/**
	 * Do work until the run is over or the deadline passes.
	 *
	 * @param ImportRun                             $run      Run in `validated` (dry run) or `importing`.
	 * @param float                                 $deadline `microtime(true)` to stop after; 0 = no limit.
	 * @param callable(string, int, int): void|null $on_batch Called after each batch with phase, done, total.
	 * @param callable(string): void|null           $on_phase Called when a phase starts.
	 */
	public function advance( ImportRun $run, float $deadline = 0.0, ?callable $on_batch = null, ?callable $on_phase = null ): ImportRun {
		if ( ! in_array( $run->status, array( ImportRun::VALIDATED, ImportRun::IMPORTING ), true ) ) {
			return $run;
		}
		if ( ! $this->lock( $run->id ) ) {
			return $run;
		}

		$previous_user = get_current_user_id();
		$report        = ImportReport::load( self::state_path( $run ) );
		if ( ! RunAs::still_allowed( $run, 'eorb_manage_settings' ) ) {
			$this->unlock( $run->id );
			return $this->fail( $run, $report, __( 'The import stopped: the person who started it can no longer import as this user.', 'editorialorbit' ) );
		}
		$context  = new ImportContext( $run, new Bundle( self::bundle_dir( $run ) ), $this->map, $report, $this->container );
		$finished = false;
		$stopped  = null;

		try {
			wp_set_current_user( $run->run_as_user_id );
			$this->quietly(
				function () use ( $run, $context, $deadline, $on_batch, $on_phase, &$finished ): void {
					$finished = $run->dry_run ? $this->plan_all( $run, $context ) : $this->import_batches( $run, $context, $deadline, $on_batch, $on_phase );
				}
			);
		} catch ( Throwable $error ) {
			$stopped = $error->getMessage();
		} finally {
			wp_set_current_user( $previous_user );
			$this->unlock( $run->id );
		}
		if ( null !== $stopped ) {
			/* translators: %s: error message. */
			return $this->fail( $run, $report, sprintf( __( 'The import stopped: %s', 'editorialorbit' ), $stopped ) );
		}

		$fresh = $this->runs->find( $run->id ) ?? $run;
		if ( ! empty( $finished ) && ! $fresh->is_finished() ) {
			return $this->finish( $fresh, $report );
		}

		return $fresh;
	}

	/**
	 * Run work with activity marked `import` and notifications off (IMP rule 7).
	 *
	 * @param callable(): void $work Work.
	 */
	private function quietly( callable $work ): void {
		$source = static function ( $entry ) {
			if ( is_array( $entry ) ) {
				$entry['source'] = 'import';
			}
			return $entry;
		};
		$nobody = static fn(): array => array();
		$noop   = static fn(): bool => false;

		add_filter( 'eorb_activity_entry', $source, 999 );
		add_filter( 'eorb_notification_recipients', $nobody, 999 );
		add_filter( 'eorb_notification_emails_allowed', $noop, 999 );
		wp_defer_term_counting( true );
		try {
			$work();
		} finally {
			wp_defer_term_counting( false );
			remove_filter( 'eorb_activity_entry', $source, 999 );
			remove_filter( 'eorb_notification_recipients', $nobody, 999 );
			remove_filter( 'eorb_notification_emails_allowed', $noop, 999 );
		}
	}

	/**
	 * Dry run: plan every record, write nothing (EO-IMP-008).
	 *
	 * @param ImportRun     $run     Run.
	 * @param ImportContext $context Context.
	 * @return bool Finished.
	 */
	private function plan_all( ImportRun $run, ImportContext $context ): bool {
		$progress = array();
		foreach ( $this->importers() as $phase => $importer ) {
			if ( ! $this->selected( $run, $phase, $importer ) || ! $importer->plans() ) {
				continue;
			}
			$items = $importer->items( $context );
			$context->report->touch( $importer->report_key() );
			foreach ( $items as $item ) {
				$record = $this->filtered( $item['record'], $importer->entity(), $run );
				try {
					$action = $importer->plan( $record, $context );
				} catch ( Throwable $error ) {
					$context->report->fail( $importer->report_key(), (string) ( $record['source_id'] ?? '' ), 'eorb_import_failed', $error->getMessage(), $item['file'] );
					continue;
				}
				$context->report->count( $importer->report_key(), Importers\AbstractImporter::COUNTERS[ $action ] ?? 'skipped' );
			}
			$this->missing_in_source( $importer, $context );
			$progress[ $phase ] = self::progress_row( count( $items ), count( $items ), $context->report->totals()[ $importer->report_key() ] ?? array() );
		}
		$context->report->set( 'dry_run', true );
		$context->report->save( self::state_path( $run ) );
		$this->runs->update(
			$run->id,
			array(
				'progress' => $progress,
				'totals'   => $context->report->totals(),
			)
		);

		return true;
	}

	/**
	 * Import batches from the checkpoint.
	 *
	 * @param ImportRun                             $run      Run.
	 * @param ImportContext                         $context  Context.
	 * @param float                                 $deadline Stop after (0 = never).
	 * @param callable(string, int, int): void|null $on_batch Progress callback.
	 * @param callable(string): void|null           $on_phase Phase callback.
	 * @return bool Finished.
	 */
	private function import_batches( ImportRun $run, ImportContext $context, float $deadline, ?callable $on_batch, ?callable $on_phase ): bool {
		$checkpoint = $run->checkpoint;
		$phase_from = is_string( $checkpoint['phase'] ?? null ) ? $checkpoint['phase'] : self::PHASES[0];
		$cursor     = (int) ( $checkpoint['cursor'] ?? 0 );
		$progress   = $run->progress;
		$started    = false;

		foreach ( $this->importers() as $phase => $importer ) {
			if ( ! $started ) {
				if ( $phase !== $phase_from ) {
					continue;
				}
				$started = true;
			} else {
				$cursor = 0;
			}
			if ( ! $this->selected( $run, $phase, $importer ) ) {
				continue;
			}

			$items = $importer->items( $context );
			$total = count( $items );
			$size  = $this->batch_size( $run, $phase );
			if ( 0 === $cursor ) {
				$context->report->phase( $phase, 'started', Dates::now_utc() );
				$context->report->touch( $importer->report_key() );
				if ( null !== $on_phase ) {
					$on_phase( $phase );
				}
			}

			while ( $cursor < $total ) {
				$fresh = $this->runs->find( $run->id );
				if ( null === $fresh || ImportRun::CANCELLED === $fresh->status ) {
					return false;
				}

				foreach ( array_slice( $items, $cursor, $size ) as $item ) {
					$importer->import( $this->filtered( $item['record'], $importer->entity(), $run ), $item['file'], $context );
				}
				$cursor             = min( $total, $cursor + $size );
				$progress[ $phase ] = self::progress_row( $cursor, $total, $context->report->totals()[ $importer->report_key() ] ?? array() );
				$this->checkpoint( $run, $context, $phase, $cursor, $progress );
				if ( null !== $on_batch ) {
					$on_batch( $phase, $cursor, $total );
				}
				if ( $cursor < $total && $deadline > 0 && microtime( true ) >= $deadline ) {
					return false;
				}
			}

			$progress[ $phase ] = self::progress_row( $total, $total, $context->report->totals()[ $importer->report_key() ] ?? array() );
			$this->missing_in_source( $importer, $context );
			$context->report->phase( $phase, 'finished', Dates::now_utc() );
			$next = self::next_phase( $phase );
			$this->checkpoint( $run, $context, $next ?? $phase, null === $next ? $total : 0, $progress );

			if ( null !== $next && $deadline > 0 && microtime( true ) >= $deadline ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Store the checkpoint, progress and totals after a batch.
	 *
	 * @param ImportRun            $run      Run.
	 * @param ImportContext        $context  Context.
	 * @param string               $phase    Phase.
	 * @param int                  $cursor   Records done in the phase.
	 * @param array<string, mixed> $progress Progress.
	 */
	private function checkpoint( ImportRun $run, ImportContext $context, string $phase, int $cursor, array $progress ): void {
		$context->report->save( self::state_path( $run ) );
		$this->runs->update(
			$run->id,
			array(
				'checkpoint' => array_merge(
					$run->checkpoint,
					array(
						'dir'    => $run->dir(),
						'phase'  => $phase,
						'cursor' => $cursor,
					)
				),
				'progress'   => $progress,
				'totals'     => $context->report->totals(),
			)
		);
	}

	/**
	 * The phase after one, or null.
	 *
	 * @param string $phase Phase.
	 */
	private static function next_phase( string $phase ): ?string {
		$index = array_search( $phase, self::PHASES, true );

		return false === $index ? null : ( self::PHASES[ $index + 1 ] ?? null );
	}

	/**
	 * One progress row.
	 *
	 * @param int                  $done   Done.
	 * @param int                  $total  Total.
	 * @param array<string, mixed> $totals Counts.
	 * @return array<string, int>
	 */
	private static function progress_row( int $done, int $total, array $totals ): array {
		return array(
			'done'      => $done,
			'total'     => $total,
			'created'   => (int) ( $totals['created'] ?? 0 ),
			'updated'   => (int) ( $totals['updated'] ?? 0 ),
			'skipped'   => (int) ( $totals['skipped'] ?? 0 ),
			'failed'    => (int) ( $totals['failed'] ?? 0 ),
			'conflicts' => (int) ( $totals['conflicts'] ?? 0 ),
		);
	}

	/**
	 * Records imported before that the bundle no longer has (EO-IMP-006). Not for partial bundles.
	 *
	 * @param Importer      $importer Importer.
	 * @param ImportContext $context  Context.
	 */
	private function missing_in_source( Importer $importer, ImportContext $context ): void {
		$entity = $importer->map_entity();
		if ( null === $entity || ! empty( $context->bundle->option( 'partial', false ) ) || array() !== (array) ( $context->run->checkpoint['only'] ?? array() ) ) {
			return;
		}
		$present = array();
		foreach ( $context->bundle->records( $importer->entity() ) as $record ) {
			$present[ (string) ( $record['source_id'] ?? '' ) ] = true;
		}
		foreach ( $this->map->all_for( $context->platform(), $entity ) as $source_id => $local_id ) {
			if ( ! isset( $present[ (string) $source_id ] ) ) {
				$context->report->missing_in_source( $importer->report_key(), (string) $source_id, $local_id );
			}
		}
	}

	/**
	 * Whether a phase runs under `--only`.
	 *
	 * @param ImportRun $run      Run.
	 * @param string    $phase    Phase.
	 * @param Importer  $importer Importer.
	 */
	private function selected( ImportRun $run, string $phase, Importer $importer ): bool {
		$only = array_values( array_filter( (array) ( $run->checkpoint['only'] ?? array() ), 'is_string' ) );
		if ( array() === $only ) {
			return true;
		}
		if ( isset( self::ONLY[ $phase ] ) ) {
			return array() !== array_intersect( self::ONLY[ $phase ], $only );
		}

		return in_array( $importer->entity(), $only, true );
	}

	/**
	 * Batch size of a phase (`--batch` overrides the record batch; files stay at 25).
	 *
	 * @param ImportRun $run   Run.
	 * @param string    $phase Phase.
	 */
	private function batch_size( ImportRun $run, string $phase ): int {
		if ( 'assets' === $phase ) {
			return self::ASSETS_BATCH;
		}
		$batch = (int) ( $run->checkpoint['batch'] ?? 0 );

		return $batch > 0 ? min( 1000, $batch ) : self::BATCH;
	}

	/**
	 * `eorb_import_record` (hooks.md §1.8).
	 *
	 * @param array<string, mixed> $record Record.
	 * @param string               $entity Entity.
	 * @param ImportRun            $run    Run.
	 * @return array<string, mixed>
	 */
	private function filtered( array $record, string $entity, ImportRun $run ): array {
		/**
		 * Filters a bundle record before it is imported.
		 *
		 * @param array     $record Record.
		 * @param string    $entity Entity (`tasks`, `campaigns`…).
		 * @param ImportRun $run    The run.
		 */
		$filtered = apply_filters( 'eorb_import_record', $record, $entity, $run );

		return is_array( $filtered ) && isset( $filtered['source_id'] ) ? $filtered : $record;
	}

	/**
	 * Write the reports and end the run.
	 *
	 * @param ImportRun    $run    Run.
	 * @param ImportReport $report Report.
	 */
	public function finish( ImportRun $run, ImportReport $report ): ImportRun {
		$now = Dates::now_utc();
		$report->set( 'finished_at', $now );
		$report->save( self::state_path( $run ) );
		$fresh = $this->runs->find( $run->id ) ?? $run;
		$path  = $this->writer->write( $fresh, $report );

		$this->runs->update_if(
			$run->id,
			array( ImportRun::VALIDATED, ImportRun::IMPORTING ),
			array(
				'status'      => ImportRun::DONE,
				'finished_at' => $now,
				'report_path' => $path,
				'totals'      => $report->totals(),
				'error'       => null,
			)
		);
		$fresh = $this->runs->find( $run->id ) ?? $run;
		$this->after_finish( $fresh, $report );

		return $fresh;
	}

	/**
	 * Fail a run with a report.
	 *
	 * @param ImportRun    $run     Run.
	 * @param ImportReport $report  Report.
	 * @param string       $message Error.
	 */
	public function fail( ImportRun $run, ImportReport $report, string $message ): ImportRun {
		$now = Dates::now_utc();
		$report->set( 'error', $message );
		$report->set( 'finished_at', $now );
		$report->save( self::state_path( $run ) );
		$fresh = $this->runs->find( $run->id ) ?? $run;
		$path  = '' === $run->dir() ? null : $this->writer->write( $fresh, $report );

		$this->runs->update(
			$run->id,
			array(
				'status'      => ImportRun::FAILED,
				'error'       => mb_substr( $message, 0, 2000 ),
				'finished_at' => $now,
				'report_path' => $path,
				'totals'      => $report->totals(),
			)
		);
		$fresh = $this->runs->find( $run->id ) ?? $run;
		$this->after_finish( $fresh, $report );

		return $fresh;
	}

	/**
	 * Log, announce and tidy up a finished run.
	 *
	 * @param ImportRun    $run    Run.
	 * @param ImportReport $report Report.
	 */
	private function after_finish( ImportRun $run, ImportReport $report ): void {
		if ( ! $run->dry_run && isset( $run->checkpoint['phase'] ) ) {
			$this->activity( 'import.finished', $run, array( 'status' => $run->status ) );
		}

		/**
		 * Fires after an import run ends (done or failed).
		 *
		 * @param ImportRun $run    The run.
		 * @param array     $totals Totals per entity.
		 */
		do_action( 'eorb_import_completed', $run, $report->totals() );

		// WP-CLI imports keep nothing they don't need: the unpacked copy goes unless --keep-bundle.
		if ( 'cli' === $run->origin && ! $run->keep_bundle ) {
			$this->storage->delete( self::bundle_dir( $run ) );
		}
	}

	/**
	 * Delete a run's uploaded and unpacked bundle (IMP rule 6), keeping the reports.
	 *
	 * @param ImportRun $run Run.
	 */
	public function delete_bundle( ImportRun $run ): void {
		if ( '' !== $run->dir() ) {
			$this->storage->delete( self::bundle_dir( $run ) );
			$this->storage->delete( $run->dir() . '/chunks' );
		}
		if ( null !== $run->bundle_path && 'rest' === $run->origin ) {
			$this->storage->delete( $run->bundle_path );
		}
		$this->runs->update( $run->id, array( 'bundle_path' => null ) );
	}

	/**
	 * Write an `import.*` activity entry.
	 *
	 * @param string               $action Action.
	 * @param ImportRun            $run    Run.
	 * @param array<string, mixed> $after  Values.
	 */
	private function activity( string $action, ImportRun $run, array $after = array() ): void {
		if ( ! $this->container->has( ActivityLogger::class ) ) {
			return;
		}
		$this->container->get( ActivityLogger::class )->log(
			$action,
			'import',
			$run->id,
			array(
				'actor_id' => $run->created_by,
				'source'   => 'import',
				'after'    => $after + array(
					'platform' => $run->source_platform,
					'tenant'   => $run->source_tenant,
				),
			)
		);
	}

	/**
	 * The importers, by phase, for the services this site has.
	 *
	 * @return array<string, Importer>
	 */
	public function importers(): array {
		$c   = $this->container;
		$has = static fn( string ...$ids ): bool => array() === array_filter( $ids, static fn( string $id ): bool => ! $c->has( $id ) );
		$out = array();

		foreach ( self::PHASES as $phase ) {
			$importer = null;
			switch ( $phase ) {
				case 'labels':
					$importer = $has( LabelTypeRepository::class, LabelTypeRegistry::class ) ? new LabelsImporter( $c->get( LabelTypeRepository::class ), $c->get( LabelTypeRegistry::class ) ) : null;
					break;
				case 'fields':
					$importer = $has( FieldRepository::class, FieldService::class ) ? new FieldsImporter( $c->get( FieldRepository::class ), $c->get( FieldService::class ) ) : null;
					break;
				case 'users':
					$importer = new UsersImporter();
					break;
				case 'teams':
					$importer = $has( TeamRepository::class ) ? new TeamsImporter( $c->get( TeamRepository::class ) ) : null;
					break;
				case 'workflows':
					$importer = $has( WorkflowRepository::class ) ? new WorkflowsImporter( $c->get( WorkflowRepository::class ) ) : null;
					break;
				case 'campaigns':
					$importer = $has( CampaignRepository::class ) ? new CampaignsImporter( $c->get( CampaignRepository::class ) ) : null;
					break;
				case 'assets':
					$importer = new AssetsImporter( new AssetMetaRepository() );
					break;
				case 'campaign_files':
					$importer = $has( AttachmentRepository::class, CampaignRepository::class ) ? new CampaignFilesImporter( $c->get( AttachmentRepository::class ) ) : null;
					break;
				case 'tasks':
					$importer = $has( TaskRepository::class, PostLinker::class ) ? new TasksImporter( $c->get( TaskRepository::class ), $c->get( PostLinker::class ) ) : null;
					break;
				case 'task_links':
					$importer = $has( TaskLinkRepository::class, WatcherRepository::class ) ? new TaskLinksImporter( $c->get( TaskLinkRepository::class ), $c->get( WatcherRepository::class ) ) : null;
					break;
				case 'briefs':
					$importer = $has( BriefRepository::class, TaskRepository::class ) ? new BriefsImporter( $c->get( BriefRepository::class ), $c->get( TaskRepository::class ) ) : null;
					break;
				case 'comments':
					$importer = $has( CommentRepository::class ) ? new CommentsImporter( $c->get( CommentRepository::class ) ) : null;
					break;
				case 'publish_targets':
					$importer = new DestinationsImporter();
					break;
				case 'history':
					$importer = $has( ActivityRepository::class ) ? new HistoryImporter( $c->get( ActivityRepository::class ) ) : null;
					break;
			}
			if ( null !== $importer ) {
				$out[ $phase ] = $importer;
			}
		}

		return $out;
	}

	/**
	 * Take the run's lock (one batch at a time).
	 *
	 * @param int $run_id Run.
	 */
	private function lock( int $run_id ): bool {
		$key = 'eorb_import_lock_' . $run_id;
		if ( add_option( $key, (string) ( time() + self::LOCK_SECONDS ), '', false ) ) {
			return true;
		}
		$until = (int) get_option( $key, 0 );
		if ( $until < time() ) {
			update_option( $key, (string) ( time() + self::LOCK_SECONDS ), false );
			return true;
		}

		return false;
	}

	/**
	 * Release the lock.
	 *
	 * @param int $run_id Run.
	 */
	private function unlock( int $run_id ): void {
		delete_option( 'eorb_import_lock_' . $run_id );
	}
}
