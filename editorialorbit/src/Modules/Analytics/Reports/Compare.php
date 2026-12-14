<?php
/**
 * Compare to the previous period, and the figures every report derives from sums
 * (EO-ANA-019, analytics.md §8 "Report maths").
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Deltas carry both forms so the Value/% toggle needs no new request: `value` (absolute change;
 * percentage points for rates) and `pct` (percent change; null when the previous value is 0,
 * which the UI shows as "New"). Average position is lower-is-better (`better` says which way).
 *
 * @phpstan-import-type Sums from ReportsData
 */
final class Compare {

	/**
	 * Metrics where lower is better.
	 */
	public const LOWER_IS_BETTER = array( 'position' );

	/**
	 * Metrics that are rates (deltas in points).
	 */
	public const RATES = array( 'engagement_rate', 'ctr', 'scroll_90_rate', 'share_of_all', 'new_user_share' );

	/**
	 * Derived figures from sums: average attention time = engagement seconds ÷ users;
	 * engagement rate = engaged sessions ÷ sessions; CTR and position recomputed from the sums.
	 *
	 * @param array $sums Sums.
	 * @phpstan-param Sums $sums
	 * @return array<string, int|float|null>
	 */
	public static function figures( array $sums ): array {
		return array(
			'pageviews'              => $sums['pageviews'],
			'users'                  => $sums['users'],
			'pageviews_per_user'     => $sums['users'] > 0 ? round( $sums['pageviews'] / $sums['users'], 2 ) : null,
			'attention_seconds'      => $sums['users'] > 0 ? (int) round( $sums['engagement_seconds'] / $sums['users'] ) : null,
			'engagement_rate'        => $sums['sessions'] > 0 ? round( $sums['engaged_sessions'] / $sums['sessions'], 4 ) : null,
			'sessions'               => $sums['sessions'],
			'engaged_sessions'       => $sums['engaged_sessions'],
			'key_events'             => $sums['key_events'],
			'clicks'                 => $sums['clicks'],
			'impressions'            => $sums['impressions'],
			'ctr'                    => $sums['impressions'] > 0 ? round( $sums['clicks'] / $sums['impressions'], 4 ) : null,
			'position'               => $sums['impressions'] > 0 ? round( $sums['position_weight'] / $sums['impressions'], 1 ) : null,
			'avg_engagement_seconds' => $sums['users'] > 0 ? (int) round( $sums['engagement_seconds'] / $sums['users'] ) : null,
		);
	}

	/**
	 * One KPI: `{value, previous, delta: {value, pct, new}, better}`.
	 *
	 * @param string         $metric   Metric key.
	 * @param int|float|null $value    This period.
	 * @param int|float|null $previous Comparison period (null when not comparing).
	 * @param bool           $comparing Whether a comparison is on.
	 * @return array{value: int|float|null, previous: int|float|null, delta: array{value: int|float|null, pct: float|null, new: bool}|null, better: string|null}
	 */
	public static function kpi( string $metric, $value, $previous, bool $comparing = true ): array {
		if ( ! $comparing ) {
			return array(
				'value'    => $value,
				'previous' => null,
				'delta'    => null,
				'better'   => null,
			);
		}

		$delta = self::delta( $value, $previous, in_array( $metric, self::RATES, true ) );
		$up    = null === $delta['value'] ? null : ( $delta['value'] > 0 ? 'up' : ( $delta['value'] < 0 ? 'down' : 'flat' ) );
		if ( null !== $up && 'flat' !== $up && in_array( $metric, self::LOWER_IS_BETTER, true ) ) {
			$better = 'up' === $up ? 'worse' : 'better';
		} else {
			$better = null === $up || 'flat' === $up ? 'flat' : ( 'up' === $up ? 'better' : 'worse' );
		}

		return array(
			'value'    => $value,
			'previous' => $previous,
			'delta'    => $delta,
			'better'   => $better,
		);
	}

	/**
	 * The change from `$previous` to `$current` (TC-ANA-019b): previous 0 → "New";
	 * 200 → 150 is −50 / −25%. Rates change in points (0.61 → 0.63 is +2.0 points).
	 *
	 * @param int|float|null $current  Current.
	 * @param int|float|null $previous Previous.
	 * @param bool           $rate     Whether the values are rates (0–1).
	 * @return array{value: int|float|null, pct: float|null, new: bool}
	 */
	public static function delta( $current, $previous, bool $rate = false ): array {
		if ( null === $current || null === $previous ) {
			return array(
				'value' => null,
				'pct'   => null,
				'new'   => null !== $current && null === $previous && $current > 0,
			);
		}
		if ( $rate ) {
			return array(
				'value' => round( ( $current - $previous ) * 100, 1 ),
				'pct'   => 0 == $previous ? null : round( ( $current - $previous ) / $previous * 100, 1 ), // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 0 and 0.0.
				'new'   => 0 == $previous && $current > 0, // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 0 and 0.0.
			);
		}
		$diff = $current - $previous;

		return array(
			'value' => is_float( $diff ) ? round( $diff, 2 ) : $diff,
			'pct'   => 0 == $previous ? null : round( $diff / $previous * 100, 1 ), // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 0 and 0.0.
			'new'   => 0 == $previous && $current > 0, // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 0 and 0.0.
		);
	}

	/**
	 * KPIs for a set of keys from two figure sets.
	 *
	 * @param array<int, string>                 $keys     Metric keys.
	 * @param array<string, int|float|null>      $current  This period's figures.
	 * @param array<string, int|float|null>|null $previous Comparison figures, or null.
	 * @return array<string, array<string, mixed>>
	 */
	public static function kpis( array $keys, array $current, ?array $previous ): array {
		$out = array();
		foreach ( $keys as $key ) {
			$out[ $key ] = self::kpi( $key, $current[ $key ] ?? null, null === $previous ? null : ( $previous[ $key ] ?? null ), null !== $previous );
		}

		return $out;
	}
}
