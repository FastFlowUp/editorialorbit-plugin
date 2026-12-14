<?php
/**
 * Campaigns on tasks: the `GET /tasks` campaign filter, the task shape and the task writes
 * (EO-PLAN-007, EO-PLAN-012, EO-PLAN-013, EO-PLAN-025).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Database\ReadMemo;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Url;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Plugs into the free Plan module through its filters only (Free never imports Pro):
 *
 * - `eorb_task_query_args`: `campaign[]` (+ `include_sub_campaigns`, default true) becomes
 *   `campaign_ids`, with every live descendant added (EO-PLAN-012, EO-PLAN-025).
 * - `eorb_task_rest_response`: adds `campaign` and `linked_campaigns` (rest-api.md §3).
 * - `eorb_task_filters`: adds `campaigns[]` to `GET /tasks/filters`.
 * - `POST /tasks` `campaign_id` and `PATCH /tasks/{id}` `campaign_id` / `linked_campaign_ids`:
 *   checked on `rest_dispatch_request` (after the route's permission check, before the
 *   callback, so a bad campaign refuses the whole request) and written on
 *   `rest_request_after_callbacks` once the task change succeeded.
 */
class TaskCampaigns {

	/**
	 * Campaign storage.
	 *
	 * @var CampaignRepository
	 */
	private CampaignRepository $campaigns;

	/**
	 * Task storage.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger
	 */
	private ActivityLogger $activity;

	/**
	 * Checked campaign changes waiting for their request to succeed, by request object ID.
	 *
	 * @var array<int, array{campaign_id?: int|null, linked_campaign_ids?: list<int>}>
	 */
	private array $pending = array();

	/**
	 * Linked campaign IDs read in this request, by task ID.
	 *
	 * @var array<int, list<int>>
	 */
	private array $linked = array();

	/**
	 * Build the bridge.
	 *
	 * @param CampaignRepository $campaigns Campaign storage.
	 * @param TaskRepository     $tasks     Task storage.
	 * @param ActivityLogger     $activity  Activity log.
	 */
	public function __construct( CampaignRepository $campaigns, TaskRepository $tasks, ActivityLogger $activity ) {
		$this->campaigns = $campaigns;
		$this->tasks     = $tasks;
		$this->activity  = $activity;
	}

	/**
	 * Campaign IDs to filter on: the given ones plus, by default, every live descendant.
	 *
	 * @param int[] $ids          Campaign IDs asked for.
	 * @param bool  $descendants  Include sub-campaigns.
	 * @return list<int>
	 */
	public function expand( array $ids, bool $descendants ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( (int) $id > 0 ) {
				$out[] = (int) $id;
			}
		}

