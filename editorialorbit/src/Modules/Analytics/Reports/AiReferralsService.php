<?php
/**
 * Reports › AI assistants (SCR-ANA-13, EO-ANA-026, R54a): visits from ChatGPT, Perplexity,
 * Gemini, Copilot and other assistants.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Modules\Analytics\AiReferrers;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /analytics/ai-referrals`. Sums `ai_source` breakdown rows; the share of all visits
 * divides by the sessions of the base query. "(direct)" visits are never counted as AI.
 */
class AiReferralsService extends ReportService {

	/**
	 * Build the service.
	 *
	 * @param ReportsData         $data  Reads.
	 * @param AiReferrers         $ai    Assistant list.
	 * @param TaskRepository|null $tasks Tasks.
	 */
	public function __construct( ReportsData $data, private AiReferrers $ai, ?TaskRepository $tasks = null ) {
		parent::__construct( $data, $tasks );
	}

	/**
	 * The report.
	 *
	 * @param ReportFilters $filters  Filters.
	 * @param int           $user_id  Reader.
	 * @param string        $group    `assistant` or `post`.
	 * @param int|null      $post_id  One post.
	 * @param string        $interval Interval.
	 * @return array<string, mixed>
	 */
	public function report( ReportFilters $filters, int $user_id, string $group = 'assistant', ?int $post_id = null, string $interval = 'day' ): array {
		$labels  = $this->ai->labels();
		$compare = $filters->previous();
		$now     = $this->totals( $filters, $user_id, $post_id );
		$before  = null === $compare ? null : $this->totals( $compare, $user_id, $post_id );

		$kpis = array();
		foreach ( array( 'visits', 'engaged', 'pageviews', 'key_events', 'share_of_all' ) as $key ) {
			$kpis[ $key ] = Compare::kpi( $key, $now[ $key ], null === $before ? null : $before[ $key ], null !== $before );
		}

		$assistants = array();
		$raw        = array();
		foreach ( $this->data->dims( $filters, $user_id, 'ai_source', 'value', $post_id ) as $row ) {
			[ $key ] = explode( '|', $row['value'] ) + array( '' );
			if ( str_contains( $row['value'], '|' ) ) {
				$raw[ $key ][] = substr( $row['value'], strlen( $key ) + 1 );
			}
			$sums                   = $row['sums'];
			$current                = $assistants[ $key ] ?? array(
				'key'        => $key,
				'label'      => $labels[ $key ] ?? $key,
				'visits'     => 0,
				'engaged'    => 0,
				'pageviews'  => 0,
				'key_events' => 0.0,
			);
			$current['visits']     += $sums['sessions'];
			$current['engaged']    += $sums['engaged_sessions'];
			$current['pageviews']  += $sums['pageviews'];
			$current['key_events'] += $sums['key_events'];
			$assistants[ $key ]     = $current;
		}
		foreach ( $raw as $key => $sources ) {
			$assistants[ $key ]['raw_sources'] = array_values( array_unique( $sources ) );
		}
		usort( $assistants, static fn( array $a, array $b ): int => $b['visits'] <=> $a['visits'] );

		// Trend split by assistant.
		$by_day = array();
		foreach ( $this->data->dims( $filters, $user_id, 'ai_source', 'day_value', $post_id ) as $row ) {
			$key                       = explode( '|', $row['value'] )[0];
			$bucket                    = \EditorialOrbit\Modules\Plan\Reports\OpsStatsService::bucket( $row['day'], $interval );
			$by_day[ $bucket ][ $key ] = ( $by_day[ $bucket ][ $key ] ?? 0 ) + $row['sums']['sessions'];
		}
		$trend = array();
		foreach ( array_keys( self::bucketed( array(), $filters, $interval ) ) as $date ) {
			$trend[] = array(
				'date'         => $date,
				'by_assistant' => (object) ( $by_day[ $date ] ?? array() ),
			);
		}

		$top_posts = array();
		if ( null === $post_id ) {
			$per_post = array();
			foreach ( $this->data->dims( $filters, $user_id, 'ai_source', 'post_value' ) as $row ) {
				$key                                 = explode( '|', $row['value'] )[0];
				$per_post[ $row['post_id'] ][ $key ] = ( $per_post[ $row['post_id'] ][ $key ] ?? 0 ) + $row['sums']['sessions'];
			}
			uasort( $per_post, static fn( array $a, array $b ): int => array_sum( $b ) <=> array_sum( $a ) );
			foreach ( array_slice( $per_post, 0, 'post' === $group ? 50 : 10, true ) as $id => $split ) {
				$top_posts[] = $this->post_info( (int) $id ) + array(
					'visits'       => (int) array_sum( $split ),
					'by_assistant' => $split,
				);
			}
		}

		$looked_for = array();
		foreach ( $labels as $key => $label ) {
			if ( AiReferrers::OTHER !== $key ) {
				$looked_for[] = array(
					'key'   => $key,
					'label' => $label,
				);
			}
		}

		return array(
			'range'      => array(
				'from' => $filters->from,
				'to'   => $filters->to,
			),
			'kpis'       => $kpis,
			'trend'      => $trend,
			'interval'   => $interval,
			'assistants' => array_values( $assistants ),
			'top_posts'  => $top_posts,
			'looked_for' => $looked_for,
			'has_data'   => $now['visits'] > 0,
		);
	}

	/**
	 * Totals of AI visits and the share of all visits.
	 *
	 * @param ReportFilters $filters Filters.
	 * @param int           $user_id Reader.
	 * @param int|null      $post_id One post.
	 * @return array{visits: int, engaged: int, pageviews: int, key_events: float, share_of_all: float|null}
	 */
	private function totals( ReportFilters $filters, int $user_id, ?int $post_id ): array {
		$sum = ReportsData::zero();
		foreach ( $this->data->dims( $filters, $user_id, 'ai_source', 'value', $post_id ) as $row ) {
			$sum = ReportsData::plus( $sum, $row['sums'] );
		}
		$all = $this->data->totals( $filters, $user_id, $post_id );

		return array(
			'visits'       => $sum['sessions'],
			'engaged'      => $sum['engaged_sessions'],
			'pageviews'    => $sum['pageviews'],
			'key_events'   => $sum['key_events'],
			'share_of_all' => self::share( $sum['sessions'], $all['sessions'] ),
		);
	}
}
