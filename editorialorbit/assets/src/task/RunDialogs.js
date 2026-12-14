/**
 * The Steps panel's run dialogs: Reassign step (EO-WF-016, M1-T37), Reopen task (SCR-WF-15,
 * EO-WF-022, M1-T96) and Change steps (SCR-WF-16, EO-WF-023, M1-T97). UI words follow
 * ux-guidelines §3: a workflow is a "set of steps".
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Checkbox,
	Dialog,
	FormField,
	Select,
	Textarea,
} from '@editorialorbit/ui';
import { AssigneePicker } from '../common/components/AssigneePicker';
import { MAX_COMMENT } from './StepActionDialogs';
import { currentRunStep, reassignCan, stepAssignee } from './model';

/**
 * Reassign the current step to a person (EO-WF-016). The picker offers only people who can
 * edit the task, or approve it on an approval step (`GET /users?can=`).
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Close.
 * @param {Object}   props.task         Task with its run.
 * @param {Function} props.fetcher      `( path ) => Promise`, path below `editorialorbit/v1`.
 * @param {Function} props.onReassign   `( userId ) => Promise`.
 */
export function ReassignDialog( {
	open,
	onOpenChange,
	task,
	fetcher,
	onReassign,
} ) {
	const run = task?.run;
	const step = currentRunStep( run );
	const can = reassignCan( run );
	const [ person, setPerson ] = useState( null );

	useEffect( () => {
		if ( open ) {
			setPerson( null );
		}
	}, [ open ] );

	const now = stepAssignee( step )?.name;
	const current = step?.run?.assignee?.id;

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			size="sm"
			title={
				step?.name
					? sprintf(
							/* translators: %s: step name. */
							__( 'Reassign “%s”', 'editorialorbit' ),
							step.name
					  )
					: __( 'Reassign step', 'editorialorbit' )
			}
			description={
				now
					? sprintf(
							/* translators: %s: who has the step now. */
							__(
								'It’s with %s now. Both of you are told.',
								'editorialorbit'
							),
							now
					  )
					: __(
							'The new person is told, and so is whoever had it.',
							'editorialorbit'
					  )
			}
			primaryAction={ {
				label: __( 'Reassign', 'editorialorbit' ),
				disabledReason: person
					? undefined
					: __( 'Choose who takes this step.', 'editorialorbit' ),
				onAction: () => onReassign( person.value ),
			} }
		>
			<FormField
				label={ __( 'Give it to', 'editorialorbit' ) }
				required
				help={
					can === 'approve'
						? __(
								'Only people who can approve are listed.',
								'editorialorbit'
						  )
						: __(
								'Only people who can edit this task are listed.',
								'editorialorbit'
						  )
				}
			>
				<AssigneePicker
					value={ person }
					onChange={ setPerson }
					kinds={ [ 'user' ] }
					can={ can }
					taskId={ can === 'edit_task' ? task?.id : undefined }
					exclude={
						current ? [ { type: 'user', value: current } ] : []
					}
					fetcher={ fetcher }
				/>
			</FormField>
		</Dialog>
	);
}

/**
 * Reopen a finished task (SCR-WF-15, EO-WF-022): the last step starts again. A published task
 * needs the "stays published" confirmation; the reason is optional.
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Close.
 * @param {Object}   props.task         Task with its run.
 * @param {Function} props.onReopen     `( {reason, confirm_published} ) => Promise`.
 */
export function ReopenDialog( { open, onOpenChange, task, onReopen } ) {
	const published = task?.status === 'published';
	const steps = task?.run?.steps || [];
	const last = steps[ steps.length - 1 ];
	const [ reason, setReason ] = useState( '' );
	const [ confirmed, setConfirmed ] = useState( false );

	useEffect( () => {
		if ( open ) {
			setReason( '' );
			setConfirmed( false );
		}
	}, [ open ] );

	let description;
	if ( published ) {
		description = __(
			'The post stays published. Changes you save from now on need approval again.',
			'editorialorbit'
		);
	} else if ( last?.is_approval ) {
		description = __(
			'The approval is undone and the task goes back to review.',
			'editorialorbit'
		);
	} else {
		description = __(
			'The last step starts again. Approvals stay as they are.',
			'editorialorbit'
		);
	}

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Reopen task?', 'editorialorbit' ) }
			description={ description }
			primaryAction={ {
				label: __( 'Reopen task', 'editorialorbit' ),
				disabledReason:
					published && ! confirmed
						? __(
								'Confirm that the post stays published.',
								'editorialorbit'
						  )
						: undefined,
				onAction: () =>
					onReopen( {
						reason: reason.trim(),
						...( published ? { confirm_published: true } : {} ),
					} ),
			} }
		>
			{ last?.name && (
				<p className="eo-task-steps__hint">
					{ sprintf(
						/* translators: %s: step name. */
						__( 'Reopens at: %s', 'editorialorbit' ),
						last.name
					) }
				</p>
			) }
			<FormField
				label={ __( 'Why reopen it?', 'editorialorbit' ) }
				optional
			>
				<Textarea
					variant="comment"
					rows={ 3 }
					maxRows={ 8 }
					maxLength={ MAX_COMMENT }
					value={ reason }
					onChange={ ( next ) => setReason( next ) }
				/>
			</FormField>
			{ published && (
				<Checkbox
					checked={ confirmed }
					onChange={ setConfirmed }
					label={ __(
						'I understand the post stays published',
						'editorialorbit'
					) }
				/>
			) }
		</Dialog>
	);
}

