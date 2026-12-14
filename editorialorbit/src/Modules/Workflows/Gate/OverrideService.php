<?php
/**
 * Emergency publish override: "Publish without approval" (EO-WF-019, R19, hooks.md §3.5).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Gate;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistService;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Support\Dates;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST errors); screens escape them where they show them.

/**
 * Grants a one-time pass on the task's open run: `override_token`, `override_by`,
 * `override_reason` and `override_expires_at = now + 15 min`. The next publish or schedule of
 * the post consumes it (PublishGate, GateGuard, WorkflowService::publish(); `gate_state` becomes
 * `overridden`). Granting logs `gate.overridden` with the reason, fires `eorb_gate_overridden`
 * and sends `gate_overridden` to the run's approvers and the author (email always on, R19).
 * Callers check `eorb_override_gate`; the service checks it again.
 */
final class OverrideService {

	public const CAPABILITY = 'eorb_override_gate';

	public const REASON_MIN = 10;

	public const REASON_MAX = 5000;

	/** The pass lasts 15 minutes. */
	public const PASS_SECONDS = 900;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Workflow service (steps, approvers, notifications).
	 *
	 * @var WorkflowService
	 */
	private WorkflowService $workflows;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Checklist rules (absent in unit tests).
	 *
	 * @var ChecklistService|null
	 */
	private ?ChecklistService $checklist;

	/**
	 * Build the service.
	 *
	 * @param RunRepository         $runs      Runs.
	 * @param WorkflowService       $workflows Workflow service.
	 * @param ActivityLogger        $activity  Activity log.
	 * @param ChecklistService|null $checklist Checklist rules (the log names the ones the pass skips).
	 */
	public function __construct( RunRepository $runs, WorkflowService $workflows, ActivityLogger $activity, ?ChecklistService $checklist = null ) {
		$this->runs      = $runs;
		$this->workflows = $workflows;
		$this->activity  = $activity;
		$this->checklist = $checklist;
	}

	/**
	 * The blocking "before publish" checklist rules the task fails now: the pass skips them too
	 * (R19), so the log names them (TC-WF-004ak, R766).
	 *
	 * @param Task $task Task.
	 * @return list<string> Rule keys.
	 */
	private function skipped_checks( Task $task ): array {
		if ( null === $this->checklist ) {
			return array();
		}
		$skipped = array();
		foreach ( ChecklistRegistry::failing( $this->checklist->check( $task ), ChecklistRegistry::BLOCKING ) as $result ) {
			if ( ChecklistRegistry::BEFORE_PUBLISH === ( $result['when'] ?? '' ) ) {
				$skipped[] = (string) $result['rule'];
			}
		}

		return array_values( array_unique( $skipped ) );
	}

	/**
	 * Why a reason is refused, or null when it is 10–5,000 characters (trimmed, tags removed).
	 *
	 * @param mixed $reason Reason.
	 */
	public static function reason_error( mixed $reason ): ?string {
		$text = is_string( $reason ) ? trim( wp_strip_all_tags( $reason ) ) : '';
		if ( mb_strlen( $text ) < self::REASON_MIN ) {
			/* translators: %d: minimum number of characters. */
			return sprintf( __( 'Say why this can’t wait, in at least %d characters.', 'editorialorbit' ), self::REASON_MIN );
		}
		if ( mb_strlen( $text ) > self::REASON_MAX ) {
			/* translators: %s: maximum number of characters. */
			return sprintf( __( 'Reasons can be up to %s characters.', 'editorialorbit' ), number_format_i18n( self::REASON_MAX ) );
		}

		return null;
	}

	/**
	 * Whether the user may publish this task without approval now: holds `eorb_override_gate`,
	 * the task has an open run whose approval check is closed, and its post isn't live or
	 * scheduled yet.
	 *
	 * @param Task $task    Task.
	 * @param int  $user_id User.
	 */
	public function available( Task $task, int $user_id ): bool {
		if ( $user_id <= 0 || ! user_can( $user_id, self::CAPABILITY ) ) {
			return false;
		}

		return null === $this->blocker( $task );
	}

	/**
	 * Who is told about an override: the approvers of the run's approval steps, the task's
	 * author and the post's author, without the person overriding.
	 *
	 * @param Task $task     Task.
	 * @param int  $actor_id Who overrides (left out).
	 * @return list<array{id: int, name: string, role: string}> `role` is `approver` or `author`.
	 */
	public function recipients( Task $task, int $actor_id = 0 ): array {
		$run = $this->runs->open_for_task( $task->id );

		$roles = array();
		if ( null !== $run ) {
			foreach ( $this->workflows->steps( $run ) as $step ) {
				if ( $step->is_approval ) {
					foreach ( $this->workflows->assignee_user_ids( $step, $task ) as $user_id ) {
						$roles[ $user_id ] = 'approver';
					}
				}
			}
		}

		$post    = null === $task->post_id ? null : get_post( $task->post_id );
		$authors = array( $task->created_by, $post instanceof WP_Post ? (int) $post->post_author : 0 );
		foreach ( $authors as $user_id ) {
			if ( $user_id > 0 && ! isset( $roles[ $user_id ] ) ) {
				$roles[ $user_id ] = 'author';
			}
		}

		$out = array();
		foreach ( $roles as $user_id => $role ) {
			$user = $user_id === $actor_id ? false : get_userdata( $user_id );
			if ( $user instanceof WP_User && user_can( $user, 'eorb_view_task', $task->id ) ) {
				$out[] = array(
					'id'   => $user->ID,
					'name' => $user->display_name,
					'role' => $role,
				);
			}
		}

		return $out;
	}

