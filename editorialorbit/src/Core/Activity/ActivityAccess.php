<?php
/**
 * Who may read which object's history (EO-CORE-008, capabilities.md §3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Activity;

use Closure;
use EditorialOrbit\Core\Capabilities\Lookups\CampaignLookup;
use EditorialOrbit\Core\Capabilities\Lookups\TaskLookup;
use EditorialOrbit\Core\Capabilities\MetaCaps;

defined( 'ABSPATH' ) || exit;

/**
 * One rule per object type of `GET /activity`, plus the `eorb_view_task_activity` meta capability.
 *
 * A rule answers `null` when the object doesn't exist (404), `false` when the user may not
 * read its history (403) and `true` when they may. The primitive `eorb_view_activity` is
 * checked by the controller first. Other areas add their type with register() (Teams adds `team`).
 */
final class ActivityAccess {

	/**
	 * Meta capability: read one task's history (capabilities.md §3).
	 */
	public const VIEW_TASK_ACTIVITY = 'eorb_view_task_activity';

	private const DENY = array( 'do_not_allow' );

	/**
	 * Rules by object type.
	 *
	 * @var array<string, Closure(int, int): ?bool>
	 */
	private array $rules = array();

	/**
	 * Builds the task lookup (resolved on each use, so a later binding wins).
	 *
	 * @var Closure(): TaskLookup
	 */
	private Closure $tasks;

	/**
	 * Builds the campaign lookup.
	 *
	 * @var Closure(): CampaignLookup
	 */
	private Closure $campaigns;

	/**
	 * Storage, for the content and template look-ups.
	 *
	 * @var ActivityRepository
	 */
	private ActivityRepository $repository;

	/**
	 * Build the rules for `task`, `content`, `campaign` and `template`.
	 *
	 * @param Closure            $tasks      Returns the TaskLookup.
	 * @param Closure            $campaigns  Returns the CampaignLookup.
	 * @param ActivityRepository $repository Storage.
	 * @phpstan-param Closure(): TaskLookup $tasks
	 * @phpstan-param Closure(): CampaignLookup $campaigns
	 */
	public function __construct( Closure $tasks, Closure $campaigns, ActivityRepository $repository ) {
		$this->tasks      = $tasks;
		$this->campaigns  = $campaigns;
		$this->repository = $repository;

		$this->register( 'task', fn( int $user_id, int $id ): ?bool => $this->task_rule( $user_id, $id ) );
		$this->register(
			'content',
			function ( int $user_id, int $id ): ?bool {
				$task_id = $this->repository->content_task_id( $id );

				return null === $task_id ? null : $this->task_rule( $user_id, $task_id );
			}
		);
		$this->register(
			'campaign',
			function ( int $user_id, int $id ): ?bool {
				if ( null === ( $this->campaigns )()->find( $id ) ) {
					return null;
				}

				return user_can( $user_id, MetaCaps::VIEW_CAMPAIGN, $id );
			}
		);
		$this->register(
			'template',
			function ( int $user_id, int $id ): ?bool {
				if ( ! $this->repository->template_exists( $id ) ) {
					return null;
				}

				return user_can( $user_id, 'eorb_view_plan' );
			}
		);
	}

	/**
	 * Add or replace the rule for an object type.
	 *
	 * @param string  $object_type Object type, e.g. `team`.
	 * @param Closure $rule        `( int $user_id, int $object_id ): ?bool`.
	 * @phpstan-param Closure(int, int): ?bool $rule
	 */
	public function register( string $object_type, Closure $rule ): void {
		$this->rules[ $object_type ] = $rule;
	}

	/**
	 * Whether a rule exists for the type.
	 *
	 * @param string $object_type Object type.
	 */
	public function supports( string $object_type ): bool {
		return isset( $this->rules[ $object_type ] );
	}

	/**
	 * `null` = no such object, `false` = refused, `true` = allowed.
	 *
	 * @param int    $user_id     User ID.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 */
	public function check( int $user_id, string $object_type, int $object_id ): ?bool {
		if ( ! isset( $this->rules[ $object_type ] ) || $object_id <= 0 ) {
			return null;
		}

		return ( $this->rules[ $object_type ] )( $user_id, $object_id );
	}

	/**
	 * The `eorb_view_task_activity` mapping (capabilities.md §3): users with
	 * `eorb_edit_all_tasks`, `eorb_approve` or `edit_others_posts` read the history of any task
	 * they can view; others only of tasks they created, are assigned to, or whose linked post
	 * they can edit. Maps to `eorb_view_activity` when the object check passes.
	 *
	 * @param int $user_id User ID.
	 * @param int $task_id Task ID.
	 * @return array<int, string>
	 */
	public function map_task_activity( int $user_id, int $task_id ): array {
		if ( $user_id <= 0 || $task_id <= 0 ) {
			return self::DENY;
		}

		$task = ( $this->tasks )()->find( $task_id );
		if ( null === $task ) {
			return self::DENY;
		}

		if ( user_can( $user_id, 'eorb_edit_all_tasks' )
			|| user_can( $user_id, 'eorb_approve' )
			|| user_can( $user_id, 'edit_others_posts' )
		) {
			return user_can( $user_id, MetaCaps::VIEW_TASK, $task_id ) ? array( 'eorb_view_activity' ) : self::DENY;
		}

		if ( $task->created_by === $user_id
			|| $task->assignee_id === $user_id
			|| ( null !== $task->post_id && user_can( $user_id, 'edit_post', $task->post_id ) )
		) {
			return array( 'eorb_view_activity' );
		}

		return self::DENY;
	}

	/**
	 * The `map_meta_cap` callback for `eorb_view_task_activity`.
	 *
	 * @param mixed $caps    Primitive capabilities so far.
	 * @param mixed $cap     Capability being checked.
	 * @param mixed $user_id User ID.
	 * @param mixed $args    `$args[0]` is the task ID.
	 * @return mixed
	 */
	public function map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( self::VIEW_TASK_ACTIVITY !== $cap ) {
			return $caps;
		}

		$task_id = is_array( $args ) && isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;

		return $this->map_task_activity( (int) $user_id, $task_id );
	}

	/**
	 * The task rule: the task must exist, then `eorb_view_task_activity`.
	 *
	 * @param int $user_id User ID.
	 * @param int $task_id Task ID.
	 */
	private function task_rule( int $user_id, int $task_id ): ?bool {
		if ( null === ( $this->tasks )()->find( $task_id ) ) {
			return null;
		}

		return user_can( $user_id, self::VIEW_TASK_ACTIVITY, $task_id );
	}
}
