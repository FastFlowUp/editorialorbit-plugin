<?php
/**
 * Action Scheduler counts for the EditorialOrbit groups (support.md §3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\SiteHealth;

use ActionScheduler;
use ActionScheduler_Store;
use ActionScheduler_Versions;
use EditorialOrbit\Core\Jobs\JobScheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Asks Action Scheduler's own store, so it works with any data store it uses.
 */
class JobStats {

	/**
	 * How late a pending action must be to count as running late (support.md §3.1).
	 */
	public const LATE_AFTER = HOUR_IN_SECONDS;

	/**
	 * More late actions than this make the jobs test critical.
	 */
	public const CRITICAL_LATE = 100;

	/**
	 * Failures counted over this window.
	 */
	public const FAILED_WINDOW = DAY_IN_SECONDS;

	/**
	 * Whether Action Scheduler is loaded and ready.
	 */
	public function is_ready(): bool {
		return class_exists( ActionScheduler::class ) && ActionScheduler::is_initialized();
	}

	/**
	 * Pending actions per group due before a time.
	 *
	 * @param int $before Unix time.
	 * @return array<string, int> Group => count; groups with none are left out.
	 */
	public function past_due( int $before ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}

		return $this->count_per_group(
			array(
				'status'       => ActionScheduler_Store::STATUS_PENDING,
				'date'         => as_get_datetime_object( $before ),
				'date_compare' => '<=',
			)
		);
	}

	/**
	 * Pending actions per group.
	 *
	 * @return array<string, int>
	 */
	public function pending(): array {
		if ( ! $this->is_ready() ) {
			return array();
		}

		return $this->count_per_group( array( 'status' => ActionScheduler_Store::STATUS_PENDING ) );
	}

	/**
	 * Actions per group that failed since a time.
	 *
	 * @param int $since Unix time.
	 * @return array<string, int>
	 */
	public function failed_since( int $since ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}

		return $this->count_per_group(
			array(
				'status'           => ActionScheduler_Store::STATUS_FAILED,
				'modified'         => as_get_datetime_object( $since ),
				'modified_compare' => '>=',
			)
		);
	}

	/**
	 * Action Scheduler version and data store class.
	 *
	 * @return array{version: string, store: string}
	 */
	public function scheduler(): array {
		if ( ! $this->is_ready() ) {
			return array(
				'version' => '',
				'store'   => '',
			);
		}

		return array(
			'version' => class_exists( ActionScheduler_Versions::class ) ? (string) ActionScheduler_Versions::instance()->latest_version() : '',
			'store'   => (string) get_class( ActionScheduler::store() ),
		);
	}

	/**
	 * Count matching actions in each EditorialOrbit group. Action Scheduler must be ready.
	 *
	 * @param array<string, mixed> $query Action Scheduler query arguments.
	 * @return array<string, int>
	 */
	private function count_per_group( array $query ): array {
		$store  = ActionScheduler::store();
		$counts = array();
		foreach ( JobScheduler::groups() as $group ) {
			$count = (int) $store->query_actions( array( 'group' => $group ) + $query, 'count' );
			if ( $count > 0 ) {
				$counts[ $group ] = $count;
			}
		}

		return $counts;
	}
}
