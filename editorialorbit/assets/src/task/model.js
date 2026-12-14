/**
 * Pure helpers for the task page: the Steps panel rows from a Run (EO-WF-021), the one
 * primary action (ux-guidelines §5.1) and the task's Started, Due and Completed dates
 * (EO-PLAN-033).
 */
import { __, sprintf } from '@wordpress/i18n';

/** Step run statuses that count as finished. */
const FINISHED = [ 'completed', 'approved', 'skipped' ];

/**
 * Display names of a step's assignees, as one string ("Approver", "Legal · Maya Chen").
 *
 * @param {Object} step Run step (`assignees[]` with `name`).
 * @return {string} Names, or ''.
 */
export function assigneeNames( step ) {
	return ( step?.assignees || [] )
		.map( ( assignee ) => assignee?.name )
		.filter( Boolean )
		.join( ', ' );
}

/**
 * Who a step is with: the person on its step run, else its assignee rule's name. Teams show
 * as a team avatar (R40b).
 *
 * @param {Object} step Run step.
 * @return {{name: string, id: (number|string|undefined), kind: string}|undefined} StepsList assignee.
 */
export function stepAssignee( step ) {
	const person = step?.run?.assignee;
	if ( person?.name ) {
		return { name: person.name, id: person.id, kind: 'person' };
	}
	const names = assigneeNames( step );
	if ( ! names ) {
		return undefined;
	}
	const first = step.assignees[ 0 ] || {};
	return {
		name: names,
		id: first.value ?? names,
		kind: first.type === 'team' ? 'team' : 'person',
	};
}

/**
 * The StepsList state of one step.
 *
 * @param {Object}      step      Run step.
 * @param {number|null} currentId The run's current step.
 * @param {string}      runStatus The run's status.
 * @return {string} `done`, `current`, `sent-back`, `skipped` or `upcoming`.
 */
export function stepState( step, currentId, runStatus ) {
	const status = step?.run?.status;
	if ( status === 'skipped' ) {
		return 'skipped';
	}
	if ( status === 'changes_requested' || status === 'sent_back' ) {
		return 'sent-back';
	}
	if ( FINISHED.includes( status ) ) {
		return 'done';
	}
	if ( runStatus !== 'completed' && step?.id === currentId ) {
		return 'current';
	}
	return 'upcoming';
}

/**
 * The plain-words note under a step: who approved it, or who it waits for.
 *
 * @param {Object} step  Run step.
 * @param {string} state Its StepsList state.
 * @return {string} Note, or ''.
 */
export function stepNote( step, state ) {
	const by = step?.run?.completed_by?.name;
	if ( step?.run?.status === 'approved' ) {
		return by
			? /* translators: %s: person's name. */
			  sprintf( __( 'Approved by %s', 'editorialorbit' ), by )
			: __( 'Approved', 'editorialorbit' );
	}
	if ( state === 'sent-back' && by ) {
		/* translators: %s: person's name. */
		return sprintf( __( 'Asked for changes: %s', 'editorialorbit' ), by );
	}
	if ( state === 'skipped' ) {
		const reason = step?.run?.skipped_reason;
		if ( by && reason ) {
			return sprintf(
				/* translators: 1: person's name, 2: why the step was skipped. */
				__( 'Skipped by %1$s: %2$s', 'editorialorbit' ),
				by,
				reason
			);
		}
		return by
			? /* translators: %s: person's name. */
			  sprintf( __( 'Skipped by %s', 'editorialorbit' ), by )
			: __( 'Skipped', 'editorialorbit' );
	}
	if ( state === 'current' && step?.run?.is_overdue ) {
		// Past its due date (EO-WF-013); the date beside it says when it was due.
		return __( 'Overdue', 'editorialorbit' );
	}
	return '';
}

/**
 * The run's current step (from `steps`), or undefined.
 *
 * @param {Object|null} run Run.
 * @return {Object|undefined} Run step.
 */
export function currentRunStep( run ) {
	const currentId = run?.current_step_id ?? run?.current_step?.id;
	return ( run?.steps || [] ).find( ( step ) => step.id === currentId );
}

