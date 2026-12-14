/**
 * Settings › Steps › Edit a set of steps (SCR-WF-01; EO-WF-008, EO-WF-009, EO-WF-021;
 * M1-T41). Steps top to bottom as cards, reordered by dragging (or Space, ↑/↓, Space), each
 * with its own assignee, due offset, approval flag and actions. Save sends the whole set with
 * `PUT /workflows/{id}`, which publishes a new version: tasks already running keep the steps
 * they started with.
 *
 * The Settings card (M1-T42; EO-WF-009, EO-WF-014, R18): the content types that start with this
 * set (saved to `eorb_settings_workflows` with the steps), "Re-approve after edits" (a setting of
 * the version, so running tasks keep theirs) and "Update existing tasks…", which saves with
 * `apply_to_in_flight` so running tasks move to the new version.
 *
 * The Settings card's Checklist (M1-T45, EO-WF-015): checks before approval or publishing,
 * each Blocking or Warning only, saved as `settings.checklist` with the version.
 *
 * Each step picks the labels and custom fields needed before it can be left (M1-T98).
 * An approval step can have several reviewers (M1-T115, ReviewersField.js). Steps and reviewer
 * rows can have "Only when…" rules (M1-T117, OnlyWhen.js) built from `GET /workflows/rule-schema`;
 * its `problems[]` for this set (rules naming something deleted) show as warnings at the top.
 */
