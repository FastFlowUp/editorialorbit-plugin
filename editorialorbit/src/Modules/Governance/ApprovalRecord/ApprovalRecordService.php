<?php
/**
 * One task's approval record and the bulk export (EO-WF-038; M3-T43, M3-T44).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\ApprovalRecord;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Support\Json;
use Throwable;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.
// phpcs:disable WordPress.WP.AlternativeFunctions -- files are written inside our own exports folder, in a background job.

/**
 * The bulk export runs as `eorb_approval_record_export`: 25 tasks per run, the cursor (last
 * task ID) and the running file in `eorb_exports.params`; a CSV, or with `pdf_zip` a zip of
 * the CSV and one PDF per task (at most 500 tasks). Files are kept 7 days
 * (`eorb_exports.type = approval_record`). Every export is logged as
 * `approval_record.exported`.
 *
 * @phpstan-import-type Record from ApprovalRecordBuilder
 */
final class ApprovalRecordService {

	public const JOB       = 'eorb_approval_record_export';
	public const TYPE      = 'approval_record';
	public const BATCH     = 25;
	public const MAX_ZIP   = 500;
	public const FORMATS   = array( 'csv', 'pdf_zip' );
	private const MAX_SCAN = 100000;

	/**
	 * Build it.
	 *
	 * @param ApprovalRecordBuilder    $builder   Builder.
	 * @param ApprovalRecordRepository $records   Reads.
	 * @param ExportRepository         $exports   Export rows.
	 * @param ExportService            $files     Export folder and expiry.
	 * @param JobScheduler|null        $jobs      Jobs.
	 * @param ActivityLogger           $activity  Activity log.
	 * @param Closure                  $task      `fn( int $id ): ?Task`.
	 * @param Closure                  $filter    `fn( ?int $campaign, ?string $label ): ?list<int>` task IDs, null for no filter.
	 */
	public function __construct(
		private ApprovalRecordBuilder $builder,
		private ApprovalRecordRepository $records,
		private ExportRepository $exports,
		private ExportService $files,
		private ?JobScheduler $jobs,
		private ActivityLogger $activity,
		private Closure $task,
		private Closure $filter
	) {}

	/**
	 * The record of one task, rendered, and logged.
	 *
	 * @param Task   $task    Task.
	 * @param string $format  `pdf` or `csv`.
	 * @param array  $parts Parts.
	 * @phpstan-param list<string> $parts
	 * @param int    $user_id Who exports.
	 * @return array{bytes: string, filename: string, type: string}
	 * @throws RestError `500 eorb_pdf_failed`.
	 */
	public function export_one( Task $task, string $format, array $parts, int $user_id ): array {
		$record = $this->builder->build( $task, $parts, $user_id, time() );
		try {
			$bytes = 'pdf' === $format ? PdfRenderer::render( $record ) : CsvRenderer::render( $record );
		} catch ( Throwable $error ) {
			throw new RestError( 'eorb_pdf_failed', __( 'Couldn\'t build the file.', 'editorialorbit' ), 500 );
		}

		$this->activity->log(
			'approval_record.exported',
			'task',
			$task->id,
			array(
				'actor_id' => $user_id,
				'meta'     => array(
					'format'  => $format,
					'include' => $record['include'],
				),
			)
		);

		return array(
			'bytes'    => $bytes,
			'filename' => 'approval-record-' . $record['task']['ref'] . '.' . ( 'pdf' === $format ? 'pdf' : 'csv' ),
			'type'     => 'pdf' === $format ? 'application/pdf' : 'text/csv; charset=utf-8',
		);
	}

	/**
	 * Queue a bulk export.
	 *
	 * @param array<string, mixed> $input   `from`, `to` (Y-m-d, site time), `campaign?`, `label?`, `format`, `include[]`.
	 * @param int                  $user_id Who asks.
	 * @return int Export ID.
	 * @throws RestError `400 rest_invalid_param`, `400 eorb_too_many_tasks`.
	 */
	public function request_bulk( array $input, int $user_id ): int {
		$params = $this->clean_bulk( $input );
		if ( 'pdf_zip' === $params['format'] ) {
			$ids = $this->records->task_ids_with_decisions( $params['from_utc'], $params['to_utc'], $this->only( $params ), 0, self::MAX_ZIP + 1 );
			if ( count( $ids ) > self::MAX_ZIP ) {
				throw new RestError(
					'eorb_too_many_tasks',
					sprintf(
						/* translators: %d: most tasks in a zip of PDFs. */
						__( 'A zip of PDFs can hold up to %d tasks. Choose a shorter range or export a CSV.', 'editorialorbit' ),
						self::MAX_ZIP
					),
					400
				);
			}
		}

		$name = sprintf(
			/* translators: 1: start date, 2: end date. */
			__( 'Approval records · %1$s – %2$s', 'editorialorbit' ),
			$params['from'],
			$params['to']
		);
		$id = $this->exports->create( $user_id, self::TYPE, $name, Json::encode( $params ) );
		$this->jobs?->schedule_single( time(), self::JOB, array( 'export_id' => $id ), 'workflows', false );

		$this->activity->log(
			'approval_record.exported',
			'export',
			$id,
			array(
				'actor_id' => $user_id,
				'meta'     => array(
					'format'   => $params['format'],
					'from'     => $params['from'],
					'to'       => $params['to'],
					'campaign' => $params['campaign'],
					'label'    => $params['label'],
				),
			)
		);

		return $id;
	}

