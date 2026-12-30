<?php
/**
 * The publish gate rule (EO-WF-004, hooks.md §3.1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Gate;

use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Engine\WorkflowEngine;
use EditorialOrbit\Modules\Workflows\Runs\Run;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\StepRunRepository;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use EditorialOrbit\Support\Dates;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Checks, in order: gated post type (else not applicable); already published before this save
 * (WF rule 8, not applicable); a run whose gate state passed with every approval step approved,
 * or a valid one-time override; `eorb_gate_check` (checklist, Sites); `eorb_publish` for
 * the user (cron: the user who scheduled it). Core still checks `publish_posts` itself.
 * There is no public bypass filter.
 */
class PublishGate {

	public const PATHS = array( 'ui', 'rest', 'cli', 'xmlrpc', 'cron' );

	/**
	 * Gated post types.
	 *
	 * @var PostLinker
	 */
	private PostLinker $linker;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Step runs.
	 *
	 * @var StepRunRepository
	 */
	private StepRunRepository $step_runs;

	/**
	 * Templates.
	 *
	 * @var WorkflowRepository
	 */
	private WorkflowRepository $workflows;

	/**
	 * Engine.
	 *
	 * @var WorkflowEngine
	 */
	private WorkflowEngine $engine;

	/**
	 * Build the gate.
	 *
	 * @param PostLinker         $linker    Gated post types.
	 * @param TaskRepository     $tasks     Tasks.
	 * @param RunRepository      $runs      Runs.
	 * @param StepRunRepository  $step_runs Step runs.
	 * @param WorkflowRepository $workflows Templates.
	 * @param WorkflowEngine     $engine    Engine.
	 */
	public function __construct( PostLinker $linker, TaskRepository $tasks, RunRepository $runs, StepRunRepository $step_runs, WorkflowRepository $workflows, WorkflowEngine $engine ) {
		$this->linker    = $linker;
		$this->tasks     = $tasks;
		$this->runs      = $runs;
		$this->step_runs = $step_runs;
		$this->workflows = $workflows;
		$this->engine    = $engine;
	}

	/**
	 * The request path for the activity log: `cli`, `cron`, `xmlrpc`, `rest` or `ui`.
	 */
	public static function detect_path(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return 'xmlrpc';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}

		return 'ui';
	}

	/**
	 * Whether the gate applies to a post type.
	 *
	 * @param string $post_type Post type.
	 */
	public function is_gated( string $post_type ): bool {
		return $this->linker->is_gated( $post_type );
	}

	/**
	 * Evaluate the gate for a publish or schedule of a post.
	 *
	 * @param WP_Post     $post            The post (its ID may be 0 for a new post).
	 * @param int         $user_id         Acting user (ignored on the `cron` path).
	 * @param string      $path            `ui`, `rest`, `cli`, `xmlrpc` or `cron`.
	 * @param string|null $previous_status Status before this save; read from the database when null.
	 */
	public function evaluate( WP_Post $post, int $user_id, string $path, ?string $previous_status = null ): GateResult {
		if ( ! $this->is_gated( (string) $post->post_type ) ) {
			return GateResult::not_applicable();
		}

		if ( null === $previous_status ) {
			$previous_status = $post->ID > 0 ? (string) get_post_status( $post->ID ) : 'new';
		}
		if ( 'publish' === $previous_status ) {
			return GateResult::not_applicable();
		}

		$task    = $post->ID > 0 ? $this->tasks->find_by_post( $post->ID ) : null;
		$run     = null === $task ? null : $this->runs->open_for_task( $task->id );
		$reasons = array();
		$token   = null;

		if ( null === $run ) {
			$reasons[] = GateResult::APPROVAL_PENDING;
		} elseif ( $run->has_valid_override( Dates::now_utc() ) ) {
			$token = $run->override_token;
		} elseif ( Run::GATE_PASSED_IMPORTED === $run->gate_state ) {
			$reasons = array();
		} elseif ( Run::GATE_PASSED !== $run->gate_state
			|| ! $this->engine->is_approved( $this->workflows->steps( $run->workflow_version_id ), $this->step_runs->latest_for_run( $run->id ) )
		) {
			$reasons[] = GateResult::APPROVAL_PENDING;
		}

		/**
		 * Filters whether someone else's approval counts for this post: on a site paired as a
		 * destination, the main site's approval passes the gate for a post it sent
		 * (`_eorb_hub_origin` with `_eorb_hub_approval`, EO-HUB-002, R315).
		 *
		 * @param bool       $approved Approved elsewhere. Default false.
		 * @param WP_Post    $post     The post.
		 * @param mixed|null $task     Its task, if any.
		 */
		if ( in_array( GateResult::APPROVAL_PENDING, $reasons, true ) && true === apply_filters( 'eorb_gate_approved_elsewhere', false, $post, $task ) ) {
			$reasons = array_values( array_diff( $reasons, array( GateResult::APPROVAL_PENDING ) ) );
		}

		$result = new GateResult( $reasons, true, $token, $run?->id );

		/**
		 * Filters the gate result: a module adds checklist reasons, Sites adds `publishing_paused`.
		 * Use GateResult::with_reason(); reasons can't be removed.
		 *
		 * @param GateResult $result  The result so far.
		 * @param WP_Post    $post    The post.
		 * @param int        $user_id Acting user.
		 * @param string     $path    Path.
		 */
		$filtered = apply_filters( 'eorb_gate_check', $result, $post, $user_id, $path );
		if ( $filtered instanceof GateResult ) {
			// A filter may only add reasons.
			foreach ( $filtered->reasons() as $reason ) {
				if ( ! in_array( $reason, $result->reasons(), true ) ) {
					$result = $result->with_reason( $reason, $filtered->label( $reason ) );
				}
			}
		}

		$capability_user = 'cron' === $path ? $this->scheduler_of( $task?->id, $post ) : $user_id;
		if ( ! user_can( $capability_user, 'eorb_publish' ) ) {
			$result = $result->with_reason( GateResult::NO_PUBLISH_CAP );
		}

		return $result;
	}

	/**
	 * On the cron path, the user who scheduled the post (`eorb_tasks.scheduled_by`), else its author.
	 *
	 * @param int|null $task_id Task.
	 * @param WP_Post  $post    Post.
	 */
	private function scheduler_of( ?int $task_id, WP_Post $post ): int {
		$by = null === $task_id ? null : $this->runs->scheduled_by( $task_id );

		return null !== $by && $by > 0 ? $by : (int) $post->post_author;
	}
}
