<?php
/**
 * Reports › Overview (SCR-ANA-01, EO-ANA-011, EO-ANA-019): KPIs with change, trend, traffic by
 * channel, top 10 content and performance by a label type.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /reports/overview`.
 */
class OverviewService extends ReportService {

	public const KPIS = array( 'pageviews', 'users', 'attention_seconds', 'engagement_rate', 'key_events', 'clicks', 'impressions' );

	/**
	 * Build the service.
	 *
	 * @param ReportsData              $data        Reads.
	 * @param TaskRepository|null      $tasks       Tasks.
	 * @param LabelTypeRepository|null $label_types Label types.
	 */
	public function __construct( ReportsData $data, ?TaskRepository $tasks = null, private ?LabelTypeRepository $label_types = null ) {
		parent::__construct( $data, $tasks );
	}

	/**
	 * The report.
	 *
	 * @param ReportFilters $filters    Filters.
	 * @param int           $user_id    Reader.
	 * @param string        $interval   Trend interval.
	 * @param string        $label_type Label type slug for "by label" (first type when empty).
	 * @return array<string, mixed>
	 */
	public function report( ReportFilters $filters, int $user_id, string $interval = 'day', string $label_type = '' ): array {
		[ $current, $previous ] = $this->figures_pair( $filters, $user_id );
		$compare                = $filters->previous();

		$kpis = Compare::kpis( self::KPIS, $current, $previous );

		$nvr                        = $this->new_vs_returning( $filters, $user_id );
		$kpis['new_user_share']     = Compare::kpi( 'new_user_share', $nvr['share'], null === $compare ? null : $this->new_vs_returning( $compare, $user_id )['share'], null !== $compare );
		$kpis['pageviews_per_user'] = Compare::kpi( 'pageviews_per_user', $current['pageviews_per_user'], $previous['pageviews_per_user'] ?? null, null !== $previous );

		$top = $this->data->by_post( $filters, $user_id, 'pageviews', 'desc', 10 );
		$ids = array_map( static fn( array $row ): int => $row['post_id'], $top );
		$old = array();
		if ( null !== $compare && array() !== $ids ) {
			foreach ( $this->data->by_post( $compare, $user_id, 'pageviews', 'desc', 10, 0, $ids ) as $row ) {
				$old[ $row['post_id'] ] = $row['sums']['pageviews'];
			}
		}
		$lines       = $this->sparklines( $filters, $user_id, $ids );
		$top_content = array();
		foreach ( $top as $row ) {
			$top_content[] = $this->post_info( $row['post_id'] ) + array(
				'pageviews' => $row['sums']['pageviews'],
				'change'    => null === $compare ? null : Compare::delta( $row['sums']['pageviews'], $old[ $row['post_id'] ] ?? 0 ),
				'sparkline' => $lines[ $row['post_id'] ] ?? array(),
			);
		}

		return array(
			'range'       => array(
				'from' => $filters->from,
				'to'   => $filters->to,
			),
			'compare'     => null === $compare ? null : array(
				'mode' => $filters->compare,
				'from' => $compare->from,
				'to'   => $compare->to,
			),
			'kpis'        => $kpis,
			'trend'       => $this->trend( $filters, $user_id, $interval, array( 'pageviews', 'users', 'clicks' ) ),
			'interval'    => $interval,
			'channels'    => $this->channels( $filters, $user_id, $compare ),
			'top_content' => $top_content,
			'by_label'    => $this->by_label( $filters, $user_id, $label_type ),
			'has_data'    => $current['pageviews'] > 0 || $current['clicks'] > 0 || $current['impressions'] > 0,
		);
	}

	/**
	 * New and returning users and the new share.
	 *
	 * @param ReportFilters $filters Filters.
	 * @param int           $user_id Reader.
	 * @param int|null      $post_id One post.
	 * @return array{new: int, returning: int, share: float|null}
	 */
	public function new_vs_returning( ReportFilters $filters, int $user_id, ?int $post_id = null ): array {
		$new       = 0;
		$returning = 0;
		foreach ( $this->data->dims( $filters, $user_id, 'new_vs_returning', 'value', $post_id ) as $row ) {
			if ( 'new' === $row['value'] ) {
				$new += $row['sums']['users'];
			} elseif ( 'returning' === $row['value'] ) {
				$returning += $row['sums']['users'];
			}
		}

		return array(
			'new'       => $new,
			'returning' => $returning,
			'share'     => self::share( $new, $new + $returning ),
		);
	}

