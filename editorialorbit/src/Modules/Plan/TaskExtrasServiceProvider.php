<?php
/**
 * Watchers, task links and task files for the Plan module (M1-T73, M1-T74, M1-T75).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Core\Statuses\StatusRegistry;
use EditorialOrbit\Modules\Plan\Attachments\AttachmentRepository;
use EditorialOrbit\Modules\Plan\Attachments\AttachmentService;
use EditorialOrbit\Modules\Plan\Links\CycleCheck;
use EditorialOrbit\Modules\Plan\Links\LinkService;
use EditorialOrbit\Modules\Plan\Links\TaskLinkRepository;
use EditorialOrbit\Modules\Plan\Rest\AttachmentsController;
use EditorialOrbit\Modules\Plan\Rest\LinksController;
use EditorialOrbit\Modules\Plan\Rest\WatchController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Watchers\AutoWatch;
use EditorialOrbit\Modules\Plan\Watchers\WatcherRepository;
use EditorialOrbit\Modules\Plan\Watchers\WatchService;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Added by PlanServiceProvider (needs its TaskRepository and StatusRegistry, the core Activity
 * provider and, for follower notifications, the core Notifications provider). Hook callbacks
 * resolve services from the container when they run.
 */
final class TaskExtrasServiceProvider implements ServiceProvider {

	/**
	 * `include[]` parts of `GET /tasks/{id}` this provider fills.
	 */
	private const INCLUDES = array( 'watchers', 'links', 'attachments' );

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( WatcherRepository::class, static fn(): WatcherRepository => new WatcherRepository() );
		$container->singleton(
			WatchService::class,
			static fn( Container $c ): WatchService => new WatchService(
				$c->get( WatcherRepository::class ),
				$c->get( ActivityLogger::class ),
				$c->has( Notifier::class ) ? $c->get( Notifier::class ) : null
			)
		);
		$container->singleton(
			AutoWatch::class,
			static fn( Container $c ): AutoWatch => new AutoWatch( $c->get( WatchService::class ), $c->get( TaskRepository::class ), $c->get( StatusRegistry::class ) )
		);

		$container->singleton( TaskLinkRepository::class, static fn(): TaskLinkRepository => new TaskLinkRepository() );
		$container->singleton( CycleCheck::class, static fn( Container $c ): CycleCheck => new CycleCheck( $c->get( TaskLinkRepository::class ) ) );
		$container->singleton(
			LinkService::class,
			static fn( Container $c ): LinkService => new LinkService(
				$c->get( TaskLinkRepository::class ),
				$c->get( CycleCheck::class ),
				$c->get( TaskRepository::class ),
				$c->get( StatusRegistry::class ),
				$c->get( ActivityLogger::class )
			)
		);

		$container->singleton( AttachmentRepository::class, static fn(): AttachmentRepository => new AttachmentRepository() );
		$container->singleton(
			AttachmentService::class,
			static fn( Container $c ): AttachmentService => new AttachmentService( $c->get( AttachmentRepository::class ), $c->get( ActivityLogger::class ) )
		);

