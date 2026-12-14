<?php
/**
 * Operations stats and KPIs (EO-ANA-001, EO-ANA-016): cycle time, throughput, on-time rate,
 * average task delay and average steps per task.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Computed from EditorialOrbit's own tables; makes no external request (TC-ANA-001h).
 * Durations count calendar days in the site time zone (ANA rule 8).
 *
 * @phpstan-import-type PublishedRow from OpsReportsRepository
 */
class OpsStatsService {

	/**
	 * Build the service.
	 *
	 * @param OpsReportsRepository $repository Reads.
	 * @param bool                 $workflows  Whether the Workflows module is on (step lead time).
	 */
	public function __construct( private OpsReportsRepository $repository, private bool $workflows = true ) {}

	/**
	 * The `GET /reports/operations` body.
	 *
	 * @param ReportFilters $filters Filters.
	 * @return array<string, mixed>
	 */
	public function report( ReportFilters $filters ): array {
		$published = $this->repository->published( $filters );
		$kpis      = $this->kpis( $published, $filters );

		$previous = $filters->previous();
		if ( null !== $previous ) {
			$kpis['previous'] = $this->kpis( $this->repository->published( $previous ), $previous );
		}

		return array(
			'range'              => array(
				'from' => $filters->from,
				'to'   => $filters->to,
			),
			'kpis'               => $kpis,
			'tasks_by_status'    => $this->repository->open_counts( $filters ),
			'published_per_week' => self::per_interval( array_map( static fn( array $row ): ?string => ReportFilters::utc_to_site_day( $row['published_at'] ), $published ), $filters, 'week' ),
			'step_lead_time'     => $this->workflows ? $this->step_lead_time( $filters ) : array(),
			'workflows'          => $this->workflows,
			'empty'              => array() === $published,
		);
	}

	/**
	 * KPI figures for a set of published tasks.
	 *
	 * @param array<int, PublishedRow> $published Published tasks.
	 * @param ReportFilters            $filters   Filters (for the overdue count).
	 * @return array<string, int|float|null>
	 */
	public function kpis( array $published, ReportFilters $filters ): array {
		$cycle   = array();
		$brief   = array();
		$delays  = array();
		$planned = 0;
		$on_time = 0;
		$steps   = array();

		foreach ( $published as $row ) {
			$done    = ReportFilters::utc_to_site_day( $row['published_at'] );
			$created = ReportFilters::utc_to_site_day( $row['created_at'] );
			if ( null === $done ) {
				continue;
			}
			if ( null !== $created ) {
				$cycle[] = max( 0, ReportFilters::span( $created, $done ) - 1 );
			}
			$brief_day = ReportFilters::utc_to_site_day( $row['brief_at'] );
			if ( null !== $brief_day && $brief_day <= $done ) {
				$brief[] = ReportFilters::span( $brief_day, $done ) - 1;
			}
			$plan_day = ReportFilters::utc_to_site_day( $row['planned_at'] );
			if ( null !== $plan_day ) {
				++$planned;
				if ( $done <= $plan_day ) {
					++$on_time;
				} else {
					$delays[] = ReportFilters::span( $plan_day, $done ) - 1;
				}
			}
			if ( $row['steps'] > 0 ) {
				$steps[] = $row['steps'];
			}
		}

		return array(
			'tasks_completed'              => count( $published ),
			'avg_task_duration_days'       => self::mean( $cycle ),
			'avg_task_delay_days'          => self::mean( $delays ),
			'avg_steps_per_task'           => self::mean( $steps ),
			'median_cycle_days'            => self::median( $cycle ),
			'median_brief_to_publish_days' => self::median( $brief ),
			'on_time_rate'                 => $planned > 0 ? round( $on_time / $planned, 4 ) : null,
			'late_count'                   => count( $delays ),
			'overdue_count'                => $this->repository->overdue_count( $filters ),
		);
	}

	/**
	 * Median hours each step took, in workflow order (`step_lead_time[{step_key, name, median_hours}]`).
	 *
	 * @param ReportFilters $filters Filters.
	 * @return list<array{step_key: string, name: string, median_hours: float|null, count: int}>
	 */
	public function step_lead_time( ReportFilters $filters ): array {
		$by_step = array();
		foreach ( $this->repository->finished_steps( $filters ) as $row ) {
			$start = strtotime( $row['started_at'] . ' UTC' );
			$end   = strtotime( $row['completed_at'] . ' UTC' );
			if ( false === $start || false === $end || $end < $start ) {
				continue;
			}
			$key = $row['step_key'];
			if ( ! isset( $by_step[ $key ] ) ) {
				$by_step[ $key ] = array(
					'name'     => $row['name'],
					'position' => $row['position'],
					'hours'    => array(),
				);
			}
			$by_step[ $key ]['hours'][] = ( $end - $start ) / HOUR_IN_SECONDS;
		}

		uasort( $by_step, static fn( array $a, array $b ): int => $a['position'] <=> $b['position'] );

		$out = array();
		foreach ( $by_step as $key => $step ) {
			$median = self::median( $step['hours'] );
			$out[]  = array(
				'step_key'     => (string) $key,
				'name'         => $step['name'],
				'median_hours' => null === $median ? null : round( $median, 1 ),
				'count'        => count( $step['hours'] ),
			);
		}

		return $out;
	}

	/**
	 * Count days into day, week (starting Monday) or month buckets over the whole range,
	 * including empty buckets.
	 *
	 * @param array<int, string|null> $days     Site-time days, one per event.
	 * @param ReportFilters           $filters  Range.
	 * @param string                  $interval `day`, `week` or `month`.
	 * @return list<array{x: string, y: int}>
	 */
	public static function per_interval( array $days, ReportFilters $filters, string $interval ): array {
		$buckets = array();
		foreach ( $filters->each_day() as $day ) {
			$buckets[ self::bucket( $day, $interval ) ] = 0;
		}
		foreach ( $days as $day ) {
			if ( null === $day ) {
				continue;
			}
			$key = self::bucket( $day, $interval );
			if ( isset( $buckets[ $key ] ) ) {
				++$buckets[ $key ];
			}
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
	 * The bucket a day belongs to: the day, the Monday of its week or the first of its month.
	 *
	 * @param string $day      `Y-m-d`.
	 * @param string $interval `day`, `week` or `month`.
	 */
	public static function bucket( string $day, string $interval ): string {
		if ( 'month' === $interval ) {
			return substr( $day, 0, 7 ) . '-01';
		}
		if ( 'week' === $interval ) {
			$weekday = (int) gmdate( 'N', (int) strtotime( $day . ' 00:00:00 UTC' ) );

			return ReportFilters::shift( $day, 1 - $weekday );
		}

		return $day;
	}

	/**
	 * The mean, rounded to one decimal, or null for no values.
	 *
	 * @param array<int, int|float> $values Values.
	 */
	public static function mean( array $values ): ?float {
		return array() === $values ? null : round( array_sum( $values ) / count( $values ), 1 );
	}

	/**
	 * The median, or null for no values.
	 *
	 * @param array<int, int|float> $values Values.
	 */
	public static function median( array $values ): ?float {
		if ( array() === $values ) {
			return null;
		}
		sort( $values );
		$count  = count( $values );
		$middle = intdiv( $count, 2 );

		return (float) ( 0 === $count % 2 ? ( $values[ $middle - 1 ] + $values[ $middle ] ) / 2 : $values[ $middle ] );
	}
}
