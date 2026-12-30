<?php
/**
 * Create, upload, start, run and cancel imports (EO-IMP-004, EO-IMP-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Support\Dates;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * The REST flow (R417: chunks numbered from 1, `X-EO-Chunk-Sha256` lower-case hex):
 * `POST /import` → `PUT /import/{id}/chunks/{n}` → `POST /import/{id}/start` → the
 * `eorb_import_run` job (batches under 30 s, re-queued until done) → `eorb_import_cleanup`
 * one hour after the end. WP-CLI makes a run from a local zip and drives the same runner.
 */
class ImportService {

	public const JOB         = 'eorb_import_run';
	public const CLEANUP_JOB = 'eorb_import_cleanup';
	public const MODULE      = 'import';

	/**
	 * Seconds of work per job run (well under 30 s per request, TC-IMP-005c).
	 */
	public const BATCH_SECONDS = 20;

	/**
	 * A poll that finds a run untouched this long does one step itself (sites without a
	 * working WP-Cron loopback).
	 */
	public const STALL_SECONDS = 15;

	/**
	 * Build the service.
	 *
	 * @param ImportRunRepository $runs      Runs.
	 * @param ImportRunner        $runner    Runner.
	 * @param ImportStorage       $storage   Folders.
	 * @param JobScheduler|null   $scheduler Jobs.
	 */
	public function __construct(
		private ImportRunRepository $runs,
		private ImportRunner $runner,
		private ImportStorage $storage,
		private ?JobScheduler $scheduler = null
	) {
	}

	/**
	 * The runner.
	 */
	public function runner(): ImportRunner {
		return $this->runner;
	}

	/**
	 * Start an upload (`POST /import`).
	 *
	 * @param array<string, mixed> $input      `filename, size, sha256, chunk_size, run_as_user_id, dry_run, overwrite, keep_bundle`.
	 * @param int                  $created_by Current user.
	 * @throws RestError `400 eorb_user_required`, `400 rest_invalid_param`.
	 */
	public function create_upload( array $input, int $created_by ): ImportRun {
		$run_as = isset( $input['run_as_user_id'] ) && is_numeric( $input['run_as_user_id'] ) ? (int) $input['run_as_user_id'] : 0;
		if ( $run_as <= 0 || false === get_userdata( $run_as ) ) {
			throw new RestError( 'eorb_user_required', __( 'Choose the user that owns this import', 'editorialorbit' ), 400 );
		}
		self::check_run_as( $created_by, $run_as );

		$size   = isset( $input['size'] ) && is_numeric( $input['size'] ) ? (int) $input['size'] : 0;
		$sha256 = isset( $input['sha256'] ) && is_string( $input['sha256'] ) ? strtolower( $input['sha256'] ) : '';
		$chunk  = isset( $input['chunk_size'] ) && is_numeric( $input['chunk_size'] ) ? (int) $input['chunk_size'] : 0;
		$errors = array();
		if ( $size <= 0 ) {
			$errors['size'] = __( 'Send the bundle size in bytes.', 'editorialorbit' );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $sha256 ) ) {
			$errors['sha256'] = __( 'Send the bundle sha256 as 64 hex characters.', 'editorialorbit' );
		}
		if ( $chunk <= 0 || $chunk > wp_max_upload_size() ) {
			/* translators: %s: largest upload size, e.g. 8 MB. */
			$errors['chunk_size'] = sprintf( __( 'Use chunks of at most %s.', 'editorialorbit' ), size_format( wp_max_upload_size() ) );
		}
		if ( array() !== $errors ) {
			throw new RestError( 'rest_invalid_param', __( 'Some details need fixing.', 'editorialorbit' ), 400, array( 'params' => $errors ) );
		}

		$dir = $this->storage->create_run_dir();
		$id  = $this->runs->insert(
			array(
				'status'          => ImportRun::UPLOADING,
				'dry_run'         => ! empty( $input['dry_run'] ),
				'overwrite'       => ! empty( $input['overwrite'] ),
				'keep_bundle'     => ! empty( $input['keep_bundle'] ),
				'run_as_user_id'  => $run_as,
				'created_by'      => $created_by,
				'origin'          => 'rest',
				'bundle_path'     => $dir . '/bundle.zip',
				'bundle_size'     => $size,
				'bundle_sha256'   => $sha256,
				'chunks_expected' => (int) ceil( $size / $chunk ),
				'checkpoint'      => array(
					'dir'      => $dir,
					'filename' => sanitize_file_name( (string) ( $input['filename'] ?? 'bundle.zip' ) ),
				),
			)
		);

