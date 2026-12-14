<?php
/**
 * Reports › Search (SCR-ANA-05, EO-ANA-013): Search Console clicks, impressions, CTR and
 * position with change, trend, top posts and top queries.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Modules\Analytics\DimsRepository;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /reports/search`, `GET /reports/search/queries`. Search Console lags 2–3 days: days at
 * the end of the range with no rows yet are `unavailable_days`, not zero (TC-ANA-013c).
 */
class SearchService extends ReportService {

	/**
	 * The report.
	 *
	 * @param ReportFilters $filters  Filters.
	 * @param int           $user_id  Reader.
	 * @param string        $interval Interval.
	 * @return array<string, mixed>
	 */
	public function report( ReportFilters $filters, int $user_id, string $interval = 'day' ): array {
		[ $current, $previous ] = $this->figures_pair( $filters, $user_id );

		$top_posts = array();
		foreach ( $this->data->by_post( $filters, $user_id, 'clicks', 'desc', 10 ) as $row ) {
			$f           = Compare::figures( $row['sums'] );
			$top_posts[] = $this->post_info( $row['post_id'] ) + array(
				'clicks'      => $f['clicks'],
				'impressions' => $f['impressions'],
				'ctr'         => $f['ctr'],
				'position'    => $f['position'],
			);
		}

		$top_queries = array();
		foreach ( $this->data->dims( $filters, $user_id, 'query', 'value', null, null, 26 ) as $row ) {
			if ( DimsRepository::OTHER_QUERY === $row['value'] ) {
				continue;
			}
			$f             = Compare::figures( $row['sums'] );
			$top_queries[] = array(
				'query'       => $row['value'],
				'clicks'      => $f['clicks'],
				'impressions' => $f['impressions'],
				'ctr'         => $f['ctr'],
				'position'    => $f['position'],
			);
		}

		$unavailable = $this->unavailable_days( $filters );
		$trend       = $this->trend( $filters, $user_id, $interval, array( 'clicks', 'impressions', 'ctr', 'position' ) );
		if ( 'day' === $interval ) {
			foreach ( $trend as $i => $point ) {
				if ( in_array( $point['date'], $unavailable, true ) ) {
					$trend[ $i ]['clicks']      = null;
					$trend[ $i ]['impressions'] = null;
					$trend[ $i ]['ctr']         = null;
					$trend[ $i ]['position']    = null;
					$trend[ $i ]['unavailable'] = true;
				}
			}
		}

		return array(
			'range'            => array(
				'from' => $filters->from,
				'to'   => $filters->to,
			),
			'kpis'             => Compare::kpis( array( 'clicks', 'impressions', 'ctr', 'position' ), $current, $previous ),
			'trend'            => $trend,
			'top_posts'        => array_slice( $top_posts, 0, 10 ),
			'top_queries'      => array_slice( $top_queries, 0, 25 ),
			'unavailable_days' => $unavailable,
			'has_data'         => $current['impressions'] > 0,
		);
	}

	/**
	 * Days at the end of the range Search Console hasn't reported yet (within the last 3 days).
	 *
	 * @param ReportFilters $filters Range.
	 * @return list<string>
	 */
	public function unavailable_days( ReportFilters $filters ): array {
		$have   = $this->data->gsc_days( $filters );
		$latest = array() === $have ? null : max( $have );
		$cutoff = ReportFilters::shift( ReportFilters::today(), -3 );
		$out    = array();
		foreach ( $filters->each_day() as $day ) {
			if ( $day > $cutoff && ( null === $latest || $day > $latest ) ) {
				$out[] = $day;
			}
		}

		return $out;
	}

	/**
	 * Posts that ranked for one query (TC-ANA-013b).
	 *
	 * @param string        $query   Query.
	 * @param ReportFilters $filters Range.
	 * @param int           $user_id Reader.
	 * @return list<array<string, mixed>>
	 */
	public function posts_for_query( string $query, ReportFilters $filters, int $user_id ): array {
		$out = array();
		foreach ( $this->data->dims( $filters, $user_id, 'query', 'post', null, $query ) as $row ) {
			$f     = Compare::figures( $row['sums'] );
			$info  = $this->post_info( $row['post_id'] );
			$out[] = array(
				'post_id'     => $row['post_id'],
				'title'       => $info['title'],
				'url'         => $info['url'],
				'task'        => $info['task'],
				'clicks'      => $f['clicks'],
				'impressions' => $f['impressions'],
				'ctr'         => $f['ctr'],
				'position'    => $f['position'],
			);
		}

		return $out;
	}
}
