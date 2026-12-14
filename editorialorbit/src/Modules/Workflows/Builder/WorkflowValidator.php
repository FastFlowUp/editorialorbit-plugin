<?php
/**
 * Checks a workflow body from the vertical builder (SCR-WF-01; EO-WF-008, EO-WF-021).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Builder;

use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Modules\Workflows\Templates\StepActions;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistFeature;
use EditorialOrbit\Modules\Workflows\MultiStepEngine;
use EditorialOrbit\Modules\Workflows\Rules\RuleShape;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Every problem of a body at once, so the builder can mark each step: `400 rest_invalid_param`
 * with `data.params` (summary per top-level field) and `data.steps` (`{index: {field: message}}`),
 * or `400 eorb_workflow_needs_approval` when the steps are fine but none approves, or every
 * approval step has an "Only when…" rule (`data.reason = every_approval_has_rule`, EO-WF-037,
 * WF rule 4). A rule on the first step is marked on that step: the run always starts there
 * (R239). Nothing is saved when it refuses.
 *
 * A clean body comes back normalised (known actions only, offsets in range, keys kept) for the
 * free controller, which stores it as a new version.
 */
class WorkflowValidator {

	/**
	 * Longest step or workflow name (EO-WF-008).
	 */
	public const MAX_NAME = 100;

	/**
	 * Longest step description.
	 */
	public const MAX_DESCRIPTION = 1000;

	/**
	 * Most people, teams or roles on one step (as the free controller).
	 */
	public const MAX_ASSIGNEES = 20;

	/**
	 * Due offsets run from 0 to this many days.
	 */
	public const MAX_DUE_DAYS = 365;

	/**
	 * Due modes (data-model.md §3.6).
	 */
	public const DUE_MODES = array( 'after_start', 'before_planned' );

	/**
	 * Escalation delays run from 0 to this many days (EO-WF-013).
	 */
	public const MAX_ESCALATION_DAYS = 30;

	/**
	 * Most labels and custom fields one step can require (EO-WF-020).
	 */
	public const MAX_REQUIRED = 30;

	/**
	 * Most reviewer rows on one approval step (EO-WF-036).
	 */
	public const MAX_REVIEWERS = 6;

	/**
	 * Build the validator.
	 *
	 * @param TeamRepository|null $teams Teams, for team assignees.
	 */
	public function __construct( private ?TeamRepository $teams = null ) {}

