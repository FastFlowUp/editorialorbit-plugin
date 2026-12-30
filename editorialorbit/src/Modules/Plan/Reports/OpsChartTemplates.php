<?php
/**
 * The operations chart templates (EO-ANA-015, CMP operationalReporting).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Reports;

use EditorialOrbit\Core\Refs;
use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

/**
 * `tasks_by_status`, `tasks_completed`, `on_time`, `lead_time`, `step_lead_time`,
 * `campaign_lead_time` and `campaigns_by_status` (with Campaigns on), `asset_uploads`, and
 * `asset_views` (with Google connected). "Requests by status" isn't offered (R41). The list
 * passes through the `eorb_ops_chart_templates` filter.
 *
 * Every chart answers `{template, label, shape, series:[{key, label, points:[{x, y}]}], empty}`;
 * `shape` is `time` (x = bucket start date) or `category` (x = a name).
 */
class OpsChartTemplates {

	/**
	 * Build the templates.
	 *
	 * @param OpsReportsRepository $repository Reads.
	 * @param OpsStatsService      $stats      KPIs and buckets.
	 * @param bool                 $campaigns  Whether campaigns are on.
	 * @param bool                 $analytics  Whether Google data is available (asset views).
	 * @param bool                 $workflows  Whether Workflows is on (step lead time).
	 */
	public function __construct(
		private OpsReportsRepository $repository,
		private OpsStatsService $stats,
		private bool $campaigns = true,
		private bool $analytics = false,
		private bool $workflows = true
	) {}

	/**
	 * Templates on offer, key => label, in display order.
	 *
	 * @return array<string, string>
	 */
	public function available(): array {
		$templates = array(
			'tasks_by_status' => __( 'Tasks by status', 'editorialorbit' ),
			'tasks_completed' => __( 'Tasks completed', 'editorialorbit' ),
			'on_time'         => __( 'On-time performance', 'editorialorbit' ),
			'lead_time'       => __( 'Lead time', 'editorialorbit' ),
		);
		if ( $this->workflows ) {
			$templates['step_lead_time'] = __( 'Step lead time', 'editorialorbit' );
		}
		if ( $this->campaigns ) {
			$templates['campaign_lead_time']  = __( 'Campaign lead time', 'editorialorbit' );
			$templates['campaigns_by_status'] = __( 'Campaigns by status', 'editorialorbit' );
		}
		$templates['asset_uploads'] = __( 'Asset uploads', 'editorialorbit' );
		if ( $this->analytics ) {
			$templates['asset_views'] = __( 'Asset views', 'editorialorbit' );
		}

		/**
		 * Filters the operations chart templates (EO-ANA-015). A template added here needs a
		 * matching `eorb_ops_chart_data_{key}` filter that returns its series.
		 *
		 * @param array<string, string> $templates Key => label.
		 */
		$filtered = apply_filters( 'eorb_ops_chart_templates', $templates );
		$filtered = (array) $filtered;
		unset( $filtered['requests_by_status'] ); // Parked with Requests (R41).

		return array_map( 'strval', $filtered );
	}

