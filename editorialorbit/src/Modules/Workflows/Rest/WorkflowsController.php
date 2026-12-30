<?php
/**
 * `GET|POST /workflows`, `GET|PUT|PATCH|DELETE /workflows/{id}` and
 * `POST /workflows/{id}/duplicate` (rest-api.md §4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rest;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Modules\Workflows\Runs\RunRepository;
use EditorialOrbit\Modules\Workflows\Runs\WorkflowService;
use EditorialOrbit\Modules\Workflows\Settings\WorkflowsTab;
use EditorialOrbit\Modules\Workflows\Templates\DefaultWorkflowInstaller;
use EditorialOrbit\Modules\Workflows\Templates\Step;
use EditorialOrbit\Modules\Workflows\Templates\StepActions;
use EditorialOrbit\Modules\Workflows\Templates\Workflow;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use InvalidArgumentException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; screens escape them where they show them.

/**
 * Sets of steps for Settings › Steps (SCR-SET-02; EO-SET-005, EO-WF-001; M1-T40).
 *
 * Sets of steps can be created, duplicated, turned off, made the default and deleted; every
 * save publishes a new version (versions are immutable, R79). The builder (M1-T41) brings the
 * full step editor and its validator.
 */
final class WorkflowsController extends RestController {

	/**
	 * Most people, teams or roles on one step.
	 */
	private const MAX_ASSIGNEES = 20;

	/**
	 * Longest escalation delay, in days (EO-WF-013).
	 */
	public const MAX_ESCALATION_DAYS = 30;

	/**
	 * Workflow storage.
	 *
	 * @var WorkflowRepository
	 */
	private WorkflowRepository $workflows;

	/**
	 * Workflow service (versions, default).
	 *
	 * @var WorkflowService
	 */
	private WorkflowService $service;

	/**
	 * Runs, for "tasks in progress".
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Gated post types.
	 *
	 * @var PostLinker
	 */
	private PostLinker $linker;

	/**
	 * Settings storage, for `default_workflow_id`.
	 *
	 * @var SettingsRepository|null
	 */
	private ?SettingsRepository $settings;

	/**
	 * Teams, for team assignees.
	 *
	 * @var TeamRepository|null
	 */
	private ?TeamRepository $teams;

	/**
	 * Activity log.
	 *
	 * @var ActivityLogger|null
	 */
	private ?ActivityLogger $activity;

	/**
	 * Checklist rules, to check `settings.checklist` (EO-WF-015).
	 *
	 * @var ChecklistRegistry|null
	 */
	private ?ChecklistRegistry $checklist;

	/**
	 * Build the controller.
	 *
	 * @param WorkflowRepository      $workflows Workflow storage.
	 * @param WorkflowService         $service   Workflow service.
	 * @param RunRepository           $runs      Runs.
	 * @param PostLinker              $linker    Gated post types.
	 * @param SettingsRepository|null $settings  Settings storage.
	 * @param TeamRepository|null     $teams     Teams.
	 * @param ActivityLogger|null     $activity  Activity log.
	 * @param ChecklistRegistry|null  $checklist Checklist rules.
	 */
	public function __construct(
		WorkflowRepository $workflows,
		WorkflowService $service,
		RunRepository $runs,
		PostLinker $linker,
		?SettingsRepository $settings = null,
		?TeamRepository $teams = null,
		?ActivityLogger $activity = null,
		?ChecklistRegistry $checklist = null
	) {
		parent::__construct();
		$this->rest_base = 'workflows';
		$this->workflows = $workflows;
		$this->service   = $service;
		$this->runs      = $runs;
		$this->linker    = $linker;
		$this->settings  = $settings;
		$this->teams     = $teams;
		$this->activity  = $activity;
		$this->checklist = $checklist;
	}