/**
 * The steps Ask for changes can send the task back to (EO-WF-011): those above the current
 * step, with the one to offer first: the nearest work step above (usually the writer's),
 * else the first step.
 *
 * @param {Object|null} run Run.
 * @return {{steps: {step: Object, index: number}[], preferred: (Object|undefined)}} Targets.
 */
export function sendBackTargets( run ) {
	const all = run?.steps || [];
	const current = currentRunStep( run );
	const at = current ? all.indexOf( current ) : -1;
	const steps =
		at > 0
			? all.slice( 0, at ).map( ( step, index ) => ( { step, index } ) )
			: [];
	const work = steps.filter( ( { step } ) => ! step.is_approval );
	const preferred = ( work[ work.length - 1 ] || steps[ 0 ] )?.step;
	return { steps, preferred };
}

/**
 * A step with several reviewers is with all of them: "Editor, Managing editor" (EO-WF-036).
 *
 * @param {Object} step Run step (`steps[].reviews`).
 * @return {Object|undefined} StepsList assignee.
 */
function reviewersAssignee( step ) {
	const rows = step?.reviews?.reviewers || [];
	if ( rows.length < 2 ) {
		return undefined;
	}
	return {
		name: rows.map( ( row ) => row.name ).join( ', ' ),
		id: `reviewers-${ step.id }`,
		kind: 'team',
	};
}

/**
 * The Run's steps as StepsList rows (EO-WF-021): number, name, assignee, state.
 *
 * @param {Object|null} run The task's run with its `steps` (`include[]=run`).
 * @return {Object[]} StepsList steps; `[]` without a run.
 */
export function stepsFromRun( run ) {
	if ( ! run || ! Array.isArray( run.steps ) ) {
		return [];
	}
	const currentId = run.current_step_id ?? run.current_step?.id ?? null;
	return run.steps.map( ( step ) => {
		const state = stepState( step, currentId, run.status );
		return {
			id: String( step.id ),
			name: step.name,
			state,
			assignee: reviewersAssignee( step ) || stepAssignee( step ),
			due: step.run?.due_at || undefined,
			completedAt:
				state === 'done' || state === 'sent-back'
					? step.run?.completed_at || undefined
					: undefined,
			note: stepNote( step, state ) || undefined,
			isApproval: Boolean( step.is_approval ),
		};
	} );
}

/**
 * The header's one primary action for this viewer and step (ux-guidelines §5.1), with the
 * secondary that goes beside it. Schedule and Publish join with the Publish tab (M1-T95).
 *
 * @param {Object} task Task with `run.available_actions` (`include[]=run`).
 * @return {{primary: (string|null), secondary: (string|null)}} Action keys.
 */
export function headerActions( task ) {
	const actions = runActions( task );
	if ( actions.includes( 'approve' ) ) {
		return {
			primary: 'approve',
			secondary: actions.includes( 'request_changes' )
				? 'request_changes'
				: null,
		};
	}
	if ( actions.includes( 'submit' ) ) {
		return { primary: 'submit', secondary: null };
	}
	if ( actions.includes( 'complete' ) ) {
		return { primary: 'complete', secondary: null };
	}
	return { primary: null, secondary: null };
}

/** What a published task still offers until it is reopened (EO-WF-022, EO-WF-023). */
const AFTER_PUBLISH = [ 'reopen', 'switch_workflow' ];

/**
 * Whether the task is published and wasn't reopened since: nothing needs doing on its steps
 * (no Approve, Ask for changes, Withdraw, Skip or Reassign) until someone reopens it.
 *
 * @param {Object} task Task with its run (`run.reopened_at` from `include[]=run`).
 * @return {boolean} Settled.
 */
export function isSettledPublished( task ) {
	if ( task?.status !== 'published' ) {
		return false;
	}
	const reopened = task?.run?.reopened_at;
	return (
		! reopened ||
		Boolean(
			task?.published_at &&
				new Date( reopened ) < new Date( task.published_at )
		)
	);
}

/**
 * What the viewer can do on the task's run now (`run.available_actions`), with nothing but
 * Reopen and Change steps once the task is published and not reopened.
 *
 * @param {Object} task Task with its run.
 * @return {string[]} Action keys.
 */
