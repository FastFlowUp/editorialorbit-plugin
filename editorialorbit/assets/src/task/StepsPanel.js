/**
 * The Steps panel (SCR-WF-02, M1-T99, EO-WF-021, EO-WF-005): where the task is in its steps
 * and who acts next. Steps are listed top to bottom with number, name, assignee and status;
 * the current step is open with its actions as secondary buttons (the header holds the one
 * primary, R48). Free's single approval step uses the same layout. Above the list: the
 * task's Started, Due and Completed dates; below it: who follows the task (EO-PLAN-036).
 * Reassign step (EO-WF-016), Reopen task (EO-WF-022) and Change steps (EO-WF-023) open
 * their dialogs here (RunDialogs.js); a published task offers nothing else until reopened.
 */
import { StepLines } from './extra-slots';
import { Suspense, lazy, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Avatar,
	AvatarGroup,
	Banner,
	Button,
	DescriptionList,
	IconInfo,
	IconSteps,
	IconTile,
	ProgressBar,
	StepsList,
	Tooltip,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { taskCalls } from './api';
import {
	progressText,
	changeStepsPlacement,
	runActions,
	currentRunStep,
	stepActionHint,
	stepAssignee,
	stepsFromRun,
	switchBlockedReason,
	taskDates,
} from './model';
import { Deferred } from './Deferred';
import { NeededList } from './NeededList';
import { StepTodo } from './StepTodo';
import { editSendsBack } from './todo';
import { missingReason } from './required';

// Reassign step, Reopen task and Change steps load with their chunk the first time one opens.
const runDialog = ( name ) =>
	lazy( () =>
		import(
			/* webpackChunkName: "task-step-dialogs" */ './RunDialogs'
		).then( ( module ) => ( { default: module[ name ] } ) )
	);
const ReassignDialog = runDialog( 'ReassignDialog' );
const ReopenDialog = runDialog( 'ReopenDialog' );
const SwitchStepsDialog = runDialog( 'SwitchStepsDialog' );

// Several reviewers on one step (EO-WF-036, M1-T115): only tasks whose steps have them load it.
const ReviewerRows = lazy( () =>
	import(
		/* webpackChunkName: "task-reviewers" */ './reviewers/ReviewerRows'
	)
);

/**
 * Actions of the current step, as secondary buttons (SCR-WF-02 "Current step card").
 *
 * @param {Object}   props
 * @param {Object}   props.run      The task's run.
 * @param {string[]} props.actions  What the viewer can do now (runActions()).
 * @param {string}   props.busy     The action running, or ''.
 * @param {Function} props.onAction `( key ) => void`.
 * @param {Object}   props.task     Task (what the step still needs, EO-WF-020).
 * @param {boolean}  props.rows     Whether the step's reviewer rows hold Approve and Ask for changes.
 */
function StepActions( { run, actions, busy, onAction, task, rows } ) {
	const buttons = [];

	if ( actions.includes( 'submit' ) ) {
		buttons.push( [
			'submit',
			__( 'Submit for review', 'editorialorbit' ),
		] );
	}
	if ( actions.includes( 'complete' ) ) {
		buttons.push( [ 'complete', __( 'Complete step', 'editorialorbit' ) ] );
	}
	// With several reviewers each row has its own Approve and Ask for changes.
	if ( actions.includes( 'approve' ) && ! rows ) {
		buttons.push( [ 'approve', __( 'Approve', 'editorialorbit' ) ] );
	}
	// Ask for changes: back to the first step or the chosen one (`send_back`).
	if (
		! rows &&
		( actions.includes( 'request_changes' ) ||
			actions.includes( 'send_back' ) )
	) {
		buttons.push( [
			'request_changes',
			__( 'Ask for changes', 'editorialorbit' ),
		] );
	}
	if ( actions.includes( 'withdraw' ) ) {
		buttons.push( [ 'withdraw', __( 'Withdraw', 'editorialorbit' ) ] );
	}
	if ( actions.includes( 'skip' ) ) {
		buttons.push( [ 'skip', __( 'Skip step', 'editorialorbit' ) ] );
	}
	if ( actions.includes( 'reassign' ) ) {
		buttons.push( [ 'reassign', __( 'Reassign', 'editorialorbit' ) ] );
	}
	if ( run?.undo?.undo_token ) {
		buttons.push( [
			'undo_approve',
			__( 'Undo approval', 'editorialorbit' ),
		] );
	}

	if ( ! buttons.length ) {
		return null;
	}
	const current = currentRunStep( run );

	return (
		<div className="eo-task-steps__actions">
			{ buttons.map( ( [ key, label ] ) => {
				const needs = missingReason( task, key );
				// Skip step and Reassign say what they do (R563); a disabled button explains why instead.
				const hint = needs ? '' : stepActionHint( key, current );
				const button = (
					<Button
						key={ key }
						variant={
							[ 'withdraw', 'skip', 'reassign' ].includes( key )
								? 'tertiary'
								: 'secondary'
						}
						size="sm"
						loading={ busy === key }
						disabled={
							( Boolean( busy ) && busy !== key ) || !! needs
						}
						disabledReason={ needs || undefined }
						onClick={ () => onAction( key ) }
					>
						{ label }
					</Button>
				);
				return hint ? (
					<Tooltip key={ key } content={ hint } kind="description">
						{ button }
					</Tooltip>
				) : (
					button
				);
			} ) }
		</div>
	);
}

/**
 * The open step's detail: who it is with, when it started, and its actions.
 *
 * @param {Object}   props
 * @param {Object}   props.step     The StepsList step.
 * @param {Object}   props.run      The task's run.
 * @param {string[]} props.actions  What the viewer can do now.
 * @param {string}   props.busy     The action running, or ''.
 * @param {Function} props.onAction Runs a step action.
 * @param {Object}   props.task     Task.
 * @param {Function} [props.api]    Fetcher (the to-do's featured image).
 */
function StepDetail( { step, run, actions, busy, onAction, task, api } ) {
	const dates = useDateAdapter();
	const source = ( run?.steps || [] ).find(
		( item ) => String( item.id ) === step.id
	);
	const started = source?.run?.started_at;
	const isCurrent = step.state === 'current';
	const reviews = source?.reviews?.reviewers?.length ? source.reviews : null;

	return (
		<div className="eo-task-steps__detail">
			<p className="eo-task-steps__hint">
				{ [
					step.isApproval
						? __( 'Approval step', 'editorialorbit' )
						: __( 'Work step', 'editorialorbit' ),
					started &&
						sprintf(
							/* translators: %s: date the step started. */
							__( 'Started %s', 'editorialorbit' ),
							dates.format( started )
						),
				]
					.filter( Boolean )
					.join( ' · ' ) }
			</p>
			{ reviews && (
				<Suspense fallback={ null }>
					<ReviewerRows
						reviews={ reviews }
						canAct={
							isCurrent &&
							[ 'approve', 'request_changes', 'send_back' ].some(
								( key ) => actions.includes( key )
							)
						}
						busy={ busy }
						onApprove={ ( key ) =>
							onAction( 'approve', { reviewer_key: key } )
						}
						onAsk={ ( key, name ) =>
							onAction( 'request_changes', {
								reviewer_key: key,
								name,
							} )
						}
					/>
				</Suspense>
			) }
			<StepLines task={ task } step={ step } run={ run } />
			{ isCurrent && <NeededList task={ task } /> }
			{ isCurrent && source && (
				<StepTodo step={ source } task={ task } api={ api } />
			) }
			{ isCurrent && (
				<StepActions
					run={ run }
					actions={ actions }
					busy={ busy }
					onAction={ onAction }
					task={ task }
					rows={ Boolean( reviews ) }
				/>
			) }
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.task        Task with `run` (`include[]=run`) and `watchers`.
 * @param {string}   props.busy        The step action running, or ''.
 * @param {Function} props.onAction    `( key, extra? ) => void`: submit, complete, approve,
 *                                     request_changes, skip, withdraw, undo_approve.
 * @param {Function} [props.api]       Fetcher from createApi(), for Reassign, Reopen and
 *                                     Change steps.
 * @param {Function} [props.onChanged] Reload the task after one of them.
 */
export function StepsPanel( { task, busy = '', onAction, api, onChanged } ) {
	const dates = useDateAdapter();
	const toast = useToast();
	const calls = useMemo( () => ( api ? taskCalls( api ) : null ), [ api ] );
	const [ dialog, setDialog ] = useState( '' );
	const run = task?.run;
	const actions = runActions( task );
	const canSwitch = Boolean( calls ) && actions.includes( 'switch_workflow' );
	const switchBlocked = switchBlockedReason( task );
	const placement = changeStepsPlacement( task, canSwitch );
	const suggested = placement === 'notice' ? run?.suggested_workflow : null;

	// Reassign, Reopen and Change steps open their dialog; the rest go to the page.
	const act = ( key, extra ) => {
		if ( key === 'reassign' ) {
			setDialog( 'reassign' );
		} else {
			onAction( key, extra );
		}
	};
	const finish = async ( message ) => {
		setDialog( '' );
		await onChanged?.();
		toast.show( { variant: 'success', message } );
	};
	const reassign = async ( userId ) => {
		const result = await calls.run( task.id, 'reassign', {
			user_id: userId,
		} );
		const step = ( result?.run?.steps || [] ).find(
			( item ) => item.id === result?.run?.current_step_id
		);
		const who = stepAssignee( step )?.name;
		await finish(
			who
				? sprintf(
						/* translators: %s: person who has the step now. */
						__( 'Reassigned to %s', 'editorialorbit' ),
						who
				  )
				: __( 'Reassigned', 'editorialorbit' )
		);
	};
	const reopen = async ( body ) => {
		await calls.run( task.id, 'reopen', body );
		await finish( __( 'Task reopened', 'editorialorbit' ) );
	};
	const switchSteps = async ( workflowId ) => {
		const result = await calls.run( task.id, 'switch', {
			workflow_id: workflowId,
			confirm: true,
		} );
		const name = result?.run?.workflow?.name;
		await finish(
			name
				? sprintf(
						/* translators: %s: name of the new set of steps. */
						__( 'Now following “%s”', 'editorialorbit' ),
						name
				  )
				: __( 'Steps changed', 'editorialorbit' )
		);
	};
	const steps = stepsFromRun( run );
	const when = taskDates( task );
	const watchers = Array.isArray( task?.watchers ) ? task.watchers : [];
	const total = run?.progress?.total ?? steps.length;
	const done =
		run?.progress?.done ??
		steps.filter( ( step ) => step.state === 'done' ).length;
	const format = ( value ) => ( value ? dates.format( value ) : '' );

	// A person's name, or an em dash for nobody (the Details card).
	const personCell = ( who ) =>
		who?.name ? (
			<span className="eo-task-steps__person">
				<Avatar
					id={ who.id }
					name={ who.name }
					src={ who.avatar }
					size="xs"
					decorative
				/>
				{ who.name }
			</span>
		) : (
			''
		);

	return (
		<div className="eo-task-steps">
			<section className="eo-task-card eo-task-steps__card">
				{ run && total > 0 && (
					<div className="eo-task-steps__progress">
						<p className="eo-task-steps__workflow">
							<IconTile
								icon={ IconSteps }
								tint="lilac"
								size="sm"
							/>
							<span className="eo-task-steps__workflow-name">
								{ run.workflow?.name || run.workflow_name }
							</span>
							<span className="eo-task-steps__count">
								{ progressText( run ) }
							</span>
						</p>
						{ placement === 'link' && (
							<Button
								className="eo-task-steps__change"
								variant="tertiary"
								size="sm"
								disabled={ Boolean( switchBlocked ) }
								disabledReason={ switchBlocked || undefined }
								onClick={ () => setDialog( 'switch' ) }
							>
								{ switchBlocked ||
									__( 'Change steps', 'editorialorbit' ) }
							</Button>
						) }
						<ProgressBar
							size="sm"
							value={ done }
							max={ total }
							variant={
								run.status === 'completed'
									? 'success'
									: 'default'
							}
							label={ __( 'Steps done', 'editorialorbit' ) }
							valueText={ progressText( run ) }
						/>
					</div>
				) }

				{ editSendsBack( task ) && (
					<Banner kind="info" className="eo-task-steps__edit-note">
						{ __(
							'Editing will send this task back to review.',
							'editorialorbit'
						) }
					</Banner>
				) }

				{ suggested && (
					<Banner
						kind="info"
						actions={
							<Button
								variant="secondary"
								size="sm"
								onClick={ () => setDialog( 'switch' ) }
							>
								{ __( 'Change steps', 'editorialorbit' ) }
							</Button>
						}
					>
						{ sprintf(
							/* translators: %s: name of the set of steps for the task's type. */
							__(
								'This type of content uses “%s”. Change to those steps?',
								'editorialorbit'
							),
							suggested.name
						) }
					</Banner>
				) }

				{ steps.length > 0 ? (
					<StepsList
						steps={ steps }
						busy={ Boolean( busy ) }
						renderDetail={ ( step ) => (
							<StepDetail
								step={ step }
								task={ task }
								run={ run }
								actions={ actions }
								busy={ busy }
								onAction={ act }
							/>
						) }
					/>
				) : (
					<p className="eo-task-steps__empty">
						{ __(
							'This task has no steps. Updates are allowed.',
							'editorialorbit'
						) }
					</p>
				) }

				{ calls && actions.includes( 'reopen' ) && (
					<div className="eo-task-steps__actions">
						<Button
							variant="secondary"
							size="sm"
							onClick={ () => setDialog( 'reopen' ) }
						>
							{ __( 'Reopen task', 'editorialorbit' ) }
						</Button>
					</div>
				) }
			</section>

			<section
				className="eo-task-card eo-task-steps__details"
				aria-labelledby="eo-task-steps-details"
			>
				<h3 id="eo-task-steps-details" className="eo-task-card__title">
					<IconTile icon={ IconInfo } tint="sky" size="sm" />
					{ __( 'Details', 'editorialorbit' ) }
				</h3>
				<DescriptionList
					variant="divided"
					className="eo-task-steps__dates"
					items={ [
						...( task?.assignee?.name || task?.author?.name
							? [
									{
										term: __( 'Owner', 'editorialorbit' ),
										value: personCell( task.assignee ),
									},
									{
										term: __( 'Writer', 'editorialorbit' ),
										value: personCell( task.author ),
									},
							  ]
							: [] ),
						{
							term: __( 'Started', 'editorialorbit' ),
							value: format( when.started ),
						},
						{
							term: __( 'Due', 'editorialorbit' ),
							value: format( when.due ),
						},
						{
							term: __( 'Completed', 'editorialorbit' ),
							value: format( when.completed ),
						},
					] }
				/>

				<div className="eo-task-steps__followers">
					<h3 className="eo-task-steps__label">
						{ __( 'Following', 'editorialorbit' ) }
					</h3>
					{ watchers.length ? (
						<AvatarGroup
							max={ 5 }
							size="sm"
							label={ __( 'Following', 'editorialorbit' ) }
						>
							{ watchers.map( ( person ) => (
								<Avatar
									key={ person.id }
									id={ person.id }
									name={ person.name }
									src={ person.avatar }
									tooltip
								/>
							) ) }
						</AvatarGroup>
					) : (
						<p className="eo-task-steps__hint">
							{ __(
								'Nobody follows this task yet.',
								'editorialorbit'
							) }
						</p>
					) }
				</div>
			</section>

			{ calls && (
				<>
					<Deferred when={ dialog === 'reassign' }>
						<ReassignDialog
							open={ dialog === 'reassign' }
							onOpenChange={ ( open ) =>
								! open && setDialog( '' )
							}
							task={ task }
							fetcher={ ( path ) => api( path ) }
							onReassign={ reassign }
						/>
					</Deferred>
					<Deferred when={ dialog === 'reopen' }>
						<ReopenDialog
							open={ dialog === 'reopen' }
							onOpenChange={ ( open ) =>
								! open && setDialog( '' )
							}
							task={ task }
							onReopen={ reopen }
						/>
					</Deferred>
					<Deferred when={ dialog === 'switch' }>
						<SwitchStepsDialog
							open={ dialog === 'switch' }
							onOpenChange={ ( open ) =>
								! open && setDialog( '' )
							}
							task={ task }
							loadSets={ calls.workflows }
							onSwitch={ switchSteps }
						/>
					</Deferred>
				</>
			) }
		</div>
	);
}