		$container->singleton( WatchController::class, static fn( Container $c ): WatchController => new WatchController( $c->get( WatchService::class ), $c->get( TaskRepository::class ) ) );
		$container->singleton( LinksController::class, static fn( Container $c ): LinksController => new LinksController( $c->get( LinkService::class ), $c->get( TaskRepository::class ) ) );
		$container->singleton( AttachmentsController::class, static fn( Container $c ): AttachmentsController => new AttachmentsController( $c->get( AttachmentService::class ), $c->get( TaskRepository::class ) ) );
	}

	/**
	 * Hook auto-watch, follower notifications, the routes and the `include[]` parts.
	 */
	public function boot(): void {
		add_action( 'eorb_task_created', array( $this, 'task_created' ), 10, 1 );
		add_action( 'eorb_task_updated', array( $this, 'task_updated' ), 10, 2 );
		add_action( 'eorb_task_status_changed', array( $this, 'status_changed' ), AutoWatch::NOTIFY_PRIORITY, 4 );
		add_action( 'eorb_comment_created', array( $this, 'comment_mentions' ), 10, 2 );
		add_action( 'eorb_comment_created', array( $this, 'comment_created' ), AutoWatch::NOTIFY_PRIORITY, 1 );
		add_action( 'eorb_step_started', array( $this, 'step_assignee' ), 10, 2 );
		add_action( 'eorb_step_started', array( $this, 'step_started' ), AutoWatch::NOTIFY_PRIORITY, 2 );
		add_action( 'eorb_step_reassigned', array( $this, 'step_reassigned' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_rest_response' ), 10, 3 );
	}

	/**
	 * Nothing to install: the tables come with the schema.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

	/**
	 * `eorb_task_created`.
	 *
	 * @param mixed $task Task.
	 */
	public function task_created( $task ): void {
		$this->auto_watch()->task_created( $task );
	}

	/**
	 * `eorb_task_updated`.
	 *
	 * @param mixed $task    Task.
	 * @param mixed $changes Changes.
	 */
	public function task_updated( $task, $changes = array() ): void {
		$this->auto_watch()->task_updated( $task, $changes );
	}

	/**
	 * `eorb_task_status_changed` (priority 20).
	 *
	 * @param mixed $task       Task.
	 * @param mixed $old_status Old status.
	 * @param mixed $new_status New status.
	 * @param mixed $source     Source.
	 */
	public function status_changed( $task, $old_status = '', $new_status = '', $source = '' ): void {
		$this->auto_watch()->status_changed( $task, $old_status, $new_status, $source );
	}

	/**
	 * `eorb_comment_created` (priority 10).
	 *
	 * @param mixed $comment   Comment.
	 * @param mixed $mentioned Mentioned user IDs.
	 */
	public function comment_mentions( $comment, $mentioned = array() ): void {
		$this->auto_watch()->comment_mentions( $comment, $mentioned );
	}

	/**
	 * `eorb_comment_created` (priority 20).
	 *
	 * @param mixed $comment Comment.
	 */
	public function comment_created( $comment ): void {
		$this->auto_watch()->comment_created( $comment );
	}

	/**
	 * `eorb_step_started` (priority 10).
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $run      Run.
	 */
	public function step_assignee( $step_run, $run = null ): void {
		$this->auto_watch()->step_assignee( $step_run, $run );
	}

	/**
	 * `eorb_step_started` (priority 20).
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $run      Run.
	 */
	public function step_started( $step_run, $run = null ): void {
		$this->auto_watch()->step_started( $step_run, $run );
	}

	/**
	 * `eorb_step_reassigned`.
	 *
	 * @param mixed $step_run Step run.
	 * @param mixed $from     Previous assignee.
	 * @param mixed $to       New assignee.
	 */
	public function step_reassigned( $step_run, $from = 0, $to = 0 ): void {
		$this->auto_watch()->step_reassigned( $step_run, $from, $to );
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$container = $this->container();
		$container->get( WatchController::class )->register_routes();
		$container->get( LinksController::class )->register_routes();
		$container->get( AttachmentsController::class )->register_routes();
	}

	/**
	 * `eorb_task_rest_response`: fill `include[]=watchers|links|attachments` on `GET /tasks/{id}`.
	 *
	 * @param mixed $data    Task shape.
	 * @param mixed $task    Task.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function task_rest_response( $data, $task = null, $request = null ) {
		if ( ! is_array( $data ) || ! $task instanceof Task || ! $request instanceof WP_REST_Request ) {
			return $data;
		}

		$include = $request->get_param( 'include' );
		$include = is_array( $include ) ? array_intersect( self::INCLUDES, $include ) : array();
		if ( array() === $include ) {
			return $data;
		}

		$container = $this->container();
		if ( in_array( 'watchers', $include, true ) ) {
			$data['watchers'] = $container->get( WatchService::class )->watchers( $task->id );
		}
		if ( in_array( 'links', $include, true ) ) {
			$data['links'] = $container->get( LinkService::class )->grouped( $task );
		}
		if ( in_array( 'attachments', $include, true ) ) {
			$data['attachments'] = $container->get( AttachmentService::class )->list( 'task', $task->id );
		}

		return $data;
	}

	/**
	 * The auto-watch listeners.
	 */
	private function auto_watch(): AutoWatch {
		return $this->container()->get( AutoWatch::class );
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}
}