	/**
	 * Register the routes. Bodies are checked in the callbacks, after the permission check,
	 * so a signed-out request gets 401 first.
	 */
	public function register_routes(): void {
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/workflows',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'active' => array(
							'type'              => 'boolean',
							'required'          => false,
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/workflows/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
					'args'                => $id_arg + array(
						'version' => array(
							'type'              => 'integer',
							'required'          => false,
							'minimum'           => 1,
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'patch_item' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/workflows/(?P<id>\d+)/duplicate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'duplicate_item' ),
					'permission_callback' => array( $this, 'manage_permissions_check' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * `eorb_view_plan`: the list feeds pickers too (rest-api.md §4).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		unset( $request );

		return $this->authorize( 'eorb_view_plan' );
	}

	/**
	 * `eorb_manage_workflows`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function manage_permissions_check( $request ) {
		unset( $request );

		return $this->authorize( 'eorb_manage_workflows' );
	}

	/**
	 * `GET /workflows`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$active      = $request->get_param( 'active' );
		$active_only = true === $active || 'true' === $active || '1' === $active || 1 === $active;

		return $this->respond(
			function () use ( $active_only ): array {
				$this->service->default_workflow_id(); // Installs the built-in set when it's missing (EO-WF-001).
				$post_types = $this->post_types_by_workflow();

				return array_map(
					fn( Workflow $workflow ): array => $this->summary( $workflow, $post_types ),
					$this->workflows->all( $active_only )
				);
			}
		);
	}

	/**
	 * `GET /workflows/{id}`: the current version, or `version`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$workflow = $this->workflows->find( (int) $request->get_param( 'id' ) );
		if ( null === $workflow ) {
			return $this->not_found();
		}

		$version_id = $workflow->current_version_id;
		$number     = (int) $request->get_param( 'version' );
		if ( $number > 0 && $number !== $workflow->current_version ) {
			$version_id = $this->workflows->version_id( $workflow->id, $number );
			if ( null === $version_id ) {
				return $this->not_found();
			}
		}

		return rest_ensure_response( $this->detail( $workflow, $version_id ) );
	}

	/**
	 * `POST /workflows`: a new set of steps. A new set starts with Draft and Approval
	 * when no steps are sent (SCR-SET-02).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$name  = $this->clean_name( $request->get_param( 'name' ) );
				$steps = $request->get_param( 'steps' );
				$steps = null === $steps ? DefaultWorkflowInstaller::default_steps() : $this->clean_steps( $steps );

				// Validate before anything is written, so a refused set leaves no row behind.
				$code = $this->service->engine()->validate( $steps );
				if ( null !== $code ) {
					throw new RestError( $code, __( 'A set of steps needs one approval step.', 'editorialorbit' ), 400 );
				}

				$settings = $this->clean_settings( $request->get_param( 'settings' ), DefaultWorkflowInstaller::default_settings() );
				$id       = $this->workflows->insert_workflow( $name, false, false, get_current_user_id() );
				$this->service->publish_version( $id, $steps, $name, $settings, false );

				$response = rest_ensure_response( $this->detail_by_id( $id ) );
				$response->set_status( 201 );

				return $response;
			}
		);
	}

	/**
	 * `PUT /workflows/{id}`: save as a new version (EO-WF-001).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$workflow = $this->workflows->find( (int) $request->get_param( 'id' ) );
		if ( null === $workflow || null === $workflow->current_version_id ) {
			return $this->not_found();
		}
		$version_id = $workflow->current_version_id;

		return $this->respond(
			function () use ( $request, $workflow, $version_id ): array {
				$name    = null === $request->get_param( 'name' ) ? $workflow->name : $this->clean_name( $request->get_param( 'name' ) );
				$current = array_map( static fn( Step $step ): array => $step->to_definition(), $this->workflows->steps( $version_id ) );
				$sent    = $request->get_param( 'steps' );
				$steps   = $current;

				if ( null !== $sent ) {
					$steps = $this->clean_steps( $sent );
				}

				// "Re-approve after edits" and business days are per version (R18, EO-WF-009).
				$before   = $this->workflows->version_settings( $version_id );
				$settings = $this->clean_settings( $request->get_param( 'settings' ), $before );
				$apply    = in_array( $request->get_param( 'apply_to_in_flight' ), array( true, 'true', '1', 1 ), true );

				if ( $name !== $workflow->name || $steps !== $current || $settings !== $before ) {
					$this->service->publish_version( $workflow->id, $steps, $name, $settings, true, $apply );
				}

				// The multi-step engine moves the running tasks after this (EO-WF-009) and fills in `migrated_runs`.
				return $this->detail_by_id( $workflow->id ) + array( 'migrated_runs' => 0 );
			}
		);
	}

	/**
	 * `PATCH /workflows/{id}`: turn a set on or off, or make it the default.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function patch_item( $request ) {
		$workflow = $this->workflows->find( (int) $request->get_param( 'id' ) );
		if ( null === $workflow ) {
			return $this->not_found();
		}
		$active  = $request->get_param( 'is_active' );
		$default = $request->get_param( 'is_default' );
		$errors  = array();
		if ( null !== $active && ! is_bool( $active ) ) {
			$errors['is_active'] = __( 'Choose on or off.', 'editorialorbit' );
		}
		if ( null !== $default && ! is_bool( $default ) ) {
			$errors['is_default'] = __( 'Choose on or off.', 'editorialorbit' );
		}
		if ( array() !== $errors ) {
			return $this->invalid_params( $errors );
		}

		$is_default = $this->service->default_workflow_id() === $workflow->id;
		$will_be_on = null === $active ? $workflow->is_active : $active;

		if ( ( false === $active && $is_default ) || ( false === $default && $is_default ) ) {
			return $this->error(
				'eorb_last_default',
				__( 'This is the default set of steps. Make another set the default first.', 'editorialorbit' ),
				409
			);
		}
		if ( true === $default && ! $will_be_on ) {
			return $this->invalid_params( array( 'is_default' => __( 'Turn this set of steps on before making it the default.', 'editorialorbit' ) ) );
		}

		return $this->respond(
			function () use ( $workflow, $active, $default ): array {
				if ( null !== $active && $active !== $workflow->is_active ) {
					$this->workflows->update_flags( $workflow->id, array( 'is_active' => $active ) );
					if ( false === $active ) {
						$this->activity?->log( 'workflow.deactivated', 'workflow', $workflow->id, array( 'meta' => array( 'name' => $workflow->name ) ) );
					}
				}
				if ( true === $default ) {
					$this->workflows->make_default( $workflow->id );
					$this->remember_default( $workflow->id );
				}

				return $this->detail_by_id( $workflow->id );
			}
		);
	}

	/**
	 * `DELETE /workflows/{id}`: only a set that no task is using.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$workflow = $this->workflows->find( (int) $request->get_param( 'id' ) );
		if ( null === $workflow ) {
			return $this->not_found();
		}
		if ( $workflow->is_builtin ) {
			return $this->error( 'eorb_workflow_builtin', __( 'The built-in set of steps can’t be deleted. Turn it off instead.', 'editorialorbit' ), 409 );
		}

		$in_flight = count( $this->runs->active_for_workflow( $workflow->id ) );
		if ( $in_flight > 0 ) {
			return $this->error(
				'eorb_workflow_in_use',
				sprintf(
					/* translators: %d: number of tasks in progress. */
					_n(
						'This set of steps has %d task in progress. Turn it off instead.',
						'This set of steps has %d tasks in progress. Turn it off instead.',
						$in_flight,
						'editorialorbit'
					),
					$in_flight
				),
				409,
				array( 'in_flight' => $in_flight )
			);
		}
		if ( $this->service->default_workflow_id() === $workflow->id ) {
			return $this->error( 'eorb_last_default', __( 'This is the default set of steps. Make another set the default first.', 'editorialorbit' ), 409 );
		}

		return $this->respond(
			function () use ( $workflow ): array {
				$this->workflows->soft_delete( $workflow->id );

				return array( 'deleted' => true );
			}
		);
	}

	/**
	 * `POST /workflows/{id}/duplicate`: a copy named "{name} (copy)" unless `name` is sent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function duplicate_item( $request ) {
		$workflow = $this->workflows->find( (int) $request->get_param( 'id' ) );
		if ( null === $workflow || null === $workflow->current_version_id ) {
			return $this->not_found();
		}
		$version_id = $workflow->current_version_id;

		return $this->respond(
			function () use ( $request, $workflow, $version_id ): WP_REST_Response {
				$name = null === $request->get_param( 'name' )
					/* translators: %s: name of the set of steps that was copied. */
					? mb_substr( sprintf( __( '%s (copy)', 'editorialorbit' ), $workflow->name ), 0, 100 )
					: $this->clean_name( $request->get_param( 'name' ) );

				$steps = array_map( static fn( Step $step ): array => $step->to_definition(), $this->workflows->steps( $version_id ) );
				$id    = $this->workflows->insert_workflow( $name, false, false, get_current_user_id() );
				$this->service->publish_version( $id, $steps, $name, $this->workflows->version_settings( $version_id ), false );

				$response = rest_ensure_response( $this->detail_by_id( $id ) );
				$response->set_status( 201 );

				return $response;
			}
		);
	}

	/**
	 * A list row.
	 *
	 * @param Workflow                 $workflow   The workflow.
	 * @param array<int, list<string>> $post_types Post types by workflow ID.
	 * @return array<string, mixed>
	 */
	private function summary( Workflow $workflow, array $post_types ): array {
		$steps = null === $workflow->current_version_id ? array() : $this->workflows->steps( $workflow->current_version_id );

		return array(
			'id'          => $workflow->id,
			'name'        => $workflow->name,
			'version'     => $workflow->current_version,
			'is_default'  => $workflow->is_default,
			'is_active'   => $workflow->is_active,
			'is_builtin'  => $workflow->is_builtin,
			'steps_count' => count( $steps ),
			'post_types'  => $post_types[ $workflow->id ] ?? array(),
			'in_flight'   => count( $this->runs->active_for_workflow( $workflow->id ) ),
		);
	}

	/**
	 * The detail body of a workflow by ID.
	 *
	 * @param int $id Workflow ID.
	 * @return array<string, mixed>
	 * @throws RestError `404 eorb_not_found` when it's gone.
	 */
	private function detail_by_id( int $id ): array {
		$workflow = $this->workflows->find( $id );
		if ( null === $workflow ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		return $this->detail( $workflow, $workflow->current_version_id );
	}

	/**
	 * The detail body (rest-api.md §4 `GET /workflows/{id}`), plus `is_builtin`, `post_types`
	 * and `in_flight` for the Settings screen, and each assignee's display `name`.
	 *
	 * @param Workflow $workflow   The workflow.
	 * @param int|null $version_id Version row to show.
	 * @return array<string, mixed>
	 */
	private function detail( Workflow $workflow, ?int $version_id ): array {
		$version  = null === $version_id ? null : $this->workflows->version( $version_id );
		$settings = null === $version_id ? DefaultWorkflowInstaller::default_settings() : $this->workflows->version_settings( $version_id );
		$steps    = null === $version_id ? array() : $this->workflows->steps( $version_id );
		$types    = $this->post_types_by_workflow();

		return array(
			'id'          => $workflow->id,
			'name'        => null === $version ? $workflow->name : $version['name'],
			'description' => null === $version ? '' : $version['description'],
			'version'     => null === $version ? $workflow->current_version : $version['version'],
			'is_default'  => $workflow->is_default,
			'is_active'   => $workflow->is_active,
			'is_builtin'  => $workflow->is_builtin,
			'post_types'  => $types[ $workflow->id ] ?? array(),
			'in_flight'   => count( $this->runs->active_for_workflow( $workflow->id ) ),
			'settings'    => array(
				'reset_approval_on_edit' => (bool) ( $settings['reset_approval_on_edit'] ?? true ),
				'business_days'          => (bool) ( $settings['business_days'] ?? false ),
				'checklist'              => is_array( $settings['checklist'] ?? null ) ? array_values( $settings['checklist'] ) : array(),
			),
			'steps'       => array_map( fn( Step $step ): array => $this->step_body( $step ), $steps ),
		);
	}

	/**
	 * One step in a response.
	 *
	 * @param Step $step The step.
	 * @return array<string, mixed>
	 */
	private function step_body( Step $step ): array {
		return array(
			'id'                     => $step->id,
			'step_key'               => $step->step_key,
			'name'                   => $step->name,
			'description'            => $step->description,
			'assignees'              => array_map( fn( array $assignee ): array => $this->named( $assignee ), $step->assignees ),
			'assignee_locked'        => $step->assignee_locked,
			'actions'                => array_values( $step->actions ),
			'required_fields'        => array() === $step->required_fields ? (object) array() : $step->required_fields,
			'is_approval'            => $step->is_approval,
			'due_offset_days'        => $step->due_offset_days,
			'due_mode'               => $step->due_mode,
			'escalation_delay_days'  => $step->escalation_delay_days,
			'escalate_to'            => array_map( fn( array $assignee ): array => $this->named( $assignee ), $step->escalate_to ),
			'require_skip_comment'   => $step->require_skip_comment,
			// Several reviewers (EO-WF-036): null keeps the single `assignees` entry.
			'reviewers'              => $step->has_reviewers() ? array_map( fn( array $reviewer ): array => array_merge( $reviewer, array( 'assignee' => $this->named( is_array( $reviewer['assignee'] ?? null ) ? $reviewer['assignee'] : array() ) ) ), (array) $step->reviewers ) : null,
			'review_mode'            => $step->review_mode,
			'min_distinct_approvers' => $step->min_distinct_approvers,
			// The step's "Only when…" rule (EO-WF-037), null = always runs.
			'condition'              => $step->condition,
		);
	}

	/**
	 * An assignee with its display name.
	 *
	 * @param array<string, mixed> $assignee `{type, value?}`.
	 * @return array<string, mixed>
	 */
	private function named( array $assignee ): array {
		$type  = (string) ( $assignee['type'] ?? '' );
		$value = $assignee['value'] ?? null;
		$name  = '';

		if ( 'author' === $type ) {
			$name = __( 'The task’s author', 'editorialorbit' );
		} elseif ( 'user' === $type && is_numeric( $value ) ) {
			$user = get_userdata( (int) $value );
			$name = false === $user ? __( 'Deleted user', 'editorialorbit' ) : $user->display_name;
		} elseif ( 'team' === $type && is_numeric( $value ) ) {
			$team = $this->teams?->find( (int) $value );
			$name = null === $team ? __( 'Deleted team', 'editorialorbit' ) : $team->name;
		} elseif ( 'role' === $type && is_string( $value ) ) {
			$names = wp_roles()->role_names;
			$name  = isset( $names[ $value ] ) ? translate_user_role( $names[ $value ] ) : $value;
		}

		$clean = array( 'type' => $type );
		if ( null !== $value ) {
			$clean['value'] = 'role' === $type ? (string) $value : (int) $value;
		}
		$clean['name'] = $name;

		return $clean;
	}

	/**
	 * Step definitions from a request body. The module's builder validator (M1-T41) has already
	 * checked the body and answered with per-step errors; the engine checks the set again when
	 * the version is published.
	 *
	 * @param mixed $sent Submitted steps.
	 * @return list<array<string, mixed>>
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function clean_steps( $sent ): array {
		if ( ! is_array( $sent ) || ! array_is_list( $sent ) || array() === $sent ) {
			throw $this->invalid( 'steps', __( 'Send the steps as a list.', 'editorialorbit' ) );
		}

		$steps = array();
		$keys  = array();
		foreach ( $sent as $step ) {
			if ( ! is_array( $step ) ) {
				throw $this->invalid( 'steps', __( 'Send the steps as a list.', 'editorialorbit' ) );
			}
			$name = trim( sanitize_text_field( (string) ( $step['name'] ?? '' ) ) );
			if ( '' === $name || mb_strlen( $name ) > 100 ) {
				throw $this->invalid( 'steps', __( 'Give each step a name of up to 100 characters.', 'editorialorbit' ) );
			}
			$key = isset( $step['step_key'] ) ? sanitize_key( (string) $step['step_key'] ) : '';
			$key = '' === $key ? sanitize_key( str_replace( ' ', '_', remove_accents( $name ) ) ) : $key;
			$key = substr( '' === $key ? 'step' : $key, 0, 40 );
			$key = isset( $keys[ $key ] ) ? substr( $key, 0, 36 ) . '_' . count( $keys ) : $key;

			$keys[ $key ] = true;
			$is_approval  = ! empty( $step['is_approval'] );
			$steps[]      = array(
				'step_key'               => $key,
				'name'                   => $name,
				'description'            => sanitize_textarea_field( (string) ( $step['description'] ?? '' ) ),
				'assignees'              => $this->clean_assignees( $step['assignees'] ?? array(), $is_approval ),
				'assignee_locked'        => ! empty( $step['assignee_locked'] ),
				'actions'                => StepActions::clean( $step['actions'] ?? array() ),
				'required_fields'        => is_array( $step['required_fields'] ?? null ) ? $step['required_fields'] : array(),
				'is_approval'            => $is_approval,
				'due_offset_days'        => isset( $step['due_offset_days'] ) && is_numeric( $step['due_offset_days'] ) ? max( 0, min( 365, (int) $step['due_offset_days'] ) ) : null,
				'due_mode'               => 'before_planned' === ( $step['due_mode'] ?? '' ) ? 'before_planned' : 'after_start',
				'require_skip_comment'   => ! empty( $step['require_skip_comment'] ),
				'escalate_to'            => $this->clean_escalate_to( $step['escalate_to'] ?? array() ),
				'escalation_delay_days'  => isset( $step['escalation_delay_days'] ) && is_numeric( $step['escalation_delay_days'] ) ? max( 0, min( self::MAX_ESCALATION_DAYS, (int) $step['escalation_delay_days'] ) ) : 1,
				'reviewers'              => $is_approval ? $this->clean_reviewers( $step['reviewers'] ?? null ) : null,
				'review_mode'            => 'any' === ( $step['review_mode'] ?? '' ) ? 'any' : 'all',
				'min_distinct_approvers' => 2 === (int) ( $step['min_distinct_approvers'] ?? 1 ) ? 2 : 1,
				// The module's builder validator has normalised the rule (EO-WF-037); stored as `run_condition`.
				'condition'              => is_array( $step['condition'] ?? null ) && array() !== $step['condition'] ? $step['condition'] : null,
			);
		}

		return $steps;
	}

	/**
	 * An approval step's reviewer rows (EO-WF-036), as the module's builder validator normalised
	 * them: `{key, name, assignee, condition}`, each assignee one that can approve. Null or an
	 * empty list keeps the single `assignees` entry.
	 *
	 * @param mixed $value Submitted `reviewers`.
	 * @return list<array<string, mixed>>|null
	 * @throws RestError `400 rest_invalid_param` with `data.params.reviewers`.
	 */
	private function clean_reviewers( $value ): ?array {
		if ( null === $value || array() === $value ) {
			return null;
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw $this->invalid( 'reviewers', __( 'Send the reviewers as a list.', 'editorialorbit' ) );
		}

		$clean = array();
		foreach ( $value as $reviewer ) {
			$key = is_array( $reviewer ) ? sanitize_key( (string) ( $reviewer['key'] ?? '' ) ) : '';
			if ( '' === $key ) {
				throw $this->invalid( 'reviewers', __( 'Give each reviewer a name.', 'editorialorbit' ) );
			}
			try {
				$assignee = $this->clean_assignee( $reviewer['assignee'] ?? null, true );
			} catch ( RestError $error ) {
				throw $this->invalid( 'reviewers', $error->getMessage() );
			}
			$clean[] = array(
				'key'       => substr( $key, 0, 64 ),
				'name'      => mb_substr( trim( sanitize_text_field( (string) ( $reviewer['name'] ?? '' ) ) ), 0, 100 ),
				'assignee'  => $assignee,
				'condition' => is_array( $reviewer['condition'] ?? null ) ? $reviewer['condition'] : null,
			);
		}

		return $clean;
	}

	/**
	 * Who hears when a step is overdue past its escalation delay (EO-WF-013): people and teams
	 * only, no repeats, up to MAX_ASSIGNEES. An empty list turns escalation off.
	 *
	 * @param mixed $value Submitted list.
	 * @return list<array<string, mixed>>
	 * @throws RestError `400 rest_invalid_param` with `data.params.escalate_to`.
	 */
	private function clean_escalate_to( $value ): array {
		if ( null === $value ) {
			return array();
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_ASSIGNEES ) {
			throw $this->invalid( 'escalate_to', __( 'Choose up to 20 people or teams to tell.', 'editorialorbit' ) );
		}

		$clean = array();
		foreach ( $value as $entry ) {
			$type = is_array( $entry ) ? ( $entry['type'] ?? '' ) : '';
			if ( 'user' !== $type && 'team' !== $type ) {
				throw $this->invalid( 'escalate_to', __( 'Choose a person or a team to tell.', 'editorialorbit' ) );
			}
			try {
				$entry = $this->clean_assignee( $entry, false );
			} catch ( RestError $error ) {
				throw $this->invalid( 'escalate_to', $error->getMessage() );
			}
			$clean[ $entry['type'] . ':' . ( $entry['value'] ?? '' ) ] = $entry;
		}

		return array_values( $clean );
	}

	/**
	 * A step's assignee list: `author`, `user`, `team` or `role` entries. On an approval step
	 * every person must be able to approve, the task author isn't allowed (WF rule 6) and the
	 * list can't be empty.
	 *
	 * @param mixed $value       Submitted list.
	 * @param bool  $is_approval Whether the step is an approval step.
	 * @return list<array<string, mixed>>
	 * @throws RestError `400 rest_invalid_param` with `data.params.assignees`.
	 */
	private function clean_assignees( $value, bool $is_approval ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw $this->invalid( 'assignees', __( 'Send the people as a list.', 'editorialorbit' ) );
		}
		if ( count( $value ) > self::MAX_ASSIGNEES ) {
			/* translators: %d: most people, teams or roles on one step. */
			throw $this->invalid( 'assignees', sprintf( __( 'Add up to %d people, teams or roles.', 'editorialorbit' ), self::MAX_ASSIGNEES ) );
		}

		$clean = array();
		$seen  = array();
		foreach ( $value as $assignee ) {
			$entry = $this->clean_assignee( $assignee, $is_approval );
			$key   = $entry['type'] . ':' . ( $entry['value'] ?? '' );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$clean[]      = $entry;
			}
		}

		if ( $is_approval && array() === $clean ) {
			throw $this->invalid( 'assignees', __( 'Choose who approves.', 'editorialorbit' ) );
		}

		return $clean;
	}

	/**
	 * One assignee.
	 *
	 * @param mixed $assignee    Submitted entry.
	 * @param bool  $is_approval Whether the step is an approval step.
	 * @return array{type: string, value?: int|string}
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function clean_assignee( $assignee, bool $is_approval ): array {
		$type  = is_array( $assignee ) && isset( $assignee['type'] ) && is_string( $assignee['type'] ) ? $assignee['type'] : '';
		$value = is_array( $assignee ) ? ( $assignee['value'] ?? null ) : null;

		switch ( $type ) {
			case 'author':
				if ( $is_approval ) {
					throw $this->invalid( 'assignees', __( 'People can’t approve their own task. Choose someone else.', 'editorialorbit' ) );
				}
				return array( 'type' => 'author' );

			case 'user':
				$user = is_numeric( $value ) ? get_userdata( (int) $value ) : false;
				if ( false === $user ) {
					throw $this->invalid( 'assignees', __( 'Choose people who have an account on this site.', 'editorialorbit' ) );
				}
				if ( $is_approval && ! user_can( $user, 'eorb_approve' ) ) {
					/* translators: %s: person's name. */
					throw $this->invalid( 'assignees', sprintf( __( '%s can’t approve tasks. Give them the Approver role first.', 'editorialorbit' ), $user->display_name ) );
				}
				return array(
					'type'  => 'user',
					'value' => $user->ID,
				);

			case 'team':
				$team = is_numeric( $value ) ? $this->teams?->find( (int) $value ) : null;
				if ( null === $team ) {
					throw $this->invalid( 'assignees', __( 'Choose a team that exists.', 'editorialorbit' ) );
				}
				return array(
					'type'  => 'team',
					'value' => $team->id,
				);

			case 'role':
				$role = is_string( $value ) ? get_role( $value ) : null;
				if ( null === $role || ( $is_approval && ! $role->has_cap( 'eorb_approve' ) ) ) {
					throw $this->invalid( 'assignees', __( 'Choose a role whose people can approve tasks.', 'editorialorbit' ) );
				}
				return array(
					'type'  => 'role',
					'value' => $role->name,
				);
		}

		throw $this->invalid( 'assignees', __( 'Choose a person, a team or the Approver role.', 'editorialorbit' ) );
	}

	/**
	 * A version's settings from a body. `reset_approval_on_edit` ("Re-approve after edits",
	 * R18), `business_days` and the `checklist` rules (EO-WF-015, checked by ChecklistRegistry)
	 * may change; a body without `checklist` keeps the current rules. Core keeps every setting as
	 * it is (R18: Free always resets).
	 *
	 * @param mixed                $sent    Submitted `settings`, or null.
	 * @param array<string, mixed> $current The version's settings now.
	 * @return array<string, mixed>
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function clean_settings( $sent, array $current ): array {
		if ( null === $sent ) {
			return $current;
		}
		if ( ! is_array( $sent ) ) {
			throw $this->invalid( 'settings', __( 'Send the settings as an object.', 'editorialorbit' ) );
		}

		$settings = $current;
		$defaults = DefaultWorkflowInstaller::default_settings();
		foreach ( array( 'reset_approval_on_edit', 'business_days' ) as $key ) {
			if ( ! array_key_exists( $key, $sent ) ) {
				continue;
			}
			if ( ! is_bool( $sent[ $key ] ) ) {
				throw $this->invalid( 'settings', __( 'Choose on or off.', 'editorialorbit' ) );
			}
			// An unchanged value (stored or default) doesn't make a new version.
			if ( (bool) ( $current[ $key ] ?? $defaults[ $key ] ?? false ) !== $sent[ $key ] ) {
				$settings[ $key ] = $sent[ $key ];
			}
		}

		if ( array_key_exists( 'checklist', $sent ) && null !== $this->checklist ) {
			try {
				$rules = $this->checklist->clean( $sent['checklist'] );
			} catch ( InvalidArgumentException $error ) {
				throw $this->invalid( 'checklist', $error->getMessage() );
			}
			$before = is_array( $current['checklist'] ?? null ) ? array_values( $current['checklist'] ) : array();
			// An unchanged list doesn't make a new version.
			if ( $rules !== $before ) {
				$settings['checklist'] = $rules;
			}
		}

		return $settings;
	}

	/**
	 * A set name: 1–100 characters on one line.
	 *
	 * @param mixed $value Submitted name.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function clean_name( $value ): string {
		$name = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
		if ( '' === $name || mb_strlen( $name ) > 100 ) {
			throw $this->invalid( 'name', __( 'Use 1 to 100 characters.', 'editorialorbit' ) );
		}

		return $name;
	}

	/**
	 * Gated post types grouped by the set of steps a new task of that type gets: the
	 * per-type choice (`post_type_workflows`) or the default.
	 *
	 * @return array<int, list<string>>
	 */
	private function post_types_by_workflow(): array {
		$settings = get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array() );
		$map      = is_array( $settings ) && is_array( $settings['post_type_workflows'] ?? null ) ? $settings['post_type_workflows'] : array();
		$default  = $this->service->default_workflow_id();

		$grouped = array();
		foreach ( $this->linker->gated_post_types() as $type ) {
			$id               = isset( $map[ $type ] ) && is_numeric( $map[ $type ] ) ? (int) $map[ $type ] : $default;
			$grouped[ $id ][] = $type;
		}

		return $grouped;
	}

	/**
	 * Store the new default in `eorb_settings_workflows.default_workflow_id`.
	 *
	 * @param int $id Workflow ID.
	 */
	private function remember_default( int $id ): void {
		if ( null !== $this->settings ) {
			$this->settings->save( WorkflowsTab::KEY, array( 'default_workflow_id' => $id ), get_current_user_id() );
			return;
		}

		$settings                        = get_option( DefaultWorkflowInstaller::SETTINGS_OPTION, array() );
		$settings                        = is_array( $settings ) ? $settings : array();
		$settings['default_workflow_id'] = $id;
		update_option( DefaultWorkflowInstaller::SETTINGS_OPTION, $settings );
	}

	/**
	 * A `400 rest_invalid_param` to throw.
	 *
	 * @param string $field   Field key.
	 * @param string $message Message.
	 */
	private function invalid( string $field, string $message ): RestError {
		return new RestError(
			'rest_invalid_param',
			/* translators: %s: field name. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), $field ),
			400,
			array( 'params' => array( $field => $message ) )
		);
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
