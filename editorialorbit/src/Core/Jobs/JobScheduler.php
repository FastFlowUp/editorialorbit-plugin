<?php
/**
 * Action Scheduler wiring and the job conventions of jobs.md §1.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Jobs;

use ActionScheduler;
use ActionScheduler_Store;
use ActionScheduler_StoreSchema;
use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Every EditorialOrbit job goes through here:
 * - group `editorialorbit-<module>`;
 * - one associative array argument (IDs, not objects), so the handler receives `array $payload`;
 * - one-off jobs are unique per payload, recurring jobs are scheduled only when none is queued.
 *
 * Calls made before Action Scheduler is ready (it initialises on `plugins_loaded`, which has
 * already run when the plugin is being activated) wait for `action_scheduler_init`.
 */
class JobScheduler {

	public const GROUP_PREFIX = 'editorialorbit-';

	/**
	 * Module part of every group in jobs.md §1.
	 *
	 * @var array<int, string>
	 */
	public const MODULES = array( 'core', 'plan', 'workflows', 'library', 'storage', 'ai', 'analytics', 'import', 'sites', 'sso', 'agents', 'images' );

	/**
	 * Group name for a module, e.g. `editorialorbit-core`.
	 *
	 * @param string $module Module part, e.g. `core`.
	 */
	public static function group( string $module ): string {
		return self::GROUP_PREFIX . $module;
	}

	/**
	 * Every EditorialOrbit group.
	 *
	 * @return array<int, string>
	 */
	public static function groups(): array {
		return array_map( array( self::class, 'group' ), self::MODULES );
	}

	/**
	 * Whether Action Scheduler is loaded and initialised.
	 */
	public function is_ready(): bool {
		return class_exists( ActionScheduler::class ) && ActionScheduler::is_initialized();
	}

	/**
	 * Queue a job to run as soon as possible; a pending or running job with the same payload is
	 * not duplicated. A batch job may queue its own next batch (another payload) while it runs.
	 *
	 * @param string               $hook    Job name (`eorb_<noun>_<verb>`).
	 * @param array<string, mixed> $payload The job's one argument.
	 * @param string               $module  Module part of the group.
	 */
	public function enqueue_async( string $hook, array $payload = array(), string $module = 'core' ): void {
		$this->when_ready(
			static function () use ( $hook, $payload, $module ): void {
				as_enqueue_async_action( $hook, array( $payload ), self::group( $module ), true );
			}
		);
	}

	/**
	 * Run a job once at a time; a pending or running job with the same payload is not duplicated.
	 *
	 * Action Scheduler 4.0 and later compares hook, group and payload. A job whose newer time must
	 * win (e.g. per post) passes `$unique = false` and cancels its earlier action itself
	 * (unschedule_matching()).
	 *
	 * @param int                  $timestamp When, as a Unix timestamp.
	 * @param string               $hook      Job name.
	 * @param array<string, mixed> $payload   The job's one argument.
	 * @param string               $module    Module part of the group.
	 * @param bool                 $unique    Whether a pending or running action with the same payload blocks this one.
	 */
	public function schedule_single( int $timestamp, string $hook, array $payload = array(), string $module = 'core', bool $unique = true ): void {
		$this->when_ready(
			static function () use ( $timestamp, $hook, $payload, $module, $unique ): void {
				as_schedule_single_action( $timestamp, $hook, array( $payload ), self::group( $module ), $unique );
			}
		);
	}

	/**
	 * Run a job every `$interval` seconds, starting now, unless it is already scheduled.
	 *
	 * @param string $hook     Job name.
	 * @param int    $interval Seconds between runs.
	 * @param string $module   Module part of the group.
	 */
	public function schedule_every( string $hook, int $interval, string $module = 'core' ): void {
		$this->when_ready(
			static function () use ( $hook, $interval, $module ): void {
				if ( false !== as_has_scheduled_action( $hook ) ) {
					return;
				}

				as_schedule_recurring_action( time() + $interval, $interval, $hook, array( array() ), self::group( $module ), true );
			}
		);
	}

