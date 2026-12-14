<?php
/**
 * Enforces the publish gate on every WordPress publish path (EO-WF-004, hooks.md §3.2).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Gate;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Tasks\TaskStatusSync;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use WP_Error;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks: `rest_pre_insert_{post_type}` (REST, the block editor), `wp_insert_post_data` p99
 * (classic, Quick Edit, Bulk Edit, XML-RPC, WP-CLI, other plugins), and `transition_post_status`
 * p1 as the safety net for writes that skip `wp_insert_post_data` (e.g. `wp_publish_post()`).
 *
 * The same hooks keep the review statuses for the workflow (R92): a gated post moves to
 * `eorb-in-review` or `eorb-approved` only through WorkflowService (submit, approve), so the
 * task status and its run never disagree. Core `pending` ("Submit for Review") is the one
 * direct way in: it becomes `eorb-in-review` and runs as a submission.
 *
 * Our own legitimate transitions run inside allow(): a per-request, in-memory pass for one
 * post ID, valid only while the callback runs. There is no public bypass filter.
 */
class GateGuard {

	/**
	 * Statuses the gate applies to.
	 *
	 * @var list<string>
	 */
	public const GATED_STATUSES = array( 'publish', 'future' );

	public const NOTICE_TRANSIENT = 'eorb_gate_notice_';

	/**
	 * Gate reason while EditorialOrbit's publishing is held (safe mode or a copy, EO-CORE-018).
	 */
	public const SAFE_MODE = 'safe_mode';

	/**
	 * A held scheduled post is tried again this many seconds later (instances.md §4).
	 */
	public const HOLD_SECONDS = 3600;

	/**
	 * `fn(): bool` whether publishing is held (InstanceService::publishing_held()).
	 *
	 * @var Closure|null
	 */
	private static ?Closure $held = null;

	/**
	 * Active passes: post ID => depth. Post ID 0 = a new post inserted inside the callback.
	 *
	 * @var array<int, int>
	 */
	private static array $passes = array();

	/**
	 * Results of `wp_insert_post_data` checks that passed, so the safety net doesn't ask again.
	 *
	 * @var array<int, GateResult>
	 */
	private static array $checked = array();

	/**
	 * Posts the safety net reverted in this request: post ID => restored status.
	 *
	 * @var array<int, string>
	 */
	private static array $reverted = array();

	/**
	 * Scheduled posts held in this request: post ID => retry time (scheduled at p999, after
	 * core's `_transition_post_status` clears the post's cron event).
	 *
	 * @var array<int, int>
	 */
	private static array $held_posts = array();

	/**
	 * The rule.
	 *
	 * @var PublishGate
	 */
	private PublishGate $gate;

	/**
	 * Logging and announcing.
	 *
	 * @var WorkflowService
	 */
	private WorkflowService $service;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Task status sync.
	 *
	 * @var TaskStatusSync
	 */
	private TaskStatusSync $sync;

	/**
	 * Status list.
	 *
	 * @var StatusRegistry
	 */
	private StatusRegistry $statuses;

	/**
	 * Runs (override passes).
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Raw status revert.
	 *
	 * @var PostStatusRepository
	 */
	private PostStatusRepository $posts;

	/**
	 * Build the guard.
	 *
	 * @param PublishGate          $gate     The rule.
	 * @param WorkflowService      $service  Logging and announcing.
	 * @param TaskRepository       $tasks    Tasks.
	 * @param TaskStatusSync       $sync     Task status sync.
	 * @param StatusRegistry       $statuses Status list.
	 * @param RunRepository        $runs     Runs.
	 * @param PostStatusRepository $posts    Raw status revert.
	 * @param ActivityLogger|null  $activity Logs held scheduled posts.
	 */
	public function __construct( PublishGate $gate, WorkflowService $service, TaskRepository $tasks, TaskStatusSync $sync, StatusRegistry $statuses, RunRepository $runs, PostStatusRepository $posts, private ?ActivityLogger $activity = null ) {
		$this->gate     = $gate;
		$this->service  = $service;
		$this->tasks    = $tasks;
		$this->sync     = $sync;
		$this->statuses = $statuses;
		$this->runs     = $runs;
		$this->posts    = $posts;
	}