	/**
	 * Traffic by GA4 default channel group, with each channel's share.
	 *
	 * @param ReportFilters      $filters Filters.
	 * @param int                $user_id Reader.
	 * @param ReportFilters|null $compare Comparison period.
	 * @param int|null           $post_id One post.
	 * @return list<array<string, mixed>>
	 */
	public function channels( ReportFilters $filters, int $user_id, ?ReportFilters $compare = null, ?int $post_id = null ): array {
		$rows  = $this->data->dims( $filters, $user_id, 'channel', 'value', $post_id );
		$total = array_sum( array_map( static fn( array $row ): int => $row['sums']['sessions'] > 0 ? $row['sums']['sessions'] : $row['sums']['pageviews'], $rows ) );
		$old   = array();
		if ( null !== $compare ) {
			foreach ( $this->data->dims( $compare, $user_id, 'channel', 'value', $post_id ) as $row ) {
				$old[ $row['value'] ] = $row['sums']['sessions'] > 0 ? $row['sums']['sessions'] : $row['sums']['pageviews'];
			}
		}
		$out = array();
		foreach ( $rows as $row ) {
			$visits = $row['sums']['sessions'] > 0 ? $row['sums']['sessions'] : $row['sums']['pageviews'];
			$out[]  = array(
				'channel'   => $row['value'],
				'label'     => self::channel_label( $row['value'] ),
				'visits'    => $visits,
				'pageviews' => $row['sums']['pageviews'],
				'users'     => $row['sums']['users'],
				'share'     => self::share( $visits, $total ),
				'change'    => null === $compare ? null : Compare::delta( $visits, $old[ $row['value'] ] ?? 0 ),
			);
		}
		usort( $out, static fn( array $a, array $b ): int => $b['visits'] <=> $a['visits'] );

		return $out;
	}

	/**
	 * Plain channel names (R48 UX pass).
	 *
	 * @param string $channel GA4 channel group.
	 */
	public static function channel_label( string $channel ): string {
		$labels = array(
			'Organic Search' => __( 'Search engines', 'editorialorbit' ),
			'Direct'         => __( 'Direct', 'editorialorbit' ),
			'Organic Social' => __( 'Social media', 'editorialorbit' ),
			'Paid Search'    => __( 'Search ads', 'editorialorbit' ),
			'Referral'       => __( 'Other websites', 'editorialorbit' ),
			'Email'          => __( 'Email', 'editorialorbit' ),
			'Unassigned'     => __( 'Other', 'editorialorbit' ),
		);

		return $labels[ $channel ] ?? $channel;
	}

	/**
	 * Page views by the terms of one label type.
	 *
	 * @param ReportFilters $filters    Filters.
	 * @param int           $user_id    Reader.
	 * @param string        $label_type Slug (first type when empty).
	 * @return array{label_type: array{slug: string, name: string}|null, label_types: list<array{slug: string, name: string}>, rows: list<array{term: int, label: string, pageviews: int}>}
	 */
	public function by_label( ReportFilters $filters, int $user_id, string $label_type ): array {
		$types = array();
		$found = null;
		foreach ( null === $this->label_types ? array() : $this->label_types->all() as $type ) {
			if ( null !== $type->deleted_at ) {
				continue;
			}
			$types[] = array(
				'slug' => $type->slug,
				'name' => $type->name,
			);
			if ( null === $found && ( '' === $label_type || $label_type === $type->slug ) ) {
				$found = $type;
			}
		}
		if ( null === $found ) {
			return array(
				'label_type'  => null,
				'label_types' => $types,
				'rows'        => array(),
			);
		}

		$rows = array();
		foreach ( $this->data->grouped( $filters, $user_id, 'label', $found->taxonomy ) as $row ) {
			$term   = get_term_by( 'term_taxonomy_id', $row['group_id'], $found->taxonomy );
			$rows[] = array(
				'term'      => $row['group_id'],
				'label'     => $term instanceof \WP_Term ? $term->name : '',
				'pageviews' => $row['sums']['pageviews'],
			);
		}

		return array(
			'label_type'  => array(
				'slug' => $found->slug,
				'name' => $found->name,
			),
			'label_types' => $types,
			'rows'        => $rows,
		);
	}
}
