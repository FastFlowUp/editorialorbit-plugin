<?php
/**
 * One reviewer row of a running approval step (`eorb_step_reviews`, EO-WF-036).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Reviewers;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * A reviewer row's state for one attempt of a step (data-model.md §3.43). A new attempt of the
 * step gets new rows; Ask for changes and approval resets put the old attempt's approvals back
 * to `pending` (R18).
 */
final class StepReview {

	public const PENDING           = 'pending';
	public const APPROVED          = 'approved';
	public const CHANGES_REQUESTED = 'changes_requested';
	public const NOT_NEEDED        = 'not_needed';

	public const RULE_APPLIES = 'applies';
	public const RULE_SKIPPED = 'skipped';
	public const RULE_UNKNOWN = 'unknown';

	/**
	 * Build the row.
	 *
	 * @param int                  $id           ID.
	 * @param int                  $step_run_id  Step run (attempt).
	 * @param string               $reviewer_key The reviewer row's key in `eorb_steps.reviewers`.
	 * @param string               $name         Its name ("Legal").
	 * @param array<string, mixed> $assignee     `{type: user|team|role, value}`.
	 * @param string               $status       `pending`, `approved`, `changes_requested` or `not_needed`.
	 * @param int|null             $decided_by   Who decided.
	 * @param string|null          $decided_at   When (UTC).
	 * @param int|null             $comment_id   The Ask for changes comment.
	 * @param string|null          $content_hash The content hash at the decision (R18).
	 * @param string               $rule_result  `applies`, `skipped` or `unknown` (EO-WF-037).
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $step_run_id,
		public readonly string $reviewer_key,
		public readonly string $name,
		public readonly array $assignee,
		public readonly string $status,
		public readonly ?int $decided_by,
		public readonly ?string $decided_at,
		public readonly ?int $comment_id,
		public readonly ?string $content_hash,
		public readonly string $rule_result
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$assignee = Json::decode_or( is_string( $row['assignee'] ?? null ) ? $row['assignee'] : null, array() );

		return new self(
			(int) $row['id'],
			(int) $row['step_run_id'],
			(string) $row['reviewer_key'],
			(string) $row['name'],
			is_array( $assignee ) ? $assignee : array(),
			(string) $row['status'],
			null === $row['decided_by'] ? null : (int) $row['decided_by'],
			null === $row['decided_at'] ? null : (string) $row['decided_at'],
			null === $row['comment_id'] ? null : (int) $row['comment_id'],
			null === $row['content_hash'] ? null : (string) $row['content_hash'],
			(string) $row['rule_result']
		);
	}

	/**
	 * Whether the row counts for the step's rule (a row whose own rule didn't match doesn't).
	 */
	public function counts(): bool {
		return self::RULE_SKIPPED !== $this->rule_result;
	}
}
