<?php
/**
 * Saved reports and the CSV report builder routes (rest-api.md §9; EO-ANA-018, EO-ANA-021).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Rest;

use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Analytics\Reports\ReportBuilder;
use EditorialOrbit\Modules\Analytics\Reports\SavedReports;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Support\Dates;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `eorb_view_analytics` for every route. Only the owner changes or deletes a saved report or an
 * export definition (`403` for people it's shared with, `404` for everyone else).
 *
 * @phpstan-import-type SavedRow from SavedReports
 */
final class SavedReportsController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param SavedReports  $saved   Saved reports.
	 * @param ReportBuilder $builder CSV builder.
	 * @param ExportService $exports Exports.
	 */
	public function __construct( private SavedReports $saved, private ReportBuilder $builder, private ExportService $exports ) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$read = array( $this, 'can_view' );
		foreach ( array(
			'/reports/saved'                       => array(
				array( WP_REST_Server::READABLE, 'list_saved' ),
				array( WP_REST_Server::CREATABLE, 'create_saved' ),
			),
			'/reports/saved/(?P<id>\d+)'           => array(
				array( 'PATCH', 'update_saved' ),
				array( WP_REST_Server::DELETABLE, 'delete_saved' ),
			),
			'/reports/saved/(?P<id>\d+)/duplicate' => array( array( WP_REST_Server::CREATABLE, 'duplicate_saved' ) ),
			'/reports/exports'                     => array(
				array( WP_REST_Server::READABLE, 'list_exports' ),
				array( WP_REST_Server::CREATABLE, 'create_export' ),
			),
			'/reports/exports/definitions/(?P<report_id>\d+)' => array( array( WP_REST_Server::DELETABLE, 'delete_definition' ) ),
		) as $path => $handlers ) {
			$routes = array();
			foreach ( $handlers as [ $methods, $callback ] ) {
				$routes[] = array(
					'methods'             => $methods,
					'callback'            => array( $this, $callback ),
					'permission_callback' => $read,
				);
			}
			register_rest_route( self::NAMESPACE, $path, $routes );
		}
	}

	/**
	 * `eorb_view_analytics`.
	 *
	 * @return true|WP_Error
	 */
	public function can_view() {
		return $this->authorize( 'eorb_view_analytics' );
	}

	/**
	 * `GET /reports/saved`.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_saved() {
		$user = get_current_user_id();

		return rest_ensure_response( array_map( fn( array $row ): array => $this->saved->shape( $row, $user ), $this->saved->visible_to( $user, 'saved_report' ) ) );
	}

	/**
	 * `POST /reports/saved`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_saved( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$fields = $this->fields( $request, true );
				$id     = $this->saved->create( get_current_user_id(), 'saved_report', $fields['name'], $fields['screen'], $fields['state'], $fields['shared_roles'], $fields['shared_users'] );

				return new WP_REST_Response( $this->saved->shape( $this->fresh( $id ), get_current_user_id() ), 201 );
			}
		);
	}

	/**
	 * `PATCH /reports/saved/{id}` (owner only).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_saved( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$row     = $this->owned( (int) $request['id'], 'saved_report' );
				$fields  = $this->fields( $request, false );
				$changes = array();
				foreach ( array( 'name', 'screen', 'state', 'shared_roles', 'shared_users' ) as $key ) {
					if ( null !== $request->get_param( $key ) ) {
						$changes[ $key ] = $fields[ $key ];
					}
				}
				$this->saved->update( $row['id'], $changes );

				return $this->saved->shape( $this->fresh( $row['id'] ), get_current_user_id() );
			}
		);
	}

	/**
	 * `DELETE /reports/saved/{id}` (owner only).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_saved( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$row = $this->owned( (int) $request['id'], 'saved_report' );
				$this->saved->delete( $row['id'] );

				return array( 'deleted' => true );
			}
		);
	}

	/**
	 * `POST /reports/saved/{id}/duplicate` (anyone who can open it).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function duplicate_saved( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$row = $this->saved->find( (int) $request['id'] );
				if ( null === $row || 'saved_report' !== $row['kind'] || ! $this->saved->can_open( $row, get_current_user_id() ) ) {
					throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
				}
				$name = is_string( $request['name'] ) && '' !== trim( $request['name'] ) ? trim( $request['name'] ) : sprintf(
					/* translators: %s: report name. */
					__( 'Copy of %s', 'editorialorbit' ),
					$row['name']
				);
				$id = $this->saved->create( get_current_user_id(), 'saved_report', mb_substr( $name, 0, 80 ), $row['screen'], $row['state'] );

				return new WP_REST_Response( $this->saved->shape( $this->fresh( $id ), get_current_user_id() ), 201 );
			}
		);
	}

	/**
	 * `GET /reports/exports`: export history, saved definitions and the builder's entities.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_exports( WP_REST_Request $request ) {
		$user     = get_current_user_id();
		$per_page = max( 1, min( 100, (int) ( $request['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $request['page'] ?? 1 ) );
		$history  = array();
		foreach ( $this->saved->export_history( $user, $per_page, ( $page - 1 ) * $per_page ) as $ref ) {
			$export = $this->exports->find( $ref['id'] );
			if ( null === $export ) {
				continue;
			}
			$params    = json_decode( (string) $export['params'], true );
			$params    = is_array( $params ) ? $params : array();
			$history[] = $this->exports->shape( $export ) + array(
				'export_id'  => $export['id'],
				'entity'     => (string) ( $params['entity'] ?? '' ),
				'user'       => array(
					'id'   => $user,
					'name' => wp_get_current_user()->display_name,
				),
				'created_at' => Dates::to_iso( $export['created_at'] ),
				'report_id'  => isset( $params['report_id'] ) ? (int) $params['report_id'] : null,
			);
		}

		$entities = array();
		foreach ( $this->builder->entities() as $key => $entity ) {
			if ( current_user_can( $entity['capability'] ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the entity's capability.
				$entities[] = array(
					'key'     => $key,
					'label'   => $entity['label'],
					'columns' => array_map(
						static fn( string $column, string $label ): array => array(
							'key'   => $column,
							'label' => $label,
						),
						array_keys( $entity['columns'] ),
						array_values( $entity['columns'] )
					),
				);
			}
		}

		return rest_ensure_response(
			array(
				'exports'     => $history,
				'definitions' => array_map(
					fn( array $row ): array => array(
						'report_id'   => $row['id'],
						'name'        => $row['name'],
						'state'       => (object) $row['state'],
						'is_owner'    => $row['owner_id'] === $user,
						'last_run_at' => Dates::to_iso( $row['last_run_at'] ),
					),
					$this->saved->visible_to( $user, 'export_definition' )
				),
				'entities'    => $entities,
			)
		);
	}

	/**
	 * `POST /reports/exports` → `202 {export_id, report_id?}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_export( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$user      = get_current_user_id();
				$report_id = (int) ( $request['report_id'] ?? 0 );
				$state     = array(
					'entity'  => (string) ( $request['entity'] ?? '' ),
					'columns' => (array) ( $request['columns'] ?? array() ),
					'filters' => is_array( $request['filters'] ) ? $request['filters'] : array(),
					'name'    => is_string( $request['name'] ) ? trim( $request['name'] ) : '',
				);
				foreach ( array( 'from', 'to', 'range' ) as $key ) {
					if ( is_string( $request[ $key ] ) && '' !== $request[ $key ] ) {
						$state['filters'][ $key ] = $request[ $key ];
					}
				}

				if ( $report_id > 0 ) {
					$definition = $this->saved->find( $report_id );
					if ( null === $definition || 'export_definition' !== $definition['kind'] || ! $this->saved->can_open( $definition, $user ) ) {
						throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
					}
					$state = array_merge( $state, $definition['state'] );
					if ( '' === $state['name'] ) {
						$state['name'] = $definition['name'];
					}
				}

				$columns = $this->builder->check( (string) $state['entity'], array_map( 'strval', (array) $state['columns'] ), $user );
				$filters = ReportFilters::from_params( is_array( $state['filters'] ) ? $state['filters'] : array(), 90, 'none' )->for_reader();
				$saved   = $filters->to_array() + array(
					'from' => $filters->from,
					'to'   => $filters->to,
				);
				$name    = '' !== (string) $state['name'] ? mb_substr( (string) $state['name'], 0, 80 ) : $this->builder->entities()[ (string) $state['entity'] ]['label'];

				$save = $request['save_definition'] ?? false;
				if ( 0 === $report_id && is_scalar( $save ) && (bool) rest_sanitize_boolean( (string) $save ) ) {
					$report_id = $this->saved->create(
						$user,
						'export_definition',
						$name,
						'exports',
						array(
							'entity'  => $state['entity'],
							'columns' => $columns,
							'filters' => $filters->to_array(),
						)
					);
				}

				$export_id = $this->exports->request(
					$user,
					ReportBuilder::TYPE,
					array(
						'entity'    => $state['entity'],
						'columns'   => $columns,
						'filters'   => $saved,
						'name'      => $name,
						'report_id' => $report_id > 0 ? $report_id : null,
					),
					$name
				);
				if ( $report_id > 0 ) {
					$this->saved->link_export( $export_id, $report_id );
					$this->saved->update( $report_id, array( 'last_run_at' => gmdate( 'Y-m-d H:i:s' ) ) );
				}

				return new WP_REST_Response(
					array_filter(
						array(
							'export_id' => $export_id,
							'report_id' => $report_id > 0 ? $report_id : null,
						)
					),
					202
				);
			}
		);
	}

	/**
	 * `DELETE /reports/exports/definitions/{report_id}` (owner only).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_definition( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$row = $this->owned( (int) $request['report_id'], 'export_definition' );
				$this->saved->delete( $row['id'] );

				return array( 'deleted' => true );
			}
		);
	}

	/**
	 * A row just written, read back.
	 *
	 * @param int $id ID.
	 * @return SavedRow
	 * @throws RestError `404` when it's gone.
	 */
	private function fresh( int $id ): array {
		$row = $this->saved->find( $id );
		if ( null === $row ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}

		return $row;
	}

	/**
	 * A row the current user owns: `404` when they can't open it, `403` when shared with them.
	 *
	 * @param int    $id   ID.
	 * @param string $kind Kind.
	 * @return SavedRow
	 * @throws RestError 403 or 404.
	 */
	private function owned( int $id, string $kind ): array {
		$row  = $this->saved->find( $id );
		$user = get_current_user_id();
		if ( null === $row || $kind !== $row['kind'] || ! $this->saved->can_open( $row, $user ) ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}
		if ( $row['owner_id'] !== $user ) {
			throw new RestError( 'rest_forbidden', __( 'Only the person who saved this can change it.', 'editorialorbit' ), 403 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}

		return $row;
	}

	/**
	 * Validated saved-report fields.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param bool            $creating Whether name and screen are required.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array{name: string, screen: string, state: array<string, mixed>, shared_roles: list<string>, shared_users: list<int>}
	 * @throws RestError `400 rest_invalid_param`.
	 */
	private function fields( WP_REST_Request $request, bool $creating ): array {
		$errors = array();
		$name   = is_string( $request['name'] ) ? trim( sanitize_text_field( $request['name'] ) ) : '';
		if ( ( $creating || null !== $request['name'] ) && ( '' === $name || mb_strlen( $name ) > 80 ) ) {
			$errors['name'] = __( 'Use 1 to 80 characters.', 'editorialorbit' );
		}
		$screen = is_string( $request['screen'] ) ? $request['screen'] : 'overview';
		if ( ! in_array( $screen, SavedReports::SCREENS, true ) ) {
			$errors['screen'] = __( 'Choose a Reports tab.', 'editorialorbit' );
		}
		$state = is_array( $request['state'] ) ? $request['state'] : array();
		$roles = array_values( array_filter( array_map( 'sanitize_key', (array) ( $request['shared_roles'] ?? array() ) ), static fn( string $role ): bool => null !== get_role( $role ) ) );
		$users = array_values( array_filter( array_map( 'intval', (array) ( $request['shared_users'] ?? array() ) ), static fn( int $id ): bool => $id > 0 && false !== get_userdata( $id ) ) );
		if ( array() !== $errors ) {
			throw new RestError( 'rest_invalid_param', __( 'Invalid parameter(s).', 'editorialorbit' ), 400, array( 'params' => $errors ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}

		return array(
			'name'         => $name,
			'screen'       => $screen,
			'state'        => $state,
			'shared_roles' => $roles,
			'shared_users' => $users,
		);
	}
}
