/**
 * Settings › Steps (SCR-SET-02; EO-SET-005, EO-WF-001, EO-WF-014, EO-BRF-005; M1-T40).
 *
 * - Sets of steps: every set with its step chain, what it's used for, tasks in progress and
 *   whether it's in use. Edit changes a set's name and who approves (or opens the
 *   builder); New, Duplicate, Set as default, Turn off and Delete are in the row menus.
 * - Which steps a new task gets: one row per content type. Changes save straight away
 *   (`PUT /settings/workflows`) with Undo.
 * - Advanced: "Ask for a brief first" per content type and the editor options, saved with
 *   the shell's save bar.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
	useSyncExternalStore,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Card,
	CardHeader,
	Checkbox,
	EmptyState,
	Fold,
	IconButton,
	IconMore,
	IconPlus,
	IconSteps,
	IconTile,
	Input,
	Menu,
	Select,
	SettingsRow,
	SkeletonText,
	Toggle,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { useSettings } from '../context';
import { errorMessage } from '../api';
import { buildUrl } from '../../common/api';
import { useSettingsForm } from '../useSettingsForm';
import { STEPS_BUILDER, stepsBuilderSlot } from '../slots';
import StepsEditDialog from './StepsEditDialog';
import {
	NO_STEPS,
	asObject,
	chainLabel,
	choiceChange,
	choiceFor,
	discardUnsavedSet,
	eligibleTypes,
	initials,
	stepChain,
} from './steps-utils';
import './steps.scss';

/**
 * A whole number from an input, or the text as typed so the server can say what's wrong.
 *
 * @param {string} text Typed value.
 * @return {number|string} Value to store.
 */
function toInt( text ) {
	return /^\d+$/.test( text.trim() ) ? parseInt( text, 10 ) : text;
}

/**
 * `GET /wp/v2/types` next to `editorialorbit/v1`.
 *
 * @param {Object} boot Boot data.
 * @return {string} The types URL.
 */
function typesUrl( boot ) {
	const root = String( boot.restRoot || '' ).replace( /\/+$/, '' );
	return root.replace( /editorialorbit\/v1$/, 'wp/v2' ) + '/types';
}

/**
 * Who does each step, short: names, or initials for teams.
 *
 * @param {Object} step Step with named assignees.
 * @return {string} Text.
 */
function whoDoes( step ) {
	return ( step.assignees || [] )
		.map( ( assignee ) =>
			assignee.type === 'team' ? initials( assignee.name ) : assignee.name
		)
		.filter( Boolean )
		.join( ', ' );
}

/**
 * One row of the Sets of steps table.
 *
 * @param {Object}   props
 * @param {Object}   props.workflow Summary row.
 * @param {Object}   props.detail   Detail body (steps), when loaded.
 * @param {Object}   props.labels   Post type slug => label.
 * @param {Function} props.onEdit   Open the editor.
 * @param {Array}    props.actions  Row menu items.
 */
