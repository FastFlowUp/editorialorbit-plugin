<?php
/**
 * Reports › Content (SCR-ANA-03, EO-ANA-008, EO-ANA-022): performance grouped by post,
 * campaign, label, author or workflow, and the task page's 28-day summary.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Core\Refs;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /reports/content`, `POST /reports/content/export`, the task page summary.
 */
class ContentReportService extends ReportService {

	public const GROUPS   = array( 'post', 'campaign', 'label', 'author', 'workflow' );
	public const ORDERBYS = array( 'pageviews', 'users', 'avg_engagement', 'key_events', 'clicks', 'impressions', 'ctr', 'position' );
	public const COLUMNS  = array( 'pageviews', 'users', 'pageviews_per_user', 'avg_engagement_seconds', 'engagement_rate', 'key_events', 'clicks', 'impressions', 'ctr', 'position' );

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
	 * Check the grouping and sort parameters.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @return array{group_by: string, label_type: string, orderby: string, order: string, page: int, per_page: int}
	 * @throws RestError `400 rest_invalid_param` for a value outside the allow-lists (TC-ANA-008b).
	 */
	public static function options( array $params ): array {
		$errors   = array();
		$group_by = (string) ( $params['group_by'] ?? 'post' );
		if ( ! in_array( $group_by, self::GROUPS, true ) ) {
			$errors['group_by'] = __( 'Group by post, campaign, label, author or workflow.', 'editorialorbit' );
		}
		$orderby = (string) ( $params['orderby'] ?? 'pageviews' );
		if ( ! in_array( $orderby, self::ORDERBYS, true ) ) {
			$errors['orderby'] = __( 'Sort by one of the columns.', 'editorialorbit' );
		}
		$per_page = (int) ( $params['per_page'] ?? 25 );
		if ( $per_page < 1 || $per_page > 100 ) {
			$errors['per_page'] = __( 'Show 1 to 100 rows.', 'editorialorbit' );
		}
		if ( array() !== $errors ) {
			throw new RestError( 'rest_invalid_param', __( 'Invalid parameter(s).', 'editorialorbit' ), 400, array( 'params' => $errors ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON error.
		}

		return array(
			'group_by'   => $group_by,
			'label_type' => sanitize_key( (string) ( $params['label_type'] ?? '' ) ),
			'orderby'    => $orderby,
			'order'      => 'asc' === ( $params['order'] ?? 'desc' ) ? 'asc' : 'desc',
			'page'       => max( 1, (int) ( $params['page'] ?? 1 ) ),
			'per_page'   => $per_page,
		);
	}

	/**
	 * The report.
	 *
	 * @param ReportFilters                                                                                         $filters Filters.
	 * @param int                                                                                                   $user_id Reader.
	 * @param array{group_by: string, label_type: string, orderby: string, order: string, page: int, per_page: int} $options Options.
	 * @return array<string, mixed>
	 */
	public function report( ReportFilters $filters, int $user_id, array $options ): array {
		$compare = $filters->previous();
		$rows    = array();
		$total   = 0;

		if ( 'post' === $options['group_by'] ) {
			$total = $this->data->count_posts( $filters, $user_id );
			$page  = $this->data->by_post( $filters, $user_id, $options['orderby'], $options['order'], $options['per_page'], ( $options['page'] - 1 ) * $options['per_page'] );
			$ids   = array_map( static fn( array $row ): int => $row['post_id'], $page );
			$old   = array();
			if ( null !== $compare && array() !== $ids ) {
				foreach ( $this->data->by_post( $compare, $user_id, 'pageviews', 'desc', count( $ids ), 0, $ids ) as $row ) {
					$old[ $row['post_id'] ] = Compare::figures( $row['sums'] );
				}
			}
			$per = $this->data->per_post_day( $filters, $user_id, $ids );
			foreach ( $page as $row ) {
				$trend = array();
				foreach ( $filters->each_day() as $day ) {
					$trend[] = array(
						'date'      => $day,
						'pageviews' => (int) ( $per[ $row['post_id'] ][ $day ]['pageviews'] ?? 0 ),
						'clicks'    => (int) ( $per[ $row['post_id'] ][ $day ]['clicks'] ?? 0 ),
					);
				}
				$info   = $this->post_info( $row['post_id'] );
				$rows[] = $this->row( $row['post_id'], (string) $info['title'], $row['sums'], null === $compare ? null : ( $old[ $row['post_id'] ] ?? Compare::figures( ReportsData::zero() ) ), $trend ) + array( 'post' => $info );
			}
		} else {
			$taxonomy = '';
			if ( 'label' === $options['group_by'] ) {
				$taxonomy = $this->label_taxonomy( $options['label_type'] );
			}
			$groups = '' === $taxonomy && 'label' === $options['group_by'] ? array() : $this->data->grouped( $filters, $user_id, $options['group_by'], $taxonomy );
			$old    = array();
			if ( null !== $compare && array() !== $groups ) {
				foreach ( $this->data->grouped( $compare, $user_id, $options['group_by'], $taxonomy ) as $row ) {
					$old[ $row['group_id'] ] = Compare::figures( $row['sums'] );
				}
			}
			foreach ( $groups as $row ) {
				$rows[] = $this->row( $row['group_id'], $this->group_label( $options['group_by'], $row['group_id'], $taxonomy, $user_id ), $row['sums'], null === $compare ? null : ( $old[ $row['group_id'] ] ?? Compare::figures( ReportsData::zero() ) ), array() );
			}
			$rows  = self::sort_rows( $rows, $options['orderby'], $options['order'] );
			$total = count( $rows );
			$rows  = array_slice( $rows, ( $options['page'] - 1 ) * $options['per_page'], $options['per_page'] );
		}

		[ $current, $previous ] = $this->figures_pair( $filters, $user_id );
		$unmatched              = $filters->has_filters() ? null : $this->data->totals( $filters, $user_id, 0 );

		return array(
			'group_by'  => $options['group_by'],
			'rows'      => $rows,
			'total'     => $total,
			'totals'    => Compare::kpis( self::COLUMNS, $current, $previous ),
			'trend'     => $this->trend( $filters, $user_id, 'day', array( 'pageviews', 'clicks' ) ),
			'unmatched' => null === $unmatched ? null : array(
				'pageviews' => $unmatched['pageviews'],
				'clicks'    => $unmatched['clicks'],
			),
			'has_data'  => $current['pageviews'] > 0 || $current['clicks'] > 0,
		);
	}

	/**
	 * The task page summary: last 28 days against the 28 before, with a daily trend for the
	 * sparklines (EO-ANA-008).
	 *
	 * @param int $post_id Post.
	 * @param int $user_id Reader.
	 * @return array<string, mixed>
	 */
	public function summary( int $post_id, int $user_id ): array {
		$today                  = ReportFilters::today();
		$filters                = new ReportFilters( ReportFilters::shift( $today, -27 ), $today, 'previous' );
		[ $current, $previous ] = $this->figures_pair( $filters, $user_id, $post_id );

		$before = $filters->previous();

		return array(
			'range'    => array(
				'from' => $filters->from,
				'to'   => $filters->to,
			),
			'compare'  => null === $before ? null : array(
				'from' => $before->from,
				'to'   => $before->to,
			),
			'kpis'     => Compare::kpis( array( 'pageviews', 'users', 'attention_seconds', 'key_events', 'clicks', 'position' ), $current, $previous ),
			'trend'    => $this->trend( $filters, $user_id, 'day', array( 'pageviews', 'clicks' ), $post_id ),
			'has_data' => $current['pageviews'] > 0 || $current['clicks'] > 0 || ( null !== $previous && ( $previous['pageviews'] > 0 || $previous['clicks'] > 0 ) ),
			'url'      => admin_url( 'admin.php?page=eorb-reports&tab=post&post_id=' . $post_id ),
		);
	}

	/**
	 * One table row.
	 *
	 * @param int                                $id       Group ID.
	 * @param string                             $label    Group label.
	 * @param array                              $sums     Sums.
	 * @param array<string, int|float|null>|null $previous Comparison figures.
	 * @param array<int, array<string, mixed>>   $trend    Row trend.
	 * @phpstan-param array{pageviews: int, users: int, engagement_seconds: int, key_events: float, sessions: int, engaged_sessions: int, clicks: int, impressions: int, position_weight: float} $sums
	 * @return array<string, mixed>
	 */
	private function row( int $id, string $label, array $sums, ?array $previous, array $trend ): array {
		$figures = Compare::figures( $sums );
		$row     = array(
			'group_id'    => $id,
			'group_label' => $label,
		);
		foreach ( self::COLUMNS as $column ) {
			$row[ $column ] = $figures[ $column ];
		}
		$row['trend'] = $trend;
		if ( null !== $previous ) {
			$row['previous'] = array_intersect_key( $previous, array_flip( self::COLUMNS ) );
			$row['change']   = array();
			foreach ( self::COLUMNS as $column ) {
				$row['change'][ $column ] = Compare::delta( $figures[ $column ], $previous[ $column ] ?? null, in_array( $column, Compare::RATES, true ) );
			}
		}

		return $row;
	}

	/**
	 * Sort grouped rows in PHP.
	 *
	 * @param array<int, array<string, mixed>> $rows    Rows.
	 * @param string                           $orderby Key.
	 * @param string                           $order   Direction.
	 * @return list<array<string, mixed>>
	 */
	private static function sort_rows( array $rows, string $orderby, string $order ): array {
		$key = 'avg_engagement' === $orderby ? 'avg_engagement_seconds' : $orderby;
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $key, $order ): int {
				$cmp = ( $a[ $key ] ?? 0 ) <=> ( $b[ $key ] ?? 0 );
				return 'asc' === $order ? $cmp : -$cmp;
			}
		);

		return $rows;
	}