		if ( $descendants ) {
			foreach ( $this->campaigns->get_many( $out ) as $campaign ) {
				$out = array_merge( $out, $this->campaigns->descendant_ids( $campaign ) );
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * `eorb_task_query_args`: turn `campaign[]` into `campaign_ids`.
	 *
	 * @param mixed $args Arguments.
	 * @return mixed
	 */
	public function query_args( $args ) {
		if ( ! is_array( $args ) || empty( $args['campaign'] ) ) {
			return $args;
		}

		$ids = is_array( $args['campaign'] ) ? $args['campaign'] : explode( ',', (string) $args['campaign'] );
		$sub = $args['include_sub_campaigns'] ?? true;

		$args['campaign_ids'] = $this->expand( array_map( 'intval', $ids ), ! in_array( $sub, array( false, 0, '0', 'false' ), true ) );

		return $args;
	}

	/**
	 * `eorb_task_rest_response`: the primary and linked campaigns the user can see.
	 *
	 * @param mixed $data Task shape.
	 * @param mixed $task The task.
	 * @return mixed
	 */
	public function task_response( $data, $task = null ) {
		if ( ! is_array( $data ) || ! $task instanceof Task ) {
			return $data;
		}

		return $this->with_campaigns( $data, $task->id, $task->campaign_id );
	}

	/**
	 * `eorb_task_filters`: the campaigns offered in the filter bar.
	 *
	 * @param mixed $filters Filters.
	 * @return mixed
	 */
	public function task_filters( $filters ) {
		if ( ! is_array( $filters ) ) {
			return $filters;
		}

		$filters['campaigns'] = $this->choices();

		return $filters;
	}

	/**
	 * The campaigns a person can pick (the filter bar, bulk edit): live, not completed and
	 * visible to the current user.
	 *
	 * @return list<array{id: int, ref: string, title: string, color: string, parent_id: int|null, depth: int}>
	 */
	public function choices(): array {
		$campaigns = array();
		foreach ( $this->campaigns->all_live() as $campaign ) {
			if ( $campaign->is_completed() || ! current_user_can( 'eorb_view_campaign', $campaign->id ) ) {
				continue;
			}
			$campaigns[] = array(
				'id'        => $campaign->id,
				'ref'       => $campaign->ref(),
				'title'     => $campaign->title,
				'color'     => $campaign->color,
				'parent_id' => $campaign->parent_id,
				'depth'     => $campaign->depth,
			);
		}

		return $campaigns;
	}

	/**
	 * `rest_dispatch_request`: check `campaign_id` / `linked_campaign_ids` of a task write
	 * before the task changes. The route's own permission check has already passed.
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed Null, or `400 rest_invalid_param`.
	 */
	public function check_write( $result, $request ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request || ! self::is_task_write( $request ) ) {
			return $result;
		}

		$change = array();
		$errors = array();

		if ( $request->has_param( 'campaign_id' ) ) {
			$raw = $request->get_param( 'campaign_id' );
			if ( null === $raw || 0 === $raw || '0' === $raw || '' === $raw ) {
				$change['campaign_id'] = null;
			} elseif ( is_numeric( $raw ) && $this->is_usable( (int) $raw ) ) {
				$change['campaign_id'] = (int) $raw;
			} else {
				$errors['campaign_id'] = __( 'Choose a campaign that exists.', 'editorialorbit' );
			}
		}

		if ( 'PATCH' === $request->get_method() && $request->has_param( 'linked_campaign_ids' ) ) {
			$raw = $request->get_param( 'linked_campaign_ids' );
			$raw = null === $raw ? array() : $raw;
			$ids = array();
			if ( ! is_array( $raw ) ) {
				$errors['linked_campaign_ids'] = __( 'Choose campaigns that exist.', 'editorialorbit' );
			} else {
				foreach ( $raw as $id ) {
					if ( ! is_numeric( $id ) || ! $this->is_usable( (int) $id ) ) {
						$errors['linked_campaign_ids'] = __( 'Choose campaigns that exist.', 'editorialorbit' );
						break;
					}
					$ids[] = (int) $id;
				}
			}
			$change['linked_campaign_ids'] = array_values( array_unique( $ids ) );
		}

		if ( array() !== $errors ) {
			return new WP_Error(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ),
				array(
					'status' => 400,
					'params' => $errors,
				)
			);
		}

		if ( array() !== $change ) {
			$this->pending[ spl_object_id( $request ) ] = $change;
		}

		return $result;
	}

