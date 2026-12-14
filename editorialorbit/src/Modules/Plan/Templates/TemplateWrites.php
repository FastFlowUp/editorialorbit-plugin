<?php
/**
 * `template_id` on `POST /tasks` and `POST /campaigns` (EO-PLAN-029 AC2, rest-api.md).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Templates;

use DateTimeImmutable;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Rest\TasksController;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignService;
use EditorialOrbit\Modules\Plan\Rest\CampaignsController;
use Exception;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Both bridges run on `rest_dispatch_request`, after the route's own permission check
 * (`eorb_create_tasks`, `eorb_manage_campaigns`), so the template is checked only for someone
 * allowed to create. An unknown, hidden or wrong-type template is `400 rest_invalid_param`
 * (`params.template_id`).
 *
 * - **Tasks** (priority 1, before the other task-write checks): the skeleton fills in the
 *   fields the request left out (title, type, dates from `start_date` or the date of
 *   `planned_at`, assignee, post); the route then creates the task as usual. On
 *   `rest_request_after_callbacks` (priority 5) the task gets the template link, labels,
 *   fields (request `fields` win) and brief, and the response is rebuilt.
 * - **Campaigns** (priority 20, after the custom field check): the whole tree is created by
 *   TemplateApplier and answered here with the usual `201 Campaign` plus
 *   `template: {id, campaigns, tasks, skipped}`; request `fields` are written afterwards by
 *   the field bridge, as for any campaign.
 */
class TemplateWrites {

	/**
	 * Task templates waiting for their request to succeed, by request object ID.
	 *
	 * @var array<int, Template>
	 */
	private array $pending = array();

	/**
	 * Build the bridge.
	 *
	 * @param TemplateService     $service              Template rules.
	 * @param TemplateApplier     $applier              Creates from templates.
	 * @param TaskRepository      $tasks                Tasks.
	 * @param CampaignRepository  $campaigns            Campaigns.
	 * @param TasksController     $tasks_controller     The task REST shape.
	 * @param CampaignsController $campaigns_controller The campaign REST shape.
	 */
	public function __construct(
		private TemplateService $service,
		private TemplateApplier $applier,
		private TaskRepository $tasks,
		private CampaignRepository $campaigns,
		private TasksController $tasks_controller,
		private CampaignsController $campaigns_controller
	) {}