	/**
	 * Run a callback with a gate pass for one post (0 = a new post the callback inserts).
	 *
	 * @template T
	 * @param int           $post_id Post ID.
	 * @param callable(): T $work    The work.
	 * @return T
	 */
	public static function allow( int $post_id, callable $work ) {
		self::$passes[ $post_id ] = ( self::$passes[ $post_id ] ?? 0 ) + 1;
		try {
			return $work();
		} finally {
			--self::$passes[ $post_id ];
			if ( self::$passes[ $post_id ] <= 0 ) {
				unset( self::$passes[ $post_id ] );
			}
		}
	}

	/**
	 * Whether a pass is active for a post.
	 *
	 * @param int $post_id Post ID (0 = new posts).
	 */
	public static function is_allowed( int $post_id ): bool {
		return isset( self::$passes[ $post_id ] );
	}

	/**
	 * Tell the guard how to know whether EditorialOrbit's publishing is held (Core's
	 * InstanceService; null = never held).
	 *
	 * @param Closure|null $held `fn(): bool`.
	 */
	public static function hold_publishing_when( ?Closure $held ): void {
		self::$held = $held;
	}

	/**
	 * Whether EditorialOrbit's publishing is held: safe mode, or a copy that isn't a staging
	 * copy (instances.md §4).
	 */
	public static function publishing_held(): bool {
		return null !== self::$held && true === ( self::$held )();
	}

	/**
	 * `eorb_gate_check`: while publishing is held, the gate refuses on every path.
	 *
	 * @param mixed $result The result so far.
	 * @return mixed
	 */
	public static function filter_gate_check( $result ) {
		if ( ! $result instanceof GateResult || ! $result->applies || ! self::publishing_held() ) {
			return $result;
		}

		return $result->with_reason( self::SAFE_MODE, __( 'Publishing is paused because this site\'s address changed.', 'editorialorbit' ) );
	}

	/**
	 * Forget per-request state (tests).
	 */
	public static function reset(): void {
		self::$passes     = array();
		self::$checked    = array();
		self::$reverted   = array();
		self::$held_posts = array();
	}

	/**
	 * The approval check when a Scheduled task gets a new date (EO-PLAN-003 AC2, EO-WF-006):
	 * the gate runs again as if it were being scheduled now. A refusal is logged.
	 *
	 * @param Task $task The Scheduled task, before the move.
	 * @return list<string> `[]` when it may stay Scheduled; `['no_publish_cap']` when only the
	 *                      person's publish right is missing (the move goes ahead and the task
	 *                      leaves Scheduled, TC-PLAN-003d).
	 * @throws RestError `403 eorb_publish_gate` for any other reason (TC-PLAN-003e).
	 */
	public function check_reschedule( Task $task ): array {
		$post = null === $task->post_id ? null : get_post( $task->post_id );
		if ( ! $post instanceof WP_Post ) {
			return array();
		}

		$user_id = get_current_user_id();
		$path    = PublishGate::detect_path();
		$result  = $this->gate->evaluate( $post, $user_id, $path, (string) $post->post_status );
		if ( $result->passed() ) {
			return array();
		}

		$this->service->record_refusal( $post, $user_id, $result, $path, $task->id );
		if ( $result->is_capability_only() ) {
			return $result->reasons();
		}

		throw $result->to_rest_error();
	}

	/**
	 * Hook into WordPress.
	 */
	public function register_hooks(): void {
		add_filter( 'wp_insert_post_data', array( $this, 'filter_insert_post_data' ), 99, 4 );
		add_action( 'transition_post_status', array( $this, 'safety_net' ), 1, 3 );
		add_action( 'transition_post_status', array( $this, 'after_revert' ), 999, 3 );
		add_action( 'admin_notices', array( $this, 'admin_notice' ) );

		if ( did_action( 'init' ) ) {
			$this->register_rest_filters();
		} else {
			add_action( 'init', array( $this, 'register_rest_filters' ), 99 );
		}
	}

