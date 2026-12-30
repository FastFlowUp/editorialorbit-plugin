<?php
/**
 * What safe mode is holding right now, for the banner's "What's paused" and the dialog's
 * "Paused now" (SCR-CORE-06, SCR-CORE-07).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use EditorialOrbit\Core\Jobs\JobScheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Counts from Action Scheduler: scheduled tasks (their `eorb_scheduled_publish` jobs), emails
 * waiting, and every other pending EditorialOrbit job. A module adds `connected_sites` through
 * `eorb_instance_paused_counts`.
 */
class PausedWork {

	/**
	 * The counts.
	 *
	 * @return array{scheduled_tasks: int, connected_sites: int, emails: int, jobs: int}
	 */
	public function counts(): array {
		$scheduled = $this->pending( array( 'hook' => 'eorb_scheduled_publish' ) );
		$emails    = $this->pending( array( 'hook' => 'eorb_notification_email' ) );

		$all = 0;
		foreach ( JobScheduler::groups() as $group ) {
			$all += $this->pending( array( 'group' => $group ) );
		}

		$counts = array(
			'scheduled_tasks' => $scheduled,
			'connected_sites' => 0,
			'emails'          => $emails,
			'jobs'            => max( 0, $all - $scheduled - $emails ),
		);

		/**
		 * Filters the paused-work counts (a module adds `connected_sites`).
		 *
		 * @param array<string, mixed> $counts Counts (non-negative numbers).
		 */
		$filtered = (array) apply_filters( 'eorb_instance_paused_counts', $counts );
		foreach ( array_keys( $counts ) as $key ) {
			if ( isset( $filtered[ $key ] ) && is_numeric( $filtered[ $key ] ) ) {
				$counts[ $key ] = max( 0, (int) $filtered[ $key ] );
			}
		}

		return $counts;
	}

	/**
	 * Pending actions matching a query.
	 *
	 * @param array<string, mixed> $query `hook` or `group`.
	 */
	private function pending( array $query ): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}

		$ids = as_get_scheduled_actions(
			$query + array(
				'status'   => 'pending',
				'per_page' => -1,
			),
			'ids'
		);

		return count( $ids );
	}
}
