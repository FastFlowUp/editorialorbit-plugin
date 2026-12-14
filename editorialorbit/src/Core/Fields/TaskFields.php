<?php
/**
 * Custom fields on tasks and campaigns through the free plugin's filters (EO-SET-007,
 * EO-PLAN-005, EO-PLAN-007, EO-WF-020).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Json;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Free never imports Pro, so everything plugs in through hooks:
 *
 * - `eorb_task_rest_response`: the Task shape gains `fields` (`{key: value|null}`, the task's
 *   active fields).
 * - `eorb_task_filters`: `GET /tasks/filters` gains `fields[]`, the fields shown in Plan filters
 *   (`{key, label, type, choices[], options[]}`).
 * - `eorb_task_query_args`: `field[]=key:value` (any value of a field; a list matches one of its
 *   items) and `field[]=key:from..to` (date and number ranges) narrow `GET /tasks` to `ids`.
 * - `POST /tasks`, `PATCH /tasks/{id}`, `POST /campaigns` and `PATCH /campaigns/{id}` take
 *   `fields: {key: value}`: checked on `rest_dispatch_request` (after the route's permission
 *   check, so a bad value refuses the whole request) and written on
 *   `rest_request_after_callbacks` once the write succeeded. Campaign reads gain `fields` too.
 * - `eorb_step_required_fields`: fields required at a step that are empty become `missing[]`
 *   (`409 eorb_transition_invalid`, EO-WF-020).
 * - `eorb_task_post_linked` / `eorb_task_post_unlinked`: held values move to the post's
 *   custom fields, and back to the task when the post goes (EO-SET-019).
 */
class TaskFields {

	/**
	 * Definitions.
	 *
	 * @var FieldRepository
	 */
	private FieldRepository $fields;

	/**
	 * Values.
	 *
	 * @var FieldValues
	 */
	private FieldValues $values;

	/**
	 * Stored values (filtering).
	 *
	 * @var FieldValueRepository
	 */
	private FieldValueRepository $stored;

	/**
	 * Tasks.
	 *
	 * @var TaskRepository|null
	 */
	private ?TaskRepository $tasks;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger|null
	 */
	private ?ActivityLogger $activity;

	/**
	 * Checked writes waiting for their request to succeed, by request object ID.
	 *
	 * @var array<int, array{object_type: string, values: array<string, mixed>}>
	 */
	private array $pending = array();

	/**
	 * Build the bridge.
	 *
	 * @param FieldRepository      $fields   Definitions.
	 * @param FieldValues          $values   Values.
	 * @param FieldValueRepository $stored   Stored values.
	 * @param TaskRepository|null  $tasks    Tasks (null when Plan is off).
	 * @param ActivityLogger|null  $activity Activity log.
	 */
	public function __construct( FieldRepository $fields, FieldValues $values, FieldValueRepository $stored, ?TaskRepository $tasks = null, ?ActivityLogger $activity = null ) {
		$this->fields   = $fields;
		$this->values   = $values;
		$this->stored   = $stored;
		$this->tasks    = $tasks;
		$this->activity = $activity;
	}

	/**
	 * `eorb_task_rest_response`: add `fields`.
	 *
	 * @param mixed $data Task shape.
	 * @param mixed $task The task.
	 * @return mixed
	 */
	public function task_response( $data, $task = null ) {
		if ( ! is_array( $data ) || ! $task instanceof Task ) {
			return $data;
		}

		$data['fields'] = (object) $this->values->values_for( 'task', $task->id, $task->post_type, $task->post_id );

		return $data;
	}

	/**
	 * `eorb_task_filters`: the fields shown in Plan filters and as List columns.
	 *
	 * @param mixed $filters Filters.
	 * @return mixed
	 */
	public function task_filters( $filters ) {
		if ( ! is_array( $filters ) ) {
			return $filters;
		}

		$out = array();
		foreach ( $this->fields->all() as $field ) {
			if ( ! $field->in_plan_filters() || array() === $field->post_types ) {
				continue;
			}

			$options = array();
			if ( in_array( $field->type, array( Field::TEXT, Field::URL ), true ) ) {
				$options = $this->values->distinct( $field );
			}

			$out[] = array(
				'key'        => $field->key,
				'label'      => $field->label,
				'type'       => $field->type,
				'choices'    => $field->choices,
				'options'    => $options,
				'post_types' => $field->post_types,
			);
		}

		$filters['fields'] = $out;

		return $filters;
	}