export function runActions( task ) {
	const actions = task?.run?.available_actions || [];
	return isSettledPublished( task )
		? actions.filter( ( key ) => AFTER_PUBLISH.includes( key ) )
		: actions;
}

/**
 * Why Change steps can't be used now, or '' (EO-WF-023: a scheduled task is unscheduled
 * first).
 *
 * @param {Object} task Task.
 * @return {string} Reason.
 */
export function switchBlockedReason( task ) {
	return task?.status === 'scheduled'
		? __( 'Unschedule first', 'editorialorbit' )
		: '';
}

/**
 * Where the Steps panel offers Change steps (EO-WF-023, EO-WF-014): in the notice when the
 * task's type suggests another set (the notice carries the one button), else as a link
 * beside the progress, never both.
 *
 * @param {Object|null} task      Task with `run`.
 * @param {boolean}     canSwitch Change steps is available here.
 * @return {''|'notice'|'link'} Where the action goes.
 */
export function changeStepsPlacement( task, canSwitch ) {
	if ( ! canSwitch ) {
		return '';
	}
	return task?.run?.suggested_workflow && ! switchBlockedReason( task )
		? 'notice'
		: 'link';
}

/**
 * The `GET /users` `can` filter for who may take the current step (EO-WF-016): approvers for
 * an approval step, else people who can edit the task.
 *
 * @param {Object|null} run Run.
 * @return {string} `approve` or `edit_task`.
 */
export function reassignCan( run ) {
	return currentRunStep( run )?.is_approval ? 'approve' : 'edit_task';
}

/** Gate states in which the Approval check has passed (`run.gate_state`). */
const GATE_OPEN = [ 'passed', 'passed_imported', 'overridden' ];

/** Task statuses past approval: nobody is waited for any more. */
const PAST_APPROVAL = [ 'approved', 'scheduled', 'published' ];

/**
 * Whether the run's Approval check has passed (`run.gate.passed` from `include[]=run`, else
 * the summary's `gate_state`).
 *
 * @param {Object|null} run Run.
 * @return {boolean} Passed.
 */
function gateOpen( run ) {
	if ( typeof run?.gate?.passed === 'boolean' ) {
		return run.gate.passed;
	}
	return GATE_OPEN.includes( run?.gate_state ?? run?.gate?.state );
}

/**
 * The current step's reviewer rows (several reviewers, EO-WF-036), or null. The Run's
 * top-level `reviews` can be an earlier step's, so it's matched to the current step.
 *
 * @param {Object|null} run Run.
 * @return {Object|null} `reviews`.
 */
export function currentReviews( run ) {
	const reviews = run?.reviews;
	const current = run?.current_step_id ?? run?.current_step?.id;
	return reviews?.reviewers?.length &&
		current !== undefined &&
		current !== null &&
		String( reviews.step_id ) === String( current )
		? reviews
		: null;
}

/**
 * Who the task waits for while it is in review and the viewer can't approve ("Waiting for
 * Approver"), else ''. Nothing waits once the run is complete, the Approval check has
 * passed or the task is past approval, or when the current approval step isn't open (its
 * step run is approved, skipped or reset).
 *
 * @param {Object} task Task.
 * @return {string} Text.
 */
export function waitingText( task ) {
	const run = task?.run;
	const step = run?.current_step;
	const actions = run?.available_actions || [];
	const row = currentRunStep( run )?.run;
	if (
		! step?.is_approval ||
		actions.includes( 'approve' ) ||
		run?.status === 'completed' ||
		gateOpen( run ) ||
		PAST_APPROVAL.includes( task?.status ) ||
		( row?.status &&
			! [ 'in_progress', 'not_started' ].includes( row.status ) )
	) {
		return '';
	}
	// Several reviewers: the ones still waited for, by name (EO-WF-036).
	const reviews = currentReviews( run );
	const names = (
		reviews
			? reviews.reviewers.filter( ( item ) => item.status === 'pending' )
			: step.assignees || []
	)
		.map( ( item ) => item?.name )
		.filter( Boolean )
		.join( ', ' );
	return names
		? /* translators: %s: who approves, e.g. "Approver" or a person's name. */
		  sprintf( __( 'Waiting for %s', 'editorialorbit' ), names )
		: '';
}