	/**
	 * `rest_request_after_callbacks`: write the checked campaign change once the task write
	 * succeeded, then refresh the campaign fields of the response.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function apply_write( $response, $handler, $request ) {
		if ( ! $request instanceof WP_REST_Request ) {
			return $response;
		}

		$key = spl_object_id( $request );
		if ( ! isset( $this->pending[ $key ] ) ) {
			return $response;
		}

		$change = $this->pending[ $key ];
		unset( $this->pending[ $key ] );

		if ( ! $response instanceof WP_HTTP_Response || $response->get_status() >= 300 ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || ! isset( $data['id'] ) ) {
			return $response;
		}

		$task = $this->tasks->get( (int) $data['id'] );
		if ( null === $task ) {
			return $response;
		}

		$task = $this->save( $task, $change );
		$response->set_data( $this->with_campaigns( $data, $task->id, $task->campaign_id ) );

		return $response;
	}

	/**
	 * Set a task's primary and linked campaigns, logging `task.updated` and firing
	 * `eorb_task_updated` when something changed.
	 *
	 * @param Task                                                           $task   Task.
	 * @param array{campaign_id?: int|null, linked_campaign_ids?: list<int>} $change Checked change.
	 */
	public function save( Task $task, array $change ): Task {
		return $this->write( $task, $change, true )['task'];
	}

	/**
	 * Bulk edit (EO-PLAN-006): set a task's campaigns like save(), but without the task's own
	 * `task.updated` entry (bulk edit logs `task.bulk_edited` or `task.bulk_undone`). Campaign
	 * History and `eorb_task_updated` still happen. Returns the old value of each key that
	 * changed (`campaign_id`, `linked_campaign_ids`), for Undo.
	 *
	 * @param Task                                                           $task   Task.
	 * @param array{campaign_id?: int|null, linked_campaign_ids?: list<int>} $change Checked change.
	 * @return array{campaign_id?: int|null, linked_campaign_ids?: list<int>}
	 */
	public function save_for_bulk( Task $task, array $change ): array {
		return $this->write( $task, $change, false )['before'];
	}

	/**
	 * Whether a campaign is live and the current user can see it (`eorb_view_campaign`): the
	 * rule for setting it as a task's campaign.
	 *
	 * @param int $id Campaign ID.
	 */
	public function can_use( int $id ): bool {
		return $id > 0 && $this->is_usable( $id );
	}

	/**
	 * Write a campaign change.
	 *
	 * @param Task                                                           $task     Task.
	 * @param array{campaign_id?: int|null, linked_campaign_ids?: list<int>} $change   Checked change.
	 * @param bool                                                           $log_task Log `task.updated`.
	 * @return array{task: Task, before: array{campaign_id?: int|null, linked_campaign_ids?: list<int>}}
	 */
	private function write( Task $task, array $change, bool $log_task ): array {
		$old_primary = $task->campaign_id;
		$new_primary = array_key_exists( 'campaign_id', $change ) ? $change['campaign_id'] : $old_primary;

		$old_linked = $this->linked_of( $task->id );
		$new_linked = $old_linked;
		if ( array_key_exists( 'linked_campaign_ids', $change ) ) {
			$new_linked = $change['linked_campaign_ids'];
		}
		// The primary campaign is never also a linked one.
		$new_linked = array_values( array_filter( $new_linked, static fn( int $id ): bool => $id !== $new_primary ) );

		$changes = array();
		$before  = array();
		if ( $new_primary !== $old_primary ) {
			$this->tasks->update( $task->id, array( 'campaign_id' => $new_primary ) );
			$changes['campaign_id'] = array( $old_primary, $new_primary );
			$before['campaign_id']  = $old_primary;
		}

		$sorted_old = $old_linked;
		$sorted_new = $new_linked;
		sort( $sorted_old );
		sort( $sorted_new );
		if ( $sorted_old !== $sorted_new ) {
			$this->campaigns->set_linked( $task->id, $new_linked );
			$changes['linked_campaign_ids'] = array( $old_linked, $new_linked );
			$before['linked_campaign_ids']  = $old_linked;
		}
		unset( $this->linked[ $task->id ] );

		if ( array() === $changes ) {
			return array(
				'task'   => $task,
				'before' => array(),
			);
		}

		$this->tasks->forget( $task->id );
		$updated = $this->tasks->get( $task->id ) ?? $task;

		if ( $log_task ) {
			$this->activity->log(
				'task.updated',
				'task',
				$task->id,
				array(
					'before' => $before,
					'after'  => array_map( static fn( array $pair ) => $pair[1], $changes ),
				)
			);
		}

		$this->log_on_campaigns( $updated, array_merge( null === $old_primary ? array() : array( $old_primary ), $old_linked ), array_merge( null === $new_primary ? array() : array( $new_primary ), $new_linked ) );

		/** This action is documented in the free plugin's TaskService::update(). */
		do_action( 'eorb_task_updated', $updated, $changes, ActivityLogger::detect_source() );

		return array(
			'task'   => $updated,
			'before' => $before,
		);
	}

