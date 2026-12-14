/**
 * More › Related tasks (M1-T74, EO-PLAN-037, SCR-WF-11): the tasks this one depends on,
 * blocks or relates to, grouped by type. **Link task** picks the type, then a task by title
 * or `TSK-n`; a link that would make tasks depend on each other is refused beside the picker
 * (`400 eorb_link_cycle`). Dependencies are a reminder only: nothing is blocked (Plan rule 14).
 * Archived linked tasks show greyed with "Archived".
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	Combobox,
	EmptyState,
	FormField,
	IconBack,
	IconButton,
	IconMore,
	List,
	ListGroup,
	ListItem,
	Menu,
	MenuButton,
	Skeleton,
	StatusPill,
	statusSlugs,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { RefChip } from '../../common/components/RefChip';
import { relatedCalls } from './api';
import {
	LINK_TYPES,
	NO_LINKS,
	groupLabel,
	isInlineLinkError,
	linkCount,
	linkedIds,
	linkedMessage,
	normaliseLinks,
	openDependencies,
	taskOptions,
	typeDescription,
	typeLabel,
	waitingNotice,
} from './model';
import './related.scss';

/**
 * The **Link task ▾** menu: choose the type first (SCR-WF-11).
 *
 * @param {Object}   props
 * @param {Function} props.onPick `( type ) => void`.
 * @param {string}   [props.size] Button size.
 */
function LinkTaskMenu( { onPick, size = 'sm' } ) {
	return (
		<Menu
			placement="bottom-end"
			width={ 248 }
			trigger={
				<MenuButton size={ size } className="eo-task-related__link">
					{ __( 'Link task', 'editorialorbit' ) }
				</MenuButton>
			}
			items={ LINK_TYPES.map( ( type ) => ( {
				id: type,
				label: typeLabel( type ),
				description: typeDescription( type ),
				onSelect: () => onPick( type ),
			} ) ) }
		/>
	);
}

/**
 * One linked task row.
 *
 * @param {Object}   props
 * @param {Object}   props.item     Link item.
 * @param {boolean}  props.canEdit  The user may change links.
 * @param {Function} props.onRemove `( item ) => void`.
 */
function LinkRow( { item, canEdit, onRemove } ) {
	const custom = ! statusSlugs.includes( item.status );
	return (
		<ListItem
			className={
				item.archived
					? 'eo-task-related__row is-archived'
					: 'eo-task-related__row'
			}
			data-link-id={ item.link_id }
			title={ item.title || __( 'Untitled', 'editorialorbit' ) }
			href={ item.page_url }
			leading={ <RefChip value={ item.ref } /> }
			meta={
				<span className="eo-task-related__meta">
					{ item.archived ? (
						<Badge tone="off">
							{ __( 'Archived', 'editorialorbit' ) }
						</Badge>
					) : (
						<StatusPill
							status={ custom ? undefined : item.status }
							label={ custom ? item.status_label : undefined }
						/>
					) }
				</span>
			}
			actions={
				<Menu
					placement="bottom-end"
					trigger={
						<IconButton
							icon={ IconMore }
							size="sm"
							label={ sprintf(
								/* translators: %s: reference ID of the linked task, e.g. TSK-118. */
								__( 'Actions for %s', 'editorialorbit' ),
								item.ref
							) }
						/>
					}
					items={ [
						{
							id: 'open',
							label: __( 'Open task', 'editorialorbit' ),
							href: item.page_url,
						},
						...( canEdit
							? [
									{
										id: 'remove',
										label: __(
											'Remove link',
											'editorialorbit'
										),
										tone: 'danger',
										onSelect: () => onRemove( item ),
									},
							  ]
							: [] ),
					] }
				/>
			}
		/>
	);
}

/**
 * @param {Object}   props
 * @param {number}   props.taskId      Task ID.
 * @param {Object}   props.task        Task (for `can.edit`).
 * @param {Function} props.api         Fetcher from createApi().
 * @param {Function} props.onBack      Back to the task's tabs.
 * @param {Function} [props.onChanged] After a link is added or removed (the page refreshes
 *                                     the task's "Waiting on").
 */