	/**
	 * One chart.
	 *
	 * @param string        $template Template key.
	 * @param ReportFilters $filters  Filters.
	 * @param string        $interval `day`, `week` or `month`.
	 * @param string        $group_by For tasks by status: `status`, `step` or `assignee`.
	 * @return array{template: string, label: string, shape: string, series: list<array{key: string, label: string, points: list<array{x: string, y: int|float|null}>}>, empty: bool}
	 * @throws RestError `404 eorb_not_found` for a template that isn't on offer.
	 */
	public function chart( string $template, ReportFilters $filters, string $interval = 'week', string $group_by = 'status' ): array {
		$available = $this->available();
		if ( ! isset( $available[ $template ] ) ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that chart.', 'editorialorbit' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message, not HTML.
		}

		$shape  = 'time';
		$series = array();
		switch ( $template ) {
			case 'tasks_by_status':
				$shape    = 'category';
				$series[] = $this->series( 'tasks', __( 'Open tasks', 'editorialorbit' ), $this->labelled_counts( $this->repository->open_counts( $filters, $group_by ), $group_by ) );
				break;
			case 'tasks_completed':
				$series[] = $this->series( 'completed', __( 'Tasks completed', 'editorialorbit' ), OpsStatsService::per_interval( $this->published_days( $filters ), $filters, $interval ) );
				break;
			case 'on_time':
				$series = $this->on_time( $filters, $interval );
				break;
			case 'lead_time':
				$series[] = $this->series( 'median_days', __( 'Median days from created to published', 'editorialorbit' ), $this->lead_time( $filters, $interval ) );
				break;
			case 'step_lead_time':
				$shape  = 'category';
				$points = array();
				foreach ( $this->stats->step_lead_time( $filters ) as $step ) {
					$points[] = array(
						'x' => $step['name'],
						'y' => $step['median_hours'],
					);
				}
				$series[] = $this->series( 'median_hours', __( 'Median hours', 'editorialorbit' ), $points );
				break;
			case 'campaign_lead_time':
				$shape    = 'category';
				$series[] = $this->series( 'days', __( 'Days from start to complete', 'editorialorbit' ), $this->campaign_lead_time( $filters ) );
				break;
			case 'campaigns_by_status':
				$shape  = 'category';
				$counts = array();
				foreach ( $this->repository->campaigns( $this->repository->campaign_scope( $filters->campaigns, $filters->include_sub_campaigns ) ) as $campaign ) {
					$counts[ $campaign['status'] ] = ( $counts[ $campaign['status'] ] ?? 0 ) + 1;
				}
				$points = array();
				foreach ( $counts as $status => $count ) {
					$points[] = array(
						'x' => self::campaign_status_label( (string) $status ),
						'y' => $count,
					);
				}
				$series[] = $this->series( 'campaigns', __( 'Campaigns', 'editorialorbit' ), $points );
				break;
			case 'asset_uploads':
				$series[] = $this->series( 'uploads', __( 'Uploads', 'editorialorbit' ), OpsStatsService::per_interval( $this->repository->upload_days( $filters ), $filters, $interval ) );
				break;
			case 'asset_views':
				$series[] = $this->series( 'views', __( 'Views', 'editorialorbit' ), $this->sum_per_interval( $this->repository->asset_views( $filters ), $filters, $interval ) );
				break;
			default:
				/**
				 * Series of a chart template added through `eorb_ops_chart_templates`.
				 *
				 * @param array         $series   Series (empty).
				 * @param ReportFilters $filters  Filters.
				 * @param string        $interval Interval.
				 */
				$extra  = apply_filters( "eorb_ops_chart_data_{$template}", array(), $filters, $interval );
				$series = array_values( (array) $extra );
		}

		$empty = true;
		foreach ( $series as $one ) {
			foreach ( $one['points'] as $point ) {
				if ( null !== $point['y'] && 0 != $point['y'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 0 and 0.0 both count as nothing.
					$empty = false;
					break 2;
				}
			}
		}

		return array(
			'template' => $template,
			'label'    => $available[ $template ],
			'shape'    => $shape,
			'series'   => $series,
			'empty'    => $empty,
		);
	}

	/**
	 * Site-time publish days of the tasks published in the range.
	 *
	 * @param ReportFilters $filters Filters.
	 * @return list<string|null>
	 */
	private function published_days( ReportFilters $filters ): array {
		return array_map( static fn( array $row ): ?string => ReportFilters::utc_to_site_day( $row['published_at'] ), $this->repository->published( $filters ) );
	}

	/**
	 * On time and late per bucket.
	 *
	 * @param ReportFilters $filters  Filters.
	 * @param string        $interval Interval.
	 * @return list<array{key: string, label: string, points: list<array{x: string, y: int|float|null}>}>
	 */
	private function on_time( ReportFilters $filters, string $interval ): array {
		$on   = array();
		$late = array();
		foreach ( $this->repository->published( $filters ) as $row ) {
			$done = ReportFilters::utc_to_site_day( $row['published_at'] );
			$plan = ReportFilters::utc_to_site_day( $row['planned_at'] );
			if ( null === $done || null === $plan ) {
				continue;
			}
			if ( $done <= $plan ) {
				$on[] = $done;
			} else {
				$late[] = $done;
			}
		}

		return array(
			$this->series( 'on_time', __( 'On time', 'editorialorbit' ), OpsStatsService::per_interval( $on, $filters, $interval ) ),
			$this->series( 'late', __( 'Late', 'editorialorbit' ), OpsStatsService::per_interval( $late, $filters, $interval ) ),
		);
	}

	/**
	 * Median cycle days per bucket.
	 *
	 * @param ReportFilters $filters  Filters.
	 * @param string        $interval Interval.
	 * @return list<array{x: string, y: float|null}>
	 */
	private function lead_time( ReportFilters $filters, string $interval ): array {
		$by_bucket = array();
		foreach ( $filters->each_day() as $day ) {
			$by_bucket[ OpsStatsService::bucket( $day, $interval ) ] = array();
		}
		foreach ( $this->repository->published( $filters ) as $row ) {
			$done    = ReportFilters::utc_to_site_day( $row['published_at'] );
			$created = ReportFilters::utc_to_site_day( $row['created_at'] );
			if ( null === $done || null === $created ) {
				continue;
			}
			$key = OpsStatsService::bucket( $done, $interval );
			if ( isset( $by_bucket[ $key ] ) ) {
				$by_bucket[ $key ][] = ReportFilters::span( $created, $done ) - 1;
			}
		}

		$out = array();
		foreach ( $by_bucket as $x => $values ) {
			$out[] = array(
				'x' => (string) $x,
				'y' => OpsStatsService::median( $values ),
			);
		}

		return $out;
	}

	/**
	 * Days from start (or creation) to completion for campaigns completed in the range.
	 *
	 * @param ReportFilters $filters Filters.
	 * @return list<array{x: string, y: int}>
	 */
	private function campaign_lead_time( ReportFilters $filters ): array {
		$out = array();
		foreach ( $this->repository->campaigns( $this->repository->campaign_scope( $filters->campaigns, $filters->include_sub_campaigns ) ) as $campaign ) {
			$done = ReportFilters::utc_to_site_day( $campaign['completed_at'] );
			if ( null === $done || $done < $filters->from || $done > $filters->to ) {
				continue;
			}
			$start = $campaign['start_date'] ?? ReportFilters::utc_to_site_day( $campaign['created_at'] );
			if ( null === $start ) {
				continue;
			}
			$out[] = array(
				'x' => current_user_can( 'eorb_view_campaign', $campaign['id'] ) ? $campaign['title'] : Refs::campaign( $campaign['id'] ),
				'y' => max( 0, ReportFilters::span( $start, $done ) - 1 ),
			);
		}

		return $out;
	}

	/**
	 * Sum day values into buckets.
	 *
	 * @param array<string, int> $by_day   Day => value.
	 * @param ReportFilters      $filters  Range.
	 * @param string             $interval Interval.
	 * @return list<array{x: string, y: int}>
	 */
	private function sum_per_interval( array $by_day, ReportFilters $filters, string $interval ): array {
		$buckets = array();
		foreach ( $filters->each_day() as $day ) {
			$key             = OpsStatsService::bucket( $day, $interval );
			$buckets[ $key ] = ( $buckets[ $key ] ?? 0 ) + ( $by_day[ $day ] ?? 0 );
		}
		$out = array();
		foreach ( $buckets as $x => $y ) {
			$out[] = array(
				'x' => (string) $x,
				'y' => $y,
			);
		}

		return $out;
	}

	/**
	 * Name the keys of open-task counts.
	 *
	 * @param array<int, array{key: string, count: int}> $counts   Counts.
	 * @param string                                     $group_by `status`, `step` or `assignee`.
	 * @return list<array{x: string, y: int}>
	 */
	private function labelled_counts( array $counts, string $group_by ): array {
		$out = array();
		foreach ( $counts as $row ) {
			$label = $row['key'];
			if ( 'assignee' === $group_by ) {
				$user  = '0' === $row['key'] ? false : get_userdata( (int) $row['key'] );
				$label = false === $user ? __( 'Unassigned', 'editorialorbit' ) : $user->display_name;
			} elseif ( 'step' === $group_by && '' === $label ) {
				$label = __( 'No step', 'editorialorbit' );
			} elseif ( 'status' === $group_by ) {
				$label = self::status_label( $row['key'] );
			}
			$out[] = array(
				'x' => $label,
				'y' => $row['count'],
			);
		}

		return $out;
	}

	/**
	 * A task status's label.
	 *
	 * @param string $status Status slug.
	 */
	public static function status_label( string $status ): string {
		$known = array(
			'draft'         => __( 'Draft', 'editorialorbit' ),
			'in-review'     => __( 'In review', 'editorialorbit' ),
			'needs-changes' => __( 'Needs changes', 'editorialorbit' ),
			'approved'      => __( 'Approved', 'editorialorbit' ),
			'scheduled'     => __( 'Scheduled', 'editorialorbit' ),
			'published'     => __( 'Published', 'editorialorbit' ),
		);
		if ( isset( $known[ $status ] ) ) {
			return $known[ $status ];
		}
		$custom = get_option( 'eorb_statuses', array() );
		if ( is_array( $custom ) ) {
			foreach ( $custom as $row ) {
				if ( is_array( $row ) && ( $row['slug'] ?? null ) === $status && is_string( $row['label'] ?? null ) ) {
					return $row['label'];
				}
			}
		}

		return ucfirst( str_replace( '-', ' ', $status ) );
	}

	/**
	 * A campaign status's label.
	 *
	 * @param string $status Status.
	 */
	private static function campaign_status_label( string $status ): string {
		$labels = array(
			'active'    => __( 'Active', 'editorialorbit' ),
			'planned'   => __( 'Planned', 'editorialorbit' ),
			'completed' => __( 'Completed', 'editorialorbit' ),
			'on_hold'   => __( 'On hold', 'editorialorbit' ),
			'archived'  => __( 'Archived', 'editorialorbit' ),
		);

		return $labels[ $status ] ?? ucfirst( str_replace( '_', ' ', $status ) );
	}

	/**
	 * A series.
	 *
	 * @param string                                          $key    Key.
	 * @param string                                          $label  Label.
	 * @param array<int, array{x: string, y: int|float|null}> $points Points.
	 * @return array{key: string, label: string, points: list<array{x: string, y: int|float|null}>}
	 */
	private function series( string $key, string $label, array $points ): array {
		return array(
			'key'    => $key,
			'label'  => $label,
			'points' => $points,
		);
	}
}
