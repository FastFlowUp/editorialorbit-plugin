<?php
/**
 * Reports › Goals (SCR-ANA-06, EO-ANA-014): one card per GA4 key event.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /reports/conversions`: each event's total, change and sparkline, and its top posts with
 * the rate per page view. Hidden events are left out; renamed ones carry their label
 * (`eorb_settings_analytics.events`, TC-ANA-014c).
 */
class ConversionsService extends ReportService {

	/**
	 * Build the service.
	 *
	 * @param ReportsData         $data     Reads.
	 * @param AnalyticsSettings   $settings Event labels.
	 * @param TaskRepository|null $tasks    Tasks.
	 */
	public function __construct( ReportsData $data, private AnalyticsSettings $settings, ?TaskRepository $tasks = null ) {
		parent::__construct( $data, $tasks );
	}

	/**
	 * The report.
	 *
	 * @param ReportFilters $filters Filters.
	 * @param int           $user_id Reader.
	 * @param int           $top     Top posts per event.
	 * @return array{events: list<array<string, mixed>>, found: list<string>}
	 */
	public function report( ReportFilters $filters, int $user_id, int $top = 10 ): array {
		$labels  = $this->settings->events();
		$compare = $filters->previous();
		$old     = array();
		if ( null !== $compare ) {
			foreach ( $this->data->dims( $compare, $user_id, 'event', 'value' ) as $row ) {
				$old[ $row['value'] ] = $row['sums']['key_events'];
			}
		}
		$daily = array();
		foreach ( $this->data->dims( $filters, $user_id, 'event', 'day_value' ) as $row ) {
			$daily[ $row['value'] ][ $row['day'] ] = $row['sums']['key_events'];
		}
		$per_post = array();
		foreach ( $this->data->dims( $filters, $user_id, 'event', 'post_value' ) as $row ) {
			$per_post[ $row['value'] ][ $row['post_id'] ] = $row['sums']['key_events'];
		}

		$events = array();
		$found  = array();
		foreach ( $this->data->dims( $filters, $user_id, 'event', 'value' ) as $row ) {
			$name    = $row['value'];
			$found[] = $name;
			if ( ! empty( $labels[ $name ]['hidden'] ) ) {
				continue;
			}
			$sparkline = array();
			foreach ( $filters->each_day() as $day ) {
				$sparkline[] = (float) ( $daily[ $name ][ $day ] ?? 0 );
			}
			$posts = $per_post[ $name ] ?? array();
			arsort( $posts );
			$posts = array_slice( $posts, 0, $top, true );
			$views = array();
			if ( array() !== $posts ) {
				foreach ( $this->data->by_post( $filters, $user_id, 'pageviews', 'desc', count( $posts ), 0, array_keys( $posts ) ) as $p ) {
					$views[ $p['post_id'] ] = $p['sums']['pageviews'];
				}
			}
			$top_posts = array();
			foreach ( $posts as $post_id => $count ) {
				$top_posts[] = $this->post_info( (int) $post_id ) + array(
					'key_events' => $count,
					'rate'       => self::share( $count, $views[ $post_id ] ?? 0 ),
				);
			}
			$total    = $row['sums']['key_events'];
			$events[] = array(
				'event_name' => $name,
				'label'      => '' !== ( $labels[ $name ]['label'] ?? '' ) ? $labels[ $name ]['label'] : $name,
				'total'      => $total,
				'previous'   => null === $compare ? null : ( $old[ $name ] ?? 0 ),
				'delta'      => null === $compare ? null : Compare::delta( $total, $old[ $name ] ?? 0 ),
				'sparkline'  => $sparkline,
				'top_posts'  => $top_posts,
			);
		}
		usort( $events, static fn( array $a, array $b ): int => $b['total'] <=> $a['total'] );

		return array(
			'events' => $events,
			'found'  => $found,
		);
	}
}