	/**
	 * `eorb_task_query_args`: `field[]` narrows the query to `ids`. Values within one field
	 * match any; different fields must all match.
	 *
	 * @param mixed $args Arguments.
	 * @return mixed
	 */
	public function query_args( $args ) {
		if ( ! is_array( $args ) || empty( $args['field'] ) ) {
			return $args;
		}

		$specs = is_array( $args['field'] ) ? $args['field'] : explode( ',', (string) $args['field'] );
		$by    = array();
		foreach ( $specs as $spec ) {
			$parts = explode( ':', (string) $spec, 2 );
			if ( 2 !== count( $parts ) || '' === $parts[1] ) {
				continue;
			}
			$by[ $parts[0] ][] = $parts[1];
		}

		$ids = null;
		foreach ( $by as $key => $wanted ) {
			$field = $this->fields->find_by_key( (string) $key );
			if ( null === $field || ! $field->in_plan_filters() ) {
				continue;
			}

			$found = $this->values->matching_task_ids( $field, $wanted );
			$ids   = null === $ids ? $found : array_values( array_intersect( $ids, $found ) );
		}

		if ( null === $ids ) {
			return $args;
		}

		if ( isset( $args['ids'] ) && is_array( $args['ids'] ) ) {
			$ids = array_values( array_intersect( array_map( 'intval', $args['ids'] ), $ids ) );
		}
		$args['ids'] = $ids;

		return $args;
	}

	/**
	 * Filter conditions for wanted values of one field.
	 *
	 * @param Field    $field  Field.
	 * @param string[] $wanted `value` or `from..to`.
	 * @return list<array<string, string|bool>>
	 */
	public static function conditions( Field $field, array $wanted ): array {
		$out = array();
		foreach ( $wanted as $value ) {
			$value = (string) $value;
			if ( in_array( $field->type, array( Field::DATE, Field::NUMBER ), true ) && str_contains( $value, '..' ) ) {
				list( $from, $to ) = explode( '..', $value, 2 );
				$numeric           = Field::NUMBER === $field->type;
				$range             = array( 'numeric' => $numeric );
				if ( '' !== $from && ( ! $numeric || is_numeric( $from ) ) ) {
					$range['from'] = $from;
				}
				if ( '' !== $to && ( ! $numeric || is_numeric( $to ) ) ) {
					$range['to'] = $to;
				}
				if ( isset( $range['from'] ) || isset( $range['to'] ) ) {
					$out[] = $range;
				}
				continue;
			}
			if ( Field::MULTI_SELECT === $field->type ) {
				// One item of the stored JSON list, quotes included: `"EMEA"`.
				$out[] = array( 'contains' => Json::encode( $value ) );
				continue;
			}
			if ( Field::CHECKBOX === $field->type ) {
				$out[] = array( 'equals' => in_array( $value, array( '1', 'true', 'yes' ), true ) ? '1' : '0' );
				continue;
			}
			$out[] = array( 'equals' => $value );
		}

		return $out;
	}

	/**
	 * `rest_dispatch_request`: check `fields` of a task or campaign write before it runs.
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed Null, or `400 rest_invalid_param`.
	 */
	public function check_write( $result, $request ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request || ! $request->has_param( 'fields' ) ) {
			return $result;
		}

		$object_type = self::write_object( $request );
		if ( null === $object_type ) {
			return $result;
		}

		$post_type = '';
		if ( 'task' === $object_type ) {
			$post_type = $this->task_post_type( $request );
		}

