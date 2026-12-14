<?php
/**
 * Posts import from CSV: upload, column mapping, dry run, background run and report
 * (EO-PLAN-042, `/posts/import` routes, job `eorb_posts_import`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Transfer;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Support\Dates;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- files in our own uploads folder.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON.

/**
 * An import moves through `uploaded` → `checking` → `checked` (the dry run, nothing written)
 * → `queued` → `running` → `done` (or `failed`, `cancelled`). Both passes read BATCH rows at a
 * time from a byte offset and write one report row per row with something to say; the dry run
 * works inline for up to INLINE_SECONDS and then hands over to the job, so a small file is
 * checked in one request. The job runs as the person who started the import.
 *
 * @phpstan-import-type ImportState from PostImportStore
 */
final class PostImportService {

	/**
	 * The background job (group `editorialorbit-plan`).
	 */
	public const JOB = 'eorb_posts_import';

	/**
	 * Rows per batch.
	 */
	public const BATCH = 25;

	/**
	 * Seconds a dry run works inside the request before it continues in the background.
	 */
	public const INLINE_SECONDS = 8;

	/**
	 * Issues kept on the import for the screen (the report has them all).
	 */
	public const ISSUES_SHOWN = 200;

	/**
	 * Largest file in bytes (also capped by the site's upload limit).
	 */
	public const MAX_BYTES = 20 * MB_IN_BYTES;

	/**
	 * Build the service.
	 *
	 * @param PostImportStore             $store    Storage.
	 * @param PostImporter                $importer Rows.
	 * @param ActivityLogger              $activity Activity log.
	 * @param (callable(): ?JobScheduler) $jobs     Jobs, when Action Scheduler is loaded.
	 */
	public function __construct( private PostImportStore $store, private PostImporter $importer, private ActivityLogger $activity, private $jobs ) {}

	/**
	 * Store an uploaded CSV and read its header (`POST /posts/import`).
	 *
	 * @param string $source   Path of the uploaded file, or the CSV text when `$is_text`.
	 * @param string $filename Name shown on screen.
	 * @param bool   $is_text  Whether `$source` is the CSV itself.
	 * @return array<string, mixed> The import's public shape.
	 * @throws RestError `413 eorb_csv_too_large`, `400 eorb_csv_invalid`, `500 eorb_storage_failed`.
	 */
	public function upload( string $source, string $filename, bool $is_text = false ): array {
		$size = $is_text ? strlen( $source ) : (int) filesize( $source );
		if ( $size > min( self::MAX_BYTES, (int) wp_max_upload_size() ) ) {
			/* translators: %s: largest file size, e.g. "20 MB". */
			throw new RestError( 'eorb_csv_too_large', sprintf( __( 'This file is too large. Upload a CSV of at most %s.', 'editorialorbit' ), size_format( min( self::MAX_BYTES, (int) wp_max_upload_size() ) ) ), 413 );
		}
		if ( 0 === $size ) {
			throw new RestError( 'eorb_csv_invalid', __( 'This file is empty. Add a header row with your column names.', 'editorialorbit' ), 400 );
		}

		$name = PostImportStore::random_name();
		$path = $this->store->path( $name );
		$ok   = null !== $path && ( $is_text ? false !== file_put_contents( $path, $source ) : copy( $source, $path ) );
		if ( ! $ok ) {
			throw new RestError( 'eorb_storage_failed', __( 'The file couldn\'t be saved. Check that the uploads folder is writable.', 'editorialorbit' ), 500 );
		}

		try {
			$found = CsvFile::inspect( $path );
		} catch ( RestError $error ) {
			wp_delete_file( $path );
			throw $error;
		}

		$state = array(
			'id'          => $this->store->new_id(),
			'user_id'     => get_current_user_id(),
			'filename'    => sanitize_file_name( '' === $filename ? 'import.csv' : $filename ),
			'file'        => $name,
			'report'      => null,
			'size'        => $size,
			'created_at'  => time(),
			'status'      => 'uploaded',
			'separator'   => $found['separator'],
			'columns'     => $found['columns'],
			'rows'        => $found['rows'],
			'data_offset' => $found['offset'],
			'sample'      => $found['sample'],
			'mapping'     => $this->importer->suggest( $found['columns'] ),
			'options'     => self::default_options(),
			'phase'       => null,
			'offset'      => $found['offset'],
			'line'        => 1,
			'counts'      => self::empty_counts(),
			'issues'      => array(),
			'started_at'  => null,
			'finished_at' => null,
			'error'       => null,
		);
		$this->store->save( $state );

		return $this->shape( $state );
	}

