<?php
/**
 * The AI usage CSV (`type = ai_usage`, EO-AI-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai;

use EditorialOrbit\Core\Exports\ExportType;

defined( 'ABSPATH' ) || exit;

/**
 * One month's rows: time, user, feature, provider, model, tokens, cost, status, error, post and
 * task. No prompt or answer text (there is none to export).
 */
final class UsageExport implements ExportType {

	public const TYPE = 'ai_usage';

	/**
	 * Build it.
	 *
	 * @param UsageRepository $usage Usage log.
	 */
	public function __construct( private UsageRepository $usage ) {
	}

	/**
	 * `eorb_manage_integrations`.
	 */
	public function capability(): string {
		return 'eorb_manage_integrations';
	}

	/**
	 * Columns.
	 *
	 * @return list<string>
	 */
	public function columns(): array {
		return array( 'time_utc', 'user', 'feature', 'provider', 'model', 'input_tokens', 'output_tokens', 'cost_usd', 'status', 'error_code', 'post_id', 'task_id' );
	}

	/**
	 * `ai-usage-YYYY-MM.csv`.
	 *
	 * @param array<string, mixed> $params Parameters.
	 */
	public function file_name( array $params ): string {
		return 'ai-usage-' . self::month( $params ) . '.csv';
	}

	/**
	 * Rows.
	 *
	 * @param array<string, mixed> $params  Parameters (`month`).
	 * @param string|null          $cursor  Offset.
	 * @param int                  $limit   Rows.
	 * @param int                  $user_id User.
	 * @return array{rows: list<list<string|int|float|null>>, cursor: string|null}
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		$all    = array_reverse( $this->usage->rows( self::month( $params ), 0 ) );
		$offset = null === $cursor ? 0 : (int) $cursor;
		$rows   = array();
		foreach ( array_slice( $all, $offset, $limit ) as $row ) {
			$user   = (int) $row['user_id'] > 0 ? get_userdata( (int) $row['user_id'] ) : false;
			$rows[] = array(
				(string) $row['created_at'],
				false !== $user ? $user->display_name : '',
				(string) $row['feature'],
				(string) $row['provider'],
				(string) $row['model'],
				(int) $row['input_tokens'],
				(int) $row['output_tokens'],
				round( (float) $row['cost_usd'], 6 ),
				(string) $row['status'],
				null !== $row['error_code'] ? (string) $row['error_code'] : '',
				null !== $row['post_id'] ? (int) $row['post_id'] : null,
				null !== $row['task_id'] ? (int) $row['task_id'] : null,
			);
		}
		$next = $offset + count( $rows );

		return array(
			'rows'   => $rows,
			'cursor' => $next < count( $all ) ? (string) $next : null,
		);
	}

	/**
	 * The `month` parameter.
	 *
	 * @param array<string, mixed> $params Parameters.
	 */
	private static function month( array $params ): string {
		$month = $params['month'] ?? '';

		return is_string( $month ) && 1 === preg_match( '/^\d{4}-\d{2}$/', $month ) ? $month : gmdate( 'Y-m' );
	}
}