	/**
	 * Campaign History (EO-PLAN-028): one `campaign.updated` entry on each campaign the task
	 * joined (`after.task_added`) or left (`before.task_removed`), primary or linked, with the
	 * task's reference and title in `meta.task`. A task that only changes from linked to
	 * primary (or back) stays in the campaign and logs nothing there.
	 *
	 * @param Task  $task   The task as it is now.
	 * @param array $before Campaigns it was in.
	 * @param array $after  Campaigns it is in now.
	 * @phpstan-param list<int> $before
	 * @phpstan-param list<int> $after
	 */
	private function log_on_campaigns( Task $task, array $before, array $after ): void {
		$meta = array(
			'task' => array(
				'id'    => $task->id,
				'ref'   => $task->ref(),
				'title' => $task->title,
			),
		);

		foreach ( array_diff( $after, $before ) as $campaign_id ) {
			$this->activity->log(
				'campaign.updated',
				'campaign',
				$campaign_id,
				array(
					'after' => array( 'task_added' => $task->id ),
					'meta'  => $meta,
				)
			);
		}

		foreach ( array_diff( $before, $after ) as $campaign_id ) {
			$this->activity->log(
				'campaign.updated',
				'campaign',
				$campaign_id,
				array(
					'before' => array( 'task_removed' => $task->id ),
					'meta'   => $meta,
				)
			);
		}
	}

	/**
	 * Add `campaign` and `linked_campaigns` to a task shape.
	 *
	 * @param array<string, mixed> $data        Task shape.
	 * @param int                  $task_id     Task ID.
	 * @param int|null             $campaign_id Primary campaign.
	 * @return array<string, mixed>
	 */
	private function with_campaigns( array $data, int $task_id, ?int $campaign_id ): array {
		$primary = null === $campaign_id ? null : $this->campaigns->get( $campaign_id );

		$data['campaign'] = null !== $primary && current_user_can( 'eorb_view_campaign', $primary->id ) ? self::summary( $primary ) : null;

		$linked = array();
		foreach ( $this->campaigns->get_many( $this->linked_of( $task_id ) ) as $campaign ) {
			if ( $campaign->id !== $campaign_id && current_user_can( 'eorb_view_campaign', $campaign->id ) ) {
				$linked[] = self::summary( $campaign );
			}
		}
		$data['linked_campaigns'] = $linked;

		return $data;
	}

