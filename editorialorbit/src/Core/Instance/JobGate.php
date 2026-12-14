<?php
/**
 * Holds EditorialOrbit's background jobs in safe mode and on a copy (EO-CORE-018,
 * instances.md §4, jobs.md §1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use ActionScheduler;
use ActionScheduler_Action;
use EditorialOrbit\Core\Jobs\JobScheduler;
use Throwable;
use WP_Hook;

defined( 'ABSPATH' ) || exit;

/**
 * `action_scheduler_before_execute` runs CloneGuard first, so a copy that runs cron before any
 * admin visits enters safe mode before the first handler. Then, for an action in an
 * `editorialorbit-*` group:
 *
 * - **run**: nothing to do;
 * - **hold**: the handler isn't called; a one-off action is scheduled again `+1 hour` with
 *   the same hook, args and group (no attempt counted) and remembered for the release;
 *   a recurring action simply skips this run (Action Scheduler schedules its next one);
 * - **skip**: the handler isn't called and nothing is rescheduled (a copy's email and
 *   connected-site jobs, which are cancelled).
 *
 * The handler is kept from running by swapping the hook's callbacks for a no-op for this one
 * execution (restored right after), so Action Scheduler records a normal, empty run.
 * `eorb_job_allowed_in_safe_mode` lets a developer allow a local-only job.
 */
class JobGate {

	/**
	 * Hours a held action waits before it's tried again.
	 */
	public const HOLD_SECONDS = 3600;

	/**
	 * Publishing jobs (held on a copy that isn't a staging copy).
	 *
	 * @var list<string>
	 */
	public const PUBLISHING_HOOKS = array( 'eorb_scheduled_publish', 'eorb_scheduled_gate_audit' );

	/**
	 * Email jobs (cancelled on a copy while "Send emails from this copy" is off).
	 *
	 * @var list<string>
	 */
	public const EMAIL_HOOKS = array( 'eorb_notification_email', 'eorb_daily_digest' );

	/**
	 * Group of connected-site jobs.
	 */
	public const SITES_GROUP = 'editorialorbit-sites';

	public const RUN  = 'run';
	public const HOLD = 'hold';
	public const SKIP = 'skip';

	/**
	 * The identity.
	 *
	 * @var InstanceService
	 */
	private InstanceService $service;

	/**
	 * The guard.
	 *
	 * @var CloneGuard
	 */
	private CloneGuard $guard;

	/**
	 * Callbacks taken away for the running action: hook => WP_Hook.
	 *
	 * @var array<string, WP_Hook>
	 */
	private array $stashed = array();

	/**
	 * Build the gate.
	 *
	 * @param InstanceService $service The identity.
	 * @param CloneGuard      $guard   The guard.
	 */
	public function __construct( InstanceService $service, CloneGuard $guard ) {
		$this->service = $service;
		$this->guard   = $guard;
	}

	/**
	 * Hook Action Scheduler.
	 */
	public function register(): void {
		add_action( 'action_scheduler_before_execute', array( $this, 'before_execute' ), 1, 1 );
		add_action( 'action_scheduler_after_execute', array( $this, 'restore' ), 1 );
		add_action( 'action_scheduler_failed_execution', array( $this, 'restore' ), 1 );
		add_action( 'action_scheduler_execution_ignored', array( $this, 'restore' ), 1 );
	}

	/**
	 * `action_scheduler_before_execute`.
	 *
	 * @param mixed $action_id Action ID.
	 */
	public function before_execute( $action_id ): void {
		$action = self::fetch( (int) $action_id );
		if ( null === $action ) {
			return;
		}

		$group = (string) $action->get_group();
		$hook  = (string) $action->get_hook();
		if ( 0 !== strpos( $group, JobScheduler::GROUP_PREFIX ) || ReleaseJob::HOOK === $hook ) {
			return;
		}

		$this->guard->check();

		$decision = $this->decide( $hook, $group );
		if ( self::RUN === $decision ) {
			return;
		}

		/**
		 * Filters whether a job may run while safe mode holds it (instances.md §9).
		 *
		 * @param bool   $allowed Whether it runs.
		 * @param string $hook    Job hook.
		 * @param string $group   Action Scheduler group.
		 */
		if ( true === apply_filters( 'eorb_job_allowed_in_safe_mode', false, $hook, $group ) ) {
			return;
		}

		if ( self::HOLD === $decision && ! $action->get_schedule()->is_recurring() ) {
			$this->hold( $action, $hook, $group );
		}

		$this->stash( $hook );
	}

