/**
 * The task page's Details tab (M1-T71, SCR-WF-09; EO-PLAN-034, EO-WF-020, EO-SET-007).
 *
 * **Featured image** comes first (R66, M1-T133: `../featured/FeaturedImageSection`).
 * **Basics**: owner, due date and the campaign. **Labels and fields**: the
 * task's label types and its custom fields (`GET /fields`; values come in the
 * task's `fields`). Required label types carry an asterisk; what the current step requires
 * sits on top, marked "Required at this step". Text with a character limit stops at the
 * limit and shows a counter. Rows set to "Show by default" in Settings › Fields & labels
 * always show (R257); other empty optional rows wait under "Add field". Rows can be
 * dragged (or moved with the arrow keys on their handle): people with
 * `eorb_manage_settings` set the order for everyone (`PUT /field-order`), everyone else
 * for themselves (`eorb_task_page_prefs.field_order`).
 *
 * Every change saves on its own with `PATCH /tasks/{id}` (`assignee_id`, `due_at`,
 * `campaign_id`, `labels`, `fields`). Free never loads `/fields` and shows no custom fields.
 */
import { DetailsSections } from '../extra-slots';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	EmptyState,
	Fold,
	FormField,
	Menu,
	MenuButton,
	Select,
	Skeleton,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { DatePicker } from '@editorialorbit/ui/date';
import { errorMessage, fieldErrors } from '../../common/api';
import { AssigneePicker } from '../../common/components/AssigneePicker';
import { FIELD_JUMP, jumpTarget } from '../required';
import { localDay, shortDate } from '../../common/dates';
import { toWall, wallToIso } from '../publish/model';
import { detailsCalls } from './api';
import { FieldControl } from './FieldControl';
import { FeaturedImageSection } from '../featured/FeaturedImageSection';
import {
	basicsSummary,
	buildRows,
	campaignOptions,
	charCount,
	effectiveOrder,
	isFilled,
	moveKey,
	orderRows,
	reorderWithin,
	rowError,
	rowId,
	rowPayload,
	rowValue,
	splitRows,
	stepRequired,
} from './model';
import './details-tab.scss';

/** The time a due date gets when it had none (site time zone). */
const DEFAULT_DUE_TIME = '17:00';

/**
 * Load what the tab needs besides the task: label types and their labels, campaigns,
 * custom fields and the shared order.
 *
 * @param {Object} calls    detailsCalls().
 * @param {string} postType Task post type.
 * @return {Promise<Object>} `{labelTypes, terms, campaigns, fields, shared}`.
 */
async function loadMeta( calls, postType ) {
	const [ labelTypes, filters, fields, shared ] = await Promise.all( [
		calls.labelTypes(),
		calls.filters(),
		calls.fields( postType ).catch( () => [] ),
		calls.sharedOrder( postType ).catch( () => ( { order: [] } ) ),
	] );
	return {
		labelTypes: Array.isArray( labelTypes ) ? labelTypes : [],
		terms: filters?.label_types || [],
		campaigns: filters?.campaigns || [],
		fields: Array.isArray( fields ) ? fields : [],
		shared: shared?.order || [],
	};
}

/**
 * A row's label: the name, an asterisk when required, and the step tag.
 *
 * @param {Object}  props
 * @param {Object}  props.row    Row.
 * @param {boolean} props.atStep Required at the current step.
 * @param {boolean} props.filled Has a value.
 */
