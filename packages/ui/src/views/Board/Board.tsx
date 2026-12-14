/**
 * Board (components/board.md, SCR-PLAN-02): columns of cards that move between them
 * (EO-DS-009, EO-DS-003).
 *
 * - Each column is a `section` with a heading and a `ul` of cards; the board scrolls
 *   sideways inside its own labelled region, never the page.
 * - One tab stop for the cards (roving): `↑`/`↓` move within a column, `←`/`→` to the
 *   same position in the next column with cards (mirrored in RTL), `Enter` opens.
 * - Cards drag with the pointer (dnd kit, lazy `dnd` chunk). From the keyboard: `Space`
 *   picks up, `←`/`→` choose the column, `↑`/`↓` the position, `Space` drops and `Esc`
 *   cancels, each step announced in plain words ("Over In review, position 1 of 4" →
 *   "Moved to In review, position 2 of 5"). A 2px accent line shows where it lands.
 *   `M` or the card's ⋯ opens "Move to…" with the same moves (TC-DS-009b, 009c).
 * - Columns whose `accepts` says no are skipped by the keyboard and show their `hint`
 *   to a pointer drag. A drop is optimistic; a rejected `onMove` puts the card back and
 *   shows the reason in an error Toast (TC-DS-009e).
 *
 * Lives in the lazy `board` chunk: the core comes through `@editorialorbit/ui` and dnd
 * kit through `@editorialorbit/ui/dnd`, so the page keeps one copy of each.
 */
import {
	forwardRef,
	useEffect,
	useLayoutEffect,
	useMemo,
	useRef,
	useState,
} from 'react';
import type {
	ForwardedRef,
	HTMLAttributes,
	KeyboardEvent,
	PointerEvent,
	ReactElement,
	ReactNode,
	Ref,
} from 'react';
import {
	EmptyState,
	IconButton,
	IconMore,
	Menu,
	Skeleton,
	formatMessage,
	useAnnounce,
	useMessages,
	useToast,
} from '@editorialorbit/ui';
import type { MenuEntry } from '@editorialorbit/ui';
import {
	DragOverlay,
	MoveContext,
	isKeyboardStart,
	pointerWithin,
	rectIntersection,
	useDraggable,
	useDroppable,
	visualKey,
} from '@editorialorbit/ui/dnd';
import type {
	CollisionDetection,
	DragEndEvent,
	DragOverEvent,
	DragStartEvent,
	MoveKey,
} from '@editorialorbit/ui/dnd';
import { cx } from '../../internal/cx';
import { isMoveMenuKey, openMenu } from '../../internal/openMenu';
import { useMergedRef } from '../../internal/useMergedRef';
import { BoardCard } from './BoardCard';
import type { BoardCardProps } from './BoardCard';
import { BoardColumn } from './BoardColumn';
import './Board.css';

export interface BoardCardData
	extends Omit< BoardCardProps, 'title' | 'children' | 'className' > {
	id: string;
	title: string;
	/** `false` when this person can't move the task: no drag, no "Move to…". */
	movable?: boolean;
}

export interface BoardColumnData {
	id: string;
	/** The header: usually a StatusPill. */
	title: ReactNode;
	/** The column's name in words, for announcements and "Move to…" (defaults to `title`). */
	label?: string;
	/** Defaults to the number of cards. */
	count?: number;
	/** `false` refuses the card: no drop, skipped by the keyboard. */
	accepts?: ( cardId: string ) => boolean;
	/** Why it refuses, shown while dragging ("Needs approval"). */
	hint?: string;
	/** A 48px strip with the name and count; a button expands it. */
	collapsed?: boolean;
	/** The header's ⋯ menu (fold the column …). */
	menu?: MenuEntry[];
	/** Under the cards: "+ Add task". */
	footer?: ReactNode;
	/** The column's colour: tints the tray and the count (R862). */
	accent?: string;
}

export interface BoardMoveTarget {
	columnId: string;
	/** 0-based position in the column after the move. */
	index: number;
}