import {
	useCallback,
	useEffect,
	useId,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Breadcrumb,
	Button,
	Card,
	CardHeader,
	Checkbox,
	CheckboxGroup,
	FormField,
	IconButton,
	IconPlus,
	Input,
	Menu,
	SkeletonText,
	Toggle,
	useAnnounce,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import {
	MoveContext,
	SortableContext,
	closestCenter,
	isKeyboardStart,
	verticalListSortingStrategy,
} from '@editorialorbit/ui/dnd';
import StepCard from './StepCard';
import ChecklistRules from './ChecklistRules';
import {
	checklistData,
	checklistFromServer,
	checklistProblems,
	checklistToServer,
} from './checklist';
import {
	blankStep,
	checkDraft,
	copyStep,
	fromServer,
	hasErrors,
	insertAt,
	moveItem,
	sameDraft,
	serverErrors,
	setApproval,
	toServer,
	typeOptions,
	typesChange,
} from './utils';
import { fieldChoices, problemsFor } from './rules';

const NO_ERRORS = { steps: {} };

/**
 * Server settings for the builder, printed by WorkflowsProExtension.
 *
 * @return {{actions: Array, maxSteps: number, maxDays: number, maxEscalationDays: number}} Data.
 */
function serverData() {
	const data = window.editorialOrbitPro?.workflowBuilder || {};
	return {
		actions: Array.isArray( data.actions ) ? data.actions : [],
		maxSteps: Number( data.maxSteps ) || 20,
		maxDays: Number( data.maxDays ) || 365,
		maxEscalationDays: Number( data.maxEscalationDays ) || 30,
	};
}

/**
 * A plain sentence for a failed request.
 *
 * @param {any} error What apiFetch rejected with.
 * @return {string} Message.
 */
function errorText( error ) {
	if ( error?.code === 'fetch_error' ) {
		return __(
			'Couldn’t reach the site. Check your connection and try again.',
			'editorialorbit'
		);
	}
	return typeof error?.message === 'string' && error.message
		? error.message
		: __( 'Something went wrong. Try again.', 'editorialorbit' );
}

/**
 * The (+) between two cards, and "Add step" at the end: Work step or Approval step.
 *
 * @param {Object}   props
 * @param {Function} props.onAdd     `( kind ) => void`.
 * @param {string}   props.label     Accessible name.
 * @param {boolean}  props.connector Whether it's the small connector.
 * @param {boolean}  props.disabled  At the step limit.
 */
function AddStep( { onAdd, label, connector, disabled } ) {
	const items = [
		{
			label: __( 'Work step', 'editorialorbit' ),
			description: __(
				'Someone writes, designs or edits',
				'editorialorbit'
			),
			onSelect: () => onAdd( 'work' ),
		},
		{
			label: __( 'Approval step', 'editorialorbit' ),
			description: __(
				'Someone approves or asks for changes',
				'editorialorbit'
			),
			onSelect: () => onAdd( 'approval' ),
		},
	];
	const trigger = connector ? (
		<IconButton
			icon={ IconPlus }
			size="sm"
			label={ label }
			className="eo-wfb__connector-button"
			disabled={ disabled }
		/>
	) : (
		<Button variant="secondary" icon={ IconPlus } disabled={ disabled }>
			{ __( 'Add step', 'editorialorbit' ) }
		</Button>
	);
	return (
		<Menu placement="bottom-start" trigger={ trigger } items={ items } />
	);
}

/**
 * @param {Object}   props
 * @param {number}   props.workflowId Set being edited.
 * @param {Object}   props.boot       Boot data.
 * @param {Function} props.api        REST fetcher (`editorialorbit/v1`).
 * @param {Function} props.onBack     Back to the list of sets.
 */
export default function WorkflowBuilder( { workflowId, boot, api, onBack } ) {
	const settings = useMemo( serverData, [] );
	const checks = useMemo( checklistData, [] );
	const [ checklistError, setChecklistError ] = useState( '' );
	const toast = useToast();
	const confirm = useConfirm();
	const announce = useAnnounce();
	const instructionsId = useId();
	const nameRef = useRef( null );
	const focusName = useRef( false );

	const [ workflow, setWorkflow ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ saved, setSaved ] = useState( null );
	const [ draft, setDraft ] = useState( null );
	const [ openUid, setOpenUid ] = useState( null );
	const [ errors, setErrors ] = useState( NO_ERRORS );
	const [ saving, setSaving ] = useState( false );
	const [ teams, setTeams ] = useState( [] );
	const [ types, setTypes ] = useState( {} );
	const [ typeSettings, setTypeSettings ] = useState( null );
	const [ heldUid, setHeldUid ] = useState( null );
	const [ renaming, setRenaming ] = useState( false );
	const [ ruleSchema, setRuleSchema ] = useState( null );
	const beforeDrag = useRef( null );
	const byKeyboard = useRef( false );

	const labels = useMemo(
		() => ( {
			work: __( 'New step', 'editorialorbit' ),
			approval: __( 'Approval', 'editorialorbit' ),
			author: __( 'The task’s author', 'editorialorbit' ),
			approver: __( 'Approver', 'editorialorbit' ),
		} ),
		[]
	);
	const actionLabels = useMemo(
		() =>
			Object.fromEntries(
				settings.actions.map( ( action ) => [
					action.key,
					action.label,
				] )
			),
		[ settings.actions ]
	);

	const take = useCallback( ( body ) => {
		const next = {
			name: body.name,
			steps: ( body.steps || [] ).map( fromServer ),
			resetOnEdit: body.settings?.reset_approval_on_edit !== false,
			businessDays: body.settings?.business_days === true,
			checklist: checklistFromServer( body.settings?.checklist ),
			postTypes: Array.isArray( body.post_types ) ? body.post_types : [],
		};
		setWorkflow( body );
		setSaved( next );
		setDraft( next );
	}, [] );

	const load = useCallback( () => {
		setLoadError( '' );
		return api( `/workflows/${ workflowId }` ).then( take, ( error ) =>
			setLoadError( errorText( error ) )
		);
	}, [ api, take, workflowId ] );

	const loadRuleSchema = useCallback(
		() =>
			api( '/workflows/rule-schema' ).then(
				( data ) =>
					setRuleSchema(
						data && typeof data === 'object' ? data : {}
					),
				() => setRuleSchema( {} )
			),
		[ api ]
	);

	useEffect( () => {
		load();
		loadRuleSchema();
		api( '/settings/workflows' ).then(
			( data ) => setTypeSettings( data?.values || {} ),
			() => setTypeSettings( {} )
		);
		api( '/teams?per_page=100' ).then(
			( list ) => setTeams( Array.isArray( list ) ? list : [] ),
			() => setTeams( [] )
		);
		const root = String( boot.restRoot || '' )
			.replace( /\/+$/, '' )
			.replace( /editorialorbit\/v1$/, 'wp/v2' );
		window
			.fetch( `${ root }/types?context=edit`, {
				credentials: 'same-origin',
				headers: boot.restNonce ? { 'X-WP-Nonce': boot.restNonce } : {},
			} )
			.then( ( response ) => ( response.ok ? response.json() : {} ) )
			.then( ( data ) => setTypes( data || {} ) )
			.catch( () => setTypes( {} ) );
	}, [ api, boot, load, loadRuleSchema ] );

	const ruleChoices = useMemo(
		() => ( ruleSchema === null ? null : fieldChoices( ruleSchema ) ),
		[ ruleSchema ]
	);
	const ruleProblems = useMemo(
		() => problemsFor( ruleSchema?.problems, workflowId ),
		[ ruleSchema, workflowId ]
	);

	const dirty = draft !== null && ! sameDraft( draft, saved );

	// Leaving the page with unsaved steps.
	useEffect( () => {
		if ( ! dirty ) {
			return;
		}
		const onBeforeUnload = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', onBeforeUnload );
		return () =>
			window.removeEventListener( 'beforeunload', onBeforeUnload );
	}, [ dirty ] );

	// Put focus in a new step's name.
	useEffect( () => {
		if ( focusName.current && nameRef.current ) {
			focusName.current = false;
			nameRef.current.focus();
			nameRef.current.select?.();
		}
	} );

	const steps = draft?.steps || [];
	const defaultId = workflow?.is_default
		? workflowId
		: Number( typeSettings?.default_workflow_id ) || 0;

	const setSteps = ( next ) =>
		setDraft( ( current ) => ( {
			...current,
			steps: typeof next === 'function' ? next( current.steps ) : next,
		} ) );

	const patchStep = ( uid, patch ) => {
		setSteps( ( list ) =>
			list.map( ( step ) =>
				step.uid === uid ? { ...step, ...patch } : step
			)
		);
		if ( errors.steps[ uid ] ) {
			const fields = { ...errors.steps[ uid ] };
			Object.keys( patch ).forEach( ( key ) => delete fields[ key ] );
			setErrors( ( current ) => ( {
				...current,
				steps: { ...current.steps, [ uid ]: fields },
			} ) );
		}
	};

	const announceMove = ( list, uid ) => {
		const index = list.findIndex( ( step ) => step.uid === uid );
		if ( index >= 0 ) {
			announce(
				sprintf(
					/* translators: 1: step name, 2: new position. */
					__( '%1$s moved to position %2$d', 'editorialorbit' ),
					list[ index ].name,
					index + 1
				)
			);
		}
	};

	const move = ( uid, delta ) => {
		const from = steps.findIndex( ( step ) => step.uid === uid );
		const next = moveItem( steps, from, from + delta );
		if ( next !== steps ) {
			setSteps( next );
			announceMove( next, uid );
		}
	};

	const add = ( index, kind ) => {
		if ( steps.length >= settings.maxSteps ) {
			return;
		}
		const step = blankStep( kind, labels );
		setSteps( insertAt( steps, index, step ) );
		setOpenUid( step.uid );
		focusName.current = true;
		announce(
			sprintf(
				/* translators: %d: position of the new step. */
				__( 'Step added at position %d', 'editorialorbit' ),
				Math.min( index, steps.length ) + 1
			)
		);
	};

	const duplicate = ( uid ) => {
		const index = steps.findIndex( ( step ) => step.uid === uid );
		if ( index < 0 || steps.length >= settings.maxSteps ) {
			return;
		}
		const copy = copyStep(
			steps[ index ],
			sprintf(
				/* translators: %s: name of the step that was copied. */
				__( '%s (copy)', 'editorialorbit' ),
				steps[ index ].name
			)
		);
		setSteps( insertAt( steps, index + 1, copy ) );
		setOpenUid( copy.uid );
	};

	const remove = ( uid ) => {
		const before = steps;
		const step = steps.find( ( item ) => item.uid === uid );
		if ( ! step || steps.length < 2 ) {
			return;
		}
		setSteps( steps.filter( ( item ) => item.uid !== uid ) );
		toast.show( {
			message: sprintf(
				/* translators: %s: step name. */
				__(
					'“%s” removed. Save to keep the change.',
					'editorialorbit'
				),
				step.name
			),
			onUndo: () => setSteps( before ),
		} );
	};

	// Dragging: the pointer drops on another card; the keyboard moves one place per arrow.
	const onDragStart = ( event ) => {
		beforeDrag.current = steps;
		byKeyboard.current = isKeyboardStart( event );
		if ( byKeyboard.current ) {
			setHeldUid( String( event.active.id ) );
			announce(
				__(
					'Picked up. Use the up and down arrows to move it, Space to drop it.',
					'editorialorbit'
				)
			);
		}
	};
	const onKeyboardMove = ( key ) => {
		if ( ! heldUid || ( key !== 'up' && key !== 'down' ) ) {
			return;
		}
		move( heldUid, key === 'up' ? -1 : 1 );
	};
	const onDragEnd = ( event ) => {
		const { active, over } = event;
		setHeldUid( null );
		beforeDrag.current = null;
		// Keyboard moves are already applied one arrow at a time.
		if ( byKeyboard.current ) {
			byKeyboard.current = false;
			announceMove( steps, String( active.id ) );
			return;
		}
		if ( ! over || active.id === over.id ) {
			return;
		}
		const from = steps.findIndex( ( step ) => step.uid === active.id );
		const to = steps.findIndex( ( step ) => step.uid === over.id );
		const next = moveItem( steps, from, to );
		setSteps( next );
		announceMove( next, String( active.id ) );
	};
	const onDragCancel = () => {
		if ( beforeDrag.current ) {
			setSteps( beforeDrag.current );
		}
		beforeDrag.current = null;
		setHeldUid( null );
		announce( __( 'Move cancelled.', 'editorialorbit' ) );
	};

	const messages = {
		name: __( 'Use 1 to 100 characters.', 'editorialorbit' ),
		stepName: __( 'Give the step a name.', 'editorialorbit' ),
		stepNameLong: __( 'Use up to 100 characters.', 'editorialorbit' ),
		who: __( 'Choose who does this step.', 'editorialorbit' ),
		approves: __( 'Choose who approves.', 'editorialorbit' ),
		needsApproval: __(
			'A workflow needs at least one approval step.',
			'editorialorbit'
		),
		needsUnruledApproval: __(
			'Every task needs at least one approval step. Add one without a rule.',
			'editorialorbit'
		),
		firstStepRule: __(
			'The first step always runs, so it can’t have a rule. Remove the rule, or move the step down.',
			'editorialorbit'
		),
		tooMany: sprintf(
			/* translators: %d: most steps in one set. */
			__( 'A set can have up to %d steps.', 'editorialorbit' ),
			settings.maxSteps
		),
	};

	const save = async ( apply = false ) => {
		const local = checkDraft(
			draft.name,
			steps,
			messages,
			settings.maxSteps
		);
		const problems = checklistProblems( draft.checklist, checks.rules );
		if ( Object.keys( problems ).length ) {
			setErrors( { ...local, checklist: problems } );
			announce(
				__( 'Fix the marked checks to save.', 'editorialorbit' )
			);
			return;
		}
		if ( hasErrors( local ) ) {
			setErrors( local );
			const first = Object.keys( local.steps )[ 0 ];
			if ( first ) {
				setOpenUid( first );
			}
			announce(
				local.banner ||
					__( 'Fix the marked steps to save.', 'editorialorbit' )
			);
			return;
		}
		setErrors( NO_ERRORS );
		setChecklistError( '' );
		setSaving( true );
		try {
			let body = await api( `/workflows/${ workflowId }`, {
				method: 'PUT',
				data: {
					name: draft.name.trim(),
					steps: steps.map( toServer ),
					settings: {
						reset_approval_on_edit: draft.resetOnEdit,
						business_days: draft.businessDays,
						checklist: checklistToServer( draft.checklist ),
					},
					...( apply ? { apply_to_in_flight: true } : {} ),
				},
			} );
			const before = saved.postTypes || [];
			const after = draft.postTypes || [];
			if (
				JSON.stringify( [ ...before ].sort() ) !==
				JSON.stringify( [ ...after ].sort() )
			) {
				const response = await api( '/settings/workflows', {
					method: 'PUT',
					data: {
						values: typesChange(
							workflowId,
							defaultId,
							before,
							after,
							typeSettings
						),
					},
				} );
				setTypeSettings( response?.values || typeSettings );
				body = {
					...body,
					...( await api( `/workflows/${ workflowId }` ) ),
				};
			}
			take( body );
			loadRuleSchema();
			setOpenUid( null );
			setRenaming( false );
			toast.show( {
				variant: 'success',
				message: apply
					? sprintf(
							/* translators: 1: number of tasks, 2: version number. */
							_n(
								'%1$d task moved to version %2$d',
								'%1$d tasks moved to version %2$d',
								body.migrated_runs || 0,
								'editorialorbit'
							),
							body.migrated_runs || 0,
							body.version
					  )
					: __(
							'Steps saved. New tasks use them from now on.',
							'editorialorbit'
					  ),
			} );
		} catch ( error ) {
			if ( error?.data?.params?.checklist ) {
				setChecklistError( String( error.data.params.checklist ) );
			}
			const marked = serverErrors( error, steps );
			let banner = '';
			if ( ! marked.name && ! Object.keys( marked.steps ).length ) {
				banner = errorText( error );
			} else if ( error?.data?.params?.steps ) {
				banner = String( error.data.params.steps );
			}
			setErrors( { ...marked, banner } );
			const first = Object.keys( marked.steps )[ 0 ];
			if ( first ) {
				setOpenUid( first );
			}
			if ( marked.name ) {
				setRenaming( true );
			}
		} finally {
			setSaving( false );
		}
	};

	const updateExisting = async () => {
		const count = workflow.in_flight;
		const ok = await confirm( {
			title: __( 'Update existing tasks?', 'editorialorbit' ),
			description: sprintf(
				/* translators: %d: number of tasks in progress. */
				_n(
					'%d task in progress moves to these steps. It continues at the step with the same name, or at the first step. Approvals on steps that are still there are kept; it never skips a new approval step. Each move is logged.',
					'%d tasks in progress move to these steps. Each continues at the step with the same name, or at the first step. Approvals on steps that are still there are kept; none skips a new approval step. Each move is logged.',
					count,
					'editorialorbit'
				),
				count
			),
			confirmLabel: dirty
				? __( 'Save and update', 'editorialorbit' )
				: sprintf(
						/* translators: %d: number of tasks. */
						_n(
							'Update %d task',
							'Update %d tasks',
							count,
							'editorialorbit'
						),
						count
				  ),
		} );
		if ( ok ) {
			await save( true );
		}
	};

	const discard = () => {
		setDraft( saved );
		setErrors( NO_ERRORS );
		setOpenUid( null );
		setRenaming( false );
	};

	const listUrl = useMemo( () => {
		const url = new URL( window.location.href );
		url.searchParams.delete( 'workflow' );
		return url.toString();
	}, [] );

	if ( loadError ) {
		return (
			<Banner
				kind="error"
				actions={
					<>
						<Button variant="secondary" onClick={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
						<Button variant="tertiary" onClick={ onBack }>
							{ __( 'Back to Steps', 'editorialorbit' ) }
						</Button>
					</>
				}
			>
				{ loadError }
			</Banner>
		);
	}

	if ( ! draft ) {
		return (
			<div className="eo-wfb">
				<SkeletonText
					lines={ 6 }
					label={ __( 'Loading steps', 'editorialorbit' ) }
				/>
			</div>
		);
	}

	const typeRows = typeOptions( types, saved.postTypes || [] );
	const isDefaultSet = Number( workflowId ) === Number( defaultId );
	const atLimit = steps.length >= settings.maxSteps;

	return (
		<div className="eo-wfb">
			<div className="eo-wfb__head">
				<Breadcrumb
					items={ [
						{
							label: __( 'Steps', 'editorialorbit' ),
							href: listUrl,
						},
						{ label: draft.name || workflow.name },
					] }
					withCurrent
					onClick={ ( event ) => {
						if (
							event.target instanceof window.HTMLAnchorElement &&
							! event.metaKey &&
							! event.ctrlKey &&
							! dirty
						) {
							event.preventDefault();
							onBack();
						}
					} }
				/>
				<div className="eo-wfb__title-row">
					<div className="eo-wfb__title">
						{ renaming ? (
							<FormField
								label={ __(
									'Name of this set',
									'editorialorbit'
								) }
								error={ errors.name }
								required
							>
								<Input
									value={ draft.name }
									onChange={ ( name ) =>
										setDraft( ( current ) => ( {
											...current,
											name,
										} ) )
									}
									maxLength={ 100 }
									invalid={ Boolean( errors.name ) }
									width="wide"
								/>
							</FormField>
						) : (
							<>
								<h2 className="eo-wfb__heading">
									{ draft.name }
								</h2>
								<Button
									variant="link"
									size="sm"
									onClick={ () => setRenaming( true ) }
								>
									{ __( 'Rename', 'editorialorbit' ) }
								</Button>
							</>
						) }
						<Badge
							variant="result"
							tone={ workflow.is_active ? 'ok' : 'off' }
							size="sm"
						>
							{ workflow.is_active
								? __( 'Active', 'editorialorbit' )
								: __( 'Turned off', 'editorialorbit' ) }
						</Badge>
						{ workflow.is_default && (
							<Badge variant="tag" size="sm">
								{ __( 'Default', 'editorialorbit' ) }
							</Badge>
						) }
					</div>
					<div className="eo-wfb__actions">
						<Button
							variant="tertiary"
							onClick={ discard }
							disabled={ ! dirty || saving }
							disabledReason={ __(
								'No changes to discard',
								'editorialorbit'
							) }
						>
							{ __( 'Discard', 'editorialorbit' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => save() }
							loading={ saving }
							disabled={ ! dirty }
							disabledReason={ __(
								'No changes to save',
								'editorialorbit'
							) }
						>
							{ __( 'Save steps', 'editorialorbit' ) }
						</Button>
					</div>
				</div>
				<p className="eo-wfb__meta">
					{ sprintf(
						/* translators: %d: number of steps. */
						_n(
							'%d step',
							'%d steps',
							steps.length,
							'editorialorbit'
						),
						steps.length
					) }
					{ ' · ' }
					{ sprintf(
						/* translators: %d: number of tasks in progress. */
						_n(
							'used by %d task in progress',
							'used by %d tasks in progress',
							workflow.in_flight,
							'editorialorbit'
						),
						workflow.in_flight
					) }
				</p>
			</div>

			{ errors.banner && <Banner kind="error">{ errors.banner }</Banner> }
			{ ruleProblems.length > 0 && (
				<Banner
					kind="warning"
					title={ __(
						'Some rules can’t be checked',
						'editorialorbit'
					) }
				>
					<ul className="eo-wfb__rule-problems">
						{ ruleProblems.map( ( problem, index ) => (
							<li key={ index }>
								{ sprintf(
									/* translators: 1: step or "step › reviewer", 2: the warning. */
									__( '%1$s: %2$s', 'editorialorbit' ),
									problem.reviewer
										? sprintf(
												/* translators: 1: step name, 2: reviewer name. */
												__(
													'%1$s › %2$s',
													'editorialorbit'
												),
												problem.step,
												problem.reviewer
										  )
										: problem.step,
									problem.message
								) }
							</li>
						) ) }
					</ul>
				</Banner>
			) }

			<div className="eo-wfb__layout">
				<div className="eo-wfb__main">
					<p id={ instructionsId } className="eo-visually-hidden">
						{ __(
							'To move a step, press Space on its handle, use the up and down arrows, then press Space to drop it or Escape to cancel.',
							'editorialorbit'
						) }
					</p>
					<MoveContext
						instructions={ __(
							'Press Space to pick up the step. Use the up and down arrows to move it, Space to drop it, Escape to cancel.',
							'editorialorbit'
						) }
						onKeyboardMove={ onKeyboardMove }
						collisionDetection={ closestCenter }
						onDragStart={ onDragStart }
						onDragEnd={ onDragEnd }
						onDragCancel={ onDragCancel }
					>
						<SortableContext
							items={ steps.map( ( step ) => step.uid ) }
							strategy={ verticalListSortingStrategy }
						>
							<ol
								className="eo-wfb__list"
								aria-label={ __( 'Steps', 'editorialorbit' ) }
							>
								{ steps.map( ( step, index ) => (
									<StepCardWithConnector
										key={ step.uid }
										step={ step }
										index={ index }
										count={ steps.length }
										isLast={ index === steps.length - 1 }
										editing={ openUid === step.uid }
										held={ heldUid === step.uid }
										errors={
											errors.steps[ step.uid ] || {}
										}
										actionLabels={ actionLabels }
										describedBy={ instructionsId }
										onToggle={ () =>
											setOpenUid( ( current ) =>
												current === step.uid
													? null
													: step.uid
											)
										}
										onMove={ ( delta ) =>
											move( step.uid, delta )
										}
										onDuplicate={ () =>
											duplicate( step.uid )
										}
										onRemove={ () => remove( step.uid ) }
										onAddAfter={ ( kind ) =>
											add( index + 1, kind )
										}
										atLimit={ atLimit }
										onChange={ ( patch ) =>
											patchStep( step.uid, patch )
										}
										onType={ ( approval ) =>
											setSteps( ( list ) =>
												list.map( ( item ) =>
													item.uid === step.uid
														? setApproval(
																item,
																approval,
																labels
														  )
														: item
												)
											)
										}
										actions={ settings.actions }
										teams={ teams }
										api={ api }
										nameRef={
											openUid === step.uid
												? nameRef
												: undefined
										}
										maxDays={ settings.maxDays }
										maxEscalationDays={
											settings.maxEscalationDays
										}
										choices={ checks }
										ruleChoices={ ruleChoices }
										ruleProblems={ ruleProblems }
									/>
								) ) }
							</ol>
						</SortableContext>
					</MoveContext>
					<div className="eo-wfb__add">
						<AddStep
							onAdd={ ( kind ) => add( steps.length, kind ) }
							disabled={ atLimit }
						/>
						{ atLimit && (
							<span className="eo-wfb__muted">
								{ messages.tooMany }
							</span>
						) }
					</div>
				</div>

				<Card
					as="section"
					className="eo-wfb__side"
					aria-labelledby="eo-wfb-settings"
				>
					<CardHeader
						title={ __( 'Settings', 'editorialorbit' ) }
						titleId="eo-wfb-settings"
						headingLevel={ 3 }
					/>
					<div className="eo-wfb__side-block eo-wfb__side-block--first">
						{ typeSettings === null ? (
							<SkeletonText
								lines={ 2 }
								label={ __(
									'Loading task types',
									'editorialorbit'
								) }
							/>
						) : (
							<CheckboxGroup
								label={ __( 'Task types', 'editorialorbit' ) }
								value={ draft.postTypes }
								onChange={ ( postTypes ) =>
									setDraft( ( current ) => ( {
										...current,
										postTypes,
									} ) )
								}
								className="eo-wfb__types"
							>
								{ typeRows.map( ( row ) => (
									<Checkbox
										key={ row.slug }
										value={ row.slug }
										label={ row.label }
										disabled={
											isDefaultSet &&
											( saved.postTypes || [] ).includes(
												row.slug
											)
										}
									/>
								) ) }
							</CheckboxGroup>
						) }
						<p className="eo-wfb__muted">
							{ isDefaultSet
								? __(
										'New tasks of these types start with this set. It’s the default, so every type without its own set uses it too.',
										'editorialorbit'
								  )
								: __(
										'New tasks of these types start with this set. A type you clear goes back to the default set.',
										'editorialorbit'
								  ) }
						</p>
					</div>
					<div className="eo-wfb__side-block">
						<Toggle
							label={ __(
								'Re-approve after edits',
								'editorialorbit'
							) }
							description={ __(
								'When someone edits approved text, it goes back to review.',
								'editorialorbit'
							) }
							checked={ draft.resetOnEdit }
							onChange={ ( resetOnEdit ) =>
								setDraft( ( current ) => ( {
									...current,
									resetOnEdit,
								} ) )
							}
						/>
					</div>
					<div className="eo-wfb__side-block">
						<Toggle
							label={ __(
								'Count working days only',
								'editorialorbit'
							) }
							description={ __(
								'Due dates skip Saturdays and Sundays.',
								'editorialorbit'
							) }
							checked={ draft.businessDays }
							onChange={ ( businessDays ) =>
								setDraft( ( current ) => ( {
									...current,
									businessDays,
								} ) )
							}
						/>
					</div>
					<ChecklistRules
						value={ draft.checklist }
						data={ checks }
						problems={ errors.checklist || {} }
						error={ checklistError }
						onChange={ ( checklist ) => {
							setDraft( ( current ) => ( {
								...current,
								checklist,
							} ) );
							setChecklistError( '' );
							setErrors( ( current ) =>
								current.checklist
									? { ...current, checklist: undefined }
									: current
							);
						} }
					/>
					<div className="eo-wfb__side-block">
						<h4 className="eo-wfb__side-label">
							{ __( 'Tasks already using it', 'editorialorbit' ) }
						</h4>
						<p>
							{ workflow.in_flight > 0
								? sprintf(
										/* translators: %d: number of tasks in progress. */
										_n(
											'%d task uses this set. Your changes apply to new tasks; the task already using it keeps its steps.',
											'%d tasks use this set. Your changes apply to new tasks; existing tasks keep their steps.',
											workflow.in_flight,
											'editorialorbit'
										),
										workflow.in_flight
								  )
								: __(
										'No task uses this set right now. Your changes apply to new tasks.',
										'editorialorbit'
								  ) }
						</p>
						<p className="eo-wfb__muted">
							{ __(
								'Tasks already running keep the rules they started with.',
								'editorialorbit'
							) }
						</p>
						{ workflow.in_flight > 0 && (
							<div>
								<Button
									variant="secondary"
									size="sm"
									onClick={ updateExisting }
									disabled={ saving }
								>
									{ __(
										'Update existing tasks…',
										'editorialorbit'
									) }
								</Button>
							</div>
						) }
					</div>
				</Card>
			</div>
		</div>
	);
}

/**
 * A card and the (+) under it ("Add step after …"); the last card has none (Add step does it).
 *
 * @param {Object}   props            Card props, plus:
 * @param {boolean}  props.isLast     Whether it's the last card.
 * @param {Function} props.onAddAfter `( kind ) => void`.
 * @param {boolean}  props.atLimit    At the step limit.
 */
function StepCardWithConnector( { isLast, onAddAfter, atLimit, ...props } ) {
	return (
		<StepCard
			{ ...props }
			after={
				isLast ? null : (
					<div className="eo-wfb__connector">
						<AddStep
							connector
							disabled={ atLimit }
							onAdd={ onAddAfter }
							label={ sprintf(
								/* translators: %s: step name. */
								__( 'Add step after %s', 'editorialorbit' ),
								props.step.name
							) }
						/>
					</div>
				)
			}
		/>
	);
}
