<?php
/**
 * Post analytics (SCR-ANA-04, EO-ANA-012, EO-ANA-026): one post's figures over time, sources,
 * new vs returning, scroll depth, goals, search queries, per-site URLs and AI assistant visits.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Modules\Analytics\AiReferrers;
use EditorialOrbit\Modules\Analytics\AnalyticsSettings;
use EditorialOrbit\Modules\Analytics\DimsRepository;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /reports/posts/{post_id}`. The caller checks `read_post` first (404 otherwise, TC-ANA-012c).
 */
class PostAnalyticsService extends ReportService {

	/**
	 * Build the service.
	 *
	 * @param ReportsData         $data     Reads.
	 * @param OverviewService     $overview Channels and new vs returning.
	 * @param AnalyticsSettings   $settings Event labels.
	 * @param AiReferrers         $ai       Assistant labels.
	 * @param TaskRepository|null $tasks    Tasks.
	 */
	public function __construct( ReportsData $data, private OverviewService $overview, private AnalyticsSettings $settings, private AiReferrers $ai, ?TaskRepository $tasks = null ) {
		parent::__construct( $data, $tasks );
	}

	/**
	 * The report.
	 *
	 * @param int           $post_id  Post.
	 * @param ReportFilters $filters  Range and comparison.
	 * @param int           $user_id  Reader.
	 * @param string        $interval Trend interval.
	 * @return array<string, mixed>
	 */
	public function report( int $post_id, ReportFilters $filters, int $user_id, string $interval = 'day' ): array {
		[ $current, $previous ] = $this->figures_pair( $filters, $user_id, $post_id );
		$compare                = $filters->previous();

		$scroll = array_sum( array_map( static fn( array $row ): int => $row['sums']['pageviews'], $this->data->dims( $filters, $user_id, 'scroll', 'value', $post_id ) ) );

		$events = array();
		$labels = $this->settings->events();
		foreach ( $this->data->dims( $filters, $user_id, 'event', 'value', $post_id ) as $row ) {
			if ( ! empty( $labels[ $row['value'] ]['hidden'] ) ) {
				continue;
			}
			$events[] = array(
				'event_name' => $row['value'],
				'label'      => '' !== ( $labels[ $row['value'] ]['label'] ?? '' ) ? $labels[ $row['value'] ]['label'] : $row['value'],
				'key_events' => $row['sums']['key_events'],
			);
		}

		$queries = array();
		foreach ( $this->data->dims( $filters, $user_id, 'query', 'value', $post_id, null, 26 ) as $row ) {
			if ( DimsRepository::OTHER_QUERY === $row['value'] ) {
				continue;
			}
			$f         = Compare::figures( $row['sums'] );
			$queries[] = array(
				'query'       => $row['value'],
				'clicks'      => $f['clicks'],
				'impressions' => $f['impressions'],
				'ctr'         => $f['ctr'],
				'position'    => $f['position'],
			);
		}

		return array(
			'post'             => $this->post_info( $post_id ),
			'range'            => array(
				'from' => $filters->from,
				'to'   => $filters->to,
			),
			'compare'          => null === $compare ? null : array(
				'from' => $compare->from,
				'to'   => $compare->to,
			),
			'kpis'             => Compare::kpis( array( 'pageviews', 'users', 'attention_seconds', 'engagement_rate', 'key_events', 'clicks', 'impressions', 'ctr', 'position' ), $current, $previous ),
			'trend'            => $this->trend( $filters, $user_id, $interval, array( 'pageviews', 'users', 'clicks' ), $post_id ),
			'channels'         => $this->overview->channels( $filters, $user_id, $compare, $post_id ),
			'new_vs_returning' => $this->overview->new_vs_returning( $filters, $user_id, $post_id ),
			'scroll_90_rate'   => $scroll > 0 && $current['pageviews'] > 0 ? round( min( 1, $scroll / (int) $current['pageviews'] ), 4 ) : null,
			'events'           => $events,
			'queries'          => array_slice( $queries, 0, 25 ),
			'by_site'          => $this->by_site( $filters, $user_id, $post_id, $current ),
			'ai_assistants'    => $this->ai_card( $filters, $user_id, $post_id ),
			'has_data'         => $current['pageviews'] > 0 || $current['impressions'] > 0,
		);
	}

	/**
	 * Figures per site URL when the post is on several sites in the same property (EO-ANA-012):
	 * the sync keeps a `host` breakdown for posts seen on more than one host in a day.
	 *
	 * @param ReportFilters                 $filters Filters.
	 * @param int                           $user_id Reader.
	 * @param int                           $post_id Post.
	 * @param array<string, int|float|null> $total   The post's totals.
	 * @return list<array<string, mixed>>
	 */
	private function by_site( ReportFilters $filters, int $user_id, int $post_id, array $total ): array {
		$rows = $this->data->dims( $filters, $user_id, 'host', 'value', $post_id );
		if ( array() === $rows ) {
			$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

			return array(
				array(
					'host'      => $host,
					'url'       => get_permalink( $post_id ),
					'pageviews' => $total['pageviews'],
					'users'     => $total['users'],
					'clicks'    => $total['clicks'],
				),
			);
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'host'      => $row['value'],
				'url'       => 'https://' . $row['value'] . (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_PATH ),
				'pageviews' => $row['sums']['pageviews'],
				'users'     => $row['sums']['users'],
				'clicks'    => $row['sums']['clicks'],
			);
		}

		return $out;
	}

	/**
	 * "From AI assistants": visits by assistant for the post (EO-ANA-026).
	 *
	 * @param ReportFilters $filters Filters.
	 * @param int           $user_id Reader.
	 * @param int           $post_id Post.
	 * @return array{visits: int, assistants: list<array{key: string, label: string, visits: int}>}
	 */
	private function ai_card( ReportFilters $filters, int $user_id, int $post_id ): array {
		$labels = $this->ai->labels();
		$by     = array();
		foreach ( $this->data->dims( $filters, $user_id, 'ai_source', 'value', $post_id ) as $row ) {
			$key        = explode( '|', $row['value'] )[0];
			$by[ $key ] = ( $by[ $key ] ?? 0 ) + $row['sums']['sessions'];
		}
		arsort( $by );
		$assistants = array();
		foreach ( $by as $key => $visits ) {
			$assistants[] = array(
				'key'    => (string) $key,
				'label'  => $labels[ $key ] ?? (string) $key,
				'visits' => $visits,
			);
		}

		return array(
			'visits'     => (int) array_sum( $by ),
			'assistants' => $assistants,
		);
	}
}
