<?php
/**
 * A step of a workflow version (`eorb_steps`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Templates;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Steps belong to an immutable version, so runs that started on it keep them (EO-WF-009).
 *
 * @phpstan-type Assignee array{type: string, value?: int|string}
 */
final class Step {

	/**
	 * Build the step.
	 *
	 * @param int                             $id                   ID.
	 * @param int                             $workflow_version_id  Version row.
	 * @param int                             $position             Order, from 0.
	 * @param string                          $step_key             Stable key ("same name" rule).
	 * @param string                          $name                 Name.
	 * @param string                          $description          Description.
	 * @param list<array<string, mixed>>      $assignees            Assignee list (`author`, `user`, `team`, `role`).
	 * @param bool                            $assignee_locked      Whether only workflow managers reassign.
	 * @param array<int, string>              $actions              Step actions.
	 * @param array<string, mixed>            $required_fields      `{labels: [], fields: []}`.
	 * @param bool                            $is_approval          Whether it's an approval step.
	 * @param int|null                        $due_offset_days      Due offset.
	 * @param string                          $due_mode             `after_start` or `before_planned`.
	 * @param bool                            $require_skip_comment Whether skipping needs a comment.
	 * @param list<array<string, mixed>>      $escalate_to          Escalation assignees.
	 * @param list<array<string, mixed>>|null $reviewers            Reviewer rows (Pro), null = single assignee.
	 * @param int                             $escalation_delay_days Days overdue before the escalation people hear (EO-WF-013).
	 * @param string                          $review_mode          `all` ("Everyone listed") or `any` ("Any one of them"), EO-WF-036.
	 * @param int                             $min_distinct_approvers 1, or 2 for "Two different people must approve" (EO-WF-036).
	 * @param array<string, mixed>|null       $condition            The step's "Only when…" rule (Pro, EO-WF-037; `run_condition`), null = always runs.
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $workflow_version_id,
		public readonly int $position,
		public readonly string $step_key,
		public readonly string $name,
		public readonly string $description,
		public readonly array $assignees,
		public readonly bool $assignee_locked,
		public readonly array $actions,
		public readonly array $required_fields,
		public readonly bool $is_approval,
		public readonly ?int $due_offset_days,
		public readonly string $due_mode,
		public readonly bool $require_skip_comment,
		public readonly array $escalate_to = array(),
		public readonly ?array $reviewers = null,
		public readonly int $escalation_delay_days = 1,
		public readonly string $review_mode = 'all',
		public readonly int $min_distinct_approvers = 1,
		public readonly ?array $condition = null
	) {
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$list = static function ( $json ): array {
			$value = Json::decode_or( is_string( $json ) ? $json : null, array() );
			return is_array( $value ) ? array_values( $value ) : array();
		};

		$required  = Json::decode_or( is_string( $row['required_fields'] ?? null ) ? $row['required_fields'] : null, array() );
		$reviewers = Json::decode_or( is_string( $row['reviewers'] ?? null ) ? $row['reviewers'] : null, null );
		$condition = Json::decode_or( is_string( $row['run_condition'] ?? null ) ? $row['run_condition'] : null, null );

		return new self(
			(int) $row['id'],
			(int) $row['workflow_version_id'],
			(int) $row['position'],
			(string) $row['step_key'],
			(string) $row['name'],
			(string) ( $row['description'] ?? '' ),
			$list( $row['assignees'] ?? null ),
			(bool) (int) $row['assignee_locked'],
			array_values( array_map( 'strval', $list( $row['actions'] ?? null ) ) ),
			is_array( $required ) ? $required : array(),
			(bool) (int) $row['is_approval'],
			isset( $row['due_offset_days'] ) ? (int) $row['due_offset_days'] : null,
			(string) ( $row['due_mode'] ?? 'after_start' ),
			(bool) (int) ( $row['require_skip_comment'] ?? 0 ),
			$list( $row['escalate_to'] ?? null ),
			is_array( $reviewers ) ? array_values( $reviewers ) : null,
			isset( $row['escalation_delay_days'] ) ? (int) $row['escalation_delay_days'] : 1,
			'any' === ( $row['review_mode'] ?? 'all' ) ? 'any' : 'all',
			2 === (int) ( $row['min_distinct_approvers'] ?? 1 ) ? 2 : 1,
			is_array( $condition ) && array() !== $condition ? $condition : null
		);
	}

	/**
	 * The step as the data a new version is written from (no IDs).
	 *
	 * @return array<string, mixed>
	 */
	public function to_definition(): array {
		return array(
			'step_key'               => $this->step_key,
			'name'                   => $this->name,
			'description'            => $this->description,
			'assignees'              => $this->assignees,
			'assignee_locked'        => $this->assignee_locked,
			'actions'                => $this->actions,
			'required_fields'        => $this->required_fields,
			'is_approval'            => $this->is_approval,
			'due_offset_days'        => $this->due_offset_days,
			'due_mode'               => $this->due_mode,
			'require_skip_comment'   => $this->require_skip_comment,
			'escalate_to'            => $this->escalate_to,
			'escalation_delay_days'  => $this->escalation_delay_days,
			'reviewers'              => $this->reviewers,
			'review_mode'            => $this->review_mode,
			'min_distinct_approvers' => $this->min_distinct_approvers,
			'condition'              => $this->condition,
		);
	}

	/**
	 * Whether this approval step has several reviewers (EO-WF-036, Pro): its reviewer rows
	 * decide, through `eorb_step_reviews`, when it counts as approved.
	 */
	public function has_reviewers(): bool {
		return $this->is_approval && is_array( $this->reviewers ) && array() !== $this->reviewers;
	}

	/**
	 * Whether the step goes to the task author.
	 */
	public function to_author(): bool {
		foreach ( $this->assignees as $assignee ) {
			if ( 'author' === ( $assignee['type'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The first assignee of a type, or null.
	 *
	 * @param string $type `user`, `team` or `role`.
	 * @return int|string|null
	 */
	public function assignee_of( string $type ) {
		foreach ( $this->assignees as $assignee ) {
			if ( isset( $assignee['type'], $assignee['value'] ) && $assignee['type'] === $type ) {
				return 'role' === $type ? (string) $assignee['value'] : (int) $assignee['value'];
			}
		}

		return null;
	}
}