export function RelatedView( { taskId, task, api, onBack, onChanged } ) {
	const calls = useMemo( () => relatedCalls( api ), [ api ] );
	const toast = useToast();
	const canEdit = Boolean( task?.can?.edit );
	const [ state, setState ] = useState( {
		status: 'loading',
		links: NO_LINKS,
		error: null,
	} );
	const [ adding, setAdding ] = useState( '' );
	const [ picked, setPicked ] = useState( '' );
	const [ addError, setAddError ] = useState( '' );
	const [ saving, setSaving ] = useState( false );

	const load = useCallback( async () => {
		try {
			const data = await calls.links( taskId );
			setState( {
				status: 'ready',
				links: normaliseLinks( data ),
				error: null,
			} );
		} catch ( error ) {
			setState( ( previous ) => ( {
				...previous,
				status: 'error',
				error,
			} ) );
		}
	}, [ calls, taskId ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const exclude = useMemo(
		() => linkedIds( taskId, state.links ),
		[ taskId, state.links ]
	);

	const searchTasks = useCallback(
		async ( text, signal ) =>
			taskOptions( await calls.search( text, signal ), exclude ),
		[ calls, exclude ]
	);

	const startAdding = ( type ) => {
		setAdding( type );
		setPicked( '' );
		setAddError( '' );
	};

	const cancelAdding = () => {
		setAdding( '' );
		setPicked( '' );
		setAddError( '' );
	};

	const add = async () => {
		if ( ! picked ) {
			setAddError( __( 'Choose a task to link.', 'editorialorbit' ) );
			return;
		}
		setSaving( true );
		setAddError( '' );
		try {
			const link = await calls.add( taskId, Number( picked ), adding );
			cancelAdding();
			toast.show( {
				variant: 'success',
				message: linkedMessage( link ),
			} );
			await load();
			onChanged?.();
		} catch ( error ) {
			if ( isInlineLinkError( error ) ) {
				setAddError(
					error?.data?.params?.linked_task_id || errorMessage( error )
				);
			} else {
				toast.show( {
					variant: 'error',
					message: errorMessage(
						error,
						__( 'Couldn’t link the task.', 'editorialorbit' )
					),
				} );
			}
		} finally {
			setSaving( false );
		}
	};

	const remove = async ( item ) => {
		try {
			await calls.remove( taskId, item.link_id );
			await load();
			onChanged?.();
			toast.show( {
				message: __( 'Link removed', 'editorialorbit' ),
				onUndo: async () => {
					try {
						await calls.add( taskId, item.id, item.type );
						await load();
						onChanged?.();
					} catch ( error ) {
						toast.show( {
							variant: 'error',
							message: errorMessage(
								error,
								__(
									'Couldn’t put the link back.',
									'editorialorbit'
								)
							),
						} );
					}
				},
			} );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__( 'Couldn’t remove the link.', 'editorialorbit' )
				),
			} );
		}
	};

	const count = linkCount( state.links );
	const notice = waitingNotice( openDependencies( state.links ) );

	return (
		<section
			className="eo-task-related"
			aria-labelledby="eo-task-related-title"
		>
			<div className="eo-task-history__head">
				<Button
					variant="tertiary"
					size="sm"
					icon={ IconBack }
					onClick={ onBack }
				>
					{ __( 'Back to task', 'editorialorbit' ) }
				</Button>
				<h2
					id="eo-task-related-title"
					className="eo-task-page__section-title"
				>
					{ __( 'Related tasks', 'editorialorbit' ) }
				</h2>
			</div>

			<div className="eo-task-related__bar">
				<p className="eo-task-related__intro">
					{ __(
						'Dependencies show as “Waiting on” on the board, the list and this page. They never stop a status change.',
						'editorialorbit'
					) }
				</p>
				{ canEdit && count > 0 && (
					<LinkTaskMenu onPick={ startAdding } />
				) }
			</div>

			{ adding && (
				<div className="eo-task-related__add">
					<FormField
						label={ sprintf(
							/* translators: %s: link type, e.g. "Depends on". */
							__( '%s: choose a task', 'editorialorbit' ),
							typeLabel( adding )
						) }
						help={ __(
							'Search by title or reference ID, like TSK-42.',
							'editorialorbit'
						) }
						error={ addError || undefined }
					>
						<Combobox
							value={ picked }
							onChange={ ( value ) => {
								setPicked( String( value || '' ) );
								setAddError( '' );
							} }
							options={ searchTasks }
							placeholder={ __(
								'Search tasks',
								'editorialorbit'
							) }
							invalid={ Boolean( addError ) }
						/>
					</FormField>
					<div className="eo-task-related__add-actions">
						<Button
							variant="secondary"
							size="sm"
							loading={ saving }
							onClick={ add }
						>
							{ __( 'Link', 'editorialorbit' ) }
						</Button>
						<Button
							variant="tertiary"
							size="sm"
							onClick={ cancelAdding }
						>
							{ __( 'Cancel', 'editorialorbit' ) }
						</Button>
					</div>
				</div>
			) }

			{ notice && (
				<Banner kind="info" className="eo-task-related__notice">
					{ notice }
				</Banner>
			) }

			{ state.status === 'loading' && (
				<div className="eo-task-history__surface" aria-busy="true">
					{ [ 0, 1, 2 ].map( ( row ) => (
						<div className="eo-task-history__skeleton" key={ row }>
							<Skeleton width={ 56 } />
							<Skeleton width={ `${ 60 - row * 10 }%` } />
						</div>
					) ) }
				</div>
			) }

			{ state.status === 'error' && (
				<Banner
					kind="error"
					actions={
						<Button size="sm" variant="secondary" onClick={ load }>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ errorMessage(
						state.error,
						__(
							'Couldn’t load the linked tasks.',
							'editorialorbit'
						)
					) }
				</Banner>
			) }

			{ state.status === 'ready' && count === 0 && ! adding && (
				<EmptyState
					size="inline"
					headingLevel={ 3 }
					message={ __( 'No linked tasks.', 'editorialorbit' ) }
					action={
						canEdit ? (
							<LinkTaskMenu onPick={ startAdding } size="md" />
						) : undefined
					}
				/>
			) }

			{ state.status === 'ready' && count > 0 && (
				<div className="eo-task-history__surface">
					<List
						variant="flush"
						label={ __( 'Linked tasks', 'editorialorbit' ) }
					>
						{ LINK_TYPES.filter(
							( type ) => state.links[ type ].length > 0
						).map( ( type ) => (
							<ListGroup
								key={ type }
								label={ groupLabel( type ) }
								count={ state.links[ type ].length }
								data-group={ type }
							>
								{ state.links[ type ].map( ( item ) => (
									<LinkRow
										key={ item.link_id }
										item={ item }
										canEdit={ canEdit }
										onRemove={ remove }
									/>
								) ) }
							</ListGroup>
						) ) }
					</List>
				</div>
			) }
		</section>
	);
}

export default RelatedView;
