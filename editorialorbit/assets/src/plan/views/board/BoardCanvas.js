/**
 * The board itself (SCR-PLAN-02, EO-PLAN-004): Orbit UI Board (lazy `board` chunk, R100) with
 * one column per status in Settings order, TaskCards with the board peek, quick create in
 * the columns a task may start in, folded columns, swimlanes, and moves through
 * `PATCH /tasks/{id}` `{status}` (the workflow transition, rest-api.md §3).
 *
 * A move shows at once (the Plan store's optimistic `updateTask`). When the server refuses
 * it (`403 eorb_publish_gate`, `403 eorb_no_publish_cap`, `409 eorb_transition_invalid`…)
 * the store rolls the task back, Board snaps the card back and shows the server's reason in
 * an error toast. Columns that would always refuse the card are skipped while it is held
 * and say why ("Only approvers can approve"). In review → Approved is an approval instead
 * (R135): `POST /tasks/{id}/run/approve` with the Approve button's 8-second Undo (approve.js).
 *
 * Loaded on its own by BoardView, so the view's helpers stay testable without the Board chunk.
 */
import { useCallback, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	EmptyState,
	IconChevronDown,
	IconChevronRight,
	IconPlus,
	StatusPill,
	useToast,
} from '@editorialorbit/ui';
import { Board } from '@editorialorbit/ui/board';
import { TaskCard } from '../../../common/components/TaskCard';
import { QuickCreatePopover } from '../../../common/components/QuickCreate';
import {
	builtInLabels,
	canUndoMove,
	groupByLane,
	groupByStatus,
	isBeforeReview,
	isMovable,
	moveRequest,
	movedMessage,
	refusalHint,
	refusalMessage,
} from './columns';
import { approveByDrop, isApproveMove, undoApproveByDrop } from './approve';

const PRESSING = 'eo-plan-kanban-pressing';

/**
 * Hide hover peeks while a card is pressed or dragged (they would cover the columns and
 * the refusal hint), by a class on the page, so the cards don't re-render mid-drag.
 */
function holdPeeks() {
	const root = document.documentElement;
	root.classList.add( PRESSING );
	const release = () => {
		root.classList.remove( PRESSING );
		window.removeEventListener( 'pointerup', release );
		window.removeEventListener( 'pointercancel', release );
	};
	window.addEventListener( 'pointerup', release );
	window.addEventListener( 'pointercancel', release );
}

/**
 * Board columns for one lane, with each column's drop rule and hint.
 *
 * @param {Object}   args
 * @param {Object[]} args.columns   Status columns in Settings order.
 * @param {Object}   args.groups    Tasks by status slug.
 * @param {Object}   args.byId      Tasks by card ID.
 * @param {Object}   args.activeRef The card ID last pressed (for the column hint).
 * @param {string[]} args.folded    Folded column slugs.
 * @param {Function} args.setFolded `( slug, fold )`.
 * @param {Function} args.footer    `( slug ) => ReactNode` ("+ Add task").
 * @return {Object[]} Orbit UI BoardColumnData.
 */
function laneColumns( {
	columns,
	groups,
	byId,
	activeRef,
	folded,
	setFolded,
	footer,
} ) {
	const known = new Set( columns.map( ( column ) => column.slug ) );
	const all = [
		...columns,
		// A task in a status that no longer exists still shows.
		...Object.keys( groups )
			.filter( ( slug ) => ! known.has( slug ) && groups[ slug ].length )
			.map( ( slug ) => ( { slug, label: slug, builtin: false } ) ),
	];
	return all.map( ( column ) => {
		const slug = column.slug;
		const fold = folded.includes( slug );
		return {
			id: slug,
			label: column.label,
			title: (
				<StatusPill
					status={ slug }
					label={ column.builtin ? undefined : column.label }
					color={ column.builtin ? undefined : column.color }
					size="sm"
				/>
			),
			// The tray takes its status colour (R862); custom statuses bring their own.
			accent: column.builtin
				? `var(--eo-color-status-${ slug }-dot)`
				: column.color || undefined,
			accepts: ( cardId ) =>
				! refusalHint( byId.get( cardId ), slug, columns ),
			// Board shows the hint while a card is dragged over a refusing column: it is
			// the card last pressed.
			get hint() {
				return (
					refusalHint(
						byId.get( activeRef.current ),
						slug,
						columns
					) || undefined
				);
			},
			collapsed: fold,
			menu: [
				{
					id: 'fold',
					label: fold
						? __( 'Unfold column', 'editorialorbit' )
						: __( 'Fold column', 'editorialorbit' ),
					onSelect: () => setFolded( slug, ! fold ),
				},
			],
			footer: footer( slug ),
		};
	} );
}

