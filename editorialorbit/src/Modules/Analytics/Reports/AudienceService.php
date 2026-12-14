<?php
/**
 * Reports › Audience (SCR-ANA-10, EO-ANA-020): new vs returning, engagement rate and attention
 * time, and the article table.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /reports/audience`. Attention time = GA4 `userEngagementDuration` ÷ users.
 */
class AudienceService extends ReportService {

	/**
	 * Build the service.
	 *
	 * @param ReportsData         $data     Reads.
	 * @param OverviewService     $overview New vs returning.
	 * @param TaskRepository|null $tasks    Tasks.
	 */
	public function __construct( ReportsData $data, private OverviewService $overview, ?TaskRepository $tasks = null ) {
		parent::__construct( $data, $tasks );
	}

	/**
	 * The report.
	 *
	 * @param ReportFilters $filters  Filters.
	 * @param int           $user_id  Reader.
	 * @param string        $interval Interval.
	 * @return array<string, mixed>
	 */
	public function report( ReportFilters $filters, int $user_id, string $interval = 'week' ): array {
		[ $current, $previous ] = $this->figures_pair( $filters, $user_id );
		$compare                = $filters->previous();
		$nvr                    = $this->overview->new_vs_returning( $filters, $user_id );
		$old                    = null === $compare ? null : $this->overview->new_vs_returning( $compare, $user_id );

		$by_day = array();
		foreach ( $this->data->dims( $filters, $user_id, 'new_vs_returning', 'day_value' ) as $row ) {
			$by_day[ $row['day'] ][ $row['value'] ] = $row['sums']['users'];
		}
		$series = $this->trend( $filters, $user_id, $interval, array( 'engagement_rate', 'attention_seconds', 'users' ) );
		foreach ( $series as $i => $point ) {
			$new       = 0;
			$returning = 0;
			foreach ( $filters->each_day() as $day ) {
				if ( \EditorialOrbit\Modules\Plan\Reports\OpsStatsService::bucket( $day, $interval ) === $point['date'] ) {
					$new       += (int) ( $by_day[ $day ]['new'] ?? 0 );
					$returning += (int) ( $by_day[ $day ]['returning'] ?? 0 );
				}
			}
			$series[ $i ]['new']       = $new;
			$series[ $i ]['returning'] = $returning;
		}

		$articles = array();
		foreach ( $this->data->by_post( $filters, $user_id, 'pageviews', 'desc', 50 ) as $row ) {
			$f          = Compare::figures( $row['sums'] );
			$articles[] = $this->post_info( $row['post_id'] ) + array(
				'pageviews'          => $f['pageviews'],
				'users'              => $f['users'],
				'pageviews_per_user' => $f['pageviews_per_user'],
				'attention_seconds'  => $f['attention_seconds'],
				'engagement_rate'    => $f['engagement_rate'],
				'key_events'         => $f['key_events'],
			);
		}

		return array(
			'range'                 => array(
				'from' => $filters->from,
				'to'   => $filters->to,
			),
			'new_vs_returning'      => array(
				'new'       => $nvr['new'],
				'returning' => $nvr['returning'],
				'share'     => $nvr['share'],
				'previous'  => $old,
				'change'    => null === $old ? null : array(
					'new'       => Compare::delta( $nvr['new'], $old['new'] ),
					'returning' => Compare::delta( $nvr['returning'], $old['returning'] ),
				),
			),
			'kpis'                  => Compare::kpis( array( 'users', 'engagement_rate', 'attention_seconds', 'pageviews_per_user', 'engaged_sessions' ), $current, $previous ),
			'engagement_rate'       => $current['engagement_rate'],
			'avg_attention_seconds' => $current['attention_seconds'],
			'series'                => $series,
			'interval'              => $interval,
			'articles'              => $articles,
			'has_data'              => $current['users'] > 0,
		);
	}
}