	/**
	 * Remove this guard's hooks (module switched off mid-request, tests).
	 */
	public function unregister_hooks(): void {
		remove_filter( 'wp_insert_post_data', array( $this, 'filter_insert_post_data' ), 99 );
		remove_action( 'transition_post_status', array( $this, 'safety_net' ), 1 );
		remove_action( 'transition_post_status', array( $this, 'after_revert' ), 999 );
		remove_action( 'admin_notices', array( $this, 'admin_notice' ) );
		remove_action( 'init', array( $this, 'register_rest_filters' ), 99 );
		foreach ( get_post_types() as $type ) {
			remove_filter( 'rest_pre_insert_' . $type, array( $this, 'filter_rest_pre_insert' ), 10 );
		}
	}

	/**
	 * `rest_pre_insert_{post_type}` for every gated type.
	 */
	public function register_rest_filters(): void {
		foreach ( get_post_types() as $type ) {
			if ( $this->gate->is_gated( (string) $type ) && ! has_filter( 'rest_pre_insert_' . $type, array( $this, 'filter_rest_pre_insert' ) ) ) {
				add_filter( 'rest_pre_insert_' . $type, array( $this, 'filter_rest_pre_insert' ), 10, 2 );
			}
		}
	}

	/**
	 * `rest_pre_insert_{post_type}`: refuse a publish or schedule with `403 eorb_publish_gate`.
	 *
	 * @param mixed $prepared Prepared post (stdClass) or an error.
	 * @param mixed $request  The request.
	 * @return mixed
	 */
	public function filter_rest_pre_insert( $prepared, $request ) {
		if ( ! is_object( $prepared ) || $prepared instanceof WP_Error || ! $request instanceof WP_REST_Request ) {
			return $prepared;
		}

		$status = isset( $prepared->post_status ) ? (string) $prepared->post_status : '';
		if ( in_array( $status, self::workflow_statuses(), true ) ) {
			$message = $this->workflow_refusal( isset( $prepared->ID ) ? (int) $prepared->ID : 0, $status, $status );

			return null === $message ? $prepared : new WP_Error( 'eorb_transition_invalid', $message, array( 'status' => 409 ) );
		}
		if ( ! in_array( $status, self::GATED_STATUSES, true ) ) {
			return $prepared;
		}

		$post_id  = isset( $prepared->ID ) ? (int) $prepared->ID : 0;
		$previous = $post_id > 0 ? (string) get_post_status( $post_id ) : 'new';
		if ( $previous === $status || 'publish' === $previous || self::is_allowed( $post_id ) ) {
			return $prepared;
		}

		$post = $this->post_for( $post_id, (array) $prepared );
		if ( null === $post ) {
			return $prepared;
		}

		$result = $this->gate->evaluate( $post, get_current_user_id(), 'rest', $previous );
		if ( $result->passed() ) {
			if ( $post_id > 0 ) {
				self::$checked[ $post_id ] = $result;
			}
			return $prepared;
		}

		$this->service->record_refusal( $post, get_current_user_id(), $result, 'rest', $this->task_id( $post_id ) );

		return new WP_Error(
			$result->error_code(),
			$result->message(),
			array(
				'status'  => 403,
				'reasons' => $result->reasons(),
			) + ( array() === $result->labels() ? array() : array( 'labels' => $result->labels() ) ) // Checklist rule labels (EO-WF-015).
		);
	}

