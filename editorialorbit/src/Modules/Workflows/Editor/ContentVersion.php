<?php
/**
 * One saved version of a task's content: a row of `eorb_content_versions` (EO-WF-027).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Editor;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. `version` numbers the versions of one content 1, 2, 3… in the order they were kept
 * (its own sequence, not the content's save counter). `label` is empty, `before_restore:{v}`,
 * `restored:{v}` or free text such as "Imported from CMP" (EO-IMP-011).
 */
final class ContentVersion {

	/**
	 * Build the version.
	 *
	 * @param int                  $id         Row ID.
	 * @param int                  $content_id Content.
	 * @param int                  $version    Version number.
	 * @param array<string, mixed> $doc        The doc as it was.
	 * @param string               $title      The title as it was.
	 * @param string               $label      Label.
	 * @param string|null          $step_event `submitted`, `approved`, `changes_requested`, `sent_back` or null.
	 * @param int|null             $step_id    Workflow step it was kept at.
	 * @param int                  $author_id  Who saved it.
	 * @param string               $created_at When.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $content_id,
		public readonly int $version,
		public readonly array $doc,
		public readonly string $title,
		public readonly string $label,
		public readonly ?string $step_event,
		public readonly ?int $step_id,
		public readonly int $author_id,
		public readonly string $created_at
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row of `eorb_content_versions`.
	 */
	public static function from_row( array $row ): self {
		$doc = Json::decode_or( isset( $row['doc'] ) && is_string( $row['doc'] ) ? $row['doc'] : null, null );

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(int) ( $row['content_id'] ?? 0 ),
			(int) ( $row['version'] ?? 0 ),
			is_array( $doc ) ? $doc : DocSchema::empty_doc(),
			(string) ( $row['title'] ?? '' ),
			(string) ( $row['label'] ?? '' ),
			isset( $row['step_event'] ) && '' !== $row['step_event'] ? (string) $row['step_event'] : null,
			isset( $row['step_id'] ) && is_numeric( $row['step_id'] ) ? (int) $row['step_id'] : null,
			(int) ( $row['author_id'] ?? 0 ),
			(string) ( $row['created_at'] ?? '' )
		);
	}
}
