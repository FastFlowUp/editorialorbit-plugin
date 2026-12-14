<?php
/**
 * One phase of the import pipeline (importer-bundle.md §2.3 step 4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Modules\Import\ImportContext;

defined( 'ABSPATH' ) || exit;

/**
 * An importer walks the records of one bundle entity in batches. `plan()` says what would
 * happen without writing (dry run, EO-IMP-008); `import()` writes one record and counts it.
 */
interface Importer {

	/**
	 * The bundle entity whose records it walks (`tasks`, …).
	 */
	public function entity(): string;

	/**
	 * The key its counts go under in the report (`tasks`, `task_links`, …).
	 */
	public function report_key(): string;

	/**
	 * The `eorb_import_map` entity it writes, or null (it writes none).
	 */
	public function map_entity(): ?string;

	/**
	 * Whether a dry run plans this phase (false for phases that only add links).
	 */
	public function plans(): bool;

	/**
	 * The records in the order they are imported (e.g. parents first).
	 *
	 * @param ImportContext $context Run.
	 * @return list<array{file: string, record: array<string, mixed>}>
	 */
	public function items( ImportContext $context ): array;

	/**
	 * What would happen to a record: `create`, `update`, `skip_unchanged` or `conflict_local_edit`.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 */
	public function plan( array $record, ImportContext $context ): string;

	/**
	 * Import one record; counts and failures go to the context's report.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file it came from.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void;
}