	/**
	 * `wp_insert_post_data` p99: a refused publish or schedule keeps the post's previous status
	 * (new posts: Draft). Quick Edit gets `wp_die()`, WP-CLI a warning, screens a notice.
	 *
	 * @param mixed $data        Sanitised post data.
	 * @param mixed $postarr     Raw post array.
	 * @param mixed $unsanitized Unsanitised post array.
	 * @param mixed $update      Whether this is an update.
	 * @return mixed
	 */
	public function filter_insert_post_data( $data, $postarr = array(), $unsanitized = array(), $update = false ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- hook signature.
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$status = (string) ( $data['post_status'] ?? '' );
		if ( ! $this->gate->is_gated( (string) ( $data['post_type'] ?? '' ) ) ) {
			return $data;
		}

		$post_id  = is_array( $postarr ) && isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		$previous = $post_id > 0 ? (string) get_post_status( $post_id ) : 'new';

		if ( in_array( $status, self::workflow_statuses(), true ) ) {
			$requested = is_array( $postarr ) && isset( $postarr['post_status'] ) && is_string( $postarr['post_status'] ) ? $postarr['post_status'] : $status;
			$message   = $this->workflow_refusal( $post_id, $status, $requested );
			if ( null !== $message ) {
				$data['post_status'] = in_array( $previous, array( 'new', 'auto-draft', 'trash' ), true ) ? 'draft' : $previous;
				$this->tell( $post_id, new GateResult( array( 'transition_invalid' ), true, null, null, array( 'transition_invalid' => $message ) ), PublishGate::detect_path() );
			}

			return $data;
		}

		if ( ! in_array( $status, self::GATED_STATUSES, true ) ) {
			return $data;
		}
		if ( $previous === $status || 'publish' === $previous || self::is_allowed( $post_id ) || isset( self::$checked[ $post_id ] ) ) {
			return $data;
		}

		$post = $this->post_for( $post_id, $data );
		if ( null === $post ) {
			return $data;
		}

		$path    = PublishGate::detect_path();
		$user_id = get_current_user_id();
		$result  = $this->gate->evaluate( $post, $user_id, $path, $previous );

		if ( $result->passed() ) {
			if ( $post_id > 0 ) {
				self::$checked[ $post_id ] = $result;
			}
			return $data;
		}

		$this->service->record_refusal( $post, $user_id, $result, $path, $this->task_id( $post_id ) );
		$data['post_status'] = $this->fallback_status( $post_id, $previous );

		$this->tell( $post_id, $result, $path );

		return $data;
	}

	/**
	 * `transition_post_status` p1: the safety net for writes that skip `wp_insert_post_data`,
	 * and the place a passed publish is logged (`gate.passed`) and the override pass consumed.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public function safety_net( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || ! is_string( $new_status ) || ! is_string( $old_status ) ) {
			return;
		}
		if ( ! in_array( $new_status, self::GATED_STATUSES, true ) || $old_status === $new_status || 'publish' === $old_status || ! $this->gate->is_gated( (string) $post->post_type ) ) {
			return;
		}
		if ( 'future' === $old_status && 'publish' === $new_status && self::publishing_held() && null !== $this->tasks->find_by_post( $post->ID ) ) {
			$this->hold_scheduled( $post );
			return;
		}
		if ( self::is_allowed( $post->ID ) || ( 'new' === $old_status && self::is_allowed( 0 ) ) ) {
			return; // The caller of allow() logs its own transition.
		}

		$path    = PublishGate::detect_path();
		$user_id = get_current_user_id();
		$result  = self::$checked[ $post->ID ] ?? null;
		unset( self::$checked[ $post->ID ] );

		if ( null === $result ) {
			$result = $this->gate->evaluate( $post, $user_id, $path, $old_status );
		}

		if ( $result->passed() ) {
			$this->after_pass( $post, $new_status, $user_id, $path, $result );
			return;
		}

		$restore = in_array( $old_status, array( 'new', 'auto-draft' ), true ) ? 'draft' : $old_status;
		$this->posts->restore( $post->ID, $restore );
		self::$reverted[ $post->ID ] = $restore;

		$this->service->record_refusal( $post, $user_id, $result, $path, $this->task_id( $post->ID ), true );
	}

	/**
	 * A managed scheduled post going live while publishing is held stays scheduled and is
	 * tried again an hour later (instances.md §4, TC-CORE-018g); `scheduled.held` is logged.
	 * WordPress's own scheduled posts that EditorialOrbit doesn't manage aren't touched.
	 *
	 * @param WP_Post $post The post.
	 */
	private function hold_scheduled( WP_Post $post ): void {
		$this->posts->restore( $post->ID, 'future' );
		self::$reverted[ $post->ID ]   = 'future';
		self::$held_posts[ $post->ID ] = time() + self::HOLD_SECONDS;

		$task = $this->tasks->find_by_post( $post->ID );
		$this->activity?->log(
			'scheduled.held',
			'task',
			null === $task ? 0 : $task->id,
			array(
				'actor_id' => 0,
				'meta'     => array(
					'post_id'  => $post->ID,
					'retry_at' => gmdate( 'Y-m-d H:i:s', time() + self::HOLD_SECONDS ),
				),
			)
		);
	}