	/**
	 * One import, for the person who started it (a late batch runs now).
	 *
	 * @param string $id Import ID.
	 * @return array<string, mixed>
	 * @throws RestError `404`.
	 */
	public function get( string $id ): array {
		$state = $this->owned( $id );
		if ( in_array( $state['status'], array( 'checking', 'queued', 'running' ), true ) && $this->is_late( $id ) ) {
			$this->run_job( array( 'import_id' => $id ) );
			$state = $this->owned( $id );
		}

		return $this->shape( $state );
	}

	/**
	 * The person's imports, newest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function all(): array {
		$out = array();
		foreach ( $this->store->all() as $state ) {
			if ( get_current_user_id() === (int) $state['user_id'] ) {
				$out[] = $this->shape( $state, false );
			}
		}

		return $out;
	}

	/**
	 * Save the mapping and options and start the dry run (`POST /posts/import/{id}/preview`).
	 *
	 * @param string $id      Import ID.
	 * @param mixed  $mapping Target per column.
	 * @param mixed  $options Options.
	 * @return array<string, mixed>
	 * @throws RestError `404`; `409 eorb_import_running`; `400 rest_invalid_param`.
	 */
	public function preview( string $id, $mapping, $options ): array {
		$state = $this->owned( $id );
		if ( in_array( $state['status'], array( 'queued', 'running', 'done' ), true ) ) {
			throw new RestError( 'eorb_import_running', __( 'This import has already started.', 'editorialorbit' ), 409 );
		}

		$state['mapping'] = $this->clean_mapping( $mapping, count( (array) $state['columns'] ) );
		$state['options'] = $this->clean_options( $options, $state['mapping'] );
		$this->begin( $state, 'dry' );

		$until = microtime( true ) + self::INLINE_SECONDS;
		do {
			$this->run_job( array( 'import_id' => $id ) );
			$state = $this->owned( $id );
		} while ( 'checking' === $state['status'] && microtime( true ) < $until );

		return $this->shape( $state );
	}

	/**
	 * Start the real import after a dry run (`POST /posts/import/{id}/start`).
	 *
	 * @param string $id Import ID.
	 * @return array<string, mixed>
	 * @throws RestError `404`; `409 eorb_import_not_checked`.
	 */
	public function start( string $id ): array {
		$state = $this->owned( $id );
		if ( 'checked' !== $state['status'] ) {
			throw new RestError( 'eorb_import_not_checked', __( 'Check the file first, then import it.', 'editorialorbit' ), 409 );
		}

		$this->begin( $state, 'import' );
		$this->activity->log(
			'post_import.started',
			'import',
			0,
			array(
				'meta' => array(
					'import_id' => $id,
					'filename'  => $state['filename'],
					'rows'      => $state['rows'],
				),
			)
		);

		return $this->shape( $this->owned( $id ) );
	}

	/**
	 * Stop an import after its current batch, or delete a finished one (`DELETE`).
	 *
	 * @param string $id Import ID.
	 * @return array{deleted: bool, cancelled: bool}
	 * @throws RestError `404`.
	 */
	public function cancel( string $id ): array {
		$state = $this->owned( $id );
		if ( in_array( $state['status'], array( 'checking', 'queued', 'running' ), true ) ) {
			$state['status']      = 'cancelled';
			$state['finished_at'] = time();
			$this->store->save( $state );
			$this->scheduler()?->unschedule_matching( self::JOB, array( 'import_id' => $id ), 'plan' );

			return array(
				'deleted'   => false,
				'cancelled' => true,
			);
		}

		$this->store->delete( $id );

		return array(
			'deleted'   => true,
			'cancelled' => false,
		);
	}