	/**
	 * Run one batch of a bulk export (the job).
	 *
	 * @param int $export_id Export.
	 */
	public function run_batch( int $export_id ): void {
		$export = $this->exports->find( $export_id );
		if ( null === $export || ExportRepository::STATUS_QUEUED !== $export['status'] || self::TYPE !== $export['type'] ) {
			return;
		}
		$params = Json::decode_or( $export['params'], array() );
		$params = is_array( $params ) ? $params : array();
		$folder = $this->files->folder();
		if ( null === $folder ) {
			$this->exports->fail( $export_id, __( 'The uploads folder isn\'t writable.', 'editorialorbit' ) );
			return;
		}

		try {
			$this->batch( $export, $params, $folder );
		} catch ( Throwable $error ) {
			$this->exports->fail( $export_id, __( 'Couldn\'t build the file.', 'editorialorbit' ) );
		}
	}

	/**
	 * One batch.
	 *
	 * @param array                $export The export row.
	 * @param array<string, mixed> $params Its parameters.
	 * @param string               $folder Exports folder.
	 * @phpstan-param array{id: int, user_id: int, row_count: int, file_path: string|null} $export
	 */
	private function batch( array $export, array $params, string $folder ): void {
		$cursor = (int) ( $params['_cursor'] ?? 0 );
		$work   = is_string( $params['_work'] ?? null ) ? basename( $params['_work'] ) : '';
		if ( 0 === $cursor || '' === $work ) {
			// A new (or re-run) export starts a new working folder and file.
			$work             = 'approval-' . wp_generate_password( 24, false, false );
			$params['_work']  = $work;
			$params['_count'] = 0;
			wp_mkdir_p( $folder . $work );
			file_put_contents( $folder . $work . '/approval-records.csv', CsvRenderer::header() );
		}
		$dir = $folder . $work . '/';

		$ids  = $this->records->task_ids_with_decisions( (string) $params['from_utc'], (string) $params['to_utc'], $this->only( $params ), $cursor, self::BATCH );
		$rows = (int) $export['row_count'];
		foreach ( $ids as $task_id ) {
			$task = ( $this->task )( $task_id );
			if ( ! $task instanceof Task || ! user_can( $export['user_id'], 'eorb_view_task', $task->id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- meta capability.
				continue;
			}
			$record = $this->builder->build( $task, (array) ( $params['include'] ?? array() ), $export['user_id'], time() );
			$lines  = '';
			foreach ( CsvRenderer::rows( $record ) as $row ) {
				$lines .= CsvRenderer::line( $row );
				++$rows;
			}
			file_put_contents( $dir . 'approval-records.csv', $lines, FILE_APPEND );
			if ( 'pdf_zip' === $params['format'] ) {
				file_put_contents( $dir . sanitize_file_name( 'approval-record-' . $record['task']['ref'] . '.pdf' ), PdfRenderer::render( $record ) );
			}
			$params['_count'] = (int) $params['_count'] + 1;
		}

		if ( count( $ids ) === self::BATCH && $rows < self::MAX_SCAN ) {
			$params['_cursor'] = (int) end( $ids );
			$this->exports->save_progress( $export['id'], $rows, $work, Json::encode( $params ) );
			$this->jobs?->schedule_single( time(), self::JOB, array( 'export_id' => $export['id'] ), 'workflows', false );
			return;
		}

		$final = $this->finish_file( $dir, (string) $params['format'] );
		self::remove_dir( $dir );
		if ( null === $final ) {
			$this->exports->fail( $export['id'], __( 'Couldn\'t build the zip file on this server.', 'editorialorbit' ) );
			return;
		}
		$params['_cursor'] = -1;
		$this->exports->save_progress( $export['id'], $rows, $final, Json::encode( $params ) );
		$this->exports->finish( $export['id'], $final, $rows, $this->files->expires_at( self::TYPE ) );
	}

	/**
	 * Move the CSV (or a zip of the folder) into the exports folder under a random name.
	 *
	 * @param string $dir    Working folder.
	 * @param string $format `csv` or `pdf_zip`.
	 * @return string|null The file name, or null when the zip couldn't be made.
	 */
	private function finish_file( string $dir, string $format ): ?string {
		$folder = dirname( $dir ) . '/';
		$name   = wp_generate_password( 32, false, false );
		if ( 'csv' === $format ) {
			$file = $name . '.csv';

			return rename( $dir . 'approval-records.csv', $folder . $file ) ? $file : null;
		}
		if ( ! class_exists( ZipArchive::class ) ) {
			return null;
		}
		$file = $name . '.zip';
		$zip  = new ZipArchive();
		if ( true !== $zip->open( $folder . $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return null;
		}
		$entries = scandir( $dir );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' !== $entry[0] && is_file( $dir . $entry ) ) {
				$zip->addFile( $dir . $entry, $entry );
			}
		}
		$zip->close();

		return $file;
	}

