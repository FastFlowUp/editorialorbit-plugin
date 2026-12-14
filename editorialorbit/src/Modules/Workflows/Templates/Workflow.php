<?php
/**
 * A workflow template (`eorb_workflows`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Templates;

defined( 'ABSPATH' ) || exit;

/**
 * One row per template identity; its steps live on the current version (data-model §3.4).
 */
final class Workflow {

	/**
	 * Build the workflow.
	 *
	 * @param int      $id                 ID.
	 * @param string   $name               Name.
	 * @param int|null $current_version_id Current version row.
	 * @param int      $current_version    Current version number.
	 * @param bool     $is_default         Whether it's the default.
	 * @param bool     $is_active          Whether it can be chosen for new tasks.
	 * @param bool     $is_builtin         Whether it's the built-in "Review and approve".
	 * @param int      $created_by         Creator.
	 * @param string   $created_at         Created (UTC).
	 * @param string   $updated_at         Updated (UTC).
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly ?int $current_version_id,
		public readonly int $current_version,
		public readonly bool $is_default,
		public readonly bool $is_active,
		public readonly bool $is_builtin,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly string $updated_at
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(string) $row['name'],
			null === $row['current_version_id'] ? null : (int) $row['current_version_id'],
			(int) $row['current_version'],
			(bool) (int) $row['is_default'],
			(bool) (int) $row['is_active'],
			(bool) (int) $row['is_builtin'],
			(int) $row['created_by'],
			(string) $row['created_at'],
			(string) $row['updated_at']
		);
	}
}