	/**
	 * Whether a request is `POST /tasks` or `POST /campaigns` with a `template_id`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $route   `tasks` or `campaigns`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function applies( WP_REST_Request $request, string $route ): bool {
		if ( 'POST' !== $request->get_method() || untrailingslashit( $request->get_route() ) !== '/editorialorbit/v1/' . $route ) {
			return false;
		}
		$id = $request->get_param( 'template_id' );

		return null !== $id && '' !== $id && 0 !== $id && '0' !== $id;
	}

	/**
	 * `rest_dispatch_request` p1: check a task template and fill in the request.
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function check_task_write( $result, $request ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request || ! self::applies( $request, 'tasks' ) ) {
			return $result;
		}

		$template = $this->template_for( $request->get_param( 'template_id' ), Template::TYPE_TASK );
		if ( null === $template ) {
			return self::bad_template( __( 'Choose a task template that exists.', 'editorialorbit' ) );
		}

		try {
			$start = $this->applier->start_date( array( 'start_date' => $request->get_param( 'start_date' ) ) );
		} catch ( RestError $e ) {
			return $e->to_wp_error();
		}
		if ( null === $start ) {
			$start = self::local_date( $request->get_param( 'planned_at' ) );
		}

		$campaign_title = '';
		$campaign_id    = $request->get_param( 'campaign_id' );
		if ( is_numeric( $campaign_id ) && (int) $campaign_id > 0 ) {
			$campaign_title = $this->campaigns->get( (int) $campaign_id )?->title ?? '';
		}

		$present = array();
		foreach ( array( 'title', 'post_type', 'planned_at', 'planned_all_day', 'due_at', 'assignee_id', 'create_post' ) as $key ) {
			if ( $request->has_param( $key ) && null !== $request->get_param( $key ) && '' !== $request->get_param( $key ) ) {
				$present[ $key ] = true;
			}
		}
		foreach ( $this->applier->task_defaults( $template, $present, $start, $campaign_title ) as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$skeleton = is_array( $template->payload['task'] ?? null ) ? $template->payload['task'] : array();
		TemplateApplier::set_workflow_override( isset( $skeleton['workflow_id'] ) && is_int( $skeleton['workflow_id'] ) ? $skeleton['workflow_id'] : null );
		$this->pending[ spl_object_id( $request ) ] = $template;

		return $result;
	}

	/**
	 * `rest_request_after_callbacks` p5: finish a task made from a template.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function finish_task_write( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $request instanceof WP_REST_Request ) {
			return $response;
		}

		$key = spl_object_id( $request );
		if ( ! isset( $this->pending[ $key ] ) ) {
			return $response;
		}
		$template = $this->pending[ $key ];
		unset( $this->pending[ $key ] );
		TemplateApplier::set_workflow_override( null );

		if ( ! $response instanceof WP_HTTP_Response || $response->get_status() >= 300 ) {
			return $response;
		}
		$data = $response->get_data();
		$task = is_array( $data ) && isset( $data['id'] ) ? $this->tasks->get( (int) $data['id'] ) : null;
		if ( null === $task ) {
			return $response;
		}

		$fields = $request->get_param( 'fields' );
		$task   = $this->applier->finish_task( $template, $task, is_array( $fields ) ? array_map( 'strval', array_keys( $fields ) ) : array() );
		$response->set_data( $this->tasks_controller->prepare_one( $task, $request ) );

		return $response;
	}

	/**
	 * `rest_dispatch_request` p20: create a campaign tree from a campaign template.
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function campaign_write( $result, $request ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request || ! self::applies( $request, 'campaigns' ) ) {
			return $result;
		}

		$template = $this->template_for( $request->get_param( 'template_id' ), Template::TYPE_CAMPAIGN );
		if ( null === $template ) {
			return self::bad_template( __( 'Choose a campaign template that exists.', 'editorialorbit' ) );
		}

		$input = array();
		foreach ( array_merge( CampaignService::CREATABLE, array( 'start_date' ) ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}

		try {
			$result = $this->applier->create_campaign( $template, $input );
		} catch ( RestError $e ) {
			return $e->to_wp_error();
		}

		$response = new WP_REST_Response(
			$this->campaigns_controller->prepare_one( $result['campaign'] ) + array(
				'warnings' => $result['warnings'],
				'template' => array( 'id' => $template->id ) + $result['created'],
			),
			201
		);

		return $response;
	}

	/**
	 * `eorb_task_rest_response`: the template a task came from.
	 *
	 * @param mixed $data Task shape.
	 * @param mixed $task The task.
	 * @return mixed
	 */
	public static function task_response( $data, $task = null ) {
		if ( is_array( $data ) && is_object( $task ) && property_exists( $task, 'template_id' ) ) {
			$data['template_id'] = $task->template_id;
		}

		return $data;
	}

	/**
	 * A template of the type the person may use, or null.
	 *
	 * @param mixed  $raw  `template_id`.
	 * @param string $type Type.
	 */
	private function template_for( $raw, string $type ): ?Template {
		if ( ! is_numeric( $raw ) || (int) $raw <= 0 ) {
			return null;
		}
		$template = $this->service->visible( (int) $raw, get_current_user_id() );

		return null !== $template && $type === $template->type ? $template : null;
	}

	/**
	 * `400 rest_invalid_param` for `template_id`.
	 *
	 * @param string $message Message.
	 */
	private static function bad_template( string $message ): WP_Error {
		return new WP_Error(
			'rest_invalid_param',
			/* translators: %s: comma-separated field names. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), 'template_id' ),
			array(
				'status' => 400,
				'params' => array( 'template_id' => $message ),
			)
		);
	}

	/**
	 * The site date of an ISO date and time, or null.
	 *
	 * @param mixed $value `planned_at`.
	 */
	private static function local_date( $value ): ?string {
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}
		try {
			$date = new DateTimeImmutable( $value, wp_timezone() );
		} catch ( Exception $e ) {
			return null;
		}

		return $date->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}
}