	/**
	 * Adds `campaign` (the summary below, or null) to drawer notification items (R883): the
	 * task's primary campaign, or the campaign a `CPN-` item is about. Two queries for the
	 * whole page; campaigns the user can't see stay null.
	 *
	 * @param array<int|string, mixed> $items Items from `GET /notifications`.
	 * @return array<int|string, mixed>
	 */
	public function notification_items( array $items ): array {
		$task_ids = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item['task_id'] ) && is_numeric( $item['task_id'] ) && (int) $item['task_id'] > 0 ) {
				$task_ids[] = (int) $item['task_id'];
			}
		}

		$campaign_of = array();
		foreach ( $this->tasks->get_many( array_values( array_unique( $task_ids ) ) ) as $task ) {
			if ( null !== $task->campaign_id ) {
				$campaign_of[ $task->id ] = $task->campaign_id;
			}
		}

		$wanted = array();
		foreach ( $items as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$task_id = isset( $item['task_id'] ) && is_numeric( $item['task_id'] ) ? (int) $item['task_id'] : 0;
			$ref     = isset( $item['ref'] ) && is_string( $item['ref'] ) ? $item['ref'] : '';
			if ( $task_id > 0 && isset( $campaign_of[ $task_id ] ) ) {
				$wanted[ $key ] = $campaign_of[ $task_id ];
			} elseif ( 0 === $task_id && 1 === preg_match( '/^CPN-(\d+)$/', $ref, $match ) ) {
				$wanted[ $key ] = (int) $match[1];
			}
		}

		$summaries = array();
		foreach ( $this->campaigns->get_many( array_values( array_unique( $wanted ) ) ) as $campaign ) {
			if ( current_user_can( 'eorb_view_campaign', $campaign->id ) ) {
				$summaries[ $campaign->id ] = self::summary( $campaign );
			}
		}

		foreach ( $items as $key => $item ) {
			if ( is_array( $item ) ) {
				$item['campaign'] = isset( $wanted[ $key ] ) ? ( $summaries[ $wanted[ $key ] ] ?? null ) : null;
				$items[ $key ]    = $item;
			}
		}

		return $items;
	}

	/**
	 * `{id, ref, title, color, url}` of a campaign.
	 *
	 * @param Campaign $campaign Campaign.
	 * @return array<string, mixed>
	 */
	public static function summary( Campaign $campaign ): array {
		return array(
			'id'    => $campaign->id,
			'ref'   => $campaign->ref(),
			'title' => $campaign->title,
			'color' => $campaign->color,
			'url'   => Url::admin( 'eorb-campaigns', array( 'campaign' => $campaign->id ) ),
		);
	}

	/**
	 * Linked campaign IDs of a task (cached for the request).
	 *
	 * @param int $task_id Task ID.
	 * @return list<int>
	 */
	private function linked_of( int $task_id ): array {
		if ( ! isset( $this->linked[ $task_id ] ) && ReadMemo::active() ) {
			// A task list: read the linked campaigns of every task on it at once. Kept in
			// ReadMemo, so any write in the request forgets them.
			$key = 'task_campaigns:linked:' . $task_id;
			if ( ! ReadMemo::has( $key ) ) {
				$ids   = array_values( array_unique( array_merge( ReadMemo::hinted( 'tasks' ), array( $task_id ) ) ) );
				$found = array();
				foreach ( array_chunk( $ids, 500 ) as $chunk ) {
					$found += $this->campaigns->linked_ids( $chunk );
				}
				foreach ( $ids as $id ) {
					ReadMemo::put( 'task_campaigns:linked:' . $id, $found[ $id ] ?? array() );
				}
			}

			return ReadMemo::remember( $key, fn(): array => $this->campaigns->linked_ids( array( $task_id ) )[ $task_id ] ?? array() );
		}

		if ( ! isset( $this->linked[ $task_id ] ) ) {
			$this->linked[ $task_id ] = $this->campaigns->linked_ids( array( $task_id ) )[ $task_id ] ?? array();
		}

		return $this->linked[ $task_id ];
	}

	/**
	 * Whether a campaign is live and visible to the current user.
	 *
	 * @param int $id Campaign ID.
	 */
	private function is_usable( int $id ): bool {
		return null !== $this->campaigns->get( $id ) && current_user_can( 'eorb_view_campaign', $id );
	}

	/**
	 * `POST /tasks` or `PATCH /tasks/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function is_task_write( WP_REST_Request $request ): bool {
		$route  = untrailingslashit( $request->get_route() );
		$method = $request->get_method();

		if ( '/editorialorbit/v1/tasks' === $route ) {
			return 'POST' === $method;
		}

		return 'PATCH' === $method && 1 === preg_match( '#^/editorialorbit/v1/tasks/\d+$#', $route );
	}
}
