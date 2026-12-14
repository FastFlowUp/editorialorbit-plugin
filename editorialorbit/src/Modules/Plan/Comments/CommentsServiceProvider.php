<?php
/**
 * Editorial comments and @mentions (M1-T38, EO-WF-007), part of the Plan module (R88).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Comments;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Comments\Rest\CommentsController;

defined( 'ABSPATH' ) || exit;

/**
 * A child of PlanServiceProvider, so comments work with Workflows off (R88). Needs TaskRepository and the core
 * Activity and Notifications providers. Also resolves the object meta capabilities
 * `eorb_edit_comment` and `eorb_delete_comment` (capabilities.md §3) and adds `comments` to
 * `GET /tasks/{id}?include[]=comments`.
 */
final class CommentsServiceProvider implements ServiceProvider {

	public const EDIT_COMMENT   = 'eorb_edit_comment';
	public const DELETE_COMMENT = 'eorb_delete_comment';

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the comment services.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( CommentRepository::class, static fn(): CommentRepository => new CommentRepository() );
		$container->singleton( MentionParser::class, static fn(): MentionParser => new MentionParser() );
		$container->singleton(
			CommentService::class,
			static fn( Container $c ): CommentService => new CommentService(
				$c->get( CommentRepository::class ),
				$c->get( MentionParser::class ),
				$c->get( TaskRepository::class ),
				$c->get( ActivityLogger::class ),
				$c->get( Notifier::class )
			)
		);
		$container->singleton( CommentsController::class, static fn( Container $c ): CommentsController => new CommentsController( $c->get( CommentService::class ) ) );
	}

	/**
	 * Hook the routes, the meta capabilities and the task include.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 10, 4 );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_rest_response' ), 10, 3 );
	}

	/**
	 * Nothing to install: the table comes with the schema.
	 */
	public function activate(): void {}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {}

	/**
	 * Register the comments routes.
	 */
	public function register_routes(): void {
		$this->container()->get( CommentsController::class )->register_routes();
	}

	/**
	 * `map_meta_cap`: `eorb_edit_comment` and `eorb_delete_comment` on a comment ID.
	 *
	 * @param mixed $caps    Primitive capabilities so far.
	 * @param mixed $cap     Capability being checked.
	 * @param mixed $user_id User ID.
	 * @param mixed $args    Extra arguments (comment ID first).
	 * @return mixed
	 */
	public function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( self::EDIT_COMMENT !== $cap && self::DELETE_COMMENT !== $cap ) {
			return $caps;
		}

		$service = $this->container()->get( CommentService::class );
		$comment = is_array( $args ) && isset( $args[0] ) ? $service->find( (int) $args[0] ) : null;
		if ( null === $comment ) {
			return array( 'do_not_allow' );
		}

		$allowed = self::EDIT_COMMENT === $cap
			? $service->can_edit( $comment, (int) $user_id )
			: $service->can_delete( $comment, (int) $user_id );

		return $allowed ? array( 'exist' ) : array( 'do_not_allow' );
	}

	/**
	 * `eorb_task_rest_response`: add `comments` (first page of threads) when included.
	 *
	 * @param mixed $data    Task shape.
	 * @param mixed $task    Task.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function task_rest_response( $data, $task, $request ) {
		if ( ! is_array( $data ) || ! $task instanceof Task || ! $request instanceof \WP_REST_Request ) {
			return $data;
		}

		$include = $request['include'];
		if ( ! is_array( $include ) || ! in_array( 'comments', $include, true ) ) {
			return $data;
		}

		$result           = $this->container()->get( CommentService::class )->threads( 'task', $task->id, array(), 1, 50 );
		$data['comments'] = $this->container()->get( CommentsController::class )->prepare_threads( $result['threads'], get_current_user_id() );

		return $data;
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