	/**
	 * Pending actions of a job whose payload contains every key and value of `$filter`.
	 *
	 * @param string               $hook   Job name.
	 * @param array<string, mixed> $filter Payload keys and values to match.
	 * @param string               $module Module part of the group.
	 * @return array<int, array{timestamp: int, payload: array<string, mixed>}> Action ID => when and payload, by date, then in the order queued.
	 */
	public function pending( string $hook, array $filter = array(), string $module = 'core' ): array {
		if ( ! $this->is_ready() ) {
			return array();
		}

		$query = array(
			'hook'     => $hook,
			'group'    => self::group( $module ),
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => -1,
		);

		// Narrow in SQL first (`args LIKE '%"key":value%'`), so the cost follows the matching
		// actions, not every pending one of the hook; the exact check below still decides.
		$actions = array();
		foreach ( self::args_variants( $filter ) as $args ) {
			if ( null !== $args ) {
				$query['args']                  = $args;
				$query['partial_args_matching'] = 'like';
			}
			$actions += as_get_scheduled_actions( $query );
		}

		$found = array();
		foreach ( $actions as $action_id => $action ) {
			$args    = $action->get_args();
			$payload = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : array();
			if ( array_intersect_key( $payload, $filter ) != $filter ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- values compared loosely: IDs may come back as strings.
				continue;
			}

			$date                      = $action->get_schedule()->get_date();
			$found[ (int) $action_id ] = array(
				'timestamp' => null === $date ? 0 : $date->getTimestamp(),
				'payload'   => $payload,
			);
		}

		// Action Scheduler orders by date only, so actions queued in the same second came back
		// in whatever order the query plan gave (it changed with the tables' contents): by date,
		// then in the order they were queued.
		uksort(
			$found,
			static fn( int $a, int $b ): int => array( $found[ $a ]['timestamp'], $a ) <=> array( $found[ $b ]['timestamp'], $b )
		);

		return $found;
	}

	/**
	 * Whether the job has any pending action in the module's group: one indexed query,
	 * whatever the number of actions (use it instead of `pending()` to ask "is anything queued").
	 *
	 * @param string $hook   Job name.
	 * @param string $module Module part of the group.
	 */
	public function has_pending( string $hook, string $module = 'core' ): bool {
		return $this->has_status( $hook, $module, ActionScheduler_Store::STATUS_PENDING );
	}

	/**
	 * Whether the job has an action running right now in the module's group (one indexed
	 * query). With has_pending() it tells whether a self-chaining job is still alive.
	 *
	 * @param string $hook   Job name.
	 * @param string $module Module part of the group.
	 */
	public function has_running( string $hook, string $module = 'core' ): bool {
		return $this->has_status( $hook, $module, ActionScheduler_Store::STATUS_RUNNING );
	}