/**
 * One board (the whole board, or one swimlane's).
 *
 * @param {Object}   props
 * @param {string}   props.label      Accessible name of the board region.
 * @param {Object[]} props.tasks      Tasks in this board.
 * @param {Object[]} props.columns    Status columns in Settings order.
 * @param {Object}   props.fields     Card fields shown.
 * @param {string[]} props.folded     Folded column slugs.
 * @param {Function} props.setFolded  `( slug, fold )`.
 * @param {Function} props.onMove     `( task, {columnId, index} ) => Promise`.
 * @param {Function} props.footer     `( slug ) => ReactNode`.
 * @param {*}        props.emptyState Shown when the board has no cards.
 * @param {boolean}  props.busy       Skeleton cards.
 */
function LaneBoard( {
	label,
	tasks,
	columns,
	fields,
	folded,
	setFolded,
	onMove,
	footer,
	emptyState,
	busy,
} ) {
	const activeRef = useRef( null );
	const groups = groupByStatus( tasks, columns );
	const byId = new Map();
	const cards = {};
	Object.entries( groups ).forEach( ( [ slug, list ] ) => {
		cards[ slug ] = list.map( ( task ) => {
			const card = {
				id: String( task.id ),
				title: task.display_title || task.title || '',
				movable: isMovable( task ),
				task,
			};
			byId.set( card.id, task );
			return card;
		} );
	} );

	return (
		<Board
			className="eo-plan-kanban__board"
			label={ label }
			busy={ busy }
			onPointerDownCapture={ ( event ) => {
				activeRef.current =
					event.target
						?.closest?.( '[data-board-card]' )
						?.getAttribute( 'data-board-card' ) || null;
				if ( activeRef.current ) {
					holdPeeks();
				}
			} }
			columns={ laneColumns( {
				columns,
				groups,
				byId,
				activeRef,
				folded,
				setFolded,
				footer,
			} ) }
			cards={ cards }
			renderCard={ ( card ) => (
				<TaskCard
					task={ card.task }
					fields={ fields }
					peek
					/* The card is the one tab stop, the drag handle and the button that
					   opens the task, so its title is text, not a link inside it. */
					asLink={ false }
				/>
			) }
			onMove={ ( cardId, to ) => onMove( byId.get( cardId ), to ) }
			onOpen={ ( card ) => {
				if ( card.task?.page_url ) {
					window.location.assign( card.task.page_url );
				}
			} }
			onCollapsedChange={ ( slug, collapsed ) =>
				setFolded( slug, collapsed )
			}
			emptyState={ emptyState }
		/>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.store         Plan store.
 * @param {Object[]} props.tasks         Tasks on the board.
 * @param {Object[]} props.columns       Status columns in Settings order.
 * @param {string}   props.lanes         Swimlanes: `none`, `assignee`, `campaign`, `site`.
 * @param {string[]} props.folded        Folded column slugs.
 * @param {Function} props.setFolded     `( slug, fold )`.
 * @param {Object}   props.fields        Card fields shown.
 * @param {boolean}  props.busy          Tasks are loading.
 * @param {boolean}  props.canCreate     Quick create may show.
 * @param {Function} props.onTaskCreated After quick create.
 * @param {boolean}  props.hasFilters    Filters or search are on.
 * @param {Function} props.clearFilters  Clears them.
 */
export default function BoardCanvas( {
	store,
	tasks,
	columns,
	lanes,
	folded,
	setFolded,
	fields,
	busy,
	canCreate,
	onTaskCreated,
	hasFilters,
	clearFilters,
} ) {
	const toast = useToast();
	const [ foldedLanes, setFoldedLanes ] = useState( () => new Set() );

	const labelOf = useCallback(
		( slug ) =>
			columns.find( ( column ) => column.slug === slug )?.label ||
			builtInLabels()[ slug ] ||
			slug,
		[ columns ]
	);

	// R135: the same call and Undo toast as the Approve button (Home, the bell, the task page).
	const approveMove = useCallback(
		async ( task ) => {
			let result;
			try {
				result = await approveByDrop( store, task );
			} catch ( error ) {
				// Board snaps the card back and shows this in an error toast.
				throw new Error( refusalMessage( error ) );
			}
			const message = sprintf(
				/* translators: %s: task title. */
				__( 'Approved “%s”', 'editorialorbit' ),
				task.display_title || task.title || ''
			);
			const token = result?.undo_token;
			toast.show(
				token
					? {
							message,
							// A refused Undo (after 8 s: 410 eorb_undo_expired) rejects, so
							// the toast shows the server's reason instead of "Undone".
							onUndo: () =>
								undoApproveByDrop( store, task, token ).catch(
									( error ) => {
										throw new Error(
											refusalMessage( error )
										);
									}
								),
					  }
					: { variant: 'success', message }
			);
		},
		[ store, toast ]
	);

	const move = useCallback(
		async ( task, to ) => {
			if ( ! task ) {
				return;
			}
			const from =
				task.is_sent_back && task.status === 'draft'
					? 'needs-changes'
					: task.status;
			if ( isApproveMove( from, to.columnId ) ) {
				await approveMove( task );
				return;
			}
			const { changes, optimistic } = moveRequest( to.columnId );
			try {
				await store.updateTask( task.id, changes, { optimistic } );
			} catch ( error ) {
				// Board snaps the card back and shows this in an error toast.
				throw new Error( refusalMessage( error ) );
			}
			toast.show( {
				variant: 'success',
				message: movedMessage(
					from,
					to.columnId,
					labelOf( to.columnId )
				),
				action: canUndoMove( from, to.columnId )
					? {
							label: __( 'Undo', 'editorialorbit' ),
							onAction: () =>
								store
									.updateTask(
										task.id,
										moveRequest( from ).changes,
										{
											optimistic:
												moveRequest( from ).optimistic,
										}
									)
									.catch( ( error ) =>
										toast.show( {
											variant: 'error',
											message: refusalMessage( error ),
										} )
									),
					  }
					: undefined,
			} );
		},
		[ store, toast, labelOf, approveMove ]
	);

	const toggleLane = ( key ) =>
		setFoldedLanes( ( current ) => {
			const next = new Set( current );
			if ( next.has( key ) ) {
				next.delete( key );
			} else {
				next.add( key );
			}
			return next;
		} );

	const footerFor = ( lane ) => ( slug ) => {
		if ( ! canCreate || ! isBeforeReview( slug, columns ) ) {
			return null;
		}
		const defaults = { status: slug };
		if ( lanes === 'assignee' && lane.key !== 'u0' ) {
			defaults.assignee_id = Number( lane.key.slice( 1 ) );
		}
		if ( lanes === 'campaign' && lane.key !== 'c0' ) {
			defaults.campaign_id = Number( lane.key.slice( 1 ) );
		}
		return (
			<QuickCreatePopover
				store={ store }
				defaults={ defaults }
				onCreated={ onTaskCreated }
				trigger={
					<Button
						variant="tertiary"
						size="sm"
						icon={ IconPlus }
						className="eo-plan-kanban__add"
					>
						{ __( 'Add task', 'editorialorbit' ) }
					</Button>
				}
			/>
		);
	};

	const emptyState = hasFilters ? (
		<EmptyState
			size="inline"
			kind="filtered"
			message={ __( 'No tasks match these filters.', 'editorialorbit' ) }
			onClearFilters={ clearFilters }
		/>
	) : undefined;

	// In campaign lanes the lane already names the campaign.
	const cardFields =
		lanes === 'campaign' ? { ...fields, campaign: false } : fields;

	const shared = {
		columns,
		fields: cardFields,
		folded,
		setFolded,
		onMove: move,
		busy,
	};

	if ( lanes === 'none' || busy ) {
		return (
			<div className="eo-plan-kanban">
				<LaneBoard
					{ ...shared }
					label={ __( 'Tasks by status', 'editorialorbit' ) }
					tasks={ tasks }
					footer={ footerFor( { key: 'all' } ) }
					emptyState={ emptyState }
				/>
			</div>
		);
	}

	const laneList = groupByLane( tasks, lanes );

	return (
		<div className="eo-plan-kanban eo-plan-kanban--lanes">
			{ ! laneList.length && emptyState }
			{ laneList.map( ( lane ) => {
				const open = ! foldedLanes.has( lane.key );
				const count =
					lane.tasks.length === 1
						? __( '1 task', 'editorialorbit' )
						: sprintf(
								/* translators: %d: number of tasks. */
								__( '%d tasks', 'editorialorbit' ),
								lane.tasks.length
						  );
				return (
					<section
						key={ lane.key }
						className="eo-plan-kanban__lane"
						aria-label={ lane.label }
					>
						<h3 className="eo-plan-kanban__lane-heading">
							<button
								type="button"
								className="eo-plan-kanban__lane-toggle"
								aria-expanded={ open }
								onClick={ () => toggleLane( lane.key ) }
							>
								{ open ? (
									<IconChevronDown
										size={ 16 }
										aria-hidden="true"
									/>
								) : (
									<IconChevronRight
										size={ 16 }
										aria-hidden="true"
									/>
								) }
								{ lane.color && (
									<span
										className="eo-plan-kanban__lane-swatch"
										style={ { background: lane.color } }
										aria-hidden="true"
									/>
								) }
								<span className="eo-plan-kanban__lane-name">
									{ lane.label }
								</span>
								<span className="eo-plan-kanban__lane-count">
									{ count }
								</span>
							</button>
						</h3>
						{ open && (
							<LaneBoard
								{ ...shared }
								label={ sprintf(
									/* translators: %s: swimlane name, such as a person or campaign. */
									__(
										'Tasks by status: %s',
										'editorialorbit'
									),
									lane.label
								) }
								tasks={ lane.tasks }
								footer={ footerFor( lane ) }
								emptyState={ null }
							/>
						) }
					</section>
				);
			} ) }
		</div>
	);
}
