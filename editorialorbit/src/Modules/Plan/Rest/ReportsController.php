<?php
/**
 * Reports › Team (operations) routes: `GET /reports/operations`, chart templates, question
 * charts and the chart CSV export (EO-ANA-001, EO-ANA-015, EO-ANA-016).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Reports\OpsChartTemplates;
use EditorialOrbit\Modules\Plan\Reports\OpsStatsService;
use EditorialOrbit\Modules\Plan\Reports\QuestionCharts;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Every route needs `eorb_view_analytics` and lives while the Reports module (`analytics`)
 * is on (R480). Nothing here calls out of the site (TC-ANA-001h).
 */
final class ReportsController extends RestController {

	public const EXPORT_TYPE = 'ops_chart';

	/**
	 * Build the controller.
	 *
	 * @param OpsStatsService   $stats     KPIs.
	 * @param OpsChartTemplates $charts    Chart templates.
	 * @param QuestionCharts    $questions Question charts.
	 * @param ExportService     $exports   CSV exports.
	 */
	public function __construct(
		private OpsStatsService $stats,
		private OpsChartTemplates $charts,
		private QuestionCharts $questions,
		private ExportService $exports
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$read = array( $this, 'can_view' );

		register_rest_route(
			self::NAMESPACE,
			'/reports/operations',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_operations' ),
				'permission_callback' => $read,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/reports/operations/charts/(?P<template>[a-z0-9_]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_chart' ),
				'permission_callback' => $read,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/reports/operations/charts/(?P<template>[a-z0-9_]+)/export',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'export_chart' ),
				'permission_callback' => $read,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/reports/operations/questions',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_question' ),
				'permission_callback' => $read,
			)
		);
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
	 * `GET /reports/operations` (default last 90 days).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_operations( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$filters = ReportFilters::from_params( $request->get_params(), 90, 'none' )->for_reader();
				$report  = $this->stats->report( $filters );

				$report['templates']   = $this->charts->available();
				$report['label_types'] = $this->questions->label_types();

				return $report;
			}
		);
	}

	/**
	 * `GET /reports/operations/charts/{template}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_chart( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				[ $interval, $group_by ] = self::chart_options( $request->get_params() );

				return $this->charts->chart( (string) $request['template'], ReportFilters::from_params( $request->get_params(), 90, 'none' )->for_reader(), $interval, $group_by );
			}
		);
	}

	/**
	 * `POST /reports/operations/charts/{template}/export` → `202 {export_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function export_chart( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$template  = (string) $request['template'];
				$available = $this->charts->available();
				if ( ! isset( $available[ $template ] ) ) {
					throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that chart.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
				}
				$params                  = $request->get_params();
				$filters                 = ReportFilters::from_params( $params, 90, 'none' )->for_reader();
				[ $interval, $group_by ] = self::chart_options( $params );

				$id = $this->exports->request(
					get_current_user_id(),
					self::EXPORT_TYPE,
					array(
						'template' => $template,
						'interval' => $interval,
						'group_by' => $group_by,
						'filters'  => $filters->to_array() + array(
							'from' => $filters->from,
							'to'   => $filters->to,
						),
					),
					$available[ $template ]
				);

				return new WP_REST_Response( array( 'export_id' => $id ), 202 );
			}
		);
	}

	/**
	 * `GET /reports/operations/questions`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_question( WP_REST_Request $request ) {
		return $this->respond(
			fn(): array => $this->questions->answer(
				(string) ( $request['question'] ?? '' ),
				(string) ( $request['label_type'] ?? '' ),
				(int) ( $request['term'] ?? 0 ),
				ReportFilters::from_params( $request->get_params(), 90, 'none' )->for_reader()
			)
		);
	}

	/**
	 * Interval and grouping of a chart request.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @return array{0: string, 1: string}
	 */
	public static function chart_options( array $params ): array {
		$interval = isset( $params['interval'] ) && in_array( $params['interval'], array( 'day', 'week', 'month' ), true ) ? (string) $params['interval'] : 'week';
		$group_by = isset( $params['group_by'] ) && in_array( $params['group_by'], array( 'status', 'step', 'assignee' ), true ) ? (string) $params['group_by'] : 'status';

		return array( $interval, $group_by );
	}
}