/**
 * Options for Change steps: every set that is turned on except the current one, with its
 * number of steps; the suggested one (the task's type has it) first.
 *
 * @param {Object[]}    workflows   `GET /workflows?active=1`.
 * @param {number}      currentId   The run's set.
 * @param {Object|null} [suggested] `run.suggested_workflow`.
 * @return {{value: string, label: string, description: string}[]} Select options.
 */
export function switchOptions( workflows, currentId, suggested = null ) {
	const options = ( workflows || [] )
		.filter( ( item ) => item && item.id !== currentId )
		.map( ( item ) => ( {
			value: String( item.id ),
			label: item.name,
			description: sprintf(
				/* translators: %d: number of steps. */
				_n( '%d step', '%d steps', item.steps_count, 'editorialorbit' ),
				item.steps_count
			),
		} ) );
	if ( suggested ) {
		options.sort(
			( a, b ) =>
				Number( b.value === String( suggested.id ) ) -
				Number( a.value === String( suggested.id ) )
		);
	}
	return options;
}

/**
 * Change steps (SCR-WF-16, EO-WF-023): pick another set; the confirmation says the current
 * steps close and approvals don't carry over (EO-WF-009). The new set starts at step 1.
 *
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Close.
 * @param {Object}   props.task         Task with its run.
 * @param {Function} props.loadSets     `() => Promise<Object[]>`: `GET /workflows?active=1`.
 * @param {Function} props.onSwitch     `( workflowId ) => Promise`.
 */
export function SwitchStepsDialog( {
	open,
	onOpenChange,
	task,
	loadSets,
	onSwitch,
} ) {
	const run = task?.run;
	const currentId = run?.workflow?.id ?? run?.workflow_id;
	const suggested = run?.suggested_workflow || null;
	const [ sets, setSets ] = useState( { status: 'idle', list: [] } );
	const [ chosen, setChosen ] = useState( '' );

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		let live = true;
		setChosen( suggested ? String( suggested.id ) : '' );
		setSets( { status: 'loading', list: [] } );
		loadSets()
			.then( ( list ) => live && setSets( { status: 'ready', list } ) )
			.catch( () => live && setSets( { status: 'error', list: [] } ) );
		return () => {
			live = false;
		};
		// Load when the dialog opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const options = switchOptions( sets.list, currentId, suggested );
	const name = run?.workflow?.name || run?.workflow_name || '';
	const published = task?.status === 'published';

	let missing;
	if ( sets.status === 'error' ) {
		missing = __( 'Couldn’t load the sets of steps.', 'editorialorbit' );
	} else if ( sets.status === 'ready' && ! options.length ) {
		missing = __( 'There’s no other set of steps.', 'editorialorbit' );
	} else if ( ! chosen ) {
		missing = __( 'Choose a set of steps.', 'editorialorbit' );
	}

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			title={ __( 'Change steps', 'editorialorbit' ) }
			description={
				name
					? sprintf(
							/* translators: %s: name of the current set of steps. */
							__(
								'The task follows “%s” now. Changing closes these steps and starts the new set at step 1. Approvals don’t carry over.',
								'editorialorbit'
							),
							name
					  )
					: __(
							'Changing closes the current steps and starts the new set at step 1. Approvals don’t carry over.',
							'editorialorbit'
					  )
			}
			primaryAction={ {
				label: __( 'Change steps', 'editorialorbit' ),
				disabledReason: missing,
				onAction: () => onSwitch( Number( chosen ) ),
			} }
		>
			<FormField
				label={ __( 'New set of steps', 'editorialorbit' ) }
				required
				help={
					published
						? __( 'The post stays published.', 'editorialorbit' )
						: undefined
				}
			>
				<Select
					value={ chosen }
					onChange={ setChosen }
					options={ options }
					loading={ sets.status === 'loading' }
					placeholder={ __(
						'Which set of steps?',
						'editorialorbit'
					) }
				/>
			</FormField>
		</Dialog>
	);
}