function SetRow( { workflow, detail, labels, onEdit, actions } ) {
	const steps = detail?.steps || [];
	const approval = steps.find( ( step ) => step.is_approval );
	const usedFor = workflow.post_types.length
		? workflow.post_types
				.map( ( type ) => labels[ type ] || type )
				.join( ', ' )
		: '–';
	const inUse = workflow.post_types.length > 0 || workflow.in_flight > 0;

	let state;
	if ( ! workflow.is_active ) {
		state = (
			<Badge variant="result" tone="off" size="sm">
				{ __( 'Turned off', 'editorialorbit' ) }
			</Badge>
		);
	} else if ( inUse ) {
		state = (
			<Badge variant="result" tone="ok" size="sm">
				{ __( 'In use', 'editorialorbit' ) }
			</Badge>
		);
	} else {
		state = (
			<Badge variant="result" tone="off" size="sm">
				{ __( 'Not used', 'editorialorbit' ) }
			</Badge>
		);
	}

	return (
		<tr>
			<th scope="row" className="eo-steps__name-cell">
				<span className="eo-steps__name">
					<IconTile
						icon={ IconSteps }
						tint={ workflow.is_active ? 'lilac' : 'sky' }
						size="sm"
					/>
					{ workflow.name }
					{ workflow.is_default && (
						<Badge variant="tag" tone="accent" size="sm">
							{ __( 'Default', 'editorialorbit' ) }
						</Badge>
					) }
				</span>
				{ steps.length > 0 ? (
					<>
						<span
							className="eo-steps__chain eo-steps__flow"
							aria-hidden="true"
							title={ stepChain( steps ) }
						>
							{ steps.map( ( step, at ) => (
								<span
									// Steps can share a name; the position keeps keys apart.
									// eslint-disable-next-line react/no-array-index-key
									key={ at }
									className="eo-steps__flow-step"
									data-kind={
										step.is_approval ? 'approval' : 'work'
									}
								>
									{ step.name }
								</span>
							) ) }
						</span>
						<span className="eo-visually-hidden">
							{ chainLabel( steps, ( count ) =>
								sprintf(
									/* translators: %d: number of steps. */
									_n(
										'%d step',
										'%d steps',
										count,
										'editorialorbit'
									),
									count
								)
							) }
						</span>
						{ approval && (
							<span className="eo-steps__who" aria-hidden="true">
								{ sprintf(
									/* translators: %s: people, teams or roles who approve. */
									__( 'Approved by %s', 'editorialorbit' ),
									whoDoes( approval )
								) }
							</span>
						) }
					</>
				) : (
					<span className="eo-steps__chain">
						{ sprintf(
							/* translators: %d: number of steps. */
							_n(
								'%d step',
								'%d steps',
								workflow.steps_count,
								'editorialorbit'
							),
							workflow.steps_count
						) }
					</span>
				) }
			</th>
			<td data-label={ __( 'Used for', 'editorialorbit' ) }>
				{ usedFor }
			</td>
			<td
				className="eo-steps__num"
				data-label={ __( 'Tasks in progress', 'editorialorbit' ) }
			>
				{ workflow.in_flight }
			</td>
			<td className="eo-steps__state">{ state }</td>
			<td className="eo-steps__actions">
				<Button variant="link" size="sm" onClick={ onEdit }>
					{ __( 'Edit', 'editorialorbit' ) }
					<span className="eo-visually-hidden">
						{ ' ' + workflow.name }
					</span>
				</Button>
				<Menu
					placement="bottom-end"
					trigger={
						<IconButton
							icon={ IconMore }
							size="sm"
							label={ sprintf(
								/* translators: %s: name of the set of steps. */
								__( 'More actions for %s', 'editorialorbit' ),
								workflow.name
							) }
						/>
					}
					items={ actions }
				/>
			</td>
		</tr>
	);
}

/**
 * The list of sets, the defaults per content type and Advanced.
 *
 * @param {Object}   props
 * @param {Function} [props.onOpenBuilder] `( id ) => void` when the builder is registered.
 */