export interface BoardProps< T extends BoardCardData = BoardCardData >
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' > {
	columns: BoardColumnData[];
	/** Cards keyed by column ID, in display order. */
	cards: Record< string, T[] >;
	/** The card's content; defaults to `BoardCard`. */
	renderCard?: ( card: T ) => ReactNode;
	/** Enables drag and "Move to…". Reject to snap back; the message becomes the toast. */
	onMove?: ( cardId: string, to: BoardMoveTarget ) => Promise< void >;
	/** Click or `Enter` on a card (the board peek). */
	onOpen?: ( card: T ) => void;
	/** The screen's "Move to…" items (date, campaign), after the columns. */
	moveMenu?: ( card: T ) => MenuEntry[];
	/** A collapsed column's strip was activated, or its menu folded it. */
	onCollapsedChange?: ( columnId: string, collapsed: boolean ) => void;
	/** Reorder within a column (otherwise only moves between columns). */
	sortable?: boolean;
	/** Three skeleton cards per column. */
	busy?: boolean;
	/** Accessible name of the board region ("Tasks by status"). */
	label: string;
	/** Shown above the columns when no column has cards; defaults to one sentence. */
	emptyState?: ReactNode;
	/** Appended to `eo-board`; the ref is forwarded to the scroll region. */
	className?: string;
}

interface Place {
	columnId: string;
	index: number;
}

interface Held {
	id: string;
	origin: Place;
	target: Place;
}

const COLUMN = 'column:';
const CARD = 'card:';

const isRtl = ( element: Element | null ) =>
	element?.closest( '[dir]' )?.getAttribute( 'dir' ) === 'rtl';

/** Cards first (the pointer is over a card), then the column, then any overlap. */
const collision: CollisionDetection = ( args ) => {
	const within = pointerWithin( args );
	const card = within.find( ( hit ) => String( hit.id ).startsWith( CARD ) );
	if ( card ) {
		return [ card ];
	}
	if ( within.length ) {
		return within;
	}
	return rectIntersection( args );
};

interface CardItemProps {
	card: BoardCardData;
	content: ReactNode;
	tabbable: boolean;
	held: boolean;
	draggable: boolean;
	menuItems?: MenuEntry[];
	moveLabel: string;
	isHeld: () => boolean;
	onOpen?: () => void;
	onNavigate: ( event: KeyboardEvent< HTMLDivElement > ) => void;
	onFocus: () => void;
}

function CardItem( {
	card,
	content,
	tabbable,
	held,
	draggable,
	menuItems,
	moveLabel,
	isHeld,
	onOpen,
	onNavigate,
	onFocus,
}: CardItemProps ) {
	const drag = useDraggable( { id: card.id, disabled: ! draggable } );
	const drop = useDroppable( { id: CARD + card.id } );
	const moveRef = useRef< HTMLButtonElement | null >( null );
	// dnd kit types its listeners as `Function`s.
	const listeners = drag.listeners as
		| {
				onKeyDown?: ( event: KeyboardEvent< HTMLElement > ) => void;
				onPointerDown?: ( event: PointerEvent< HTMLElement > ) => void;
		  }
		| undefined;

	const onKeyDown = ( event: KeyboardEvent< HTMLDivElement > ) => {
		if ( draggable ) {
			listeners?.onKeyDown?.( event );
		}
		if ( event.defaultPrevented || isHeld() ) {
			return;
		}
		if ( isMoveMenuKey( event ) && moveRef.current ) {
			event.preventDefault();
			openMenu( moveRef.current );
		} else if ( event.key === 'Enter' ) {
			event.preventDefault();
			onOpen?.();
		} else {
			onNavigate( event );
		}
	};

	return (
		<li
			ref={ drop.setNodeRef }
			className={ cx(
				'eo-board__item',
				drag.isDragging && ! held && 'eo-board__item--source',
				held && 'eo-board__item--held'
			) }
		>
			<div
				ref={ drag.setNodeRef }
				role="button"
				tabIndex={ tabbable ? 0 : -1 }
				aria-describedby={
					draggable
						? drag.attributes[ 'aria-describedby' ]
						: undefined
				}
				data-board-card={ card.id }
				className={ cx(
					'eo-board__card',
					draggable && 'eo-board__card--draggable'
				) }
				onPointerDown={
					draggable ? listeners?.onPointerDown : undefined
				}
				onKeyDown={ onKeyDown }
				onClick={ onOpen }
				onFocus={ onFocus }
			>
				{ content }
			</div>
			{ menuItems && (
				<Menu
					placement="bottom-end"
					trigger={
						<IconButton
							ref={ moveRef }
							icon={ IconMore }
							label={ moveLabel }
							size="sm"
							tabIndex={ -1 }
							className="eo-board__card-move"
						/>
					}
					items={ menuItems }
				/>
			) }
		</li>
	);
}

