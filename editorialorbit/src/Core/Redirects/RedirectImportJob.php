<?php
/**
 * Large redirect imports in the background (EO-CORE-022, R948).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Redirects;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Redirects\Rest\RedirectsController;
use EditorialOrbit\Core\Rest\RestError;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * A real import of more than THRESHOLD rows (a CSV file or another plugin's redirects) runs
 * as the job `eorb_redirects_import`: BATCH rows per run with RedirectImporter::apply() (the
 * same per-row work as a small import), as the person who started it, then the next run is
 * queued. The last run writes the one `redirects.imported` Activity log entry. One import
 * runs at a time per site.
 *
 * Everything lives in the non-autoloaded option `eorb_redirects_import`: the CSV text
 * (parsed again each run; another plugin's rows are read again), the cursor and the report
 * so far. The CSV text is dropped when the import ends; the report stays until the next
 * import, so the dialog can show it.
 *
 * Reading the progress runs a late run now (WP-Cron doesn't run on every site) and starts a
 * broken chain again from its cursor, so an import never stays "running" for good.
 *
 * @phpstan-import-type Report from RedirectImporter
 * @phpstan-type State array{id: string, user_id: int, origin: string, csv: string, total: int, cursor: int, state: string, report: Report, message: string, started_at: string, finished_at: string|null, touched_at: int}
 */
class RedirectImportJob {

	/**
	 * Job name (jobs.md §2).
	 */
	public const HOOK = 'eorb_redirects_import';

	/**
	 * The import's state.
	 */
	public const OPTION = 'eorb_redirects_import';

	/**
	 * Held while a run imports rows, so a run and a late run never overlap.
	 */
	public const LOCK_OPTION = 'eorb_redirects_import_lock';

	/**
	 * Real imports with more rows than this run in the background.
	 */
	public const THRESHOLD = 300;

	/**
	 * Rows per run (about a second of work).
	 */
	public const BATCH = 250;

	/**
	 * Seconds a queued run may wait before reading the progress runs it now.
	 */
	public const LATE_SECONDS = 5;

	/**
	 * Seconds after which a lock left by a run that died no longer holds.
	 */
	public const LOCK_SECONDS = 120;

	/**
	 * Build it.
	 *
	 * @param RedirectImporter  $importer Per-row work.
	 * @param OtherPlugins      $others   Other plugins' rows.
	 * @param JobScheduler|null $jobs     Action Scheduler (null: runs happen when the progress is read).
	 */
	public function __construct( private RedirectImporter $importer, private OtherPlugins $others, private ?JobScheduler $jobs = null ) {
	}

	/**
	 * Whether a real import of this many rows runs in the background.
	 *
	 * @param int $rows Rows to import.
	 */
	public static function in_background( int $rows ): bool {
		return $rows > self::THRESHOLD;
	}

	/**
	 * Whether an import is queued or running.
	 */
	public function active(): bool {
		$state = self::load();

		return null !== $state && in_array( $state['state'], array( 'queued', 'running' ), true );
	}