function StepsOverview( { onOpenBuilder } ) {
	const { boot, api } = useSettings();
	const toast = useToast();
	const confirm = useConfirm();
	const form = useSettingsForm( 'workflows' );
	const { values, errors, setValue } = form;

	const [ sets, setSets ] = useState( null );
	const [ details, setDetails ] = useState( {} );
	const [ types, setTypes ] = useState( null );
	const [ listError, setListError ] = useState( '' );
	const [ map, setMap ] = useState( null );
	const [ savingType, setSavingType ] = useState( '' );
	const [ editing, setEditing ] = useState( null );
	const [ search, setSearch ] = useState( '' );
	const [ showOff, setShowOff ] = useState( false );

	const loadSets = useCallback( async () => {
		setListError( '' );
		try {
			const list = await api( '/workflows' );
			setSets( list );
			const bodies = await Promise.all(
				list.map( ( workflow ) =>
					api( `/workflows/${ workflow.id }` ).catch( () => null )
				)
			);
			const next = {};
			bodies.forEach( ( body ) => {
				if ( body ) {
					next[ body.id ] = body;
				}
			} );
			setDetails( next );
		} catch ( error ) {
			setListError( errorMessage( error ) );
		}
	}, [ api ] );

	useEffect( () => {
		loadSets();
	}, [ loadSets ] );

	useEffect( () => {
		let live = true;
		apiFetch( {
			url: buildUrl( typesUrl( boot ), '', { context: 'edit' } ),
			headers: boot.restNonce ? { 'X-WP-Nonce': boot.restNonce } : {},
		} )
			.catch( () => null )
			.then( ( data ) => live && setTypes( asObject( data ) ) );
		return () => {
			live = false;
		};
	}, [ boot ] );

	// "Which steps a new task gets" keeps its own copy: it saves straight away.
	useEffect( () => {
		if ( form.status === 'ready' && map === null ) {
			setMap( {
				gated_post_types: values.gated_post_types || [],
				post_type_workflows: asObject( values.post_type_workflows ),
			} );
		}
	}, [ form.status, map, values ] );

	const defaultId = useMemo( () => {
		const flagged = ( sets || [] ).find(
			( workflow ) => workflow.is_default
		);
		return flagged ? flagged.id : values.default_workflow_id;
	}, [ sets, values.default_workflow_id ] );

	const rows = useMemo(
		() => eligibleTypes( types || {}, map?.gated_post_types || [] ),
		[ types, map ]
	);
	const labels = useMemo(
		() =>
			Object.fromEntries(
				rows.map( ( row ) => [ row.slug, row.label ] )
			),
		[ rows ]
	);

	const saveMap = async ( change, { undo } = {} ) => {
		const response = await api( '/settings/workflows', {
			method: 'PUT',
			data: { values: change },
		} );
		const saved = response.values || {};
		setMap( {
			gated_post_types: saved.gated_post_types || [],
			post_type_workflows: asObject( saved.post_type_workflows ),
		} );
		loadSets();
		if ( undo ) {
			toast.show( {
				message: __( 'Settings saved', 'editorialorbit' ),
				onUndo: undo,
			} );
		}
	};

	const chooseFor = async ( slug, choice ) => {
		const before = {
			gated_post_types: map.gated_post_types,
			post_type_workflows: map.post_type_workflows,
		};
		setSavingType( slug );
		try {
			await saveMap( choiceChange( slug, choice, map, defaultId ), {
				undo: () => saveMap( before ),
			} );
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		} finally {
			setSavingType( '' );
		}
	};

	const setOptions = useMemo( () => {
		const active = ( sets || [] ).filter(
			( workflow ) => workflow.is_active
		);
		return [
			...active.map( ( workflow ) => ( {
				value: String( workflow.id ),
				label: workflow.name,
			} ) ),
			{
				value: NO_STEPS,
				label: __( 'No review steps', 'editorialorbit' ),
			},
		];
	}, [ sets ] );

	const patch = async ( workflow, data, message ) => {
		try {
			await api( `/workflows/${ workflow.id }`, {
				method: 'PATCH',
				data,
			} );
			toast.show( { variant: 'success', message } );
			loadSets();
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		}
	};

	const remove = async ( workflow ) => {
		const ok = await confirm( {
			title: sprintf(
				/* translators: %s: name of the set of steps. */
				__( 'Delete “%s”?', 'editorialorbit' ),
				workflow.name
			),
			description: __(
				'It is removed from the list. Finished tasks keep their history.',
				'editorialorbit'
			),
			confirmLabel: __( 'Delete', 'editorialorbit' ),
			tone: 'danger',
		} );
		if ( ! ok ) {
			return;
		}
		try {
			await api( `/workflows/${ workflow.id }`, { method: 'DELETE' } );
			toast.show( {
				variant: 'success',
				message: __( 'Set of steps deleted', 'editorialorbit' ),
			} );
			loadSets();
		} catch ( error ) {
			if ( error?.code === 'eorb_workflow_in_use' ) {
				const turnOff = await confirm( {
					title: __(
						'This set of steps is in use',
						'editorialorbit'
					),
					description: errorMessage( error ),
					confirmLabel: __( 'Turn off', 'editorialorbit' ),
				} );
				if ( turnOff ) {
					patch(
						workflow,
						{ is_active: false },
						__( 'Set of steps turned off', 'editorialorbit' )
					);
				}
				return;
			}
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		}
	};

	const rowActions = ( workflow ) => [
		{
			label: __( 'Duplicate', 'editorialorbit' ),
			onSelect: async () => {
				try {
					await api( `/workflows/${ workflow.id }/duplicate`, {
						method: 'POST',
					} );
					toast.show( {
						variant: 'success',
						message: __(
							'Set of steps duplicated',
							'editorialorbit'
						),
					} );
					loadSets();
				} catch ( error ) {
					toast.show( {
						variant: 'error',
						message: errorMessage( error ),
					} );
				}
			},
		},
		{
			label: __( 'Set as default', 'editorialorbit' ),
			disabled: workflow.is_default || ! workflow.is_active,
			onSelect: () =>
				patch(
					workflow,
					{ is_default: true },
					__( 'Default changed', 'editorialorbit' )
				),
		},
		workflow.is_active
			? {
					label: __( 'Turn off', 'editorialorbit' ),
					disabled: workflow.is_default,
					onSelect: () =>
						patch(
							workflow,
							{ is_active: false },
							__( 'Set of steps turned off', 'editorialorbit' )
						),
			  }
			: {
					label: __( 'Turn on', 'editorialorbit' ),
					onSelect: () =>
						patch(
							workflow,
							{ is_active: true },
							__( 'Set of steps turned on', 'editorialorbit' )
						),
			  },
		'separator',
		{
			label: __( 'Delete', 'editorialorbit' ),
			tone: 'danger',
			disabled: workflow.is_builtin || workflow.is_default,
			onSelect: () => remove( workflow ),
		},
	];

	const createSet = async () => {
		try {
			const created = await api( '/workflows', {
				method: 'POST',
				data: { name: __( 'New set of steps', 'editorialorbit' ) },
			} );
			if ( onOpenBuilder ) {
				onOpenBuilder( created.id, true );
				return;
			}
			await loadSets();
			setEditing( created.id );
		} catch ( error ) {
			toast.show( { variant: 'error', message: errorMessage( error ) } );
		}
	};

	if ( form.status === 'error' ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ form.reload }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ form.loadError }
			</Banner>
		);
	}

	const visible = ( sets || [] ).filter(
		( workflow ) =>
			( showOff || workflow.is_active ) &&
			( ! search.trim() ||
				workflow.name
					.toLowerCase()
					.includes( search.trim().toLowerCase() ) )
	);
	const gated = map?.gated_post_types || [];
	const errorCount = Object.keys( errors ).length;
	const requireBrief = asObject( values.require_brief );

	const newSet = (
		<Button variant="primary" icon={ IconPlus } onClick={ createSet }>
			{ __( 'New set of steps', 'editorialorbit' ) }
		</Button>
	);

	let table;
	if ( listError ) {
		table = (
			<div className="eo-steps__pad">
				<Banner
					kind="error"
					actions={
						<Button variant="secondary" onClick={ loadSets }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ listError }
				</Banner>
			</div>
		);
	} else if ( sets === null ) {
		table = (
			<div className="eo-steps__pad">
				<SkeletonText
					lines={ 3 }
					label={ __( 'Loading sets of steps', 'editorialorbit' ) }
				/>
			</div>
		);
	} else if ( ! visible.length ) {
		table = (
			<EmptyState
				size="inline"
				message={ __(
					'No sets of steps yet. Add one so work is approved before it’s published.',
					'editorialorbit'
				) }
			/>
		);
	} else {
		table = (
			<div className="eo-steps__table-wrap">
				<table className="eo-steps__table">
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Name', 'editorialorbit' ) }
							</th>
							<th scope="col">
								{ __( 'Used for', 'editorialorbit' ) }
							</th>
							<th scope="col" className="eo-steps__num">
								{ __( 'Tasks in progress', 'editorialorbit' ) }
							</th>
							<th scope="col">
								<span className="eo-visually-hidden">
									{ __( 'In use', 'editorialorbit' ) }
								</span>
							</th>
							<th scope="col">
								<span className="eo-visually-hidden">
									{ __( 'Actions', 'editorialorbit' ) }
								</span>
							</th>
						</tr>
					</thead>
					<tbody>
						{ visible.map( ( workflow ) => (
							<SetRow
								key={ workflow.id }
								workflow={ workflow }
								detail={ details[ workflow.id ] }
								labels={ labels }
								onEdit={ () =>
									onOpenBuilder
										? onOpenBuilder( workflow.id )
										: setEditing( workflow.id )
								}
								actions={ rowActions( workflow ) }
							/>
						) ) }
					</tbody>
				</table>
			</div>
		);
	}

	return (
		<div className="eo-steps">
			{ errorCount > 0 && (
				<Banner kind="error">
					{ sprintf(
						/* translators: %d: number of settings with an error. */
						_n(
							'Fix %d setting to save. It is marked below.',
							'Fix %d settings to save. Each one is marked below.',
							errorCount,
							'editorialorbit'
						),
						errorCount
					) }
				</Banner>
			) }

			<Card
				as="section"
				padding="none"
				aria-labelledby="eo-steps-sets"
				className="eo-steps__card"
			>
				<CardHeader
					title={ __( 'Sets of steps', 'editorialorbit' ) }
					titleId="eo-steps-sets"
					description={ __(
						'Each set lists its steps in order, with who does each one.',
						'editorialorbit'
					) }
					headingLevel={ 2 }
					actions={ newSet }
				/>
				{ ( sets || [] ).length > 1 && (
					<div className="eo-steps__filters">
						<Input
							variant="search"
							value={ search }
							onChange={ setSearch }
							placeholder={ __(
								'Search sets of steps',
								'editorialorbit'
							) }
							aria-label={ __(
								'Search sets of steps',
								'editorialorbit'
							) }
						/>
						<Toggle
							size="sm"
							label={ __(
								'Show turned-off sets',
								'editorialorbit'
							) }
							checked={ showOff }
							onChange={ setShowOff }
						/>
					</div>
				) }
				{ table }
			</Card>

			<Card
				as="section"
				aria-labelledby="eo-steps-types"
				className="eo-steps__card"
			>
				<CardHeader
					title={ __(
						'Which steps a new task gets',
						'editorialorbit'
					) }
					titleId="eo-steps-types"
					description={ __(
						'Changes save straight away.',
						'editorialorbit'
					) }
					headingLevel={ 2 }
				/>
				{ map === null || types === null || sets === null ? (
					<SkeletonText
						lines={ 3 }
						label={ __(
							'Loading content types',
							'editorialorbit'
						) }
					/>
				) : (
					<div className="eo-steps__rows">
						{ rows.map( ( row ) => {
							const choice = choiceFor(
								row.slug,
								map,
								defaultId
							);
							let help;
							if ( choice === NO_STEPS ) {
								help = __(
									'Tasks publish without approval. Not recommended.',
									'editorialorbit'
								);
							} else {
								help = __(
									'People can switch to another set on a task if they need to.',
									'editorialorbit'
								);
							}
							return (
								<SettingsRow
									key={ row.slug }
									label={ row.label }
									help={ help }
								>
									<Select
										value={ choice }
										options={ setOptions }
										onChange={ ( next ) =>
											next !== choice &&
											chooseFor( row.slug, next )
										}
										loading={ savingType === row.slug }
										disabled={ Boolean( savingType ) }
										className="eo-steps__select"
									/>
								</SettingsRow>
							);
						} ) }
					</div>
				) }
			</Card>

			{ form.status === 'ready' ? (
				<Fold
					title={ __( 'Advanced', 'editorialorbit' ) }
					summary={ __(
						'Ask for a brief first, approving your own work, Classic Editor notice',
						'editorialorbit'
					) }
					persistKey="eorb-settings-steps-advanced"
					headingLevel={ 2 }
				>
					<div className="eo-steps__rows">
						<SettingsRow
							label={ __(
								'Ask for a brief first',
								'editorialorbit'
							) }
							help={ __(
								'Tasks of these types need a brief before anyone starts writing. Default: off.',
								'editorialorbit'
							) }
							error={ errors.require_brief }
						>
							{ gated.length ? (
								<div className="eo-steps__checks">
									{ gated.map( ( slug ) => (
										<Checkbox
											key={ slug }
											label={ labels[ slug ] || slug }
											checked={ Boolean(
												requireBrief[ slug ]
											) }
											onChange={ ( on ) => {
												const next = {
													...requireBrief,
												};
												if ( on ) {
													next[ slug ] = true;
												} else {
													delete next[ slug ];
												}
												setValue(
													'require_brief',
													next
												);
											} }
										/>
									) ) }
								</div>
							) : (
								<p className="eo-steps__muted">
									{ __(
										'No content type goes through steps.',
										'editorialorbit'
									) }
								</p>
							) }
						</SettingsRow>
						<SettingsRow
							label={ __(
								'Admins can approve their own work',
								'editorialorbit'
							) }
							help={ __(
								'Their approval is marked as their own in the history. Others never approve their own task. Default: on.',
								'editorialorbit'
							) }
							error={ errors.self_approval_admins }
						>
							<Toggle
								label={
									values.self_approval_admins
										? __( 'On', 'editorialorbit' )
										: __( 'Off', 'editorialorbit' )
								}
								checked={ Boolean(
									values.self_approval_admins
								) }
								onChange={ ( on ) =>
									setValue( 'self_approval_admins', on )
								}
							/>
						</SettingsRow>
						<SettingsRow
							label={ __(
								'Check for changes every',
								'editorialorbit'
							) }
							help={ __(
								'How often the editor looks for new steps and comments. Default: 30 seconds.',
								'editorialorbit'
							) }
							error={ errors.editor_poll_seconds }
						>
							<Input
								type="number"
								min={ 15 }
								max={ 300 }
								value={ String(
									values.editor_poll_seconds ?? ''
								) }
								onChange={ ( text ) =>
									setValue(
										'editor_poll_seconds',
										toInt( text )
									)
								}
								suffix={ __( 'seconds', 'editorialorbit' ) }
							/>
						</SettingsRow>
						<SettingsRow
							label={ __(
								'Classic Editor notice',
								'editorialorbit'
							) }
							help={ __(
								'On Classic Editor screens, say when a post is edited in WordPress instead. Default: on.',
								'editorialorbit'
							) }
							error={ errors.classic_metabox }
						>
							<Toggle
								label={
									values.classic_metabox
										? __( 'On', 'editorialorbit' )
										: __( 'Off', 'editorialorbit' )
								}
								checked={ Boolean( values.classic_metabox ) }
								onChange={ ( on ) =>
									setValue( 'classic_metabox', on )
								}
							/>
						</SettingsRow>
					</div>
				</Fold>
			) : (
				<Card>
					<SkeletonText
						lines={ 2 }
						label={ __( 'Loading settings', 'editorialorbit' ) }
					/>
				</Card>
			) }

			<StepsEditDialog
				workflowId={ editing }
				api={ api }
				onClose={ () => setEditing( null ) }
				onSaved={ () => {
					toast.show( {
						variant: 'success',
						message: __( 'Steps saved', 'editorialorbit' ),
					} );
					loadSets();
				} }
			/>
		</div>
	);
}

