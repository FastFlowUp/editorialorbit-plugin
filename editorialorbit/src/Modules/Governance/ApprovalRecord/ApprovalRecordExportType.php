<?php
/**
 * The `approval_record` export type, for downloads (EO-WF-038).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\ApprovalRecord;

use EditorialOrbit\Core\Exports\ExportType;

defined( 'ABSPATH' ) || exit;

/**
 * Registered with ExportService so `GET /exports/{id}` and its file route know who may
 * download the file and what it's called. Its rows are written by ApprovalRecordService in
 * its own job (`eorb_approval_record_export`), not by the CSV job.
 */
final class ApprovalRecordExportType implements ExportType {

	/**
	 * `eorb_manage_settings`.
	 */
	public function capability(): string {
		return 'eorb_manage_settings';
	}

	/**
	 * The CSV columns.
	 *
	 * @return list<string>
	 */
	public function columns(): array {
		return CsvRenderer::columns();
	}

	/**
	 * `approval-records-2026-10-01-2026-10-31.csv` (or `.zip`).
	 *
	 * @param array<string, mixed> $params Parameters.
	 */
	public function file_name( array $params ): string {
		$from = is_string( $params['from'] ?? null ) ? $params['from'] : '';
		$to   = is_string( $params['to'] ?? null ) ? $params['to'] : '';

		return 'approval-records-' . $from . '-' . $to . ( 'pdf_zip' === ( $params['format'] ?? '' ) ? '.zip' : '.csv' );
	}

	/**
	 * Not used: the rows are written by the approval record job.
	 *
	 * @param array<string, mixed> $params  Parameters.
	 * @param string|null          $cursor  Cursor.
	 * @param int                  $limit   Limit.
	 * @param int                  $user_id User.
	 * @return array{rows: list<list<string|int|float|null>>, cursor: string|null}
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		unset( $params, $cursor, $limit, $user_id );

		return array(
			'rows'   => array(),
			'cursor' => null,
		);
	}
}