	/**
	 * The report file's path and download name, for the person who started the import.
	 *
	 * @param string $id Import ID.
	 * @return array{path: string, name: string}
	 * @throws RestError `404`.
	 */
	public function report( string $id ): array {
		$state = $this->owned( $id );
		$path  = $this->store->path( (string) ( $state['report'] ?? '' ) );
		if ( null === $path || ! is_readable( $path ) ) {
			throw new RestError( 'eorb_not_found', __( 'There\'s no report for this import yet.', 'editorialorbit' ), 404 );
		}

		return array(
			'path' => $path,
			'name' => sanitize_file_name( preg_replace( '/\.csv$/i', '', (string) $state['filename'] ) . '-report.csv' ),
		);
	}

	/**
	 * `eorb_posts_import`: one batch of the dry run or the import.
	 *
	 * @param array<string, mixed> $payload `{import_id}`.
	 */
	public function run_job( array $payload ): void {
		$id    = isset( $payload['import_id'] ) && is_string( $payload['import_id'] ) ? $payload['import_id'] : '';
		$state = $this->store->get( $id );
		if ( null === $state || ! in_array( $state['status'], array( 'checking', 'queued', 'running' ), true ) || ! $this->store->lock( $id ) ) {
			return;
		}

		$previous = get_current_user_id();
		try {
			wp_set_current_user( (int) $state['user_id'] );
			if ( ! current_user_can( PostsExport::CAPABILITY ) ) {
				$this->finish( $state, 'failed', __( 'You can no longer import posts.', 'editorialorbit' ) );
				return;
			}
			$this->batch( $state );
		} catch ( Throwable $error ) {
			$state = $this->store->get( $id ) ?? $state;
			$this->finish( $state, 'failed', __( 'The import stopped because of an error. Download the report to see where.', 'editorialorbit' ) );
		} finally {
			wp_set_current_user( $previous );
			$this->store->unlock( $id );
		}
	}

	/**
	 * Daily cleanup: imports older than a week (`eorb_cleanup`).
	 */
	public function cleanup(): int {
		return $this->store->cleanup();
	}

	/**
	 * Work through one batch.
	 *
	 * @param array<string, mixed> $state Import.
	 */
	private function batch( array $state ): void {
		$dry  = 'dry' === $state['phase'];
		$file = $this->store->path( (string) $state['file'] );
		if ( null === $file || ! is_readable( $file ) ) {
			$this->finish( $state, 'failed', __( 'The uploaded file is gone. Upload it again.', 'editorialorbit' ) );
			return;
		}

		if ( 'queued' === $state['status'] ) {
			$state['status']     = 'running';
			$state['started_at'] = time();
		}

		$read   = CsvFile::read( $file, (string) $state['separator'], (int) $state['offset'], self::BATCH, count( (array) $state['columns'] ) );
		$report = $this->store->path( (string) $state['report'] );
		$handle = null === $report ? false : fopen( $report, 'ab' );

		foreach ( $read['rows'] as $cells ) {
			++$state['line'];
			$plan = $this->importer->plan( $cells, (array) $state['mapping'], (array) $state['options'] );
			if ( ! $dry ) {
				$plan = $this->importer->run( $plan, (array) $state['options'], (string) $state['id'], (int) $state['line'] );
			}
			$state = $this->count( $state, $plan, $dry );
			foreach ( $plan['issues'] as $issue ) {
				$row = array( (int) $state['line'], $plan['title'], self::action_word( $plan['action'], $dry ), self::level_word( $issue['level'] ), $issue['column'], $issue['message'] );
				if ( false !== $handle ) {
					fputcsv( $handle, ExportService::safe_row( $row ), ',', '"', '' );
				}
				if ( count( $state['issues'] ) < self::ISSUES_SHOWN && 'info' !== $issue['level'] ) {
					$state['issues'][] = array(
						'line'    => (int) $state['line'],
						'title'   => $plan['title'],
						'action'  => $plan['action'],
						'level'   => $issue['level'],
						'column'  => $issue['column'],
						'message' => $issue['message'],
					);
				}
			}
		}
		if ( false !== $handle ) {
			fclose( $handle );
		}

		$state['offset'] = $read['offset'];
		$fresh           = $this->store->get( (string) $state['id'] );
		if ( null !== $fresh && 'cancelled' === $fresh['status'] ) {
			return;
		}

		if ( $read['done'] ) {
			$this->finish( $state, $dry ? 'checked' : 'done' );
			return;
		}

		$this->store->save( $state );
		$this->schedule( (string) $state['id'] );
	}

