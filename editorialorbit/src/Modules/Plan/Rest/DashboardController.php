<?php
/**
 * `GET /dashboard/summary` (rest-api.md §3, EO-ANA-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Rest;

use DateTimeImmutable;
use EditorialOrbit\Core\Rest\RestController;
use EditorialOrbit\Modules\Plan\Reports\OpsReportsRepository;
use EditorialOrbit\Modules\Plan\Reports\OpsStatsService;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `{tasks_due_this_week, on_time_rate, analytics: null|{…}}`; `analytics` comes from the Reports
 * module through `eorb_dashboard_summary` and stays null without Google (TC-ANA-009b).
 */
final class DashboardController extends RestController {

	/**
	 * Build the controller.
	 *
	 * @param OpsReportsRepository $ops Reads.
	 */
	public function __construct( private OpsReportsRepository $ops ) {
		parent::__construct();
	}

	/**
	 * Register the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/dashboard/summary',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'summary' ),
				'permission_callback' => array( $this, 'can_view' ),
			)
		);
	}

	/**
	 * `eorb_view_analytics` or `eorb_view_plan`.
	 *
	 * @return true|WP_Error
	 */
	public function can_view() {
		if ( ! is_user_logged_in() ) {
			return $this->forbidden();
		}

		return current_user_can( 'eorb_view_analytics' ) || current_user_can( 'eorb_view_plan' ) ? true : $this->forbidden();
	}

	/**
	 * The summary.
	 *
	 * @return WP_REST_Response
	 */
	public function summary(): WP_REST_Response {
		return rest_ensure_response( $this->data() );
	}

	/**
	 * The summary data.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		$today  = ReportFilters::today();
		$day    = new DateTimeImmutable( $today );
		$monday = ReportFilters::shift( $today, 1 - (int) $day->format( 'N' ) );
		$week   = new ReportFilters( $monday, ReportFilters::shift( $monday, 6 ), 'none' );
		$last28 = new ReportFilters( ReportFilters::shift( $today, -27 ), $today, 'none' );
		$stats  = ( new OpsStatsService( $this->ops, false ) )->kpis( $this->ops->published( $last28 ), $last28 );

		$summary = array(
			'tasks_due_this_week' => $this->ops->due_count( $week ),
			'on_time_rate'        => $stats['on_time_rate'],
			'tasks_completed_28d' => $stats['tasks_completed'],
			'analytics'           => null,
			'reports_url'         => admin_url( 'admin.php?page=eorb-reports' ),
			'plan_url'            => admin_url( 'admin.php?page=eorb-plan' ),
		);

		/**
		 * Filters the dashboard widget's summary (the Reports module adds `analytics`).
		 *
		 * @param array<string, mixed> $summary Summary.
		 */
		$filtered = apply_filters( 'eorb_dashboard_summary', $summary );

		return (array) $filtered;
	}
}