		$checked = $this->values->check( $request->get_param( 'fields' ), $object_type, $post_type );
		if ( array() !== $checked['errors'] ) {
			return new WP_Error(
				'rest_invalid_param',
				/* translators: %s: comma-separated field names. */
				sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $checked['errors'] ) ) ),
				array(
					'status' => 400,
					'params' => $checked['errors'],
				)
			);
		}

		$this->pending[ spl_object_id( $request ) ] = array(
			'object_type' => $object_type,
			'values'      => $checked['values'],
		);

		return $result;
	}

	/**
	 * `rest_request_after_callbacks`: write the checked values once the task or campaign write
	 * succeeded, and add `fields` to campaign responses.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function apply_write( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $request instanceof WP_REST_Request ) {
			return $response;
		}

		$key     = spl_object_id( $request );
		$pending = $this->pending[ $key ] ?? null;
		unset( $this->pending[ $key ] );

		$campaign_read = self::is_campaign_route( $request );
		if ( null === $pending && ! $campaign_read ) {
			return $response;
		}
		if ( ! $response instanceof WP_HTTP_Response || $response->get_status() >= 300 ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || ! isset( $data['id'] ) ) {
			return $response;
		}
		$id = (int) $data['id'];

		if ( null !== $pending && 'task' === $pending['object_type'] ) {
			$task = null === $this->tasks ? null : $this->tasks->get( $id );
			if ( null !== $task ) {
				$this->save_task( $task, $pending['values'] );
				$response->set_data( $this->task_response( $data, $task ) );
			}
			return $response;
		}

		if ( null !== $pending ) {
			$this->save_campaign( $id, $pending['values'] );
		}
		$data['fields'] = (object) $this->values->values_for( 'campaign', $id );
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Write a task's values, logging `task.updated` and firing `eorb_task_updated` when
	 * something changed.
	 *
	 * @param Task                 $task   Task.
	 * @param array<string, mixed> $values Checked values by key.
	 * @return array<string, array{0: mixed, 1: mixed}> Changes.
	 */
	public function save_task( Task $task, array $values ): array {
		// The post type may have changed in the same request: keep only fields it uses.
		$values  = array_intersect_key( $values, $this->values->values_for( 'task', $task->id, $task->post_type, $task->post_id ) );
		$changes = $this->values->write( 'task', $task->id, $values, $task->post_id );
		if ( array() === $changes ) {
			return $changes;
		}

		$this->activity?->log(
			'task.updated',
			'task',
			$task->id,
			array(
				'before' => array( 'fields' => array_map( static fn( array $pair ) => $pair[0], $changes ) ),
				'after'  => array( 'fields' => array_map( static fn( array $pair ) => $pair[1], $changes ) ),
			)
		);

		$this->tasks?->forget( $task->id );
		$updated = $this->tasks?->get( $task->id ) ?? $task;

		/** This action is documented in the free plugin's TaskService::update(). */
		do_action(
			'eorb_task_updated',
			$updated,
			array(
				'fields' => array(
					array_map( static fn( array $pair ) => $pair[0], $changes ),
					array_map( static fn( array $pair ) => $pair[1], $changes ),
				),
			),
			ActivityLogger::detect_source()
		);

		return $changes;
	}

	/**
	 * Write a campaign's values, logging `campaign.updated` when something changed.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param array<string, mixed> $values      Checked values by key.
	 * @return array<string, array{0: mixed, 1: mixed}> Changes.
	 */
	public function save_campaign( int $campaign_id, array $values ): array {
		$changes = $this->values->write( 'campaign', $campaign_id, $values );
		if ( array() !== $changes ) {
			$this->activity?->log(
				'campaign.updated',
				'campaign',
				$campaign_id,
				array(
					'before' => array( 'fields' => array_map( static fn( array $pair ) => $pair[0], $changes ) ),
					'after'  => array( 'fields' => array_map( static fn( array $pair ) => $pair[1], $changes ) ),
				)
			);
		}

		return $changes;
	}

	/**
	 * `eorb_step_required_fields`: add the step's empty required fields to `missing[]`.
	 *
	 * @param mixed $required `{labels[], fields[], missing?[]}`.
	 * @param mixed $step     The step.
	 * @param mixed $task     The task.
	 * @return mixed
	 */
	public function step_required_fields( $required, $step = null, $task = null ) {
		unset( $step );
		if ( ! is_array( $required ) || ! $task instanceof Task || empty( $required['fields'] ) || ! is_array( $required['fields'] ) ) {
			return $required;
		}

		$keys    = array_values( array_map( 'strval', array_filter( $required['fields'], 'is_scalar' ) ) );
		$missing = isset( $required['missing'] ) && is_array( $required['missing'] ) ? $required['missing'] : array();
		foreach ( $this->values->missing( $keys, 'task', $task->id, $task->post_type, $task->post_id ) as $field ) {
			$missing[] = array(
				'type'  => 'field',
				'key'   => $field->key,
				'label' => $field->label,
			);
		}
		$required['missing'] = $missing;

		return $required;
	}

	/**
	 * `eorb_campaign_deleted`: its values go with it.
	 *
	 * @param mixed $campaign The campaign.
	 */
	public function campaign_deleted( $campaign ): void {
		if ( is_object( $campaign ) && isset( $campaign->id ) && is_int( $campaign->id ) ) {
			$this->stored->remove_object( 'campaign', $campaign->id );
			$this->values->forget( 'campaign', $campaign->id );
		}
	}

	/**
	 * `eorb_task_post_linked`: the task's held values become custom fields on its post
	 * (EO-SET-019).
	 *
	 * @param mixed $task    The task.
	 * @param mixed $post_id The post.
	 */
	public function post_linked( $task, $post_id ): void {
		if ( $task instanceof Task && is_numeric( $post_id ) && (int) $post_id > 0 ) {
			$this->values->move_to_post( $task->id, (int) $post_id );
		}
	}

	/**
	 * `eorb_task_post_unlinked`: keep a copy of the post's values on the task (the post keeps
	 * its custom fields).
	 *
	 * @param mixed $task    The task (already unlinked).
	 * @param mixed $post_id The post it had.
	 */
	public function post_unlinked( $task, $post_id ): void {
		if ( $task instanceof Task && is_numeric( $post_id ) && (int) $post_id > 0 ) {
			$this->values->hold_from_post( $task->id, (int) $post_id, $task->post_type );
		}
	}

	/**
	 * The post type a task write is for: the one sent, else the task's, else Posts.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function task_post_type( WP_REST_Request $request ): string {
		$sent = $request->get_param( 'post_type' );
		if ( is_string( $sent ) && '' !== $sent ) {
			return $sent;
		}

		$id   = (int) $request->get_param( 'id' );
		$task = $id > 0 && null !== $this->tasks ? $this->tasks->get( $id ) : null;

		return null === $task ? 'post' : $task->post_type;
	}

	/**
	 * `task` or `campaign` for a write that takes `fields`, else null.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function write_object( WP_REST_Request $request ): ?string {
		$route  = untrailingslashit( $request->get_route() );
		$method = $request->get_method();

		foreach ( array(
			'task'     => 'tasks',
			'campaign' => 'campaigns',
		) as $object => $base ) {
			if ( '/editorialorbit/v1/' . $base === $route && 'POST' === $method ) {
				return $object;
			}
			if ( 'PATCH' === $method && 1 === preg_match( '#^/editorialorbit/v1/' . $base . '/\d+$#', $route ) ) {
				return $object;
			}
		}

		return null;
	}

	/**
	 * `GET|POST|PATCH` of one campaign (its response gets `fields`).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function is_campaign_route( WP_REST_Request $request ): bool {
		$route  = untrailingslashit( $request->get_route() );
		$method = $request->get_method();

		if ( '/editorialorbit/v1/campaigns' === $route ) {
			return 'POST' === $method;
		}

		return in_array( $method, array( 'GET', 'PATCH' ), true ) && 1 === preg_match( '#^/editorialorbit/v1/campaigns/\d+$#', $route );
	}
}
