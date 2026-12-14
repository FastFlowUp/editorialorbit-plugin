<?php
/**
 * Task counts and progress of a campaign (EO-PLAN-013).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Pure arithmetic over the repository's task rows. A task linked to several campaigns of the
 * same set counts once (Plan rule 12). Done = published; late = overdue and not published.
 *
 * On-time rate (EO-PLAN-020, M1-T101): of the published tasks that have a planned date, the
 * percentage published on or before the planned day, both read as calendar days in the site
 * timezone (the same rule as the operations stats, EO-ANA-001). Null when no published task
 * has a planned date.
 *
 * @phpstan-type TaskRow array{task_id: int, campaign_id: int, status: string, overdue: bool, planned_at?: string|null, published_at?: string|null}
 * @phpstan-type Stats array{tasks_total: int, by_status: array<string, int>, published: int, published_pct: int, overdue: int, on_time: int, on_time_rate: int|null}
 * @phpstan-type Progress array{done: int, late: int, other: int, total: int}
 */
final class CampaignProgress {

	public const PUBLISHED = 'published';

	/**
	 * Counts over the tasks linked to any of the campaigns.
	 *
	 * @param array<int, mixed> $rows         Task rows (any campaigns).
	 * @phpstan-param list<TaskRow> $rows
	 * @param int[]             $campaign_ids The campaigns to count (the campaign alone, or with its descendants).
	 * @param DateTimeZone|null $timezone     Site timezone for the on-time days (UTC when null).
	 * @return Stats
	 */
	public static function stats( array $rows, array $campaign_ids, ?DateTimeZone $timezone = null ): array {
		$wanted = array_fill_keys( $campaign_ids, true );
		$tasks  = array();
		foreach ( $rows as $row ) {
			if ( isset( $wanted[ $row['campaign_id'] ] ) ) {
				$tasks[ $row['task_id'] ] = $row;
			}
		}

		$by_status = array();
		$published = 0;
		$overdue   = 0;
		$timed     = 0;
		$on_time   = 0;
		foreach ( $tasks as $row ) {
			$by_status[ $row['status'] ] = ( $by_status[ $row['status'] ] ?? 0 ) + 1;
			if ( self::PUBLISHED === $row['status'] ) {
				++$published;
				$in_time = self::on_time( $row['planned_at'] ?? null, $row['published_at'] ?? null, $timezone );
				if ( null !== $in_time ) {
					++$timed;
					$on_time += $in_time ? 1 : 0;
				}
			} elseif ( $row['overdue'] ) {
				++$overdue;
			}
		}

		$total = count( $tasks );

		return array(
			'tasks_total'   => $total,
			'by_status'     => $by_status,
			'published'     => $published,
			'published_pct' => $total > 0 ? (int) round( 100 * $published / $total ) : 0,
			'overdue'       => $overdue,
			'on_time'       => $on_time,
			'on_time_rate'  => $timed > 0 ? (int) round( 100 * $on_time / $timed ) : null,
		);
	}

	/**
	 * Whether a task was published on or before its planned day (site timezone), or null when
	 * either time is missing.
	 *
	 * @param string|null       $planned_at   Planned time, UTC `Y-m-d H:i:s`.
	 * @param string|null       $published_at Published time, UTC.
	 * @param DateTimeZone|null $timezone     Site timezone (UTC when null).
	 */
	public static function on_time( ?string $planned_at, ?string $published_at, ?DateTimeZone $timezone = null ): ?bool {
		if ( null === $planned_at || null === $published_at || '' === $planned_at || '' === $published_at ) {
			return null;
		}

		$utc      = new DateTimeZone( 'UTC' );
		$timezone = $timezone ?? $utc;
		try {
			$planned   = ( new DateTimeImmutable( $planned_at, $utc ) )->setTimezone( $timezone )->format( 'Y-m-d' );
			$published = ( new DateTimeImmutable( $published_at, $utc ) )->setTimezone( $timezone )->format( 'Y-m-d' );
		} catch ( Exception $error ) {
			return null;
		}

		return $published <= $planned;
	}

	/**
	 * The progress bar: done, late and the rest (EO-PLAN-013, EO-PLAN-027).
	 *
	 * @param array<string, mixed> $stats Counts.
	 * @phpstan-param Stats $stats
	 * @return Progress
	 */
	public static function progress( array $stats ): array {
		$total = $stats['tasks_total'];
		$done  = $stats['published'];
		$late  = $stats['overdue'];

		return array(
			'done'  => $done,
			'late'  => $late,
			'other' => max( 0, $total - $done - $late ),
			'total' => $total,
		);
	}
}