	/**
	 * Start a pass: reset the counts and the report, queue the first batch.
	 *
	 * @param array<string, mixed> $state Import.
	 * @param string               $phase `dry` or `import`.
	 */
	private function begin( array $state, string $phase ): void {
		$old = $this->store->path( (string) ( $state['report'] ?? '' ) );
		if ( null !== $old && file_exists( $old ) ) {
			wp_delete_file( $old );
		}

		$report = PostImportStore::random_name();
		$path   = $this->store->path( $report );
		if ( null !== $path ) {
			$handle = fopen( $path, 'wb' );
			if ( false !== $handle ) {
				fwrite( $handle, "\xEF\xBB\xBF" );
				fputcsv( $handle, array( __( 'Line', 'editorialorbit' ), __( 'Title', 'editorialorbit' ), __( 'What happened', 'editorialorbit' ), __( 'Level', 'editorialorbit' ), __( 'Column', 'editorialorbit' ), __( 'Message', 'editorialorbit' ) ), ',', '"', '' );
				fclose( $handle );
			}
		}

		$state['phase']       = $phase;
		$state['status']      = 'dry' === $phase ? 'checking' : 'queued';
		$state['report']      = null === $path ? null : $report;
		$state['offset']      = (int) $state['data_offset'];
		$state['line']        = 1;
		$state['counts']      = self::empty_counts();
		$state['issues']      = array();
		$state['started_at']  = 'dry' === $phase ? time() : null;
		$state['finished_at'] = null;
		$state['error']       = null;
		$this->store->save( $state );
		$this->schedule( (string) $state['id'] );
	}

	/**
	 * Finish a pass.
	 *
	 * @param array<string, mixed> $state  Import.
	 * @param string               $status `checked`, `done` or `failed`.
	 * @param string|null          $error  Why it failed.
	 */
	private function finish( array $state, string $status, ?string $error = null ): void {
		$state['status']      = $status;
		$state['finished_at'] = time();
		$state['error']       = $error;
		$this->store->save( $state );
		$this->scheduler()?->unschedule_matching( self::JOB, array( 'import_id' => (string) $state['id'] ), 'plan' );

		if ( 'import' === $state['phase'] ) {
			$this->activity->log(
				'post_import.finished',
				'import',
				0,
				array(
					'meta' => array(
						'import_id' => $state['id'],
						'status'    => $status,
						'counts'    => $state['counts'],
					),
				)
			);
		}
	}

	/**
	 * Count one row.
	 *
	 * @param array<string, mixed> $state Import.
	 * @param array<string, mixed> $plan  Row result.
	 * @param bool                 $dry   Dry run.
	 * @return array<string, mixed>
	 */
	private function count( array $state, array $plan, bool $dry ): array {
		$key = array(
			'create' => 'created',
			'update' => 'updated',
			'skip'   => 'skipped',
			'error'  => 'failed',
		)[ $plan['action'] ] ?? 'failed';
		++$state['counts'][ $key ];
		++$state['counts']['done'];
		foreach ( (array) $plan['issues'] as $issue ) {
			if ( 'warning' === $issue['level'] ) {
				++$state['counts']['warnings'];
				break;
			}
		}
		unset( $dry );

		return $state;
	}

