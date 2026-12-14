<?php
/**
 * `eorb_export_csv`: writes a CSV export in batches (jobs.md).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Exports\Jobs;

use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Exports\FileFormat;
use EditorialOrbit\Core\Exports\ParamColumns;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Support\Json;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Exits unless the export is still `queued`. Each run appends up to 1,000 rows to a
 * `.csv.part` file, stores the cursor and queues itself again; the last run renames the file
 * to `.csv` and marks the export `done`. Rows come from the export type, filtered by what
 * the requesting user may read; every cell is escaped against spreadsheet formulas.
 *
 * @phpstan-import-type ExportRow from ExportRepository
 */
class ExportCsvJob {

	public const HOOK = ExportService::JOB;

	/**
	 * Rows written per run.
	 */
	public const BATCH = 1000;

	/**
	 * Key of the cursor inside the stored parameters.
	 */
	public const CURSOR = '_cursor';

	/**
	 * Seconds after which a batch's lock counts as left over from a run that died.
	 */
	public const LOCK_TTL = 300;

	/**
	 * Build the job.
	 *
	 * @param ExportService    $exports    Types, folder and escaping.
	 * @param ExportRepository $repository Storage.
	 * @param JobScheduler     $jobs       Queues the next batch.
	 */
	public function __construct( private ExportService $exports, private ExportRepository $repository, private JobScheduler $jobs ) {}

	/**
	 * Write one batch.
	 *
	 * @param array<string, mixed> $payload `{export_id}`.
	 * @return string The export's status afterwards (`queued` when another batch is queued).
	 */
	public function run( array $payload ): string {
		$export_id = isset( $payload['export_id'] ) && is_numeric( $payload['export_id'] ) ? (int) $payload['export_id'] : 0;
		if ( $export_id <= 0 ) {
			return '';
		}

		// One batch at a time per export: Action Scheduler and ExportsController::nudge() may both
		// try. The row is read again inside the lock, so the cursor is always the latest.
		if ( ! $this->lock( $export_id ) ) {
			return ExportRepository::STATUS_QUEUED;
		}

		try {
			$export = $this->repository->find( $export_id );
			if ( null === $export || ExportRepository::STATUS_QUEUED !== $export['status'] ) {
				return null === $export ? '' : $export['status'];
			}

			try {
				return $this->write_batch( $export );
			} catch ( Throwable $error ) {
				$this->fail( $export, __( 'The export stopped because of an error. Try again.', 'editorialorbit' ) );
				return ExportRepository::STATUS_FAILED;
			}
		} finally {
			delete_option( self::lock_name( $export_id ) );
		}
	}

	/**
	 * Take the export's lock (an option, added atomically). A lock older than LOCK_TTL is
	 * left from a run that died, and is taken over.
	 *
	 * @param int $export_id Export ID.
	 */
	private function lock( int $export_id ): bool {
		$name = self::lock_name( $export_id );
		if ( add_option( $name, (string) time(), '', false ) ) {
			return true;
		}

		$since = (int) get_option( $name, 0 );
		if ( $since > 0 && time() - $since < self::LOCK_TTL ) {
			return false;
		}

		delete_option( $name );

		return add_option( $name, (string) time(), '', false );
	}

	/**
	 * The lock option of an export.
	 *
	 * @param int $export_id Export ID.
	 */
	private static function lock_name( int $export_id ): string {
		return 'eorb_export_lock_' . $export_id;
	}

	/**
	 * Append one batch and finish or queue the next.
	 *
	 * @param array $export The export.
	 * @phpstan-param ExportRow $export
	 */
	private function write_batch( array $export ): string {
		$type = $this->exports->type( $export['type'] );
		if ( null === $type ) {
			return $this->fail( $export, __( 'This export isn\'t available any more.', 'editorialorbit' ) );
		}

		if ( ! user_can( $export['user_id'], $type->capability() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the type's capability.
			return $this->fail( $export, __( 'You can no longer export this.', 'editorialorbit' ) );
		}

		$decoded = Json::decode_or( $export['params'], array() );
		$params  = is_array( $decoded ) ? $decoded : array();
		$cursor  = isset( $params[ self::CURSOR ] ) && is_string( $params[ self::CURSOR ] ) ? $params[ self::CURSOR ] : null;
		unset( $params[ self::CURSOR ] );

		$format = $type instanceof FileFormat ? $type->extension( $params ) : 'csv';
		$first  = null === $export['file_path'];
		$name   = $first ? ExportService::random_name( $format ) : (string) $export['file_path'];
		$file   = $this->exports->path( $name );
		if ( null === $file ) {
			return $this->fail( $export, __( 'The export file couldn\'t be saved. Check that the uploads folder is writable.', 'editorialorbit' ) );
		}

		$batch = $type->rows( $params, $cursor, $type instanceof FileFormat ? max( 1, $type->batch_size( $params ) ) : self::BATCH, $export['user_id'] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams rows into our own uploads folder.
		$handle = fopen( $file, $first ? 'wb' : 'ab' );
		if ( false === $handle ) {
			return $this->fail( $export, __( 'The export file couldn\'t be saved. Check that the uploads folder is writable.', 'editorialorbit' ) );
		}

		$last = null === $batch['cursor'] || array() === $batch['rows'];
		if ( 'csv' !== $format && $type instanceof FileFormat ) {
			// A type with its own format (WXR, EO-PLAN-042): its rows are already escaped.
			if ( $first ) {
				fwrite( $handle, $type->open( $params ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streams into our own uploads folder.
			}
			foreach ( $batch['rows'] as $row ) {
				fwrite( $handle, (string) ( $row[0] ?? '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streams into our own uploads folder.
			}
			if ( $last ) {
				fwrite( $handle, $type->close( $params ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streams into our own uploads folder.
			}
		} else {
			if ( $first ) {
				fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 byte order mark, so spreadsheets read accents right.
				fputcsv( $handle, ExportService::safe_row( $type instanceof ParamColumns ? $type->columns_for( $params ) : $type->columns() ), ',', '"', '' );
			}
			foreach ( $batch['rows'] as $row ) {
				fputcsv( $handle, ExportService::safe_row( $row ), ',', '"', '' );
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the handle opened above.

		$row_count = $export['row_count'] + count( $batch['rows'] );

		if ( ! $last ) {
			$params[ self::CURSOR ] = $batch['cursor'];
			$this->repository->save_progress( $export['id'], $row_count, $name, Json::encode( $params ) );
			$this->jobs->schedule_single( time(), self::HOOK, array( 'export_id' => $export['id'] ), 'core', false );

			return ExportRepository::STATUS_QUEUED;
		}

		$final = (string) preg_replace( '/\.part$/', '', $name );
		$path  = $this->exports->path( $final );
		if ( null === $path || ! rename( $file, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- inside our own uploads folder.
			return $this->fail( $export, __( 'The export file couldn\'t be saved. Check that the uploads folder is writable.', 'editorialorbit' ) );
		}

		$this->repository->finish( $export['id'], $final, $row_count, $this->exports->expires_at( $export['type'] ) );

		return ExportRepository::STATUS_DONE;
	}

	/**
	 * Mark the export failed and remove a half-written file.
	 *
	 * @param array  $export  The export.
	 * @param string $message Plain reason.
	 * @phpstan-param ExportRow $export
	 */
	private function fail( array $export, string $message ): string {
		if ( null !== $export['file_path'] ) {
			$file = $this->exports->path( $export['file_path'] );
			if ( null !== $file && file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}

		$this->repository->fail( $export['id'], $message );

		return ExportRepository::STATUS_FAILED;
	}
}