	/**
	 * `409 eorb_redirects_import_running` while another import is queued or running.
	 *
	 * @throws RestError When an import is running.
	 */
	public function ensure_idle(): void {
		if ( $this->active() ) {
			throw new RestError( 'eorb_redirects_import_running', __( 'Redirects are still being imported. Wait until that import ends, then try again.', 'editorialorbit' ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}
	}

	/**
	 * Start a background import and queue its first run.
	 *
	 * @param string $origin  `csv`, `redirection` or `rank_math`.
	 * @param int    $total   Rows.
	 * @param string $csv     The CSV text (`csv` only).
	 * @param int    $user_id Who imports.
	 * @return array<string, mixed> The progress.
	 * @throws RestError `409 eorb_redirects_import_running`.
	 */
	public function start( string $origin, int $total, string $csv, int $user_id ): array {
		$this->ensure_idle();

		$state = array(
			'id'          => wp_generate_password( 20, false ),
			'user_id'     => $user_id,
			'origin'      => $origin,
			'csv'         => 'csv' === $origin ? $csv : '',
			'total'       => $total,
			'cursor'      => 0,
			'state'       => 'queued',
			'report'      => RedirectImporter::empty_report( false, $total ),
			'message'     => '',
			'started_at'  => gmdate( 'Y-m-d H:i:s' ),
			'finished_at' => null,
			'touched_at'  => time(),
		);
		self::save( $state );
		$this->queue( $state['id'] );

		return self::shape( $state );
	}

	/**
	 * One import's progress; a late or stalled import runs a batch now.
	 *
	 * @param string $job_id Import ID.
	 * @return array<string, mixed>
	 * @throws RestError `404 eorb_not_found`.
	 */
	public function progress( string $job_id ): array {
		$state = self::load();
		if ( null === $state || ! hash_equals( $state['id'], $job_id ) ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn’t find this import.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}
		$this->nudge();

		return self::shape( self::load() ?? $state );
	}

	/**
	 * The running import's progress, or null (for the overview route).
	 *
	 * @return array<string, mixed>|null
	 */
	public function current(): ?array {
		if ( ! $this->active() ) {
			return null;
		}
		$this->nudge();
		$state = self::load();

		return null === $state ? null : self::shape( $state );
	}

	/**
	 * `eorb_redirects_import`: import the next BATCH rows; queue the next run or finish.
	 *
	 * @param mixed $payload `{job_id}`.
	 */
	public function run( $payload = array() ): void {
		$job_id = is_array( $payload ) && isset( $payload['job_id'] ) && is_string( $payload['job_id'] ) ? $payload['job_id'] : '';
		$state  = self::load();
		if ( null === $state || ! hash_equals( $state['id'], $job_id ) || ! in_array( $state['state'], array( 'queued', 'running' ), true ) ) {
			return;
		}

		if ( ! add_option( self::LOCK_OPTION, (string) time(), '', false ) ) {
			if ( time() - (int) get_option( self::LOCK_OPTION, 0 ) < self::LOCK_SECONDS ) {
				return;
			}
			update_option( self::LOCK_OPTION, (string) time(), false );
		}

		$previous = get_current_user_id();
		try {
			wp_set_current_user( $state['user_id'] );
			if ( ! current_user_can( RedirectsController::CAPABILITY ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- eorb_manage_redirects.
				$state['state']       = 'failed';
				$state['message']     = __( 'The import stopped: the person who started it can no longer manage redirects.', 'editorialorbit' );
				$state['finished_at'] = gmdate( 'Y-m-d H:i:s' );
				$state['csv']         = '';
				self::save( $state );
				return;
			}
			$this->batch( $state );
		} finally {
			wp_set_current_user( $previous );
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Run a queued run now when it is late, or start a broken chain again from its cursor.
	 */
	private function nudge(): void {
		$state = self::load();
		if ( null === $state || ! in_array( $state['state'], array( 'queued', 'running' ), true ) || $state['touched_at'] > time() - self::LATE_SECONDS ) {
			return;
		}
		if ( null !== $this->jobs ) {
			if ( $this->jobs->has_running( self::HOOK ) ) {
				return;
			}
			foreach ( $this->jobs->pending( self::HOOK, array( 'job_id' => $state['id'] ) ) as $action ) {
				if ( $action['timestamp'] > time() - self::LATE_SECONDS ) {
					return;
				}
			}
			$this->jobs->unschedule_matching( self::HOOK, array( 'job_id' => $state['id'] ) );
		}

		$this->run( array( 'job_id' => $state['id'] ) );
	}

	/**
	 * Import one batch and store the progress.
	 *
	 * @param array $state The import.
	 * @phpstan-param State $state
	 */
	private function batch( array $state ): void {
		try {
			$rows  = 'csv' === $state['origin'] ? RedirectsCsv::parse( $state['csv'] ) : $this->others->rows( $state['origin'] );
			$slice = array_slice( $rows, $state['cursor'], self::BATCH );

			$state['state']           = 'running';
			$state['report']          = $this->importer->apply( $slice, false, $state['user_id'], $state['origin'], $state['report'] );
			$state['cursor']         += count( $slice );
			$state['total']           = count( $rows );
			$state['report']['total'] = $state['total'];
		} catch ( Throwable $error ) {
			unset( $error );
			$state['state']   = 'failed';
			$state['message'] = __( 'The import stopped before the end. Check the redirects list, then import the rest again.', 'editorialorbit' );
		}

		if ( 'failed' === $state['state'] || $state['cursor'] >= $state['total'] ) {
			$state['state']       = 'failed' === $state['state'] ? 'failed' : 'done';
			$state['finished_at'] = gmdate( 'Y-m-d H:i:s' );
			$state['csv']         = '';
			self::save( $state );
			$this->importer->log_import( $state['report'], $state['origin'] );
			return;
		}

		self::save( $state );
		$this->queue( $state['id'] );
	}

	/**
	 * Queue the next run.
	 *
	 * @param string $job_id Import ID.
	 */
	private function queue( string $job_id ): void {
		$this->jobs?->schedule_single( time(), self::HOOK, array( 'job_id' => $job_id ), 'core', false );
	}

	/**
	 * The public shape: `{job_id, state, origin, total, done, report?, message?}`; the report
	 * (the same shape as a small import's) once the import ends.
	 *
	 * @param array $state The import.
	 * @phpstan-param State $state
	 * @return array<string, mixed>
	 */
	private static function shape( array $state ): array {
		$shape = array(
			'job_id' => $state['id'],
			'state'  => $state['state'],
			'origin' => $state['origin'],
			'total'  => $state['total'],
			'done'   => min( $state['cursor'], $state['total'] ),
		);
		if ( in_array( $state['state'], array( 'done', 'failed' ), true ) ) {
			$shape['report'] = $state['report'];
		}
		if ( '' !== $state['message'] ) {
			$shape['message'] = $state['message'];
		}

		return $shape;
	}

	/**
	 * Store the import, stamped now; never autoloaded (it can hold a 2 MB file).
	 *
	 * @param array $state The import.
	 * @phpstan-param State $state
	 */
	private static function save( array $state ): void {
		$state['touched_at'] = time();
		update_option( self::OPTION, $state, false );
	}

	/**
	 * The stored import, or null.
	 *
	 * @return State|null
	 */
	private static function load(): ?array {
		wp_cache_delete( self::OPTION, 'options' );
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) || ! isset( $stored['id'], $stored['report'] ) || ! is_string( $stored['id'] ) || ! is_array( $stored['report'] ) ) {
			return null;
		}

		return array( // @phpstan-ignore return.type (the report is stored by save() only)
			'id'          => $stored['id'],
			'user_id'     => (int) ( $stored['user_id'] ?? 0 ),
			'origin'      => is_string( $stored['origin'] ?? null ) ? $stored['origin'] : 'csv',
			'csv'         => is_string( $stored['csv'] ?? null ) ? $stored['csv'] : '',
			'total'       => (int) ( $stored['total'] ?? 0 ),
			'cursor'      => (int) ( $stored['cursor'] ?? 0 ),
			'state'       => in_array( $stored['state'] ?? null, array( 'queued', 'running', 'done', 'failed' ), true ) ? (string) $stored['state'] : 'failed',
			'report'      => $stored['report'],
			'message'     => is_string( $stored['message'] ?? null ) ? $stored['message'] : '',
			'started_at'  => is_string( $stored['started_at'] ?? null ) ? $stored['started_at'] : '',
			'finished_at' => is_string( $stored['finished_at'] ?? null ) ? $stored['finished_at'] : null,
			'touched_at'  => (int) ( $stored['touched_at'] ?? 0 ),
		);
	}
}
