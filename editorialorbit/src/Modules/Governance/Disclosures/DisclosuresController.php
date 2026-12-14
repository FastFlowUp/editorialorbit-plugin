<?php
/**
 * Disclosure rules and the task's AI-use note choice (EO-SET-018, EO-AI-016).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\Disclosures;

use Closure;
use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Routes (rest-api.md §2, §8):
 * - `GET /brand-rules/disclosures` (`eorb_view_plan`; `include_counts` adds `open_tasks`,
 *   `task_id` lists only the rules that apply to that task, with `eorb_view_task` on it)
 * - `POST /brand-rules/disclosures`, `PATCH|DELETE /brand-rules/disclosures/{id}`,
 *   `PUT /brand-rules/disclosures/order` (`eorb_manage_settings`)
 * - `PUT /tasks/{id}/ai-disclosure` (`eorb_edit_task`)
 *
 * Changes are logged as `disclosure_rule.created|updated|deleted` and `ai.disclosure_changed`.
 */
final class DisclosuresController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param DisclosureRules $rules    Rules.
	 * @param AiNote          $note     AI-use note.
	 * @param ActivityLogger  $activity Activity log.
	 * @param Closure         $task     `fn( int $id ): ?Task` (fresh).
	 */
	public function __construct( private DisclosureRules $rules, private AiNote $note, private ActivityLogger $activity, private Closure $task ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/brand-rules/disclosures',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_rules' ),
					'permission_callback' => array( $this, 'can_list' ),
					'args'                => array(
						'include_counts' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'task_id'        => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_rule' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/brand-rules/disclosures/order',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'reorder' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'ids' => array(
							'type'          => 'array',
							'eorb_required' => true,
							'items'         => array( 'type' => 'integer' ),
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/brand-rules/disclosures/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_rule' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_rule' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/tasks/(?P<id>\d+)/ai-disclosure',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'set_ai_disclosure' ),
					'permission_callback' => array( $this, 'can_edit_task' ),
					'args'                => array(
						'disclosure' => array(
							'type'          => 'string',
							'eorb_required' => true,
							'enum'          => AiNote::CHOICES,
						),
					),
				),
			)
		);
	}

	/**
	 * `eorb_view_plan`, plus `eorb_view_task` on `task_id`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_list( $request ) {
		$task_id = (int) $request->get_param( 'task_id' );

		return $task_id > 0 ? $this->authorize( 'eorb_view_plan', 'eorb_view_task', $task_id ) : $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * `eorb_manage_settings`.
	 *
	 * @return true|WP_Error
	 */
	public function can_manage() {
		return $this->authorize( 'eorb_manage_settings' );
	}

	/**
	 * `eorb_edit_task` on the task.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_edit_task( $request ) {
		return $this->authorize( 'eorb_view_plan', 'eorb_edit_task', (int) $request->get_param( 'id' ) );
	}

	/**
	 * `GET /brand-rules/disclosures`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_rules( $request ) {
		$task_id = (int) $request->get_param( 'task_id' );
		if ( $task_id > 0 ) {
			$task = ( $this->task )( $task_id );
			if ( ! $task instanceof Task ) {
				return $this->not_found();
			}

			return rest_ensure_response( array_map( static fn( DisclosureRule $rule ): array => $rule->to_array(), $this->rules->matching( $task ) ) );
		}

		$counts = $request->get_param( 'include_counts' ) && current_user_can( 'eorb_manage_settings' ) ? $this->rules->open_counts() : null;
		$out    = array();
		foreach ( $this->rules->repository()->all() as $rule ) {
			$row = $rule->to_array();
			if ( null !== $counts ) {
				$row['open_tasks'] = $counts[ $rule->id ] ?? 0;
			}
			$out[] = $row;
		}

		return rest_ensure_response( $out );
	}

	/**
	 * `POST /brand-rules/disclosures` → `201`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_rule( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$clean               = $this->rules->clean( self::body( $request ), false );
				$clean['created_by'] = get_current_user_id();
				$id                  = $this->rules->repository()->insert( $clean );
				$rule                = $this->rules->repository()->find( $id );
				$this->log( 'disclosure_rule.created', $id, $clean );

				$response = new WP_REST_Response( null === $rule ? array( 'id' => $id ) : $rule->to_array() );
				$response->set_status( 201 );

				return $response;
			}
		);
	}

	/**
	 * `PATCH /brand-rules/disclosures/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_rule( $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( null === $this->rules->repository()->find( $id ) ) {
			return $this->not_found();
		}

		return $this->respond(
			function () use ( $request, $id ): array {
				$clean = $this->rules->clean( self::body( $request ), true );
				if ( array() !== $clean ) {
					$this->rules->repository()->update( $id, $clean );
					$this->log( 'disclosure_rule.updated', $id, $clean );
				}
				$rule = $this->rules->repository()->find( $id );

				return null === $rule ? array( 'id' => $id ) : $rule->to_array();
			}
		);
	}

	/**
	 * `DELETE /brand-rules/disclosures/{id}` → `{deleted: true}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_rule( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$rule = $this->rules->repository()->find( $id );
		if ( null === $rule ) {
			return $this->not_found();
		}
		$this->rules->repository()->delete( $id );
		$this->log( 'disclosure_rule.deleted', $id, array( 'name' => $rule->name ) );

		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * `PUT /brand-rules/disclosures/order` → the list.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function reorder( $request ) {
		$ids = $request->get_param( 'ids' );
		$ids = is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
		foreach ( $ids as $id ) {
			if ( null === $this->rules->repository()->find( $id ) ) {
				return $this->invalid_params( array( 'ids' => __( 'One of these rules doesn\'t exist any more. Reload the page.', 'editorialorbit' ) ) );
			}
		}
		$this->rules->repository()->reorder( $ids );

		return rest_ensure_response( array_map( static fn( DisclosureRule $rule ): array => $rule->to_array(), $this->rules->repository()->all() ) );
	}

	/**
	 * `PUT /tasks/{id}/ai-disclosure` → the task's AI-use note state.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_ai_disclosure( $request ) {
		$task = ( $this->task )( (int) $request->get_param( 'id' ) );
		if ( ! $task instanceof Task ) {
			return $this->not_found();
		}
		$choice = (string) $request->get_param( 'disclosure' );
		if ( $choice !== $task->ai_disclosure ) {
			$this->rules->repository()->set_ai_disclosure( $task->id, $choice );
			$this->activity->log(
				'ai.disclosure_changed',
				'task',
				$task->id,
				array(
					'before' => array( 'disclosure' => $task->ai_disclosure ),
					'after'  => array( 'disclosure' => $choice ),
				)
			);
			$fresh = ( $this->task )( $task->id );
			$task  = $fresh instanceof Task ? $fresh : $task;
		}

		return rest_ensure_response( $this->ai_state( $task ) );
	}

	/**
	 * The task's AI-use note state.
	 *
	 * @param Task $task Task.
	 * @return array<string, mixed>
	 */
	public function ai_state( Task $task ): array {
		return array(
			'assisted'       => $task->ai_assisted,
			'share'          => $task->ai_share,
			'disclosure'     => in_array( $task->ai_disclosure, AiNote::CHOICES, true ) ? $task->ai_disclosure : 'auto',
			'note_will_show' => $this->note->will_show( $task ),
		);
	}

	/**
	 * Log a rule change: the changed keys and the name, never the whole text.
	 *
	 * @param string               $action Action.
	 * @param int                  $id     Rule ID.
	 * @param array<string, mixed> $clean  Changed fields.
	 */
	private function log( string $action, int $id, array $clean ): void {
		$this->activity->log(
			$action,
			'disclosure_rule',
			$id,
			array(
				'meta' => array(
					'name'    => isset( $clean['name'] ) ? (string) $clean['name'] : '',
					'changed' => array_values( array_diff( array_keys( $clean ), array( 'created_by' ) ) ),
				),
			)
		);
	}

	/**
	 * The JSON body (or form params).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private static function body( $request ): array {
		$json = $request->get_json_params();

		return null === $json ? $request->get_body_params() : (array) $json; // @phpstan-ignore identical.alwaysFalse
	}
}
