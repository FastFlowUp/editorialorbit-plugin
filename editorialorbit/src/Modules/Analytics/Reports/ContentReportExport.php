<?php
/**
 * CSV of Reports › Content as shown (`eorb_exports.type = content_report`, EO-ANA-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

use EditorialOrbit\Core\Exports\ExportType;
use EditorialOrbit\Core\Exports\ParamColumns;
use EditorialOrbit\Modules\Plan\Reports\ReportFilters;

defined( 'ABSPATH' ) || exit;

/**
 * Same grouping, range and filters as the screen; rows limited to posts the requester can read.
 * Kept 24 hours like other screen exports.
 */
final class ContentReportExport implements ExportType, ParamColumns {

	/**
	 * Build the export.
	 *
	 * @param ContentReportService $content Report.
	 */
	public function __construct( private ContentReportService $content ) {}

	/**
	 * `eorb_view_analytics`.
	 */
	public function capability(): string {
		return 'eorb_view_analytics';
	}

	/**
	 * Unused (columns_for()).
	 *
	 * @return list<string>
	 */
	public function columns(): array {
		return array();
	}

	/**
	 * Header: the group, then the figures.
	 *
	 * @param array<string, mixed> $params Stored parameters.
	 * @return list<string>
	 */
	public function columns_for( array $params ): array {
		$group = is_array( $params['options'] ?? null ) ? (string) ( $params['options']['group_by'] ?? 'post' ) : 'post';
		$head  = array(
			'post'     => __( 'Post', 'editorialorbit' ),
			'campaign' => __( 'Campaign', 'editorialorbit' ),
			'label'    => __( 'Label', 'editorialorbit' ),
			'author'   => __( 'Author', 'editorialorbit' ),
			'workflow' => __( 'Workflow', 'editorialorbit' ),
		)[ $group ] ?? __( 'Post', 'editorialorbit' );

		return array(
			$head,
			__( 'Page views', 'editorialorbit' ),
			__( 'Visitors (sum of daily)', 'editorialorbit' ),
			__( 'Page views per visitor', 'editorialorbit' ),
			__( 'Time on page (seconds)', 'editorialorbit' ),
			__( 'Engagement rate', 'editorialorbit' ),
			__( 'Goals', 'editorialorbit' ),
			__( 'Search clicks', 'editorialorbit' ),
			__( 'Impressions', 'editorialorbit' ),
			__( 'Click rate', 'editorialorbit' ),
			__( 'Average position', 'editorialorbit' ),
		);
	}

	/**
	 * `content-performance-{from}-{to}.csv`.
	 *
	 * @param array<string, mixed> $params Stored parameters.
	 */
	public function file_name( array $params ): string {
		$filters = is_array( $params['filters'] ?? null ) ? $params['filters'] : array();

		return sanitize_file_name( sprintf( 'content-performance-%s-%s.csv', (string) ( $filters['from'] ?? '' ), (string) ( $filters['to'] ?? '' ) ) );
	}

	/**
	 * One page of 100 rows per batch.
	 *
	 * @param array<string, mixed> $params  Stored parameters.
	 * @param string|null          $cursor  Page number.
	 * @param int                  $limit   Most rows.
	 * @param int                  $user_id Requester.
	 * @return array{rows: list<list<string|int|float|null>>, cursor: string|null}
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		unset( $limit );
		$page    = null === $cursor ? 1 : max( 1, (int) $cursor );
		$options = is_array( $params['options'] ?? null ) ? $params['options'] : array();
		$options = ContentReportService::options(
			array_merge(
				$options,
				array(
					'page'     => $page,
					'per_page' => 100,
				)
			)
		);
		$filters = ReportFilters::from_array( is_array( $params['filters'] ?? null ) ? $params['filters'] : array() );
		$report  = $this->content->report( $filters, $user_id, $options );

		$rows = array();
		foreach ( (array) $report['rows'] as $row ) {
			$rows[] = array(
				(string) $row['group_label'],
				$row['pageviews'],
				$row['users'],
				$row['pageviews_per_user'],
				$row['avg_engagement_seconds'],
				$row['engagement_rate'],
				$row['key_events'],
				$row['clicks'],
				$row['impressions'],
				$row['ctr'],
				$row['position'],
			);
		}
		$more = $page * 100 < (int) $report['total'];

		return array(
			'rows'   => $rows,
			'cursor' => $more ? (string) ( $page + 1 ) : null,
		);
	}
}
