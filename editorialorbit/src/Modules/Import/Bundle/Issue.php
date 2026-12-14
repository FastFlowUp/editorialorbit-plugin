<?php
/**
 * One validation error or warning (EO-IMP-001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Bundle;

defined( 'ABSPATH' ) || exit;

/**
 * Which file, which record, why: the shape the report lists (importer-bundle.md §2.3).
 */
final class Issue {

	/**
	 * Build an issue.
	 *
	 * @param string      $file      File in the bundle.
	 * @param string|null $source_id Record source ID, when the issue is about one record.
	 * @param string      $reason    Plain reason.
	 * @param string      $code      Machine code (`checksum_mismatch`, `missing_reference`, `schema`…).
	 */
	public function __construct(
		public readonly string $file,
		public readonly ?string $source_id,
		public readonly string $reason,
		public readonly string $code = 'invalid'
	) {
	}

	/**
	 * Array form for the report.
	 *
	 * @return array{file: string, source_id: string|null, code: string, reason: string}
	 */
	public function to_array(): array {
		return array(
			'file'      => $this->file,
			'source_id' => $this->source_id,
			'code'      => $this->code,
			'reason'    => $this->reason,
		);
	}
}