	/**
	 * The taxonomy of a label type slug (the first type when empty).
	 *
	 * @param string $slug Slug.
	 */
	private function label_taxonomy( string $slug ): string {
		foreach ( null === $this->label_types ? array() : $this->label_types->all() as $type ) {
			if ( null === $type->deleted_at && ( '' === $slug || $type->slug === $slug ) ) {
				return $type->taxonomy;
			}
		}

		return '';
	}

	/**
	 * A group's name. A campaign the reader can't view shows its reference, not its title.
	 *
	 * @param string $group_by Grouping.
	 * @param int    $id       Group ID.
	 * @param string $taxonomy Label taxonomy.
	 * @param int    $user_id  Reader.
	 */
	private function group_label( string $group_by, int $id, string $taxonomy, int $user_id ): string {
		if ( 0 === $id ) {
			return array(
				'campaign' => __( 'No campaign', 'editorialorbit' ),
				'author'   => __( 'Unknown author', 'editorialorbit' ),
				'workflow' => __( 'No workflow', 'editorialorbit' ),
			)[ $group_by ] ?? __( 'None', 'editorialorbit' );
		}
		switch ( $group_by ) {
			case 'author':
				$user = get_userdata( $id );
				return false === $user ? '' : $user->display_name;
			case 'label':
				$term = get_term_by( 'term_taxonomy_id', $id, $taxonomy );
				return $term instanceof \WP_Term ? $term->name : '';
			case 'campaign':
				return user_can( $user_id, 'eorb_view_campaign', $id ) ? $this->data->name_of( $group_by, $id ) : Refs::campaign( $id );
			default:
				return $this->data->name_of( $group_by, $id );
		}
	}
}