function RowLabel( { row, atStep, filled } ) {
	return (
		<>
			{ row.label }
			{ row.required && (
				<span className="eo-details__asterisk" aria-hidden="true">
					{ ' *' }
				</span>
			) }
			{ atStep && (
				<Badge
					size="sm"
					tone={ filled ? 'ok' : 'warn' }
					className="eo-details__step-tag"
				>
					{ __( 'Required at this step', 'editorialorbit' ) }
				</Badge>
			) }
		</>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.task        Task (with `run`).
 * @param {Object}   props.boot        Boot data (`can`, `adminUrl`, `task.prefs`).
 * @param {Function} props.api         Fetcher from createApi().
 * @param {Function} [props.onChanged] Called after a change the header shows (owner, due
 *                                     date, campaign).
 */
export function DetailsTab( { task, boot, api, onChanged } ) {
	const calls = useMemo( () => detailsCalls( api ), [ api ] );
	const toast = useToast();
	const dates = useDateAdapter();
	const canShare = Boolean( boot?.can?.manage_settings );
	const postType = task.post_type || 'post';
	const editable = task.can?.edit !== false;
	const adminBase = String( boot?.adminUrl || '' ).replace( /\/?$/, '/' );

	const [ current, setCurrent ] = useState( task );
	const [ meta, setMeta ] = useState( { status: 'loading' } );
	const [ errors, setErrors ] = useState( {} );
	const [ counts, setCounts ] = useState( {} );
	const [ added, setAdded ] = useState( () => new Set() );
	const [ order, setOrder ] = useState( null );
	const [ announcement, setAnnouncement ] = useState( '' );
	const [ dragFrom, setDragFrom ] = useState( null );
	const [ dragOver, setDragOver ] = useState( null );
	const focusNext = useRef( '' );

	// The page refetched the task (another tab saved, a step moved on).
	useEffect( () => setCurrent( task ), [ task ] );

	const load = useCallback( async () => {
		setMeta( { status: 'loading' } );
		try {
			const data = await loadMeta( calls, postType );
			setMeta( { status: 'ready', ...data } );
		} catch ( error ) {
			setMeta( { status: 'error', error } );
		}
	}, [ calls, postType ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const rows = useMemo( () => {
		if ( meta.status !== 'ready' ) {
			return [];
		}
		const built = buildRows( {
			labelTypes: meta.labelTypes,
			terms: meta.terms,
			fields: meta.fields,
			postType,
		} );
		return orderRows(
			built,
			order || effectiveOrder( boot?.task?.prefs, meta.shared, postType )
		);
	}, [ meta, postType, order, boot ] );

	const values = useMemo( () => {
		const out = {};
		rows.forEach( ( row ) => {
			out[ row.key ] = rowValue( row, current );
		} );
		return out;
	}, [ rows, current ] );

	const step = useMemo( () => stepRequired( current ), [ current ] );
	const { shown, hidden } = splitRows( rows, values, step.keys, added );
	const stepRows = shown.filter( ( row ) => step.keys.has( row.key ) );
	const listRows = shown.filter( ( row ) => ! step.keys.has( row.key ) );
	const missing = stepRows.filter(
		( row ) => ! isFilled( values[ row.key ] )
	);

	// A link from what the step still needs (`#eo-detail-…`, EO-WF-020): open the fold,
	// scroll to the row and focus its control, then drop the hash.
	const [ jump, setJump ] = useState( () =>
		jumpTarget( window.location.hash )
	);
	useEffect( () => {
		const onJump = ( event ) => setJump( event?.detail?.id || '' );
		window.addEventListener( FIELD_JUMP, onJump );
		return () => window.removeEventListener( FIELD_JUMP, onJump );
	}, [] );
	useEffect( () => {
		if ( ! jump || meta.status !== 'ready' ) {
			return;
		}
		setJump( '' );
		window.history.replaceState(
			null,
			'',
			window.location.href.split( '#' )[ 0 ]
		);
		const node = document.getElementById( jump );
		const fold = node?.closest( '[hidden]' );
		if ( fold?.id ) {
			document.querySelector( `[aria-controls="${ fold.id }"]` )?.click();
		}
		window.requestAnimationFrame( () => {
			node?.scrollIntoView?.( { block: 'center' } );
			node?.querySelector(
				'input, textarea, button[aria-haspopup], button'
			)?.focus();
		} );
	}, [ jump, meta.status ] );

	// Focus a row just added with "Add field".
	useEffect( () => {
		if ( ! focusNext.current ) {
			return;
		}
		const node = document.getElementById( rowId( focusNext.current ) );
		focusNext.current = '';
		node?.querySelector(
			'input, textarea, button[aria-haspopup], button'
		)?.focus();
	} );

	const saved = useCallback(
		() =>
			toast.show( {
				variant: 'success',
				message: __( 'Saved', 'editorialorbit' ),
			} ),
		[ toast ]
	);

	const saveRow = useCallback(
		async ( row, value ) => {
			try {
				const data = await calls.patch(
					current.id,
					rowPayload( row, value )
				);
				setCurrent( ( previous ) => ( {
					...previous,
					labels: data?.labels ?? previous.labels,
					fields: data?.fields ?? previous.fields,
					updated_at: data?.updated_at ?? previous.updated_at,
				} ) );
				setErrors( ( previous ) => ( {
					...previous,
					[ row.key ]: '',
				} ) );
				saved();
				if ( step.keys.has( row.key ) ) {
					// The header and Steps panel say what the step still needs.
					onChanged?.();
				}
			} catch ( error ) {
				const message =
					rowError( row, fieldErrors( error ) ) ||
					errorMessage(
						error,
						__( 'Couldn’t save. Try again.', 'editorialorbit' )
					);
				setErrors( ( previous ) => ( {
					...previous,
					[ row.key ]: message,
				} ) );
			}
		},
		[ calls, current.id, saved, step, onChanged ]
	);

	const saveBasics = useCallback(
		async ( key, data ) => {
			try {
				const result = await calls.patch( current.id, data );
				setCurrent( ( previous ) => ( {
					...previous,
					...result,
					run: previous.run,
				} ) );
				setErrors( ( previous ) => ( { ...previous, [ key ]: '' } ) );
				saved();
				onChanged?.();
			} catch ( error ) {
				const params = fieldErrors( error ) || {};
				setErrors( ( previous ) => ( {
					...previous,
					[ key ]:
						params[ Object.keys( data )[ 0 ] ] ||
						errorMessage(
							error,
							__( 'Couldn’t save. Try again.', 'editorialorbit' )
						),
				} ) );
			}
		},
		[ calls, current.id, saved, onChanged ]
	);

	const saveOrder = useCallback(
		async ( keys ) => {
			const prefs = boot?.task?.prefs;
			try {
				if ( canShare ) {
					await calls.saveSharedOrder( postType, keys );
					if ( prefs?.field_order?.[ postType ]?.length ) {
						// Their own order would hide the shared one from them.
						await calls.saveMyOrder( postType, [] );
						delete prefs.field_order[ postType ];
					}
				} else {
					await calls.saveMyOrder( postType, keys );
					if ( prefs ) {
						prefs.field_order = {
							...( Array.isArray( prefs.field_order )
								? {}
								: prefs.field_order || {} ),
							[ postType ]: keys,
						};
					}
				}
			} catch ( error ) {
				toast.show( {
					variant: 'error',
					message: errorMessage(
						error,
						__( 'Couldn’t save the order.', 'editorialorbit' )
					),
				} );
			}
		},
		[ boot, calls, canShare, postType, toast ]
	);

	const move = ( from, to ) => {
		const listKeys = listRows.map( ( row ) => row.key );
		const nextList = moveKey( listKeys, from, to );
		if ( nextList === listKeys ) {
			return;
		}
		const next = reorderWithin(
			rows.map( ( row ) => row.key ),
			listKeys,
			nextList
		);
		setOrder( next );
		setAnnouncement(
			sprintf(
				/* translators: 1: field name, 2: new position, 3: number of fields. */
				__( '%1$s moved to position %2$d of %3$d.', 'editorialorbit' ),
				listRows[ from ].label,
				to + 1,
				listRows.length
			)
		);
		saveOrder( next );
	};

	const renderRow = ( row, index, sortable ) => {
		const value = values[ row.key ];
		const filled = isFilled( value );
		const atStep = step.keys.has( row.key );
		const needed = atStep && ! filled;
		const counter = row.limit
			? {
					value: counts[ row.key ] ?? charCount( value ?? '' ),
					max: row.limit,
			  }
			: undefined;
		const dragProps =
			sortable && editable
				? {
						draggable: true,
						onDragStart: ( event ) => {
							setDragFrom( index );
							event.dataTransfer.effectAllowed = 'move';
							event.dataTransfer.setData( 'text/plain', row.key );
						},
						onDragOver: ( event ) => {
							event.preventDefault();
							setDragOver( index );
						},
						onDrop: ( event ) => {
							event.preventDefault();
							if ( dragFrom !== null ) {
								move( dragFrom, index );
							}
							setDragFrom( null );
							setDragOver( null );
						},
						onDragEnd: () => {
							setDragFrom( null );
							setDragOver( null );
						},
				  }
				: {};
		return (
			<li
				key={ row.key }
				id={ rowId( row.key ) }
				className={ [
					'eo-details__row',
					needed && 'eo-details__row--needed',
					sortable &&
						dragFrom === index &&
						'eo-details__row--dragging',
					sortable &&
						dragOver === index &&
						dragFrom !== index &&
						'eo-details__row--over',
				]
					.filter( Boolean )
					.join( ' ' ) }
				data-row={ row.key }
				{ ...dragProps }
			>
				{ sortable && editable && (
					<button
						type="button"
						className="eo-details__handle"
						aria-label={ sprintf(
							/* translators: 1: field name, 2: position, 3: number of fields. */
							__(
								'Move %1$s, position %2$d of %3$d',
								'editorialorbit'
							),
							row.label,
							index + 1,
							listRows.length
						) }
						aria-keyshortcuts="ArrowUp ArrowDown Alt+ArrowUp Alt+ArrowDown"
						onKeyDown={ ( event ) => {
							if ( event.key === 'ArrowUp' ) {
								event.preventDefault();
								move( index, index - 1 );
							} else if ( event.key === 'ArrowDown' ) {
								event.preventDefault();
								move( index, index + 1 );
							}
						} }
					>
						<span aria-hidden="true">⠿</span>
					</button>
				) }
				<FormField
					className="eo-details__field"
					label={
						<RowLabel
							row={ row }
							atStep={ atStep }
							filled={ filled }
						/>
					}
					help={ row.helper || undefined }
					error={ errors[ row.key ] || undefined }
					counter={ counter }
				>
					<FieldControl
						row={ row }
						value={ value }
						disabled={ ! editable }
						aria-required={ row.required || atStep || undefined }
						onCount={ ( count ) =>
							setCounts( ( previous ) =>
								previous[ row.key ] === count
									? previous
									: { ...previous, [ row.key ]: count }
							)
						}
						onSave={ ( next ) => saveRow( row, next ) }
					/>
				</FormField>
				{ needed && ! errors[ row.key ] && (
					<p className="eo-details__needed">
						{ step.isApproval
							? __(
									'Required to approve this step',
									'editorialorbit'
							  )
							: __(
									'Required to complete this step',
									'editorialorbit'
							  ) }
					</p>
				) }
			</li>
		);
	};

	// Basics.
	const tz = dates?.timeZone || 'UTC';
	const dueDay = current.due_at ? localDay( dates, current.due_at ) : null;
	// `campaign` is null when the task has none (undefined when the module is off).
	const hasCampaign = current.campaign !== undefined;
	const basics = (
		<Fold
			title={ __( 'Basics', 'editorialorbit' ) }
			summary={ basicsSummary(
				current,
				( iso ) => shortDate( dates, iso ),
				{
					unassigned: __( 'No owner', 'editorialorbit' ),
					/* translators: %s: due date, e.g. "12 Nov". */
					due: __( 'due %s', 'editorialorbit' ),
				}
			) }
			defaultOpen
			persistKey="task-details-basics"
			className="eo-details__fold"
		>
			<div className="eo-details__basics">
				<FormField
					label={ __( 'Owner', 'editorialorbit' ) }
					error={ errors.assignee || undefined }
				>
					<AssigneePicker
						kinds={ [ 'user' ] }
						can="assign"
						taskId={ current.id }
						fetcher={ ( path ) => api( path ) }
						value={
							current.assignee
								? { type: 'user', value: current.assignee.id }
								: null
						}
						known={
							current.assignee
								? [
										{
											type: 'user',
											value: current.assignee.id,
											label: current.assignee.name,
										},
								  ]
								: []
						}
						disabled={ ! editable }
						placeholder={ __( 'No owner', 'editorialorbit' ) }
						onChange={ ( next ) =>
							saveBasics( 'assignee', {
								assignee_id: next?.value ?? null,
							} )
						}
					/>
				</FormField>
				<FormField
					label={ __( 'Due date', 'editorialorbit' ) }
					error={ errors.due || undefined }
				>
					<DatePicker
						mode="date"
						value={ dueDay }
						clearable
						disabled={ ! editable }
						onChange={ ( next ) => {
							if ( typeof next !== 'string' || ! next ) {
								saveBasics( 'due', { due_at: null } );
								return;
							}
							const time = current.due_at
								? ( toWall( current.due_at, tz ) || '' ).slice(
										11
								  ) || DEFAULT_DUE_TIME
								: DEFAULT_DUE_TIME;
							saveBasics( 'due', {
								due_at: wallToIso( `${ next }T${ time }`, tz ),
							} );
						} }
					/>
				</FormField>
				{ hasCampaign && (
					<FormField
						label={ __( 'Campaign', 'editorialorbit' ) }
						error={ errors.campaign || undefined }
					>
						<Select
							value={
								current.campaign?.id
									? String( current.campaign.id )
									: ''
							}
							options={ [
								{
									value: '',
									label: __(
										'No campaign',
										'editorialorbit'
									),
								},
								...campaignOptions( meta.campaigns ),
							] }
							disabled={ ! editable || meta.status !== 'ready' }
							onChange={ ( next ) =>
								saveBasics( 'campaign', {
									campaign_id: next ? Number( next ) : null,
								} )
							}
						/>
					</FormField>
				) }
			</div>
		</Fold>
	);

	let fieldsBody;
	if ( meta.status === 'loading' ) {
		fieldsBody = (
			<div className="eo-details__loading" aria-busy="true">
				<span className="eo-visually-hidden">
					{ __( 'Loading fields…', 'editorialorbit' ) }
				</span>
				<Skeleton width="40%" />
				<Skeleton width="100%" height={ 36 } />
				<Skeleton width="30%" />
				<Skeleton width="100%" height={ 36 } />
			</div>
		);
	} else if ( meta.status === 'error' ) {
		fieldsBody = (
			<Banner
				kind="error"
				actions={
					<Button size="sm" variant="secondary" onClick={ load }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ errorMessage(
					meta.error,
					__( 'Couldn’t load the fields.', 'editorialorbit' )
				) }
			</Banner>
		);
	} else if ( ! rows.length ) {
		fieldsBody = (
			<EmptyState
				size="inline"
				headingLevel={ 4 }
				message={ __(
					'No labels or custom fields for this kind of task yet.',
					'editorialorbit'
				) }
				action={
					canShare ? (
						<Button
							variant="secondary"
							size="sm"
							render={
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button supplies the text.
								<a
									href={ `${ adminBase }admin.php?page=eorb-settings&tab=fields` }
								/>
							}
						>
							{ __( 'Add them in Settings', 'editorialorbit' ) }
						</Button>
					) : undefined
				}
			/>
		);
	} else {
		const addItems = hidden.map( ( row ) => ( {
			id: row.key,
			label: row.label,
			description:
				row.kind === 'label'
					? __( 'Label', 'editorialorbit' )
					: undefined,
			onSelect: () => {
				focusNext.current = row.key;
				setAdded( ( previous ) => new Set( previous ).add( row.key ) );
			},
		} ) );
		if ( canShare ) {
			addItems.push( {
				id: 'create',
				label: __( 'Create a field…', 'editorialorbit' ),
				href: `${ adminBase }admin.php?page=eorb-settings&tab=fields`,
			} );
		}
		fieldsBody = (
			<>
				{ stepRows.length > 0 && (
					<section
						className="eo-details__step"
						aria-labelledby="eo-details-step-title"
					>
						<h4
							id="eo-details-step-title"
							className="eo-details__step-title"
						>
							{ sprintf(
								/* translators: %s: workflow step name, e.g. "Legal review". */
								__(
									'Needed at this step · %s',
									'editorialorbit'
								),
								step.name
							) }
							<span className="eo-details__step-count">
								{ missing.length
									? sprintf(
											/* translators: 1: fields still empty, 2: fields the step needs. */
											__(
												'%1$d of %2$d missing',
												'editorialorbit'
											),
											missing.length,
											stepRows.length
									  )
									: __( 'All filled', 'editorialorbit' ) }
							</span>
						</h4>
						<ul className="eo-details__rows">
							{ stepRows.map( ( row, index ) =>
								renderRow( row, index, false )
							) }
						</ul>
					</section>
				) }
				{ listRows.length > 0 && (
					<ul
						className="eo-details__rows"
						aria-describedby={
							editable ? 'eo-details-order-note' : undefined
						}
					>
						{ listRows.map( ( row, index ) =>
							renderRow( row, index, true )
						) }
					</ul>
				) }
				<div className="eo-details__foot">
					{ editable && addItems.length > 0 && (
						<Menu
							placement="bottom-start"
							trigger={
								<MenuButton size="sm" variant="secondary">
									{ __( 'Add field', 'editorialorbit' ) }
								</MenuButton>
							}
							items={ addItems }
						/>
					) }
					{ editable && listRows.length > 1 && (
						<p
							id="eo-details-order-note"
							className="eo-details__order-note"
						>
							{ canShare
								? __(
										'Drag a field, or focus its handle and use the arrow keys, to change the order for everyone.',
										'editorialorbit'
								  )
								: __(
										'Drag a field, or focus its handle and use the arrow keys, to change the order. Only you see your order.',
										'editorialorbit'
								  ) }
						</p>
					) }
				</div>
			</>
		);
	}

	const filledCount = shown.filter( ( row ) =>
		isFilled( values[ row.key ] )
	).length;
	let fieldsSummary = '';
	if ( missing.length ) {
		fieldsSummary = sprintf(
			/* translators: %d: number of fields the current step still needs. */
			__( '%d needed at this step', 'editorialorbit' ),
			missing.length
		);
	} else if ( shown.length ) {
		fieldsSummary = sprintf(
			/* translators: 1: filled fields, 2: fields shown. */
			__( '%1$d of %2$d filled', 'editorialorbit' ),
			filledCount,
			shown.length
		);
	}

	return (
		<div className="eo-details" data-tab="details">
			<p className="eo-details__intro">
				{ __(
					'Everything about this task except the text.',
					'editorialorbit'
				) }
			</p>
			{ ! editable && (
				<p className="eo-details__readonly">
					{ __(
						'You can see these details but not change them.',
						'editorialorbit'
					) }
				</p>
			) }
			<FeaturedImageSection task={ current } boot={ boot } api={ api } />
			{ basics }
			<Fold
				title={ __( 'Labels and custom fields', 'editorialorbit' ) }
				summary={ fieldsSummary || undefined }
				defaultOpen
				persistKey="task-details-fields"
				className="eo-details__fold"
			>
				{ fieldsBody }
			</Fold>
			<DetailsSections
				task={ current }
				api={ api }
				onChanged={ onChanged }
			/>
			<div className="eo-visually-hidden" aria-live="polite">
				{ announcement }
			</div>
		</div>
	);
}
