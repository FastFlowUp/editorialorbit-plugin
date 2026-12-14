<?php
/**
 * `eorb_ai_usage`: one row per AI call, metadata only (EO-AI-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai;

use EditorialOrbit\Core\Database\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Columns: time, month (site timezone), user, feature, provider, model, input and output
 * tokens, estimated cost, status (`ok`, `failed`, `refused_cap`, `refused_rate`), error code,
 * duration, post and task. There is no column for the prompt or the answer (AI rule 5).
 *
 * Month totals are cached for 60 seconds in the object cache and dropped on every insert
 * (security.md §4).
 */
class UsageRepository extends Repository {

	public const STATUSES = array( 'ok', 'failed', 'refused_cap', 'refused_rate', 'refused_credits' );

	private const CACHE_GROUP = 'eorb_ai_usage';

	/**
	 * Record one call.
	 *
	 * @param array{user_id: int, feature: string, provider: string, model?: string, input_tokens?: int, output_tokens?: int, cost_usd?: float|null, status: string, error_code?: string|null, duration_ms?: int, post_id?: int|null, task_id?: int|null} $row Row.
	 * @param string                                                                                                                                                                                                                                      $month `YYYY-MM` in the site timezone.
	 * @return int Row ID.
	 */
	public function record( array $row, string $month ): int {
		$id = $this->insert_row(
			'ai_usage',
			array(
				'created_at'    => $this->now(),
				'usage_month'   => $month,
				'user_id'       => max( 0, (int) $row['user_id'] ),
				'feature'       => substr( $row['feature'], 0, 32 ),
				'provider'      => substr( $row['provider'], 0, 20 ),
				'model'         => substr( (string) ( $row['model'] ?? '' ), 0, 100 ),
				'input_tokens'  => max( 0, (int) ( $row['input_tokens'] ?? 0 ) ),
				'output_tokens' => max( 0, (int) ( $row['output_tokens'] ?? 0 ) ),
				'cost_usd'      => (float) ( $row['cost_usd'] ?? 0 ),
				'status'        => in_array( $row['status'], self::STATUSES, true ) ? $row['status'] : 'failed',
				'error_code'    => isset( $row['error_code'] ) ? substr( (string) $row['error_code'], 0, 64 ) : null,
				'duration_ms'   => max( 0, (int) ( $row['duration_ms'] ?? 0 ) ),
				'post_id'       => ! empty( $row['post_id'] ) ? (int) $row['post_id'] : null,
				'task_id'       => ! empty( $row['task_id'] ) ? (int) $row['task_id'] : null,
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%f', '%s', '%s', '%d', '%d', '%d' )
		);
		wp_cache_delete( 'totals_' . $month, self::CACHE_GROUP );

		return $id;
	}

	/**
	 * A month's totals of billed calls: `{tokens, cost}`.
	 *
	 * @param string $month `YYYY-MM`.
	 * @return array{tokens: int, cost: float}
	 */
	public function month_totals( string $month ): array {
		$cached = wp_cache_get( 'totals_' . $month, self::CACHE_GROUP );
		if ( is_array( $cached ) && isset( $cached['tokens'], $cached['cost'] ) ) {
			return array(
				'tokens' => (int) $cached['tokens'],
				'cost'   => (float) $cached['cost'],
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository; cached above.
		$row    = $this->db->get_row(
			$this->db->prepare(
				'SELECT COALESCE(SUM(input_tokens + output_tokens), 0) AS tokens, COALESCE(SUM(cost_usd), 0) AS cost FROM %i WHERE usage_month = %s',
				$this->table( 'ai_usage' ),
				$month
			),
			ARRAY_A
		);
		$totals = array(
			'tokens' => (int) ( $row['tokens'] ?? 0 ),
			'cost'   => round( (float) ( $row['cost'] ?? 0 ), 6 ),
		);
		wp_cache_set( 'totals_' . $month, $totals, self::CACHE_GROUP, 60 );

		return $totals;
	}

	/**
	 * Totals grouped by a column.
	 *
	 * @param string $month `YYYY-MM`.
	 * @param string $by    `feature` or `user_id`.
	 * @return list<array{key: string, calls: int, input_tokens: int, output_tokens: int, cost_usd: float}>
	 */
	public function grouped( string $month, string $by ): array {
		$column = 'user_id' === $by ? 'user_id' : 'feature';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository; a report.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT %i AS k, COUNT(*) AS calls, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens, SUM(cost_usd) AS cost_usd FROM %i WHERE usage_month = %s GROUP BY %i ORDER BY cost_usd DESC, calls DESC',
				$column,
				$this->table( 'ai_usage' ),
				$month,
				$column
			),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ): array => array(
				'key'           => (string) $row['k'],
				'calls'         => (int) $row['calls'],
				'input_tokens'  => (int) $row['input_tokens'],
				'output_tokens' => (int) $row['output_tokens'],
				'cost_usd'      => round( (float) $row['cost_usd'], 6 ),
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * The latest rows of a month (newest first).
	 *
	 * @param string $month `YYYY-MM`.
	 * @param int    $limit Rows (0 = all, for the CSV).
	 * @return list<array<string, mixed>>
	 */
	public function rows( string $month, int $limit = 100 ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- repository.
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT id, created_at, user_id, feature, provider, model, input_tokens, output_tokens, cost_usd, status, error_code, duration_ms, post_id, task_id FROM %i WHERE usage_month = %s ORDER BY id DESC LIMIT %d',
				$this->table( 'ai_usage' ),
				$month,
				$limit > 0 ? $limit : PHP_INT_MAX
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_values( $rows ) : array();
	}
}
