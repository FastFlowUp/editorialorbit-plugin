<?php
/**
 * CSV export of one operations chart (`eorb_exports.type = ops_chart`, EO-ANA-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Reports;

use EditorialOrbit\Core\Exports\ExportType;
use EditorialOrbit\Core\Exports\ParamColumns;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * One row per x value with a column per series, exactly as "Show as table" shows it.
 */
final class OpsChartExport implements ExportType, ParamColumns {

	/**
	 * Build the export.
	 *
	 * @param OpsChartTemplates $charts Charts.
	 */
	public function __construct( private OpsChartTemplates $charts ) {}

	/**
	 * `eorb_view_analytics`.
	 */
	public function capability(): string {
		return 'eorb_view_analytics';
	}

	/**
	 * Unused: the header depends on the chart (columns_for()).
	 *
	 * @return list<string>
	 */
	public function columns(): array {
		return array();
	}

	/**
	 * The chart's table header: the x column and one column per series.
	 *
	 * @param array<string, mixed> $params Stored parameters.
	 * @return list<string>
	 */
	public function columns_for( array $params ): array {
		$chart = $this->chart( $params );

		return null === $chart ? array() : array_map( 'strval', self::table( $chart )[0] );
	}

	/**
	 * `ops-{template}-{from}-{to}.csv`.
	 *
	 * @param array<string, mixed> $params Stored parameters.
	 */
	public function file_name( array $params ): string {
		$filters = is_array( $params['filters'] ?? null ) ? $params['filters'] : array();

		return sanitize_file_name( sprintf( 'ops-%s-%s-%s.csv', (string) ( $params['template'] ?? 'chart' ), (string) ( $filters['from'] ?? '' ), (string) ( $filters['to'] ?? '' ) ) );
	}

	/**
	 * All rows in one batch (a chart is small).
	 *
	 * @param array<string, mixed> $params  Stored parameters.
	 * @param string|null          $cursor  Cursor.
	 * @param int                  $limit   Most rows.
	 * @param int                  $user_id User.
	 * @return array{rows: list<list<string|int|float|null>>, cursor: string|null}
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		unset( $limit, $user_id );
		if ( null !== $cursor ) {
			return array(
				'rows'   => array(),
				'cursor' => null,
			);
		}

		$chart = $this->chart( $params );
		$rows  = null === $chart ? array() : self::table( $chart );
		array_shift( $rows );

		return array(
			'rows'   => $rows,
			'cursor' => null,
		);
	}

	/**
	 * The chart the parameters describe, or null.
	 *
	 * @param array<string, mixed> $params Stored parameters.
	 * @return array{template: string, label: string, shape: string, series: list<array{key: string, label: string, points: list<array{x: string, y: int|float|null}>}>, empty: bool}|null
	 */
	private function chart( array $params ): ?array {
		$filters = ReportFilters::from_array( is_array( $params['filters'] ?? null ) ? $params['filters'] : array(), 90 );
		try {
			return $this->charts->chart( (string) ( $params['template'] ?? '' ), $filters, (string) ( $params['interval'] ?? 'week' ), (string) ( $params['group_by'] ?? 'status' ) );
		} catch ( Throwable $error ) {
			unset( $error );
			return null;
		}
	}

	/**
	 * A chart as table rows, header first.
	 *
	 * @param array{shape: string, series: list<array{key: string, label: string, points: list<array{x: string, y: int|float|null}>}>} $chart Chart.
	 * @return list<list<string|int|float|null>>
	 */
	public static function table( array $chart ): array {
		$header = array( 'time' === $chart['shape'] ? __( 'Date', 'editorialorbit' ) : __( 'Name', 'editorialorbit' ) );
		$by_x   = array();
		foreach ( $chart['series'] as $index => $series ) {
			$header[] = $series['label'];
			foreach ( $series['points'] as $point ) {
				$by_x[ $point['x'] ][ $index ] = $point['y'];
			}
		}

		$rows = array( $header );
		foreach ( $by_x as $x => $values ) {
			$row = array( (string) $x );
			foreach ( array_keys( $chart['series'] ) as $index ) {
				$row[] = $values[ $index ] ?? null;
			}
			$rows[] = $row;
		}

		return $rows;
	}
}