	/**
	 * Whether the next queued batch is late (WP-Cron doesn't run everywhere).
	 *
	 * @param string $id Import ID.
	 */
	private function is_late( string $id ): bool {
		$jobs = $this->scheduler();
		if ( null === $jobs ) {
			return true;
		}
		$pending = $jobs->pending( self::JOB, array( 'import_id' => $id ), 'plan' );
		if ( array() === $pending ) {
			return true;
		}
		foreach ( $pending as $action ) {
			if ( $action['timestamp'] <= time() - 3 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Queue the next batch.
	 *
	 * @param string $id Import ID.
	 */
	private function schedule( string $id ): void {
		$this->scheduler()?->schedule_single( time(), self::JOB, array( 'import_id' => $id ), 'plan', false );
	}

	/**
	 * The job scheduler, or null.
	 */
	private function scheduler(): ?JobScheduler {
		return ( $this->jobs )();
	}

	/**
	 * The import, when the current person started it.
	 *
	 * @param string $id Import ID.
	 * @return array<string, mixed>
	 * @throws RestError `404`.
	 */
	private function owned( string $id ): array {
		$state = $this->store->get( $id );
		if ( null === $state || get_current_user_id() !== (int) $state['user_id'] ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find this import.', 'editorialorbit' ), 404 );
		}

		return $state;
	}

	/**
	 * A valid mapping: a known target per column, each used once.
	 *
	 * @param mixed $mapping Target per column.
	 * @param int   $width   Columns.
	 * @return list<string>
	 * @throws RestError `400 rest_invalid_param` (unknown target, a target used twice).
	 */
	private function clean_mapping( $mapping, int $width ): array {
		$targets = $this->importer->targets();
		$out     = array();
		$used    = array();
		$list    = is_array( $mapping ) ? array_values( $mapping ) : array();
		for ( $i = 0; $i < $width; $i++ ) {
			$target = isset( $list[ $i ] ) && is_string( $list[ $i ] ) ? $list[ $i ] : '';
			if ( '' !== $target && ! in_array( $target, $targets, true ) ) {
				throw self::invalid( 'mapping', __( 'Choose a field for each column, or Skip.', 'editorialorbit' ) );
			}
			if ( '' !== $target && in_array( $target, $used, true ) ) {
				throw self::invalid( 'mapping', __( 'Each field can take one column only.', 'editorialorbit' ) );
			}
			if ( '' !== $target ) {
				$used[] = $target;
			}
			$out[] = $target;
		}
		if ( ! in_array( 'title', $used, true ) && ! in_array( 'id', $used, true ) && ! in_array( 'slug', $used, true ) && ! in_array( 'external_key', $used, true ) ) {
			throw self::invalid( 'mapping', __( 'Choose the column with the title, or one that finds existing posts (ID, slug or external key).', 'editorialorbit' ) );
		}

		return $out;
	}

	/**
	 * Valid options.
	 *
	 * @param mixed    $options Options.
	 * @param string[] $mapping Mapping.
	 * @return array<string, mixed>
	 * @throws RestError `400 rest_invalid_param` (matching on a column that isn't mapped).
	 */
	private function clean_options( $options, array $mapping ): array {
		$options = is_array( $options ) ? $options : array();
		$out     = self::default_options();

		$match = isset( $options['match_by'] ) && is_string( $options['match_by'] ) ? $options['match_by'] : 'none';
		if ( ! in_array( $match, array( 'id', 'slug', 'external_key', 'none' ), true ) ) {
			$match = 'none';
		}
		if ( 'none' !== $match && ! in_array( $match, $mapping, true ) ) {
			throw self::invalid( 'match_by', __( 'Map the column you match on first.', 'editorialorbit' ) );
		}
		$out['match_by'] = $match;
		$out['existing'] = 'skip' === ( $options['existing'] ?? '' ) ? 'skip' : 'update';
		$out['create']   = ! array_key_exists( 'create', $options ) || ! empty( $options['create'] );

		$type                = isset( $options['post_type'] ) && is_string( $options['post_type'] ) ? sanitize_key( $options['post_type'] ) : 'post';
		$out['post_type']    = post_type_exists( $type ) ? $type : 'post';
		$out['status_mode']  = 'keep' === ( $options['status_mode'] ?? '' ) ? 'keep' : 'draft';
		$out['create_terms'] = ! empty( $options['create_terms'] );

		return $out;
	}

	/**
	 * The public shape.
	 *
	 * @param array<string, mixed> $state Import.
	 * @param bool                 $full  With columns, sample and issues.
	 * @return array<string, mixed>
	 */
	private function shape( array $state, bool $full = true ): array {
		$out = array(
			'id'          => $state['id'],
			'filename'    => $state['filename'],
			'status'      => $state['status'],
			'phase'       => $state['phase'],
			'rows'        => (int) $state['rows'],
			'counts'      => $state['counts'],
			'options'     => $state['options'],
			'created_at'  => Dates::to_iso( gmdate( 'Y-m-d H:i:s', (int) $state['created_at'] ) ),
			'finished_at' => null === $state['finished_at'] ? null : Dates::to_iso( gmdate( 'Y-m-d H:i:s', (int) $state['finished_at'] ) ),
			'error'       => $state['error'],
			'report_url'  => null === $state['report'] || in_array( $state['status'], array( 'uploaded' ), true ) ? null : add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( 'editorialorbit/v1/posts/import/' . $state['id'] . '/report' ) ),
		);
		if ( $full ) {
			$out['columns'] = $state['columns'];
			$out['sample']  = $state['sample'];
			$out['mapping'] = $state['mapping'];
			$out['issues']  = $state['issues'];
		}

		return $out;
	}

	/**
	 * The defaults: match on nothing, update matches, create the rest as drafts, don't create terms.
	 *
	 * @return array<string, mixed>
	 */
	private static function default_options(): array {
		return array(
			'match_by'     => 'none',
			'existing'     => 'update',
			'create'       => true,
			'post_type'    => 'post',
			'status_mode'  => 'draft',
			'create_terms' => false,
		);
	}

	/**
	 * Zero counts.
	 *
	 * @return array<string, int>
	 */
	private static function empty_counts(): array {
		return array(
			'done'     => 0,
			'created'  => 0,
			'updated'  => 0,
			'skipped'  => 0,
			'failed'   => 0,
			'warnings' => 0,
		);
	}

	/**
	 * The report's "What happened" cell.
	 *
	 * @param string $action Row action.
	 * @param bool   $dry    Dry run.
	 */
	private static function action_word( string $action, bool $dry ): string {
		switch ( $action ) {
			case 'create':
				return $dry ? __( 'Would create', 'editorialorbit' ) : __( 'Created', 'editorialorbit' );
			case 'update':
				return $dry ? __( 'Would update', 'editorialorbit' ) : __( 'Updated', 'editorialorbit' );
			case 'skip':
				return __( 'Skipped', 'editorialorbit' );
		}

		return __( 'Not imported', 'editorialorbit' );
	}

	/**
	 * The report's "Level" cell.
	 *
	 * @param string $level Issue level.
	 */
	private static function level_word( string $level ): string {
		if ( 'error' === $level ) {
			return __( 'Error', 'editorialorbit' );
		}

		return 'warning' === $level ? __( 'Warning', 'editorialorbit' ) : __( 'Note', 'editorialorbit' );
	}

	/**
	 * A `400 rest_invalid_param` for one parameter.
	 *
	 * @param string $param   Parameter.
	 * @param string $message Plain reason.
	 */
	private static function invalid( string $param, string $message ): RestError {
		return new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( $param => $message ) ) );
	}
}