	/**
	 * Check the steps of a body.
	 *
	 * @param mixed $steps Submitted `steps`.
	 * @param mixed $name  Submitted `name`, or null when not sent.
	 * @return list<array<string, mixed>>|WP_Error The normalised steps, or the refusal.
	 */
	public function validate( $steps, $name = null ) {
		$params = array();
		$marked = array();

		if ( null !== $name ) {
			$clean_name = is_string( $name ) ? trim( sanitize_text_field( $name ) ) : '';
			if ( '' === $clean_name || mb_strlen( $clean_name ) > self::MAX_NAME ) {
				$params['name'] = __( 'Use 1 to 100 characters.', 'editorialorbit' );
			}
		}

		if ( ! is_array( $steps ) || ! array_is_list( $steps ) || array() === $steps ) {
			$params['steps'] = __( 'Add at least one step.', 'editorialorbit' );
			return $this->refuse( $params, $marked );
		}

		if ( count( $steps ) > MultiStepEngine::MAX_STEPS ) {
			/* translators: %d: most steps in one set. */
			$params['steps'] = sprintf( __( 'A set can have up to %d steps.', 'editorialorbit' ), MultiStepEngine::MAX_STEPS );
			return $this->refuse( $params, $marked );
		}

		foreach ( $steps as $step ) {
			if ( is_array( $step ) && is_array( $step['reviewers'] ?? null ) && count( $step['reviewers'] ) > self::MAX_REVIEWERS ) {
				return new WP_Error(
					'eorb_reviewer_limit',
					/* translators: %d: most reviewers on one step. */
					sprintf( __( 'A step can have up to %d reviewers.', 'editorialorbit' ), self::MAX_REVIEWERS ),
					array( 'status' => 400 )
				);
			}
		}

		$clean     = array();
		$approvals = 0;
		$unruled   = 0;
		foreach ( $steps as $index => $step ) {
			list( $definition, $errors ) = $this->step( $step );
			if ( 0 === $index && null !== ( $definition['condition'] ?? null ) && ! isset( $errors['condition'] ) ) {
				// The run starts on the first step, so its rule would never be checked (R239).
				$errors['condition'] = __( 'The first step always runs, so it can’t have a rule. Remove the rule, or move the step down.', 'editorialorbit' );
			}
			if ( array() !== $errors ) {
				$marked[ $index ] = $errors;
			}
			if ( ! empty( $definition['is_approval'] ) ) {
				++$approvals;
				if ( self::approves_every_task( $definition ) ) {
					++$unruled;
				}
			}
			$clean[] = $definition;
		}

		if ( array() !== $marked ) {
			$count           = count( $marked );
			$params['steps'] = sprintf(
				/* translators: %d: number of steps with a problem. */
				_n( 'Fix %d step to save. It is marked below.', 'Fix %d steps to save. Each one is marked below.', $count, 'editorialorbit' ),
				$count
			);
		}

		if ( array() !== $params ) {
			return $this->refuse( $params, $marked );
		}

		if ( 0 === $approvals ) {
			return new WP_Error(
				'eorb_workflow_needs_approval',
				__( 'A workflow needs at least one approval step.', 'editorialorbit' ),
				array( 'status' => 400 )
			);
		}

		if ( 0 === $unruled ) {
			// WF rule 4 (EO-WF-037): some tasks would otherwise get no approval at all.
			return new WP_Error(
				'eorb_workflow_needs_approval',
				__( 'Every task needs at least one approval step. Add one without a rule.', 'editorialorbit' ),
				array(
					'status' => 400,
					'reason' => 'every_approval_has_rule',
				)
			);
		}

		return $clean;
	}