	/**
	 * Grant the one-time pass (R19).
	 *
	 * @param Task   $task    Task.
	 * @param int    $user_id Who overrides.
	 * @param mixed  $reason  Why (10–5,000 characters).
	 * @param string $source  Activity source.
	 * @return Run The run with its pass.
	 * @throws RestError `400 eorb_reason_required`; `403 rest_forbidden`; `409 eorb_transition_invalid`.
	 */
	public function grant( Task $task, int $user_id, mixed $reason, string $source = '' ): Run {
		$invalid = self::reason_error( $reason );
		if ( null !== $invalid ) {
			throw new RestError( 'eorb_reason_required', $invalid, 400, array( 'params' => array( 'reason' => $invalid ) ) );
		}
		if ( $user_id <= 0 || ! user_can( $user_id, self::CAPABILITY ) ) {
			throw new RestError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'editorialorbit' ), 403 );
		}

		$blocker = $this->blocker( $task );
		if ( null !== $blocker ) {
			throw new RestError( 'eorb_transition_invalid', $blocker, 409, array( 'missing' => array() ) );
		}

		$run = $this->runs->open_for_task( $task->id );
		if ( null === $run ) { // Checked by blocker(); kept for the type.
			throw new RestError( 'eorb_transition_invalid', __( 'This task doesn’t need approval to publish.', 'editorialorbit' ), 409, array( 'missing' => array() ) );
		}
		$reason = trim( wp_strip_all_tags( (string) $reason ) );
		$source = '' === $source ? ActivityLogger::detect_source() : $source;

		$expires = gmdate( 'Y-m-d H:i:s', (int) strtotime( Dates::now_utc() . ' UTC' ) + self::PASS_SECONDS );
		$this->runs->update(
			$run->id,
			array(
				'override_token'      => wp_generate_password( 32, false ),
				'override_expires_at' => $expires,
				'override_by'         => $user_id,
				'override_reason'     => $reason,
			)
		);

		$this->activity->log(
			'gate.overridden',
			'task',
			$task->id,
			array(
				'task_id'     => $task->id,
				'actor_id'    => $user_id,
				'workflow_id' => $run->workflow_id,
				'source'      => $source,
				'meta'        => array(
					'reason'         => $reason,
					'run_id'         => $run->id,
					'post_id'        => $task->post_id,
					'expires_at'     => Dates::to_iso( $expires ),
					'skipped_checks' => $this->skipped_checks( $task ),
				),
			)
		);

		/**
		 * Fires after an administrator is given a one-time pass to publish without approval.
		 *
		 * @param Task   $task    The task.
		 * @param int    $user_id Who overrode the approval check.
		 * @param string $reason  Why.
		 */
		do_action( 'eorb_gate_overridden', $task, $user_id, $reason );

		$recipients = array_map( static fn( array $person ): int => $person['id'], $this->recipients( $task, $user_id ) );
		$this->workflows->notify( 'gate_overridden', $recipients, $task, array( 'reason' => $reason ), $source, $user_id );

		$granted = $this->runs->find( $run->id );

		return $granted ?? $run;
	}

	/**
	 * Why there is nothing to override, or null.
	 *
	 * @param Task $task Task.
	 */
	private function blocker( Task $task ): ?string {
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post ) {
			return __( 'Link or create a post before publishing.', 'editorialorbit' );
		}
		if ( in_array( $post->post_status, array( 'publish', 'future' ), true ) ) {
			return __( 'This post is already published or scheduled.', 'editorialorbit' );
		}

		$run = $this->runs->open_for_task( $task->id );
		if ( null === $run ) {
			return __( 'This task doesn’t need approval to publish.', 'editorialorbit' );
		}
		// Approved: nothing to override, unless a blocking "before publish" check still keeps it
		// back; the pass skips those too (R19, R766).
		if ( in_array( $run->gate_state, array( Run::GATE_PASSED, Run::GATE_PASSED_IMPORTED ), true ) && $this->workflows->engine()->is_approved( $this->workflows->steps( $run ), $this->workflows->latest_step_runs( $run ) ) && array() === $this->skipped_checks( $task ) ) {
			return __( 'This task is already approved.', 'editorialorbit' );
		}

		return null;
	}
}
