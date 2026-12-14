<?php
/**
 * `/integration-errors`: Connection problems (rest-api.md §13, M2-T42, EO-HUB-015).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sites\Rest;

use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationErrorRepository;
use EditorialOrbit\Modules\Sites\IntegrationHealth\IntegrationHealth;
use EditorialOrbit\Modules\Sites\SiteRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use EditorialOrbit\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Newest first, 50 per page; repeats of one problem on one target are one row with a count.
 * Every list answers `X-EO-Open` (open problems in all) for the badges. Needs
 * `eorb_manage_integrations` (TC-HUB-015d).
 *
 * @phpstan-import-type ErrorRow from IntegrationErrorRepository
 */
final class IntegrationErrorsController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param IntegrationErrorRepository $errors Errors.
	 * @param IntegrationHealth          $health Service.
	 * @param SiteRepository             $sites  Sites.
	 * @param TaskRepository             $tasks  Tasks.
	 */
	public function __construct(
		private IntegrationErrorRepository $errors,
		private IntegrationHealth $health,
		private SiteRepository $sites,
		private TaskRepository $tasks
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/integration-errors',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_errors' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'status'   => array(
						'type'    => 'string',
						'enum'    => array( 'open', 'resolved', 'all' ),
						'default' => 'open',
					),
					'site_id'  => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'code'     => array(
						'type' => 'string',
						'enum' => array_keys( IntegrationHealth::CODES ),
					),
					'from'     => array(
						'type'   => 'string',
						'format' => 'date-time',
					),
					'to'       => array(
						'type'   => 'string',
						'format' => 'date-time',
					),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 50,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/integration-errors/(?P<id>\d+)/resolve',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resolve' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'id'   => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'note' => array(
						'type'      => 'string',
						'maxLength' => 1000,
					),
				),
			)
		);
	}

	/**
	 * `eorb_manage_integrations`.
	 *
	 * @return true|WP_Error
	 */
	public function can_manage() {
		return $this->authorize( 'eorb_manage_integrations' );
	}

	/**
	 * `GET /integration-errors`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function list_errors( WP_REST_Request $request ): WP_REST_Response {
		$filters = array(
			'status'   => (string) $request->get_param( 'status' ),
			'site_id'  => (int) $request->get_param( 'site_id' ),
			'code'     => (string) $request->get_param( 'code' ),
			'from'     => self::db_time( $request->get_param( 'from' ) ),
			'to'       => self::db_time( $request->get_param( 'to' ) ),
			'page'     => (int) $request->get_param( 'page' ),
			'per_page' => (int) $request->get_param( 'per_page' ),
		);
		$rows    = $this->errors->list_rows( $filters );
		$total   = $this->errors->count_rows( $filters );
		$sites   = $this->sites->find_many( array_values( array_filter( array_map( static fn( array $r ): int => (int) $r['site_id'], $rows ) ) ) );

		$out = array();
		foreach ( $rows as $row ) {
			$site  = null === $row['site_id'] ? null : ( $sites[ $row['site_id'] ] ?? null );
			$task  = null === $row['task_id'] ? null : $this->tasks->get( $row['task_id'] );
			$user  = null === $row['resolved_by'] || 0 === $row['resolved_by'] ? false : get_userdata( $row['resolved_by'] );
			$out[] = array(
				'id'          => $row['id'],
				'code'        => $row['code'],
				'info'        => IntegrationHealth::CODES[ $row['code'] ] ?? false,
				'site'        => null === $site ? null : array(
					'id'   => $site->id,
					'name' => $site->label(),
					'host' => $site->host(),
				),
				'task'        => null === $task || ! current_user_can( 'eorb_view_task', $task->id ) ? null : array(
					'id'    => $task->id,
					'ref'   => $task->ref(),
					'title' => $task->display_title(),
					'url'   => admin_url( 'admin.php?page=eorb-task&id=' . $task->id . '&tab=publish' ),
				),
				'target_id'   => $row['target_id'],
				'message'     => $row['message'],
				'detail'      => (object) $row['detail'],
				'occurrences' => $row['occurrences'],
				'first_at'    => (string) Dates::to_iso( $row['first_at'] ),
				'last_at'     => (string) Dates::to_iso( $row['last_at'] ),
				'resolved_at' => Dates::to_iso( $row['resolved_at'] ),
				'resolved_by' => null === $row['resolved_by'] ? null : array(
					'id'   => $row['resolved_by'],
					'name' => false === $user ? '' : $user->display_name,
				),
				'note'        => $row['note'],
			);
		}

		$response = rest_ensure_response( $out );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $total / max( 1, $filters['per_page'] ) ) ) );
		$response->header( 'X-EO-Open', (string) $this->health->open_count() );

		return $response;
	}

	/**
	 * `POST /integration-errors/{id}/resolve`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function resolve( WP_REST_Request $request ) {
		$note   = $request->get_param( 'note' );
		$result = $this->health->resolve( (int) $request->get_param( 'id' ), get_current_user_id(), is_string( $note ) ? sanitize_textarea_field( $note ) : null );

		return null === $result ? $this->not_found() : rest_ensure_response( $result );
	}

	/**
	 * A date-time parameter in the database format, or ''.
	 *
	 * @param mixed $value Value.
	 */
	private static function db_time( $value ): string {
		$time = is_string( $value ) && '' !== $value ? strtotime( $value ) : false;

		return false === $time ? '' : gmdate( 'Y-m-d H:i:s', $time );
	}
}
