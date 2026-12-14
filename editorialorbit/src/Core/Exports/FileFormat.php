<?php
/**
 * An export type that writes its own file format (XML) instead of CSV rows (EO-PLAN-042).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Exports;

defined( 'ABSPATH' ) || exit;

/**
 * When a type implements this and extension() isn't `csv`, `eorb_export_csv` writes open()
 * first, each row's first cell as it is (already escaped by the type), then close(); the file
 * keeps the extension and `GET /exports/{id}/file` sends a matching content type.
 */
interface FileFormat {

	/**
	 * The file extension for these parameters: `csv` or `xml`.
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function extension( array $params ): string;

	/**
	 * Rows written per run (the CSV default is 1,000).
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function batch_size( array $params ): int;

	/**
	 * Text written before the first row (XML only).
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function open( array $params ): string;

	/**
	 * Text written after the last row (XML only).
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 */
	public function close( array $params ): string;
}