function DroppableColumn( {
	id,
	disabled,
	children,
}: {
	id: string;
	disabled: boolean;
	children: (
		setNodeRef: ( node: HTMLElement | null ) => void,
		isOver: boolean
	) => ReactElement;
} ) {
	const { setNodeRef, isOver } = useDroppable( {
		id: COLUMN + id,
		disabled,
	} );
	return children( setNodeRef, isOver );
}

function BoardInner< T extends BoardCardData >(
	{
		columns,
		cards,
		renderCard,
		onMove,
		onOpen,
		moveMenu,
		onCollapsedChange,
		sortable = false,
		busy = false,
		label,
		emptyState,
		className,
		...rest
	}: BoardProps< T >,
	ref: ForwardedRef< HTMLDivElement >
) {
	const messages = useMessages();
	const announce = useAnnounce();
	const toast = useToast();
	const scrollRef = useRef< HTMLDivElement | null >( null );
	const mergedRef = useMergedRef( ref, scrollRef );

	// Optimistic order per column until the screen's data catches up (or fails).
	const [ override, setOverride ] = useState< {
		order: Record< string, string[] >;
		settled: boolean;
	} | null >( null );
	useEffect( () => {
		setOverride( ( current ) =>
			current && current.settled ? null : current
		);
	}, [ cards ] );

	const byId = useMemo( () => {
		const map = new Map< string, T >();
		Object.values( cards ).forEach( ( list ) =>
			list.forEach( ( card ) => map.set( card.id, card ) )
		);
		return map;
	}, [ cards ] );

	const order: Record< string, string[] > = useMemo( () => {
		const base: Record< string, string[] > = {};
		for ( const column of columns ) {
			base[ column.id ] = ( cards[ column.id ] ?? [] ).map(
				( card ) => card.id
			);
		}
		if ( ! override ) {
			return base;
		}
		return { ...base, ...override.order };
	}, [ columns, cards, override ] );

	const placeOf = ( id: string ): Place | undefined => {
		for ( const [ columnId, ids ] of Object.entries( order ) ) {
			const index = ids.indexOf( id );
			if ( index >= 0 ) {
				return { columnId, index };
			}
		}
		return undefined;
	};
	const columnLabel = ( columnId: string ) => {
		const column = columns.find( ( item ) => item.id === columnId );
		if ( ! column ) {
			return columnId;
		}
		if ( column.label ) {
			return column.label;
		}
		return typeof column.title === 'string' ? column.title : column.id;
	};
	const accepts = ( columnId: string, cardId: string ) => {
		const column = columns.find( ( item ) => item.id === columnId );
		return !! column && ( column.accepts?.( cardId ) ?? true );
	};
	const visible = columns.filter( ( column ) => ! column.collapsed );

	// Roving focus over the cards.
	const [ focusId, setFocusId ] = useState< string | null >( null );
	const firstCard = visible
		.map( ( column ) => order[ column.id ]?.[ 0 ] )
		.find( Boolean );
	const roving = focusId && placeOf( focusId ) ? focusId : firstCard ?? null;
	const focusRequest = useRef< string | null >( null );
	useLayoutEffect( () => {
		if ( focusRequest.current && scrollRef.current ) {
			scrollRef.current
				.querySelector< HTMLElement >(
					`[data-board-card="${ focusRequest.current }"]`
				)
				?.focus();
			focusRequest.current = null;
		}
	} );
	const focusCard = ( id: string ) => {
		setFocusId( id );
		focusRequest.current = id;
	};

	// Keyboard pick-up, and the pointer drag's current target.
	const [ held, setHeldState ] = useState< Held | null >( null );
	const heldRef = useRef< Held | null >( null );
	const setHeld = ( next: Held | null ) => {
		heldRef.current = next;
		setHeldState( next );
	};
	const isHeld = () => heldRef.current !== null;
	const [ dragging, setDragging ] = useState< string | null >( null );
	const [ pointerTarget, setPointerTarget ] = useState< Place | null >(
		null
	);

	/** Cards of a column without the moving card. */
	const others = ( columnId: string, cardId: string ) =>
		( order[ columnId ] ?? [] ).filter( ( id ) => id !== cardId );
	const maxIndex = ( columnId: string, cardId: string ) =>
		others( columnId, cardId ).length;

	const commit = ( cardId: string, to: Place ) => {
		if ( ! onMove ) {
			return;
		}
		const next: Record< string, string[] > = { ...order };
		for ( const columnId of Object.keys( next ) ) {
			next[ columnId ] = next[ columnId ].filter(
				( id ) => id !== cardId
			);
		}
		const target = [ ...( next[ to.columnId ] ?? [] ) ];
		target.splice( to.index, 0, cardId );
		next[ to.columnId ] = target;
		setOverride( { order: next, settled: false } );
		focusCard( cardId );
		announce(
			formatMessage( messages.movedTo, {
				column: columnLabel( to.columnId ),
				position: to.index + 1,
				total: target.length,
			} )
		);
		onMove( cardId, to ).then(
			() =>
				setOverride( ( current ) =>
					current ? { ...current, settled: true } : current
				),
			( reason: unknown ) => {
				setOverride( null );
				focusCard( cardId );
				let message = messages.moveFailed;
				if ( reason instanceof Error && reason.message ) {
					message = reason.message;
				} else if ( typeof reason === 'string' && reason ) {
					message = reason;
				}
				toast.show( { variant: 'error', message } );
			}
		);
	};

	const overText = ( cardId: string, place: Place, origin: Place ) => {
		const count = others( place.columnId, cardId ).length;
		const total =
			place.columnId === origin.columnId
				? count + 1
				: Math.max( count, place.index + 1 );
		return formatMessage( messages.boardOver, {
			column: columnLabel( place.columnId ),
			position: place.index + 1,
			total,
		} );
	};

	const onDragStart = ( event: DragStartEvent ) => {
		const id = String( event.active.id );
		const origin = placeOf( id );
		if ( ! origin ) {
			return;
		}
		if ( ! isKeyboardStart( event ) ) {
			setDragging( id );
			return;
		}
		setHeld( { id, origin, target: origin } );
		announce(
			formatMessage( messages.boardPickedUp, {
				title: byId.get( id )?.title ?? '',
				column: columnLabel( origin.columnId ),
				position: origin.index + 1,
				total: order[ origin.columnId ].length,
			} )
		);
	};

	const onKeyboardMove = ( key: MoveKey ) => {
		const current = heldRef.current;
		if ( ! current ) {
			return;
		}
		const { id, origin, target } = current;
		const step = visualKey( key, isRtl( scrollRef.current ) );
		let next: Place | undefined;
		if ( step === 'up' || step === 'down' ) {
			if ( target.columnId === origin.columnId && ! sortable ) {
				return;
			}
			const index = Math.min(
				Math.max( target.index + ( step === 'up' ? -1 : 1 ), 0 ),
				maxIndex( target.columnId, id )
			);
			next = { columnId: target.columnId, index };
		} else if ( step === 'left' || step === 'right' ) {
			const from = visible.findIndex(
				( column ) => column.id === target.columnId
			);
			const direction = step === 'left' ? -1 : 1;
			for (
				let index = from + direction;
				index >= 0 && index < visible.length;
				index += direction
			) {
				const column = visible[ index ];
				if (
					column.id === origin.columnId ||
					accepts( column.id, id )
				) {
					next = {
						columnId: column.id,
						index:
							column.id === origin.columnId
								? origin.index
								: Math.min(
										target.index,
										maxIndex( column.id, id )
								  ),
					};
					break;
				}
			}
		}
		if (
			! next ||
			( next.columnId === target.columnId && next.index === target.index )
		) {
			return;
		}
		setHeld( { ...current, target: next } );
		announce( overText( id, next, origin ) );
	};

	const finish = ( cardId: string, origin: Place, to: Place | null ) => {
		if (
			! to ||
			( to.columnId === origin.columnId &&
				( to.index === origin.index || ! sortable ) )
		) {
			announce( messages.moveCancelled );
			focusCard( cardId );
			return;
		}
		commit( cardId, to );
	};

	const onDragOver = ( event: DragOverEvent ) => {
		if ( heldRef.current || ! event.over ) {
			return;
		}
		const id = String( event.active.id );
		const overId = String( event.over.id );
		let place: Place | undefined;
		if ( overId.startsWith( CARD ) ) {
			const overCard = overId.slice( CARD.length );
			const at = placeOf( overCard );
			if ( at && overCard !== id ) {
				const list = others( at.columnId, id );
				const rect = event.over.rect;
				const moving = event.active.rect.current.translated;
				const below =
					!! moving &&
					moving.top + moving.height / 2 > rect.top + rect.height / 2;
				place = {
					columnId: at.columnId,
					index: list.indexOf( overCard ) + ( below ? 1 : 0 ),
				};
			} else if ( at ) {
				place = at;
			}
		} else if ( overId.startsWith( COLUMN ) ) {
			const columnId = overId.slice( COLUMN.length );
			place = { columnId, index: maxIndex( columnId, id ) };
		}
		setPointerTarget(
			place && accepts( place.columnId, id ) ? place : null
		);
	};

	const onDragEnd = ( event: DragEndEvent ) => {
		const current = heldRef.current;
		if ( current ) {
			setHeld( null );
			finish( current.id, current.origin, current.target );
			return;
		}
		const id = String( event.active.id );
		const origin = placeOf( id );
		const target = pointerTarget;
		setDragging( null );
		setPointerTarget( null );
		if ( origin && target ) {
			finish( id, origin, target );
		}
	};

	const onDragCancel = () => {
		const current = heldRef.current;
		if ( current ) {
			setHeld( null );
			announce( messages.moveCancelled );
			focusCard( current.id );
		}
		setDragging( null );
		setPointerTarget( null );
	};

	const navigate = (
		event: KeyboardEvent< HTMLDivElement >,
		cardId: string
	) => {
		if ( event.altKey || event.ctrlKey || event.metaKey ) {
			return;
		}
		const keys: Record< string, MoveKey > = {
			ArrowLeft: 'left',
			ArrowRight: 'right',
			ArrowUp: 'up',
			ArrowDown: 'down',
		};
		const key = keys[ event.key ];
		const at = placeOf( cardId );
		if ( ! key || ! at ) {
			return;
		}
		event.preventDefault();
		const step = visualKey( key, isRtl( event.currentTarget ) );
		const list = order[ at.columnId ];
		if ( step === 'up' || step === 'down' ) {
			const next = list[ at.index + ( step === 'up' ? -1 : 1 ) ];
			if ( next ) {
				focusCard( next );
			}
			return;
		}
		const from = visible.findIndex(
			( column ) => column.id === at.columnId
		);
		const direction = step === 'left' ? -1 : 1;
		for (
			let index = from + direction;
			index >= 0 && index < visible.length;
			index += direction
		) {
			const target = order[ visible[ index ].id ] ?? [];
			if ( target.length ) {
				focusCard( target[ Math.min( at.index, target.length - 1 ) ] );
				return;
			}
		}
	};

	const menuFor = ( card: T ): MenuEntry[] | undefined => {
		const extra = moveMenu?.( card ) ?? [];
		if ( ! onMove || card.movable === false ) {
			return extra.length ? extra : undefined;
		}
		const at = placeOf( card.id );
		const entries: MenuEntry[] = columns
			.filter(
				( column ) =>
					column.id !== at?.columnId && accepts( column.id, card.id )
			)
			.map( ( column ) => ( {
				label: columnLabel( column.id ),
				onSelect: () =>
					commit( card.id, {
						columnId: column.id,
						index: maxIndex( column.id, card.id ),
					} ),
			} ) );
		if ( extra.length ) {
			if ( entries.length ) {
				entries.push( 'separator' );
			}
			entries.push( ...extra );
		}
		return entries.length ? entries : undefined;
	};

	let showTarget: Place | null = null;
	if ( held ) {
		showTarget = held.target;
	} else if ( dragging ) {
		showTarget = pointerTarget;
	}
	const movingId = held?.id ?? dragging;
	const empty =
		! busy && columns.every( ( column ) => ! order[ column.id ]?.length );
	const draggingCard = dragging ? byId.get( dragging ) : undefined;
	const content = ( card: T ) =>
		renderCard ? (
			renderCard( card )
		) : (
			<BoardCard { ...card } title={ card.title } />
		);

	const indicator = (
		<li
			key="indicator"
			className="eo-board__indicator"
			aria-hidden="true"
		/>
	);

	return (
		<div className={ cx( 'eo-board', className ) } { ...rest }>
			{ empty &&
				( emptyState ?? (
					<EmptyState size="inline" message={ messages.boardEmpty } />
				) ) }
			<MoveContext
				instructions={ messages.moveInstructions }
				onKeyboardMove={ onKeyboardMove }
				onDragStart={ onDragStart }
				onDragOver={ onDragOver }
				onDragEnd={ onDragEnd }
				onDragCancel={ onDragCancel }
				collisionDetection={ collision }
			>
				<div
					ref={ mergedRef }
					role="region"
					aria-label={ label }
					className="eo-board__scroll"
				>
					{ columns.map( ( column ) => {
						const ids = order[ column.id ] ?? [];
						const count = column.count ?? ids.length;
						const refusing =
							!! movingId &&
							column.id !== placeOf( movingId )?.columnId &&
							! accepts( column.id, movingId );
						const target =
							showTarget?.columnId === column.id
								? showTarget
								: null;
						const list = movingId
							? ids.filter( ( id ) => id !== movingId )
							: ids;
						const rows: ReactNode[] = [];
						ids.forEach( ( id ) => {
							if (
								target &&
								id !== movingId &&
								list.indexOf( id ) === target.index
							) {
								rows.push( indicator );
							}
							const card = byId.get( id );
							if ( ! card ) {
								return;
							}
							const draggable =
								!! onMove && card.movable !== false;
							rows.push(
								<CardItem
									key={ id }
									card={ card }
									content={ content( card ) }
									tabbable={ id === roving }
									held={ held?.id === id }
									draggable={ draggable }
									menuItems={ menuFor( card ) }
									moveLabel={ messages.moveTo }
									isHeld={ isHeld }
									onOpen={
										onOpen
											? () => onOpen( card )
											: undefined
									}
									onNavigate={ ( event ) =>
										navigate( event, id )
									}
									onFocus={ () => setFocusId( id ) }
								/>
							);
						} );
						if ( target && target.index >= list.length ) {
							rows.push( indicator );
						}
						return (
							<DroppableColumn
								key={ column.id }
								id={ column.id }
								disabled={ !! column.collapsed }
							>
								{ ( setNodeRef, isOver ) => (
									<BoardColumn
										ref={ setNodeRef }
										title={ column.title }
										label={ columnLabel( column.id ) }
										count={ count }
										collapsed={ column.collapsed }
										onExpand={
											onCollapsedChange
												? () =>
														onCollapsedChange(
															column.id,
															false
														)
												: undefined
										}
										menu={ column.menu }
										footer={ column.footer }
										accent={ column.accent }
										busy={ busy }
										target={
											!! target ||
											( isOver &&
												! refusing &&
												!! dragging )
										}
										refusedHint={
											refusing && dragging
												? column.hint
												: undefined
										}
										refusing={ refusing }
										empty={ ! busy && ! ids.length }
									>
										{ busy
											? [ 0, 1, 2 ].map( ( index ) => (
													<li
														key={ index }
														className="eo-board__item"
													>
														<Skeleton
															variant="block"
															height={ 88 }
														/>
													</li>
											  ) )
											: rows }
									</BoardColumn>
								) }
							</DroppableColumn>
						);
					} ) }
				</div>
				<DragOverlay dropAnimation={ null }>
					{ draggingCard ? (
						<div className="eo-board__card eo-board__card--lifted">
							{ content( draggingCard ) }
						</div>
					) : null }
				</DragOverlay>
			</MoveContext>
		</div>
	);
}

/** Board; generic over the card data, so `renderCard` sees the screen's own type. */
export const Board = forwardRef( BoardInner ) as < T extends BoardCardData >(
	props: BoardProps< T > & { ref?: Ref< HTMLDivElement > }
) => ReactElement;