	/**
	 * Whether the job has any action with this status in the module's group.
	 *
	 * @param string $hook   Job name.
	 * @param string $module Module part of the group.
	 * @param string $status Action Scheduler status.
	 */
	private function has_status( string $hook, string $module, string $status ): bool {
		if ( ! $this->is_ready() ) {
			return false;
		}

		return array() !== as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'group'    => self::group( $module ),
				'status'   => $status,
				'per_page' => 1,
			),
			'ids'
		);
	}

	/**
	 * The `args` filters to ask Action Scheduler for: the filter as given and, when it has
	 * numeric values, the same values typed the other way (`12` and `"12"` are stored
	 * differently). `[null]` (no narrowing) when the filter is empty or holds non-scalars.
	 *
	 * @param array<string, mixed> $filter Payload keys and values.
	 * @return list<array<string, scalar>|null>
	 */
	private static function args_variants( array $filter ): array {
		if ( array() === $filter ) {
			return array( null );
		}

		$swapped = array();
		foreach ( $filter as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				return array( null );
			}
			if ( is_int( $value ) ) {
				$swapped[ $key ] = (string) $value;
			} elseif ( is_string( $value ) && 1 === preg_match( '/^(?:0|-?[1-9][0-9]*)$/', $value ) ) {
				$swapped[ $key ] = (int) $value;
			} else {
				$swapped[ $key ] = $value;
			}
		}

		return $swapped === $filter ? array( $filter ) : array( $filter, $swapped );
	}

	/**
	 * Cancel the pending actions of a job whose payload contains every key and value of `$filter`.
	 *
	 * @param string               $hook   Job name.
	 * @param array<string, mixed> $filter Payload keys and values to match.
	 * @param string               $module Module part of the group.
	 * @return int How many were cancelled.
	 */
	public function unschedule_matching( string $hook, array $filter, string $module = 'core' ): int {
		$pending = $this->pending( $hook, $filter, $module );
		if ( array() === $pending ) {
			return 0;
		}

		$store = ActionScheduler::store();
		foreach ( array_keys( $pending ) as $action_id ) {
			$store->cancel_action( $action_id );
		}

		return count( $pending );
	}

	/**
	 * Run a job every day at a time of day in the site's time zone, unless it is already scheduled.
	 *
	 * @param string $hook   Job name.
	 * @param string $time   Time of day, `HH:MM`, site time.
	 * @param string $module Module part of the group.
	 */
	public function schedule_daily( string $hook, string $time, string $module = 'core' ): void {
		$this->when_ready(
			function () use ( $hook, $time, $module ): void {
				if ( false !== as_has_scheduled_action( $hook ) ) {
					return;
				}

				as_schedule_recurring_action( $this->next_daily_run( $time ), DAY_IN_SECONDS, $hook, array( array() ), self::group( $module ), true );
			}
		);
	}

	/**
	 * Next timestamp at `HH:MM` site time, strictly in the future.
	 *
	 * @param string   $time Time of day, `HH:MM`.
	 * @param int|null $now  Current timestamp; time() when null.
	 */
	public function next_daily_run( string $time, ?int $now = null ): int {
		$now               = $now ?? time();
		$zone              = wp_timezone();
		$run               = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );
		[ $hour, $minute ] = array_map( 'intval', explode( ':', $time ) + array( 1 => '0' ) );
		$run               = $run->setTime( $hour, $minute );

		if ( $run->getTimestamp() <= $now ) {
			$run = $run->modify( '+1 day' )->setTime( $hour, $minute );
		}

		return $run->getTimestamp();
	}

	/**
	 * Cancel every pending recurring job in every EditorialOrbit group. One-off jobs are kept.
	 * Runs on deactivation; the jobs are scheduled again when the plugin next loads.
	 */
	public function unschedule_recurring(): void {
		if ( ! $this->is_ready() ) {
			return;
		}

		$store = ActionScheduler::store();

		foreach ( self::groups() as $group ) {
			$actions = as_get_scheduled_actions(
				array(
					'group'    => $group,
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => -1,
				)
			);

			foreach ( $actions as $action_id => $action ) {
				if ( $action->get_schedule()->is_recurring() ) {
					$store->cancel_action( (int) $action_id );
				}
			}
		}
	}

	/**
	 * Cancel every pending job in every EditorialOrbit group (delete-all-data uninstall, EO-CORE-011).
	 * A network site where Action Scheduler never created its tables has nothing to cancel.
	 */
	public function unschedule_all(): void {
		if ( ! $this->is_ready() || ( class_exists( ActionScheduler_StoreSchema::class ) && ! ( new ActionScheduler_StoreSchema() )->tables_exist() ) ) {
			return;
		}

		foreach ( self::groups() as $group ) {
			as_unschedule_all_actions( '', array(), $group );
		}
	}

	/**
	 * Run now when Action Scheduler is ready, otherwise once it is.
	 *
	 * @param callable(): void $work Scheduling call.
	 */
	private function when_ready( callable $work ): void {
		if ( $this->is_ready() ) {
			$work();
			return;
		}

		add_action( 'action_scheduler_init', $work );
	}
}