		return $this->require_run( $id );
	}

	/**
	 * Refuse an import in the name of someone the person can't act for.
	 *
	 * @param int $actor_id Who starts it.
	 * @param int $run_as   Who it would run as.
	 * @throws RestError `403 eorb_import_user_forbidden`.
	 */
	private static function check_run_as( int $actor_id, int $run_as ): void {
		if ( ! RunAs::allowed( $actor_id, $run_as ) ) {
			throw new RestError( 'eorb_import_user_forbidden', __( 'You can start an import as yourself, or as someone you manage who can do no more than you can.', 'editorialorbit' ), 403 );
		}
	}

	/**
	 * Store one chunk (`PUT /import/{id}/chunks/{n}`).
	 *
	 * @param ImportRun $run    Run.
	 * @param int       $number Chunk number, 1 to `chunks_expected`.
	 * @param string    $body   Bytes.
	 * @param string    $sha256 Declared chunk sha256.
	 * @throws RestError `400 eorb_chunk_checksum`, `409 eorb_chunk_out_of_range`, `409 eorb_not_uploading`.
	 */
	public function put_chunk( ImportRun $run, int $number, string $body, string $sha256 ): int {
		if ( ImportRun::UPLOADING !== $run->status ) {
			throw new RestError( 'eorb_not_uploading', __( 'This import isn\'t taking uploads any more.', 'editorialorbit' ), 409 );
		}
		if ( $number < 1 || $number > $run->chunks_expected ) {
			throw new RestError( 'eorb_chunk_out_of_range', __( 'That chunk number is out of range.', 'editorialorbit' ), 409 );
		}
		if ( '' === $sha256 || ! hash_equals( strtolower( trim( $sha256 ) ), hash( 'sha256', $body ) ) ) {
			throw new RestError( 'eorb_chunk_checksum', __( 'The chunk didn\'t arrive intact. Send it again.', 'editorialorbit' ), 400 );
		}

		$dir = $run->dir() . '/chunks';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new RestError( 'eorb_upload_failed', __( 'The chunk couldn\'t be saved.', 'editorialorbit' ), 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- chunk in our own protected folder.
		if ( false === file_put_contents( $dir . '/' . $number . '.part', $body ) ) {
			throw new RestError( 'eorb_upload_failed', __( 'The chunk couldn\'t be saved.', 'editorialorbit' ), 500 );
		}

		$received = count( $this->received( $run ) );
		$this->runs->update( $run->id, array( 'chunks_received' => $received ) );

		return $received;
	}

	/**
	 * Chunk numbers on disk.
	 *
	 * @param ImportRun $run Run.
	 * @return list<int>
	 */
	private function received( ImportRun $run ): array {
		$out = array();
		for ( $n = 1; $n <= $run->chunks_expected; $n++ ) {
			if ( is_file( $run->dir() . '/chunks/' . $n . '.part' ) ) {
				$out[] = $n;
			}
		}

		return $out;
	}

	/**
	 * Assemble, verify and queue (`POST /import/{id}/start`).
	 *
	 * @param ImportRun $run Run.
	 * @throws RestError `409 eorb_chunks_missing`, `400 eorb_bundle_checksum`, `409 eorb_not_uploading`.
	 */
	public function start( ImportRun $run ): ImportRun {
		if ( ImportRun::UPLOADING !== $run->status ) {
			throw new RestError( 'eorb_not_uploading', __( 'This import has already started.', 'editorialorbit' ), 409 );
		}
		$received = $this->received( $run );
		if ( count( $received ) !== $run->chunks_expected ) {
			$missing = array_values( array_diff( range( 1, max( 1, $run->chunks_expected ) ), $received ) );
			throw new RestError( 'eorb_chunks_missing', __( 'Some chunks are missing. Send them, then start again.', 'editorialorbit' ), 409, array( 'missing' => array_slice( $missing, 0, 100 ) ) );
		}

		$target = (string) $run->bundle_path;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- assembling the bundle in our own folder.
		$out = fopen( $target, 'wb' );
		if ( false === $out ) {
			throw new RestError( 'eorb_upload_failed', __( 'The bundle couldn\'t be saved.', 'editorialorbit' ), 500 );
		}
		foreach ( $received as $n ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- our own chunk.
			$in = fopen( $run->dir() . '/chunks/' . $n . '.part', 'rb' );
			if ( false !== $in ) {
				stream_copy_to_stream( $in, $out );
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$this->storage->delete( $run->dir() . '/chunks' );

		$hash = hash_file( 'sha256', $target );
		if ( false === $hash || null === $run->bundle_sha256 || ! hash_equals( $run->bundle_sha256, $hash ) || filesize( $target ) !== $run->bundle_size ) {
			$this->storage->delete( $target );
			$this->runs->update(
				$run->id,
				array(
					'status'      => ImportRun::FAILED,
					'error'       => __( 'The uploaded bundle doesn\'t match its checksum.', 'editorialorbit' ),
					'finished_at' => Dates::now_utc(),
					'bundle_path' => null,
				)
			);
			throw new RestError( 'eorb_bundle_checksum', __( 'The uploaded bundle doesn\'t match its checksum. Nothing was imported.', 'editorialorbit' ), 400 );
		}

		$this->runs->update_if( $run->id, array( ImportRun::UPLOADING ), array( 'status' => ImportRun::VALIDATING ) );
		$this->queue( $run->id );

		return $this->require_run( $run->id );
	}

	/**
	 * Make a WP-CLI run from a local zip, or the unfinished run of the same bundle to resume.
	 *
	 * @param string               $zip     Bundle path.
	 * @param int                  $user_id Run-as user.
	 * @param array<string, mixed> $options `dry_run, overwrite, keep_bundle, only, batch`.
	 * @return array{run: ImportRun, resumed: bool}
	 * @throws RestError When the file can't be read.
	 */
	public function create_cli( string $zip, int $user_id, array $options ): array {
		$sha256 = is_readable( $zip ) ? hash_file( 'sha256', $zip ) : false;
		if ( false === $sha256 ) {
			throw new RestError( 'eorb_bundle_missing', __( 'The bundle file can\'t be read.', 'editorialorbit' ), 400 );
		}
		$dry_run = ! empty( $options['dry_run'] );

		$existing = $this->runs->resumable( $sha256, $dry_run );
		if ( null !== $existing && '' !== $existing->dir() && is_dir( $existing->dir() ) ) {
			return array(
				'run'     => $existing,
				'resumed' => true,
			);
		}

		$dir = $this->storage->create_run_dir();
		$id  = $this->runs->insert(
			array(
				'status'          => ImportRun::VALIDATING,
				'dry_run'         => $dry_run,
				'overwrite'       => ! empty( $options['overwrite'] ),
				'keep_bundle'     => ! empty( $options['keep_bundle'] ),
				'run_as_user_id'  => $user_id,
				'created_by'      => $user_id,
				'origin'          => 'cli',
				'bundle_path'     => (string) realpath( $zip ),
				'bundle_size'     => (int) filesize( $zip ),
				'bundle_sha256'   => $sha256,
				'chunks_expected' => 0,
				'checkpoint'      => array(
					'dir'      => $dir,
					'filename' => basename( $zip ),
					'only'     => array_values( (array) ( $options['only'] ?? array() ) ),
					'batch'    => (int) ( $options['batch'] ?? 0 ),
				),
			)
		);

		return array(
			'run'     => $this->require_run( $id ),
			'resumed' => false,
		);
	}

	/**
	 * Run a test-run's bundle for real (Settings › Import "Import now").
	 *
	 * @param ImportRun $dry_run A finished test run whose bundle is still here.
	 * @param int       $user_id Current user.
	 * @throws RestError `409 eorb_bundle_gone`.
	 */
	public function import_tested( ImportRun $dry_run, int $user_id ): ImportRun {
		if ( ! $dry_run->dry_run || ImportRun::DONE !== $dry_run->status || null === $dry_run->bundle_path || ! is_file( $dry_run->bundle_path ) ) {
			throw new RestError( 'eorb_bundle_gone', __( 'This test run\'s bundle is no longer on the site. Run the importer again.', 'editorialorbit' ), 409 );
		}

		self::check_run_as( $user_id, $dry_run->run_as_user_id );

		$dir    = $this->storage->create_run_dir();
		$target = $dir . '/bundle.zip';
		if ( ! copy( $dry_run->bundle_path, $target ) ) {
			throw new RestError( 'eorb_upload_failed', __( 'The bundle couldn\'t be copied.', 'editorialorbit' ), 500 );
		}
		$id = $this->runs->insert(
			array(
				'status'          => ImportRun::VALIDATING,
				'dry_run'         => false,
				'overwrite'       => $dry_run->overwrite,
				'keep_bundle'     => false,
				'run_as_user_id'  => $dry_run->run_as_user_id,
				'created_by'      => $user_id,
				'origin'          => 'rest',
				'bundle_path'     => $target,
				'bundle_size'     => $dry_run->bundle_size,
				'bundle_sha256'   => $dry_run->bundle_sha256,
				'chunks_expected' => 0,
				'checkpoint'      => array(
					'dir'       => $dir,
					'filename'  => (string) ( $dry_run->checkpoint['filename'] ?? 'bundle.zip' ),
					'tested_by' => $dry_run->id,
				),
			)
		);
		$this->queue( $id );

		return $this->require_run( $id );
	}

	/**
	 * Cancel a run (`DELETE /import/{id}`): it stops after the current batch and its bundle is
	 * deleted unless kept.
	 *
	 * @param ImportRun $run Run.
	 * @throws RestError `409 eorb_import_finished`.
	 */
	public function cancel( ImportRun $run ): void {
		if ( $run->is_finished() ) {
			throw new RestError( 'eorb_import_finished', __( 'This import has already finished.', 'editorialorbit' ), 409 );
		}
		$this->runs->update_if(
			$run->id,
			array( ImportRun::UPLOADING, ImportRun::VALIDATING, ImportRun::VALIDATED, ImportRun::IMPORTING ),
			array(
				'status'      => ImportRun::CANCELLED,
				'finished_at' => Dates::now_utc(),
			)
		);
		if ( ! $run->keep_bundle ) {
			$this->runner->delete_bundle( $this->require_run( $run->id ) );
		}
		$this->scheduler?->unschedule_matching( self::JOB, array( 'import_id' => $run->id ), self::MODULE );
	}

	/**
	 * Queue the job for a run.
	 *
	 * @param int $run_id Run.
	 */
	public function queue( int $run_id ): void {
		$this->scheduler?->schedule_single( time(), self::JOB, array( 'import_id' => $run_id ), self::MODULE, false );
	}

	/**
	 * The `eorb_import_run` job: one slice of work, then queue the next slice.
	 *
	 * @param array<string, mixed> $payload `{import_id}`.
	 */
	public function run_job( array $payload ): void {
		$run = $this->runs->find( (int) ( $payload['import_id'] ?? 0 ) );
		if ( null === $run || $run->is_finished() ) {
			return;
		}
		$run = $this->step( $run, microtime( true ) + self::BATCH_SECONDS );
		if ( ! $run->is_finished() && ImportRun::UPLOADING !== $run->status ) {
			$this->queue( $run->id );
		}
	}

	/**
	 * One slice of work: validate if needed, then import or plan until the deadline.
	 *
	 * @param ImportRun $run      Run.
	 * @param float     $deadline `microtime(true)` deadline.
	 */
	public function step( ImportRun $run, float $deadline ): ImportRun {
		try {
			if ( ImportRun::VALIDATING === $run->status ) {
				$run = $this->runner->prepare( $run );
			}
			if ( ! $run->is_finished() && microtime( true ) < $deadline ) {
				$run = $this->runner->advance( $run, $deadline );
			}
		} catch ( Throwable $error ) {
			/* translators: %s: error message. */
			$run = $this->runner->fail( $run, ImportReport::load( ImportRunner::state_path( $run ) ), sprintf( __( 'The import stopped: %s', 'editorialorbit' ), $error->getMessage() ) );
		}
		if ( $run->is_finished() ) {
			$this->scheduler?->schedule_single( time() + HOUR_IN_SECONDS, self::CLEANUP_JOB, array( 'import_id' => $run->id ), self::MODULE, false );
		}

		return $run;
	}

	/**
	 * A poll of a run that hasn't moved for a while does one short slice itself, so imports
	 * finish on sites where WP-Cron can't reach itself.
	 *
	 * @param ImportRun $run Run.
	 */
	public function nudge( ImportRun $run ): ImportRun {
		if ( ! in_array( $run->status, array( ImportRun::VALIDATING, ImportRun::VALIDATED, ImportRun::IMPORTING ), true ) ) {
			return $run;
		}
		$updated = strtotime( $run->updated_at . ' UTC' );
		if ( false !== $updated && time() - $updated < self::STALL_SECONDS ) {
			return $run;
		}

		return $this->step( $run, microtime( true ) + 10 );
	}

	/**
	 * The `eorb_import_cleanup` job: delete the bundle unless kept (IMP rule 6).
	 *
	 * @param array<string, mixed> $payload `{import_id}`.
	 */
	public function cleanup( array $payload ): void {
		$run = $this->runs->find( (int) ( $payload['import_id'] ?? 0 ) );
		if ( null === $run || ! $run->is_finished() || $run->keep_bundle ) {
			return;
		}
		$this->runner->delete_bundle( $run );
	}

	/**
	 * Delete bundles of runs that ended over an hour ago (the daily clean-up's share).
	 */
	public function cleanup_stale(): int {
		$count = 0;
		foreach ( $this->runs->stale_bundles( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) as $run ) {
			$this->runner->delete_bundle( $run );
			++$count;
		}

		return $count;
	}

	/**
	 * A run that must exist.
	 *
	 * @param int $id Run.
	 * @throws RestError `404 eorb_not_found`.
	 */
	public function require_run( int $id ): ImportRun {
		$run = $this->runs->find( $id );
		if ( null === $run ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that import.', 'editorialorbit' ), 404 );
		}

		return $run;
	}
}
