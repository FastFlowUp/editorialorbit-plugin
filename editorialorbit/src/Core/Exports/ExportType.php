<?php
/**
 * One kind of CSV export (`eorb_exports.type`), such as the Activity log.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Exports;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies the rows of a CSV export in batches. The job (`eorb_export_csv`) writes them; the
 * type only decides who may export, the header row and the rows (data-model.md §3.28, jobs.md).
 */
interface ExportType {

	/**
	 * The capability needed to request the export and to download its file.
	 */
	public function capability(): string;

	/**
	 * The header row, in the order rows() fills the cells.
	 *
	 * @return list<string>
	 */
	public function columns(): array;

	/**
	 * The file name offered on download, without a path, e.g. `activity-log-2026-12-04.csv`.
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function file_name( array $params ): string;

	/**
	 * One batch of rows after `$cursor`, as the requesting user may read them.
	 *
	 * @param array<string, mixed> $params  The stored export parameters (the screen's filters).
	 * @param string|null          $cursor  Where the last batch ended; null for the first batch.
	 * @param int                  $limit   Most rows to return.
	 * @param int                  $user_id The user who asked for the export.
	 * @return array{rows: list<list<string|int|float|null>>, cursor: string|null} The rows and the cursor for the next batch (null when done).
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array;
}