/**
 * The set being opened in the builder, from `&workflow=`.
 *
 * @return {number|null} Workflow ID.
 */
function workflowFromUrl() {
	const id = parseInt(
		new URLSearchParams( window.location.search ).get( 'workflow' ) || '',
		10
	);
	return id > 0 ? id : null;
}

/**
 * The page URL with `&workflow=` set or removed.
 *
 * @param {number|null} id Workflow ID.
 * @return {string} URL.
 */
function urlForWorkflow( id ) {
	const url = new URL( window.location.href );
	if ( id ) {
		url.searchParams.set( 'workflow', String( id ) );
	} else {
		url.searchParams.delete( 'workflow' );
	}
	return url.toString();
}

/**
 * The section: the overview, or the builder (SCR-WF-01) at `&workflow={id}` when it has
 * registered one (`editorialOrbit.settings.registerStepsBuilder`).
 */
export default function StepsSection() {
	const { boot, api } = useSettings();
	useSyncExternalStore(
		stepsBuilderSlot.subscribe,
		stepsBuilderSlot.getVersion
	);
	const Builder = stepsBuilderSlot.getTab( STEPS_BUILDER )?.component;
	const [ openId, setOpenId ] = useState( workflowFromUrl );
	// The set "New set of steps" just made: deleted again if left before its first save.
	const fresh = useRef( null );
	// Bumped after a discard so the list loads again without it.
	const [ listVersion, setListVersion ] = useState( 0 );
	const discard = useCallback(
		async ( id ) => {
			if ( await discardUnsavedSet( api, id ) ) {
				setListVersion( ( version ) => version + 1 );
			}
		},
		[ api ]
	);

	useEffect( () => {
		const onPop = () => {
			const id = workflowFromUrl();
			if ( fresh.current && fresh.current !== id ) {
				discard( fresh.current );
				fresh.current = null;
			}
			setOpenId( id );
		};
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [ discard ] );

	const open = useCallback(
		async ( id, isNew = false ) => {
			const made = fresh.current;
			fresh.current = isNew ? id : null;
			if ( made && made !== id ) {
				await discard( made );
			}
			window.history.pushState( {}, '', urlForWorkflow( id ) );
			setOpenId( id );
			window.scrollTo( 0, 0 );
		},
		[ discard ]
	);

	// Leaving Steps for another section (or Plan) while the new set is still unsaved.
	useEffect(
		() => () => {
			if ( fresh.current ) {
				discardUnsavedSet( api, fresh.current );
			}
		},
		[ api ]
	);

	if ( Builder && openId ) {
		return (
			<Builder
				key={ openId }
				workflowId={ openId }
				boot={ boot }
				api={ api }
				onOpen={ open }
				onBack={ () => open( null ) }
			/>
		);
	}

	return (
		<StepsOverview
			key={ listVersion }
			onOpenBuilder={ Builder ? open : undefined }
		/>
	);
}