/**
 * The toast after Approve (R170): "Approved · scheduled for {date}" when the task is (or, once
 * the Undo window closes, will be) scheduled for its publish time, else "Approved". Undo
 * reverts both.
 *
 * @param {Object}   result `POST …/run/approve` answer (`scheduled_at`, `task`).
 * @param {Function} format `( iso ) => string`: the date in the site's format.
 * @return {string} Message.
 */
export function approvedMessage( result, format ) {
	// Several reviewers: the step still waits for others, so there's no Undo (EO-WF-036).
	const left = result?.undo_token
		? ''
		: ( currentReviews( result?.run )?.reviewers || [] )
				.filter( ( item ) => item.status === 'pending' )
				.map( ( item ) => item.name )
				.join( ', ' );
	if ( left ) {
		return sprintf(
			/* translators: %s: reviewers still waited for, e.g. "Brand, Legal". */
			__( 'Approved. Still waiting for %s', 'editorialorbit' ),
			left
		);
	}
	const at =
		result?.scheduled_at ||
		( result?.task?.status === 'scheduled'
			? result.task.scheduled_at || result.task.planned_at
			: null );
	return at
		? sprintf(
				/* translators: %s: date and time it publishes. */
				__( 'Approved · scheduled for %s', 'editorialorbit' ),
				format( at )
		  )
		: __( 'Approved', 'editorialorbit' );
}

/**
 * Started, Due and Completed (EO-PLAN-033): the first step's start (else when the task was
 * created), the task's due date, and when the last step finished or the post was published.
 *
 * @param {Object} task Task with its run.
 * @return {{started: (string|null), due: (string|null), completed: (string|null)}} ISO dates.
 */
export function taskDates( task ) {
	const steps = task?.run?.steps || [];
	const starts = steps
		.map( ( step ) => step.run?.started_at )
		.filter( Boolean )
		.sort();
	let completed = task?.published_at || null;
	if ( ! completed && task?.run?.status === 'completed' ) {
		const ends = steps
			.map( ( step ) => step.run?.completed_at )
			.filter( Boolean )
			.sort();
		completed = ends[ ends.length - 1 ] || null;
	}
	return {
		started: starts[ 0 ] || task?.created_at || null,
		due: task?.due_at || null,
		completed,
	};
}

/**
 * "Step 2 of 3", or '' without steps.
 *
 * @param {Object|null} run Run.
 * @return {string} Text.
 */
export function progressText( run ) {
	const total = run?.progress?.total ?? run?.steps?.length ?? 0;
	if ( ! total ) {
		return '';
	}
	if ( run.status === 'completed' ) {
		return __( 'All steps done', 'editorialorbit' );
	}
	const index = ( run.steps || [] ).findIndex(
		( step ) => step.id === ( run.current_step_id ?? run.current_step?.id )
	);
	const position = index >= 0 ? index + 1 : ( run.progress?.done ?? 0 ) + 1;
	return sprintf(
		/* translators: 1: current step number, 2: number of steps. */
		__( 'Step %1$d of %2$d', 'editorialorbit' ),
		Math.min( position, total ),
		total
	);
}

/**
 * What Skip step and Reassign do, in one short sentence for their tooltips on the Steps panel
 * (ux-guidelines §3, R563). Other actions say what they do in their own label.
 *
 * @param {string}  key                         Action key (`skip`, `reassign`).
 * @param {Object}  [step]                      The current run step.
 * @param {boolean} [step.require_skip_comment] Skipping needs a reason.
 * @return {string} The sentence, or ''.
 */
export function stepActionHint( key, step ) {
	if ( key === 'skip' ) {
		return step?.require_skip_comment
			? __(
					'Move on without doing this step. You’ll be asked why; the reason is kept in the history.',
					'editorialorbit'
			  )
			: __(
					'Move on without doing this step. It shows as skipped in the history.',
					'editorialorbit'
			  );
	}
	if ( key === 'reassign' ) {
		return __(
			'Give this step to another person, team or role. They’re told it’s theirs now.',
			'editorialorbit'
		);
	}
	return '';
}