	/**
	 * What happens to a job now: run, hold or skip (instances.md §4).
	 *
	 * @param string $hook  Job hook.
	 * @param string $group Group.
	 */
	public function decide( string $hook, string $group ): string {
		$instance = $this->service->get();
		if ( null === $instance ) {
			return self::RUN;
		}
		if ( $instance['safe_mode']['on'] ) {
			return self::HOLD;
		}
		if ( InstanceService::ROLE_COPY !== $instance['role'] ) {
			return self::RUN;
		}

		$publishing = $instance['copy_settings']['publishing'];
		if ( in_array( $hook, self::PUBLISHING_HOOKS, true ) && ! $publishing ) {
			return self::HOLD;
		}
		if ( self::SITES_GROUP === $group && ! $publishing ) {
			return self::SKIP;
		}
		if ( in_array( $hook, self::EMAIL_HOOKS, true ) && ! $this->service->emails_allowed() ) {
			return self::SKIP;
		}

		return self::RUN;
	}

	/**
	 * Put the taken callbacks back once the action has (not) run.
	 */
	public function restore(): void {
		global $wp_filter;

		foreach ( $this->stashed as $hook => $callbacks ) {
			$wp_filter[ $hook ] = $callbacks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- puts back the callbacks taken for one held run.
		}
		$this->stashed = array();
	}

	/**
	 * "This is a copy": cancel the held publishing jobs, every pending email job and every
	 * connected-site job (instances.md §4).
	 *
	 * @return int How many actions were cancelled.
	 */
	public static function cancel_for_copy(): int {
		if ( ! function_exists( 'as_unschedule_all_actions' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}

		$count = 0;
		foreach ( array_merge( self::PUBLISHING_HOOKS, self::EMAIL_HOOKS ) as $hook ) {
			$count += self::cancel( array( 'hook' => $hook ) );
		}
		$count += self::cancel( array( 'group' => self::SITES_GROUP ) );

		return $count;
	}

	/**
	 * Cancel pending actions that match a query.
	 *
	 * @param array<string, mixed> $query `hook` or `group`.
	 */
	private static function cancel( array $query ): int {
		$ids = as_get_scheduled_actions(
			$query + array(
				'status'   => 'pending',
				'per_page' => -1,
			),
			'ids'
		);
		if ( ! is_array( $ids ) ) {
			return 0;
		}

		$store = ActionScheduler::store();
		$count = 0;
		foreach ( $ids as $id ) {
			try {
				$store->cancel_action( (int) $id );
				++$count;
			} catch ( Throwable $error ) {
				continue;
			}
		}

		return $count;
	}

	/**
	 * Schedule the same action again an hour later and remember it.
	 *
	 * @param ActionScheduler_Action $action The action.
	 * @param string                 $hook   Hook.
	 * @param string                 $group  Group.
	 */
	private function hold( ActionScheduler_Action $action, string $hook, string $group ): void {
		$args = $action->get_args();
		$id   = as_schedule_single_action( time() + self::HOLD_SECONDS, $hook, $args, $group );

		$this->service->remember_held( self::key( $hook, $group, $args ), (int) $id, $hook, $group );
	}

	/**
	 * Take the hook's callbacks away for this execution.
	 *
	 * @param string $hook Hook.
	 */
	private function stash( string $hook ): void {
		global $wp_filter;

		if ( isset( $wp_filter[ $hook ] ) && $wp_filter[ $hook ] instanceof WP_Hook && ! isset( $this->stashed[ $hook ] ) ) {
			$this->stashed[ $hook ] = $wp_filter[ $hook ];
			unset( $wp_filter[ $hook ] );
			// Action Scheduler fails an action whose hook has no callback: a no-op stands in.
			add_action( $hook, static function (): void {} );
		}
	}

	/**
	 * A stable key for held work.
	 *
	 * @param string       $hook  Hook.
	 * @param string       $group Group.
	 * @param array<mixed> $args  Args.
	 */
	public static function key( string $hook, string $group, array $args ): string {
		return md5( $hook . '|' . $group . '|' . (string) wp_json_encode( $args ) );
	}

	/**
	 * The action, or null when Action Scheduler can't give it.
	 *
	 * @param int $action_id Action ID.
	 */
	private static function fetch( int $action_id ): ?ActionScheduler_Action {
		if ( ! class_exists( ActionScheduler::class ) ) {
			return null;
		}

		try {
			$action = ActionScheduler::store()->fetch_action( (string) $action_id );
		} catch ( Throwable $error ) {
			return null;
		}

		return $action instanceof ActionScheduler_Action ? $action : null;
	}
}