	/**
	 * Whether a normalised approval step asks for approval on every task: it has no rule of
	 * its own, and it has no reviewer rows or at least one row without a rule (a step whose
	 * rows all have rules can end with every row "Not needed").
	 *
	 * @param array<string, mixed> $definition Normalised step.
	 */
	public static function approves_every_task( array $definition ): bool {
		if ( null !== ( $definition['condition'] ?? null ) ) {
			return false;
		}
		$reviewers = $definition['reviewers'] ?? null;
		if ( ! is_array( $reviewers ) || array() === $reviewers ) {
			return true;
		}
		foreach ( $reviewers as $reviewer ) {
			if ( null === ( $reviewer['condition'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One step: its normalised definition and its errors by field.
	 *
	 * @param mixed $step Submitted step.
	 * @return array{0: array<string, mixed>, 1: array<string, string>}
	 */
	private function step( $step ): array {
		if ( ! is_array( $step ) ) {
			return array( array(), array( 'name' => __( 'This step is empty.', 'editorialorbit' ) ) );
		}

		$errors      = array();
		$is_approval = ! empty( $step['is_approval'] );

		$name = is_string( $step['name'] ?? null ) ? trim( sanitize_text_field( $step['name'] ) ) : '';
		if ( '' === $name ) {
			$errors['name'] = __( 'Give the step a name.', 'editorialorbit' );
		} elseif ( mb_strlen( $name ) > self::MAX_NAME ) {
			$errors['name'] = __( 'Use up to 100 characters.', 'editorialorbit' );
		}

		$description = is_string( $step['description'] ?? null ) ? sanitize_textarea_field( $step['description'] ) : '';
		if ( mb_strlen( $description ) > self::MAX_DESCRIPTION ) {
			$errors['description'] = __( 'Use up to 1,000 characters.', 'editorialorbit' );
		}

		list( $assignees, $assignee_error ) = $this->assignees( $step['assignees'] ?? array(), $is_approval );
		if ( null !== $assignee_error ) {
			$errors['assignees'] = $assignee_error;
		}

		$offset = $step['due_offset_days'] ?? null;
		if ( '' === $offset ) {
			$offset = null;
		}
		if ( null !== $offset && ( ! is_numeric( $offset ) || (int) $offset != $offset || (int) $offset < 0 || (int) $offset > self::MAX_DUE_DAYS ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "2" and 2 are both whole numbers.
			$errors['due_offset_days'] = __( 'Use a whole number of days from 0 to 365.', 'editorialorbit' );
			$offset                    = null;
		}

		$mode = is_string( $step['due_mode'] ?? null ) ? $step['due_mode'] : 'after_start';
		if ( ! in_array( $mode, self::DUE_MODES, true ) ) {
			$errors['due_mode'] = __( 'Choose when the step is due.', 'editorialorbit' );
			$mode               = 'after_start';
		}

		list( $escalate_to, $escalate_error ) = $this->escalate_to( $step['escalate_to'] ?? array() );
		if ( null !== $escalate_error ) {
			$errors['escalate_to'] = $escalate_error;
		}

		$delay = $step['escalation_delay_days'] ?? null;
		if ( null === $delay || '' === $delay ) {
			$delay = 1;
		}
		if ( ! is_numeric( $delay ) || (int) $delay != $delay || (int) $delay < 0 || (int) $delay > self::MAX_ESCALATION_DAYS ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "2" and 2 are both whole numbers.
			$errors['escalation_delay_days'] = __( 'Use a whole number of days from 0 to 30.', 'editorialorbit' );
			$delay                           = 1;
		}

		$actions = $step['actions'] ?? array();
		if ( ! is_array( $actions ) ) {
			$errors['actions'] = __( 'Choose what they can do from the list.', 'editorialorbit' );
			$actions           = array();
		}
		$known   = StepActions::all();
		$unknown = array_filter( $actions, static fn( $key ): bool => ! is_string( $key ) || ! isset( $known[ $key ] ) );
		if ( array() !== $unknown ) {
			$errors['actions'] = __( 'Choose what they can do from the list.', 'editorialorbit' );
		}

		list( $required, $required_error ) = $this->required_fields( $step['required_fields'] ?? array() );
		if ( null !== $required_error ) {
			$errors['required_fields'] = $required_error;
		}

		$definition = array(
			'name'                  => $name,
			'description'           => $description,
			'assignees'             => $assignees,
			'assignee_locked'       => ! empty( $step['assignee_locked'] ),
			'actions'               => StepActions::clean( $actions ),
			'required_fields'       => $required,
			'is_approval'           => $is_approval,
			'due_offset_days'       => null === $offset ? null : (int) $offset,
			'due_mode'              => $mode,
			'escalate_to'           => $escalate_to,
			'escalation_delay_days' => (int) $delay,
			'require_skip_comment'  => ! empty( $step['require_skip_comment'] ),
		);
		if ( is_string( $step['step_key'] ?? null ) && '' !== $step['step_key'] ) {
			$definition['step_key'] = sanitize_key( $step['step_key'] );
		}

		// The step's own "Only when…" rule (EO-WF-037), stored as `run_condition`.
		list( $definition['condition'], $condition_error ) = self::condition( $step['condition'] ?? null );
		if ( null !== $condition_error ) {
			$errors['condition'] = $condition_error;
		}

		// Several reviewers (EO-WF-036): the step's assignees become every reviewer, so all of
		// them are notified when it starts.
		list( $review, $review_errors ) = $this->review( $step, $is_approval );
		$errors                         = array_merge( $errors, $review_errors );
		$definition                     = array_merge( $definition, $review );
		if ( null !== $review['reviewers'] ) {
			unset( $errors['assignees'] );
			$definition['assignees'] = $this->reviewer_assignees( $review['reviewers'] );
		}

		return array( $definition, $errors );
	}

	/**
	 * An "Only when…" rule in its stored shape (RuleShape), and the error when its shape is
	 * wrong (EO-WF-037; at most RuleShape::MAX_CONDITIONS conditions).
	 *
	 * @param mixed $value Submitted rule.
	 * @return array{0: array<string, mixed>|null, 1: string|null}
	 */
	private static function condition( $value ): array {
		return RuleShape::check( $value );
	}

	/**
	 * A step's reviewer rows, "Who must approve" and "Two different people must approve"
	 * (EO-WF-036): `{reviewers: list|null, review_mode, min_distinct_approvers}` and errors.
	 * Each row has a name (1–100 characters), a key (kept when sent, else made from the name,
	 * unique on the step) and an assignee who can approve (person, team or role).
	 *
	 * @param array<string, mixed> $step        Submitted step.
	 * @param bool                 $is_approval Whether the step approves.
	 * @return array{0: array{reviewers: list<array<string, mixed>>|null, review_mode: string, min_distinct_approvers: int}, 1: array<string, string>}
	 */
	private function review( array $step, bool $is_approval ): array {
		$errors = array();
		$mode   = $step['review_mode'] ?? 'all';
		if ( ! in_array( $mode, array( 'all', 'any' ), true ) ) {
			$errors['review_mode'] = __( 'Choose who must approve.', 'editorialorbit' );
			$mode                  = 'all';
		}
		$min = $step['min_distinct_approvers'] ?? 1;
		if ( ! in_array( $min, array( 1, 2, '1', '2' ), true ) ) {
			$errors['min_distinct_approvers'] = __( 'Choose one or two different people.', 'editorialorbit' );
			$min                              = 1;
		}

		$value     = $step['reviewers'] ?? null;
		$reviewers = null;
		if ( null !== $value && array() !== $value ) {
			if ( ! $is_approval ) {
				$errors['reviewers'] = __( 'Only approval steps can have several reviewers.', 'editorialorbit' );
			} elseif ( ! is_array( $value ) || ! array_is_list( $value ) ) {
				$errors['reviewers'] = __( 'Add reviewers as a list.', 'editorialorbit' );
			} else {
				$reviewers = array();
				foreach ( $value as $reviewer ) {
					$name = is_array( $reviewer ) && is_string( $reviewer['name'] ?? null ) ? trim( sanitize_text_field( $reviewer['name'] ) ) : '';
					if ( '' === $name || mb_strlen( $name ) > self::MAX_NAME ) {
						$errors['reviewers'] = __( 'Give each reviewer a name of up to 100 characters.', 'editorialorbit' );
						break;
					}
					list( $assignee, $error ) = $this->assignees( array( $reviewer['assignee'] ?? null ), true );
					if ( null !== $error ) {
						$errors['reviewers'] = $error;
						break;
					}

					$key = is_string( $reviewer['key'] ?? null ) ? sanitize_key( $reviewer['key'] ) : '';
					$key = '' === $key ? sanitize_key( str_replace( ' ', '_', remove_accents( $name ) ) ) : $key;
					$key = substr( '' === $key ? 'reviewer' : $key, 0, 60 );
					if ( isset( $reviewers[ $key ] ) ) {
						$key = substr( $key, 0, 58 ) . '_' . count( $reviewers );
					}
					list( $condition, $error ) = self::condition( $reviewer['condition'] ?? null );
					if ( null !== $error ) {
						$errors['reviewers'] = $error;
						break;
					}
					$reviewers[ $key ] = array(
						'key'       => $key,
						'name'      => $name,
						'assignee'  => $assignee[0],
						'condition' => $condition,
					);
				}
				$reviewers = array_values( $reviewers );
			}
		}

		if ( 2 === (int) $min && ( null === $reviewers || count( $reviewers ) < 2 ) && ! isset( $errors['reviewers'] ) ) {
			$errors['min_distinct_approvers'] = __( 'Add at least two reviewers for two different people to approve.', 'editorialorbit' );
		}

		return array(
			array(
				'reviewers'              => isset( $errors['reviewers'] ) ? null : $reviewers,
				'review_mode'            => $mode,
				'min_distinct_approvers' => 2 === (int) $min ? 2 : 1,
			),
			$errors,
		);
	}

	/**
	 * Every reviewer's assignee once, as the step's assignees.
	 *
	 * @param list<array<string, mixed>> $reviewers Reviewer rows.
	 * @return list<array<string, mixed>>
	 */
	private function reviewer_assignees( array $reviewers ): array {
		$assignees = array();
		foreach ( $reviewers as $reviewer ) {
			$assignee = $reviewer['assignee'];

			$assignees[ $assignee['type'] . ':' . ( $assignee['value'] ?? '' ) ] = $assignee;
		}

		return array_values( $assignees );
	}

	/**
	 * The labels and custom fields required at a step (EO-WF-020): `{labels: [type slug],
	 * fields: [field key]}`, each one that exists (custom fields turned on), no repeats. An
	 * empty choice is stored as an empty object.
	 *
	 * @param mixed $value Submitted `required_fields`.
	 * @return array{0: array<string, list<string>>, 1: string|null}
	 */
	private function required_fields( $value ): array {
		if ( null === $value || array() === $value ) {
			return array( array(), null );
		}
		if ( ! is_array( $value ) || array_is_list( $value ) || array() !== array_diff( array_keys( $value ), array( 'labels', 'fields' ) ) ) {
			return array( array(), __( 'Choose labels and custom fields from the list.', 'editorialorbit' ) );
		}

		$known = array(
			'labels' => ChecklistFeature::label_type_names(),
			'fields' => ChecklistFeature::field_names(),
		);
		$clean = array();
		$count = 0;
		foreach ( $known as $kind => $names ) {
			$list = $value[ $kind ] ?? array();
			if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
				return array( array(), __( 'Choose labels and custom fields from the list.', 'editorialorbit' ) );
			}
			$keys = array();
			foreach ( $list as $key ) {
				if ( ! is_string( $key ) || ! isset( $names[ $key ] ) ) {
					return array( array(), __( 'Some of these labels or custom fields no longer exist. Remove them, or choose others.', 'editorialorbit' ) );
				}
				if ( ! in_array( $key, $keys, true ) ) {
					$keys[] = $key;
				}
			}
			if ( array() !== $keys ) {
				$clean[ $kind ] = $keys;
				$count         += count( $keys );
			}
		}

		if ( $count > self::MAX_REQUIRED ) {
			/* translators: %d: most labels and fields one step can require. */
			return array( array(), sprintf( __( 'A step can require up to %d labels and custom fields.', 'editorialorbit' ), self::MAX_REQUIRED ) );
		}

		return array( $clean, null );
	}

	/**
	 * Who hears when the step is overdue past its escalation delay (EO-WF-013): people and teams
	 * that exist, no repeats, up to MAX_ASSIGNEES. Empty: no escalation.
	 *
	 * @param mixed $value Submitted `escalate_to`.
	 * @return array{0: list<array<string, mixed>>, 1: string|null}
	 */
	private function escalate_to( $value ): array {
		if ( null === $value ) {
			return array( array(), null );
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return array( array(), __( 'Choose people or teams to tell.', 'editorialorbit' ) );
		}
		if ( count( $value ) > self::MAX_ASSIGNEES ) {
			/* translators: %d: most people or teams to tell. */
			return array( array(), sprintf( __( 'Add up to %d people or teams.', 'editorialorbit' ), self::MAX_ASSIGNEES ) );
		}

		$clean = array();
		foreach ( $value as $entry ) {
			$type  = is_array( $entry ) && is_string( $entry['type'] ?? null ) ? $entry['type'] : '';
			$given = is_array( $entry ) ? ( $entry['value'] ?? null ) : null;
			if ( 'user' === $type ) {
				$user = is_numeric( $given ) ? get_userdata( (int) $given ) : false;
				if ( false === $user ) {
					return array( array(), __( 'Choose people who have an account on this site.', 'editorialorbit' ) );
				}
				$clean[ 'user:' . $user->ID ] = array(
					'type'  => 'user',
					'value' => $user->ID,
				);
			} elseif ( 'team' === $type ) {
				$team = is_numeric( $given ) && null !== $this->teams ? $this->teams->find( (int) $given ) : null;
				if ( null === $team ) {
					return array( array(), __( 'This team was deleted. Choose another team or a person.', 'editorialorbit' ) );
				}
				$clean[ 'team:' . $team->id ] = array(
					'type'  => 'team',
					'value' => $team->id,
				);
			} else {
				return array( array(), __( 'Choose a person or a team to tell.', 'editorialorbit' ) );
			}
		}

		return array( array_values( $clean ), null );
	}

	/**
	 * A step's assignees: a person, a team, the task author (work steps only) or a role whose
	 * people can approve (approval steps). Every step needs someone.
	 *
	 * @param mixed $value       Submitted list.
	 * @param bool  $is_approval Whether the step approves.
	 * @return array{0: list<array<string, mixed>>, 1: string|null}
	 */
	private function assignees( $value, bool $is_approval ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return array( array(), __( 'Choose who does this step.', 'editorialorbit' ) );
		}
		if ( count( $value ) > self::MAX_ASSIGNEES ) {
			/* translators: %d: most people, teams or roles on one step. */
			return array( array(), sprintf( __( 'Add up to %d people, teams or roles.', 'editorialorbit' ), self::MAX_ASSIGNEES ) );
		}

		$clean = array();
		foreach ( $value as $assignee ) {
			$type  = is_array( $assignee ) && is_string( $assignee['type'] ?? null ) ? $assignee['type'] : '';
			$given = is_array( $assignee ) ? ( $assignee['value'] ?? null ) : null;

			switch ( $type ) {
				case 'author':
					if ( $is_approval ) {
						return array( array(), __( 'People can’t approve their own task. Choose someone else.', 'editorialorbit' ) );
					}
					$clean[] = array( 'type' => 'author' );
					break;

				case 'user':
					$user = is_numeric( $given ) ? get_userdata( (int) $given ) : false;
					if ( false === $user ) {
						return array( array(), __( 'Choose people who have an account on this site.', 'editorialorbit' ) );
					}
					if ( $is_approval && ! user_can( $user, 'eorb_approve' ) ) {
						/* translators: %s: person's name. */
						return array( array(), sprintf( __( '%s can’t approve tasks. Give them the Approver role first.', 'editorialorbit' ), $user->display_name ) );
					}
					$clean[] = array(
						'type'  => 'user',
						'value' => $user->ID,
					);
					break;

				case 'team':
					$team = is_numeric( $given ) && null !== $this->teams ? $this->teams->find( (int) $given ) : null;
					if ( null === $team ) {
						return array( array(), __( 'This team was deleted. Choose another team or a person.', 'editorialorbit' ) );
					}
					$clean[] = array(
						'type'  => 'team',
						'value' => $team->id,
					);
					break;

				case 'role':
					$role = is_string( $given ) ? get_role( $given ) : null;
					if ( null === $role || ( $is_approval && ! $role->has_cap( 'eorb_approve' ) ) ) {
						return array( array(), __( 'Choose a role whose people can approve tasks.', 'editorialorbit' ) );
					}
					$clean[] = array(
						'type'  => 'role',
						'value' => $role->name,
					);
					break;

				default:
					return array( array(), __( 'Choose a person, a team or the task’s author.', 'editorialorbit' ) );
			}
		}

		if ( array() === $clean ) {
			return array( array(), $is_approval ? __( 'Choose who approves.', 'editorialorbit' ) : __( 'Choose who does this step.', 'editorialorbit' ) );
		}

		return array( $clean, null );
	}

	/**
	 * `400 rest_invalid_param` with the marked fields and steps.
	 *
	 * @param array<string, string>             $params Top-level field => message.
	 * @param array<int, array<string, string>> $marked Step index => field => message.
	 */
	private function refuse( array $params, array $marked ): WP_Error {
		return new WP_Error(
			'rest_invalid_param',
			/* translators: %s: field names. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $params ) ) ),
			array(
				'status' => 400,
				'params' => $params,
				'steps'  => (object) $marked,
			)
		);
	}
}