	/**
	 * `transition_post_status` p999: after a revert, put the task back where the post is
	 * (listeners such as the task status sync ran with the refused status).
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public function after_revert( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || ! isset( self::$reverted[ $post->ID ] ) ) {
			return;
		}

		$restored = self::$reverted[ $post->ID ];
		unset( self::$reverted[ $post->ID ] );

		if ( isset( self::$held_posts[ $post->ID ] ) ) {
			wp_clear_scheduled_hook( 'publish_future_post', array( $post->ID ) );
			wp_schedule_single_event( self::$held_posts[ $post->ID ], 'publish_future_post', array( $post->ID ) );
			unset( self::$held_posts[ $post->ID ] );
		}

		$this->tasks->forget();
		$task = $this->tasks->find_by_post( $post->ID );
		$to   = $this->statuses->task_status_of( $restored );
		if ( null !== $task && null !== $to && $to !== $task->status ) {
			$this->sync->write_status( $task, $to, PublishGate::detect_path(), false, 'gate_reverted' );
		}
	}

	/**
	 * `admin_notices`: "Needs approval before publishing" after a refused classic or bulk save.
	 */
	public function admin_notice(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}

		$notice = get_transient( self::NOTICE_TRANSIENT . $user_id );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( self::NOTICE_TRANSIENT . $user_id );

