<?php
/**
 * A task: one row of `eorb_tasks` (R13).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Tasks;

use EditorialOrbit\Core\Refs;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. Dates are UTC database values (`Y-m-d H:i:s`) or null. Change a task through
 * TaskService, never by writing the row directly.
 */
final class Task {

	/**
	 * Build the task.
	 *
	 * @param int         $id                 Task ID.
	 * @param int|null    $post_id            Linked post (unique, nullable).
	 * @param string      $post_type          Post type.
	 * @param string      $title              Title.
	 * @param string      $status             Status slug (never `needs-changes`).
	 * @param int|null    $campaign_id        Primary campaign (Pro).
	 * @param int|null    $assignee_id        Assignee.
	 * @param int         $created_by         Creator, the task author.
	 * @param string|null $planned_at         Planned date.
	 * @param bool        $planned_all_day    Whether the planned date has no time.
	 * @param string|null $due_at             Due date.
	 * @param int|null    $current_run_id     Current workflow run.
	 * @param bool        $has_brief          Whether it has a brief.
	 * @param bool        $is_sent_back       Whether it was sent back (Needs changes).
	 * @param bool        $is_overdue         Whether it is overdue.
	 * @param string      $origin             Where it was created.
	 * @param int|null    $template_id        Template it came from (Pro).
	 * @param string|null $published_at       When the post was published.
	 * @param string|null $completed_at       When the run completed.
	 * @param string|null $reopened_at        When the run was last reopened.
	 * @param string|null $archived_at        When it was archived.
	 * @param string|null $locale             Locale (R54d).
	 * @param int|null    $translation_group  Translation group (R54d).
	 * @param int|null    $refresh_of_task_id Task this one refreshes.
	 * @param bool        $ai_assisted        AI help accepted.
	 * @param int         $ai_share           Percent of AI-marked text.
	 * @param string      $ai_disclosure      AI-use note setting.
	 * @param string      $created_at         Created.
	 * @param string      $updated_at         Last updated.
	 */
	public function __construct(
		public readonly int $id,
		public readonly ?int $post_id,
		public readonly string $post_type,
		public readonly string $title,
		public readonly string $status,
		public readonly ?int $campaign_id,
		public readonly ?int $assignee_id,
		public readonly int $created_by,
		public readonly ?string $planned_at,
		public readonly bool $planned_all_day,
		public readonly ?string $due_at,
		public readonly ?int $current_run_id,
		public readonly bool $has_brief,
		public readonly bool $is_sent_back,
		public readonly bool $is_overdue,
		public readonly string $origin,
		public readonly ?int $template_id,
		public readonly ?string $published_at,
		public readonly ?string $completed_at,
		public readonly ?string $reopened_at,
		public readonly ?string $archived_at,
		public readonly ?string $locale,
		public readonly ?int $translation_group,
		public readonly ?int $refresh_of_task_id,
		public readonly bool $ai_assisted,
		public readonly int $ai_share,
		public readonly string $ai_disclosure,
		public readonly string $created_at,
		public readonly string $updated_at
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row of `eorb_tasks`.
	 */
	public static function from_row( array $row ): self {
		$int  = static fn( string $key ): ?int => isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ? (int) $row[ $key ] : null;
		$str  = static fn( string $key ): ?string => isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && '' !== (string) $row[ $key ] ? (string) $row[ $key ] : null;
		$bool = static fn( string $key ): bool => isset( $row[ $key ] ) && 1 === (int) $row[ $key ];

		return new self(
			(int) $int( 'id' ),
			$int( 'post_id' ),
			(string) ( $str( 'post_type' ) ?? 'post' ),
			(string) ( $row['title'] ?? '' ),
			(string) ( $str( 'status' ) ?? 'draft' ),
			$int( 'campaign_id' ),
			$int( 'assignee_id' ),
			(int) $int( 'created_by' ),
			$str( 'planned_at' ),
			$bool( 'planned_all_day' ),
			$str( 'due_at' ),
			$int( 'current_run_id' ),
			$bool( 'has_brief' ),
			$bool( 'is_sent_back' ),
			$bool( 'is_overdue' ),
			(string) ( $str( 'origin' ) ?? 'ui' ),
			$int( 'template_id' ),
			$str( 'published_at' ),
			$str( 'completed_at' ),
			$str( 'reopened_at' ),
			$str( 'archived_at' ),
			$str( 'locale' ),
			$int( 'translation_group' ),
			$int( 'refresh_of_task_id' ),
			$bool( 'ai_assisted' ),
			(int) $int( 'ai_share' ),
			(string) ( $str( 'ai_disclosure' ) ?? 'auto' ),
			(string) ( $str( 'created_at' ) ?? '' ),
			(string) ( $str( 'updated_at' ) ?? '' )
		);
	}

	/**
	 * The title to show: the stored title, or "Untitled" while it is empty (R96: a task
	 * started from Posts › Add New keeps an empty title until the writer types one).
	 */
	public function display_title(): string {
		return '' === trim( $this->title ) ? __( 'Untitled', 'editorialorbit' ) : $this->title;
	}

	/**
	 * The reference ID, `TSK-{id}`, after the `eorb_task_ref` filter (EO-PLAN-032).
	 */
	public function ref(): string {
		$ref = Refs::task( $this->id );

		/**
		 * Filters a task's reference ID.
		 *
		 * @param string $ref  Reference, e.g. `TSK-42`.
		 * @param Task   $task The task.
		 */
		$filtered = apply_filters( 'eorb_task_ref', $ref, $this );

		return is_string( $filtered ) && '' !== $filtered ? $filtered : $ref;
	}

	/**
	 * Whether the task is archived.
	 */
	public function is_archived(): bool {
		return null !== $this->archived_at;
	}
}
