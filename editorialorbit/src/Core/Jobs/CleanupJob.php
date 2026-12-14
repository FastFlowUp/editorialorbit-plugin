<?php
/**
 * `eorb_cleanup`: the daily 03:00 sweep (jobs.md §2, EO-CORE-009, EO-ANA-021).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Jobs;

use ActionScheduler;
use ActionScheduler_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes read notifications older than 90 days, the files of expired exports and Action
 * Scheduler history older than 30 days in our groups. Idempotent; stops at the time budget and
 * leaves the rest for the next day.
 */
class CleanupJob {

	public const HOOK = 'eorb_cleanup';
	public const TIME = '03:00';

	public const NOTIFICATION_DAYS = 90;
	public const JOB_HISTORY_DAYS  = 30;

	private const BATCH          = 1000;
	private const SECONDS_BUDGET = 20;

	/**
	 * The cleanup SQL.
	 *
	 * @var CleanupRepository
	 */
	private CleanupRepository $repository;

	/**
	 * When the current run must stop (Unix time, with fractions).
	 *
	 * @var float
	 */
	private float $deadline = 0.0;

	/**
	 * Build the job.
	 *
	 * @param CleanupRepository $repository The cleanup SQL.
	 */
	public function __construct( CleanupRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Run every sweep.
	 *
	 * @param array<string, mixed> $payload Empty (`{}`).
	 * @return array{notifications: int, export_files: int, job_history: int} What was removed.
	 */
	public function run( array $payload = array() ): array {
		unset( $payload );

		$this->deadline = microtime( true ) + self::SECONDS_BUDGET;

		return array(
			'notifications' => $this->sweep_notifications(),
			'export_files'  => $this->sweep_export_files(),
			'job_history'   => $this->sweep_job_history(),
		);
	}

	/**
	 * Read notifications older than 90 days.
	 */
	private function sweep_notifications(): int {
		$before = gmdate( 'Y-m-d H:i:s', time() - self::NOTIFICATION_DAYS * DAY_IN_SECONDS );
		$total  = 0;

		do {
			$deleted = $this->repository->delete_read_notifications( $before, self::BATCH );
			$total  += $deleted;
		} while ( self::BATCH === $deleted && $this->has_time() );

		return $total;
	}

	/**
	 * Files of exports past `expires_at` (24 h, or 7 days for report CSVs, set when the export is made).
	 * The rows stay, so the export history shows them as expired (TC-ANA-021b).
	 */
	private function sweep_export_files(): int {
		$now   = gmdate( 'Y-m-d H:i:s' );
		$total = 0;

		do {
			$rows  = $this->repository->expired_export_files( $now, self::BATCH );
			$found = count( $rows );

			foreach ( $rows as $row ) {
				$file = $this->export_file( $row['file_path'] );

				if ( null !== $file ) {
					wp_delete_file( $file );
				}

				$this->repository->clear_export_file( $row['id'] );
				++$total;
			}
		} while ( self::BATCH === $found && $this->has_time() );

		return $total;
	}

	/**
	 * Finished, failed and cancelled actions older than 30 days in EditorialOrbit groups.
	 */
	private function sweep_job_history(): int {
		if ( ! class_exists( ActionScheduler::class ) || ! ActionScheduler::is_initialized() ) {
			return 0;
		}

		$store  = ActionScheduler::store();
		$before = as_get_datetime_object( '@' . ( time() - self::JOB_HISTORY_DAYS * DAY_IN_SECONDS ) );
		$total  = 0;

		foreach ( JobScheduler::groups() as $group ) {
			do {
				$ids = (array) $store->query_actions(
					array(
						'group'        => $group,
						'status'       => array( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler_Store::STATUS_FAILED, ActionScheduler_Store::STATUS_CANCELED ),
						'date'         => $before,
						'date_compare' => '<',
						'per_page'     => self::BATCH,
					)
				);

				$found = count( $ids );

				foreach ( $ids as $id ) {
					$store->delete_action( (string) $id );
					++$total;
				}
			} while ( self::BATCH === $found && $this->has_time() );
		}

		return $total;
	}

	/**
	 * Absolute path of an export file, only when it lies inside the exports folder.
	 *
	 * @param string $path Stored path: absolute, or relative to the exports folder.
	 */
	private function export_file( string $path ): ?string {
		$uploads = wp_upload_dir( null, false );
		$folder  = trailingslashit( (string) $uploads['basedir'] ) . 'editorialorbit/exports/';
		$file    = path_is_absolute( $path ) ? $path : $folder . ltrim( $path, '/' );
		$real    = realpath( $file );
		$root    = realpath( $folder );

		if ( false === $real || false === $root || ! str_starts_with( $real, trailingslashit( $root ) ) ) {
			return null;
		}

		return $real;
	}

	/**
	 * Whether the run is still inside its time budget.
	 */
	private function has_time(): bool {
		return microtime( true ) < $this->deadline;
	}
}