		$titles = array();
		foreach ( (array) ( $notice['posts'] ?? array() ) as $post_id ) {
			$title = get_the_title( (int) $post_id );
			if ( '' !== $title ) {
				$titles[] = $title;
			}
		}

		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( (string) ( $notice['message'] ?? '' ) );
		if ( count( $titles ) > 1 ) {
			echo ' ' . esc_html( implode( ', ', $titles ) );
		}
		echo '</p></div>';
	}

	/**
	 * The post statuses only the workflow sets: In review and Approved.
	 *
	 * @return list<string>
	 */
	private static function workflow_statuses(): array {
		return array(
			StatusRegistry::post_status_of( StatusRegistry::IN_REVIEW ),
			StatusRegistry::post_status_of( StatusRegistry::APPROVED ),
		);
	}

	/**
	 * Why a gated post can't move to In review or Approved by a direct status change (R92), or
	 * null when it can: the workflow is writing it (inside allow()), it's already there, the task already has
	 * that status (Approved also from Scheduled: unscheduling), or it's core `pending` and the
	 * task can be submitted.
	 *
	 * @param int    $post_id   Post ID (0 = new).
	 * @param string $status    `eorb-in-review` or `eorb-approved`.
	 * @param string $requested The status the caller asked for (`pending` becomes In review).
	 */
	private function workflow_refusal( int $post_id, string $status, string $requested ): ?string {
		if ( self::is_allowed( $post_id ) ) {
			return null;
		}
		if ( $post_id > 0 && get_post_status( $post_id ) === $status ) {
			return null;
		}

		$this->tasks->forget(); // The task status may have just changed: the post follows it.
		$task = $post_id > 0 ? $this->tasks->find_by_post( $post_id ) : null;
		if ( StatusRegistry::post_status_of( StatusRegistry::APPROVED ) === $status ) {
			if ( null !== $task && in_array( $task->status, array( StatusRegistry::APPROVED, StatusRegistry::SCHEDULED ), true ) ) {
				return null;
			}

			return __( 'Only an approver can approve this, from its task.', 'editorialorbit' );
		}

		if ( null !== $task && StatusRegistry::IN_REVIEW === $task->status ) {
			return null;
		}
		if ( 'pending' === $requested ) {
			if ( null === $task ) {
				return null; // A new post: its task starts In review and is submitted (WorkflowService::start_run()).
			}
			try {
				$this->service->submittable( $task );
				return null;
			} catch ( RestError $error ) {
				return $error->getMessage();
			}
		}

		return __( 'Use Submit for review to send this for approval.', 'editorialorbit' );
	}

	/**
	 * Log `gate.passed`, consume an override pass and remember who scheduled.
	 *
	 * @param WP_Post    $post       Post.
	 * @param string     $new_status New status.
	 * @param int        $user_id    User.
	 * @param string     $path       Path.
	 * @param GateResult $result     Result.
	 */
	private function after_pass( WP_Post $post, string $new_status, int $user_id, string $path, GateResult $result ): void {
		if ( ! $result->applies ) {
			return;
		}

		if ( null !== $result->override && null !== $result->run_id ) {
			$this->runs->consume_override( $result->run_id, $result->override );
		}

		$task_id = $this->task_id( $post->ID );
		if ( 'future' === $new_status && null !== $task_id && $user_id > 0 ) {
			$this->tasks->update( $task_id, array( 'scheduled_by' => $user_id ) );
		}

		$this->service->record_pass( $post, $user_id, $path, $result, $task_id );
	}

	/**
	 * The status a refused save keeps: the previous one, or for a new post its task's
	 * status (In review or Draft).
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $previous Status before.
	 */
	private function fallback_status( int $post_id, string $previous ): string {
		if ( $post_id > 0 && ! in_array( $previous, array( 'new', 'auto-draft', 'trash' ), true ) ) {
			return $previous;
		}

		$task = $post_id > 0 ? $this->tasks->find_by_post( $post_id ) : null;
		if ( null !== $task && StatusRegistry::IN_REVIEW === $task->status ) {
			return StatusRegistry::post_status_of( StatusRegistry::IN_REVIEW );
		}

		return 'draft';
	}

	/**
	 * Tell the person on their path: Quick Edit `wp_die()`, WP-CLI warning, screens a notice.
	 *
	 * @param int        $post_id Post ID.
	 * @param GateResult $result  Result.
	 * @param string     $path    Path.
	 */
	private function tell( int $post_id, GateResult $result, string $path ): void {
		$message = $result->message();

		if ( 'cli' === $path && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::warning( $message );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- core's inline-save handler checked the nonce; only the action name is read.
		$action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		if ( wp_doing_ajax() && 'inline-save' === $action ) {
			wp_die( esc_html( $message ) );
		}

		$user_id = get_current_user_id();
		if ( 'ui' !== $path || $user_id <= 0 ) {
			return;
		}

		$notice = get_transient( self::NOTICE_TRANSIENT . $user_id );
		$notice = is_array( $notice ) ? $notice : array( 'posts' => array() );

		$notice['message'] = $message;
		$notice['posts'][] = $post_id;
		set_transient( self::NOTICE_TRANSIENT . $user_id, $notice, MINUTE_IN_SECONDS * 5 );
	}

	/**
	 * A WP_Post for a post being saved.
	 *
	 * @param int                  $post_id Post ID (0 = new).
	 * @param array<string, mixed> $fields  Fields of the save.
	 */
	private function post_for( int $post_id, array $fields ): ?WP_Post {
		$existing = $post_id > 0 ? get_post( $post_id ) : null;
		$base     = $existing instanceof WP_Post ? $existing->to_array() : array();
		$merged   = array_merge( $base, array_filter( $fields, static fn( $value ): bool => is_scalar( $value ) || null === $value ) );

		$merged['ID'] = $post_id;
		if ( ! isset( $merged['post_type'] ) ) {
			return null;
		}

		return new WP_Post( (object) $merged );
	}

	/**
	 * The task linked to a post.
	 *
	 * @param int $post_id Post ID.
	 */
	private function task_id( int $post_id ): ?int {
		return $post_id > 0 ? $this->tasks->find_by_post( $post_id )?->id : null;
	}
}
