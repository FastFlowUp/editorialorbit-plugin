<?php
/**
 * `eorb_activity_prune`: the daily retention clean-up of the activity log (R137, jobs.md §2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Activity;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes activity entries older than the chosen period, in batches, through the repository.
 * With Forever (the default) it deletes nothing. Stops at the time budget and leaves the rest
 * for the next day; re-running is harmless.
 */
class ActivityPruneJob {

	/**
	 * Action Scheduler hook.
	 */
	public const HOOK = 'eorb_activity_prune';

	/**
	 * Daily run time (site time); off-peak and clear of the other daily jobs.
	 */
	public const TIME = '03:50';

	/**
	 * Rows per batch.
	 */
	public const BATCH = 1000;

	/**
	 * Seconds per run at most (jobs.md §1).
	 */
	private const SECONDS_BUDGET = 20;

	/**
	 * The activity storage.
	 *
	 * @var ActivityRepository
	 */
	private ActivityRepository $repository;

	/**
	 * Returns the kept period in days (`0` = Forever).
	 *
	 * @var Closure(): int
	 */
	private Closure $days;

	/**
	 * Build the job.
	 *
	 * @param ActivityRepository $repository The activity storage.
	 * @param Closure            $days       The chosen period in days, `0` for Forever.
	 * @phpstan-param Closure(): int $days
	 */
	public function __construct( ActivityRepository $repository, Closure $days ) {
		$this->repository = $repository;
		$this->days       = $days;
	}

	/**
	 * Run one clean-up.
	 *
	 * @param array<string, mixed> $payload Empty (`{}`).
	 * @param int|null             $now     Unix time (tests); time() when null.
	 * @return int Rows deleted.
	 */
	public function run( array $payload = array(), ?int $now = null ): int {
		unset( $payload );

		$days = ActivityRetention::normalize( ( $this->days )() );
		if ( ActivityRetention::FOREVER === $days ) {
			return 0;
		}

		$before   = gmdate( 'Y-m-d H:i:s', ( $now ?? time() ) - $days * DAY_IN_SECONDS );
		$deadline = microtime( true ) + self::SECONDS_BUDGET;
		$total    = 0;

		do {
			$deleted = $this->repository->delete_older_than( $before, self::BATCH );
			$total  += $deleted;
		} while ( self::BATCH === $deleted && microtime( true ) < $deadline );

		return $total;
	}
}