	/**
	 * Remove a working folder.
	 *
	 * @param string $dir Folder (with a trailing slash).
	 */
	private static function remove_dir( string $dir ): void {
		$entries = is_dir( $dir ) ? scandir( $dir ) : false;
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' !== $entry && '..' !== $entry && is_file( $dir . $entry ) ) {
				wp_delete_file( $dir . $entry );
			}
		}
		if ( is_dir( $dir ) ) {
			rmdir( $dir );
		}
	}

	/**
	 * The task IDs a campaign or label filter allows, or null for all.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @return list<int>|null
	 */
	private function only( array $params ): ?array {
		$campaign = isset( $params['campaign'] ) && is_numeric( $params['campaign'] ) ? (int) $params['campaign'] : null;
		$label    = isset( $params['label'] ) && is_string( $params['label'] ) && '' !== $params['label'] ? $params['label'] : null;
		if ( null === $campaign && null === $label ) {
			return null;
		}
		$ids = ( $this->filter )( $campaign, $label );

		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : null;
	}

	/**
	 * Clean bulk export input.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function clean_bulk( array $input ): array {
		$errors = array();
		$from   = self::date( $input['from'] ?? null );
		$to     = self::date( $input['to'] ?? null );
		if ( null === $from ) {
			$errors['from'] = __( 'Choose a start date.', 'editorialorbit' );
		}
		if ( null === $to ) {
			$errors['to'] = __( 'Choose an end date.', 'editorialorbit' );
		}
		if ( null !== $from && null !== $to && $to < $from ) {
			$errors['to'] = __( 'The end date is before the start date.', 'editorialorbit' );
		}
		$format = $input['format'] ?? 'csv';
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			$errors['format'] = __( 'Choose CSV, or CSV and PDFs.', 'editorialorbit' );
		}
		$label = $input['label'] ?? null;
		if ( null !== $label && ( ! is_string( $label ) || ( '' !== $label && 1 !== preg_match( '/^[a-z0-9_-]+:[a-z0-9_-]+$/', $label ) ) ) ) {
			$errors['label'] = __( 'Choose a label from the list.', 'editorialorbit' );
		}
		if ( array() !== $errors ) {
			throw new RestError( 'rest_invalid_param', __( 'Some fields need a fix.', 'editorialorbit' ), 400, array( 'params' => $errors ) );
		}

		$parts = array_values( array_intersect( ApprovalRecordBuilder::INCLUDES, (array) ( $input['include'] ?? array() ) ) );

		return array(
			'from'     => $from,
			'to'       => $to,
			'from_utc' => self::site_day_to_utc( (string) $from, 0 ),
			'to_utc'   => self::site_day_to_utc( (string) $to, 1 ),
			'campaign' => isset( $input['campaign'] ) && is_numeric( $input['campaign'] ) && (int) $input['campaign'] > 0 ? (int) $input['campaign'] : null,
			'label'    => is_string( $label ) && '' !== $label ? $label : null,
			'format'   => $format,
			'include'  => $parts,
		);
	}

	/**
	 * A `Y-m-d` date, or null.
	 *
	 * @param mixed $value Value.
	 */
	private static function date( $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return null;
		}
		$parts = array_map( 'intval', explode( '-', $value ) );

		return checkdate( $parts[1], $parts[2], $parts[0] ) ? $value : null;
	}

	/**
	 * Midnight of a site-timezone day (plus days) in UTC.
	 *
	 * @param string $day  `Y-m-d`.
	 * @param int    $plus Days to add.
	 */
	private static function site_day_to_utc( string $day, int $plus ): string {
		$date = date_create_immutable( $day . ' 00:00:00', wp_timezone() );
		if ( false === $date ) {
			return $day . ' 00:00:00';
		}
		if ( $plus > 0 ) {
			$date = $date->modify( '+' . $plus . ' day' );
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
// phpcs:enable
