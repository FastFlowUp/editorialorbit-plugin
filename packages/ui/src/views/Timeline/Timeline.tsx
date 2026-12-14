/**
 * Timeline (components/timeline.md, SCR-PLAN-04): campaigns and their tasks as bars
 * across days, weeks or months, with campaign rows that fold, a today line and a list
 * under 600px (EO-DS-009, EO-DS-003).
 *
 * - Dates are site dates (`YYYY-MM-DD`) through the provider's `dateAdapter` (today, the
 *   week start, names); the maths runs in UTC like the Calendar's.
 * - `role="treegrid"` (`grid` without hierarchy) with one tab stop: a row's name and its
 *   bar are the two cells. `↑`/`↓` move between rows, `Home`/`End` between the name and
 *   the bar, `←`/`→` on a name fold and unfold, on a bar scroll the scale by a period.
 *   `Enter` opens, `T` scrolls to today, `M` opens "Change dates…".
 * - Bars drag and resize with the pointer (dnd kit, lazy `dnd` chunk). From the keyboard:
 *   `Space` picks up, `←`/`→` move a day (`Shift` a week, `Alt` changes the end date),
 *   `Space` drops, `Esc` cancels; `Shift` + `←`/`→` on a bar that isn't held changes its
 *   end date at once (TC-DS-009f). Every change is announced ("Moved to 9 to 30 November").
 * - A change is optimistic: the bar moves at once and `onChange` saves it; a rejected
 *   promise puts it back and shows the reason in an error Toast. Dates outside the parent
 *   campaign are a warning (amber "!"), never a block (R32c).
 *
 * Lives in the lazy `timeline` chunk: the core comes through `@editorialorbit/ui` and dnd
 * kit through `@editorialorbit/ui/dnd`.
 */
import {
	forwardRef,
	useCallback,
	useEffect,
	useLayoutEffect,
	useMemo,
	useRef,
	useState,
} from 'react';
import type {
	CSSProperties,
	HTMLAttributes,
	KeyboardEvent,
	PointerEvent,
	ReactNode,
	RefObject,
} from 'react';
import {
	Button,
	EmptyState,
	IconButton,
	IconChevronDown,
	IconChevronLeft,
	IconChevronRight,
	IconMore,
	List,
	ListGroup,
	ListItem,
	Menu,
	SegmentedControl,
	Skeleton,
	StatusPill,
	breakpoints,
	formatMessage,
	useAnnounce,
	useDateAdapter,
	useMessages,
	useToast,
} from '@editorialorbit/ui';
import type { MenuEntry } from '@editorialorbit/ui';
import {
	MoveContext,
	isKeyboardStart,
	useDraggable,
	visualKey,
} from '@editorialorbit/ui/dnd';
import type {
	DragEndEvent,
	DragMoveEvent,
	DragStartEvent,
	MoveKey,
} from '@editorialorbit/ui/dnd';
import { FLAG_WORDS, campaignColor } from '../Calendar/CalendarChip';
import { addDays, toYmd } from '../../components/DatePicker/dates';
import { cx } from '../../internal/cx';
import { isMoveMenuKey, openMenu } from '../../internal/openMenu';
import { useControllableState } from '../../internal/useControllableState';
import { useMergedRef } from '../../internal/useMergedRef';
import {
	DAY_WIDTH,
	defaultRange,
	diffDays,
	pageRange,
	periodDays,
	periods as scalePeriods,
	rangeShort,
	rangeTitle,
	rangeWords,
	snapRange,
} from './scale';
import type { TimelineZoom } from './scale';
import { TimelineBar } from './TimelineBar';
import type { TimelineRowData } from './TimelineBar';
import './Timeline.css';

export type { TimelineZoom };

export interface TimelineProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' | 'onChange' > {
	/** Campaigns, sub-campaigns and tasks; `children` nest under their campaign. */
	rows: TimelineRowData[];
	/** The visible window, `YYYY-MM-DD` (or `Date`s), widened to whole periods. */
	range?: { start: string | Date; end: string | Date };
	/** Today, ‹ ›, and `←`/`→` past the edge: the new window. */
	onRangeChange?: ( range: { start: string; end: string } ) => void;
	/** `week` shows day columns, `month` weeks, `quarter` months. */
	zoom?: TimelineZoom;
	/** Shows the Week · Month · Quarter control; the screen keeps it in `eorb_plan_prefs`. */
	onZoomChange?: ( zoom: TimelineZoom ) => void;
	/** Ids of unfolded rows; every row with children by default. */
	expanded?: string[];
	onExpandedChange?: ( expanded: string[] ) => void;
	/** Enables move and resize; reject to put the bar back (the message is shown). */
	onChange?: (
		id: string,
		dates: { start: string; end: string }
	) => Promise< void >;
	/** Opens a row without `href` (click or `Enter`). */
	onOpen?: ( row: TimelineRowData ) => void;
	/** The screen's "Change dates…" items (a DatePicker range …), after the date steps. */
	moveMenu?: ( row: TimelineRowData ) => MenuEntry[];
	/** Empty state's **New campaign**. */
	onCreate?: () => void;
	/** Replaces the default empty sentence. */
	emptyState?: ReactNode;
	/** The screen's controls in the toolbar (hierarchy toggle, Colour by). */
	actions?: ReactNode;
	/** Skeleton rows while the screen loads. */
	busy?: boolean;
	/** Accessible name of the grid ("Timeline"). */
	label: string;
	/** Appended to `eo-timeline`; the ref is forwarded to the scroll region. */
	className?: string;
}

interface Flat {
	row: TimelineRowData;
	level: number;
	parent?: TimelineRowData;
	hasChildren: boolean;
	open: boolean;
	descendants: number;
}

interface Dates {
	start: string;
	end: string;
}

interface Override extends Dates {
	settled: boolean;
}

type Mode = 'move' | 'start' | 'end';

interface Held {
	id: string;
	origin: Dates;
	dates: Dates;
}

interface Dragging {
	id: string;
	mode: Mode;
	origin: Dates;
	dates: Dates;
}

type Column = 'label' | 'bar';

/** The name column (280px, `--eo-timeline-label`). */
const LABEL_WIDTH = 280;
const MIN_BAR = 24;

const toDay = ( value: string | Date ): string =>
	typeof value === 'string' ? value.slice( 0, 10 ) : toYmd( value );

const isRtl = ( element: Element | null ) =>
	element?.closest( '[dir]' )?.getAttribute( 'dir' ) === 'rtl';

const countAll = ( rows: TimelineRowData[] = [] ): number =>
	rows.reduce( ( sum, row ) => sum + 1 + countAll( row.children ), 0 );

function allParents( rows: TimelineRowData[], list: string[] = [] ) {
	for ( const row of rows ) {
		if ( row.children?.length ) {
			list.push( row.id );
			allParents( row.children, list );
		}
	}
	return list;
}

/** Narrower than `--eo-breakpoint-sm`: the list replaces the chart. */
function useNarrow( ref: RefObject< HTMLElement > ): boolean {
	const [ narrow, setNarrow ] = useState( false );
	useLayoutEffect( () => {
		const element = ref.current;
		if ( ! element || typeof ResizeObserver === 'undefined' ) {
			return;
		}
		const check = ( width: number ) =>
			setNarrow( width > 0 && width < breakpoints.sm );
		check( element.getBoundingClientRect().width );
		const observer = new ResizeObserver( ( [ entry ] ) =>
			check( entry.contentRect.width )
		);
		observer.observe( element );
		return () => observer.disconnect();
	}, [ ref ] );
	return narrow;
}

/** A row's dates: a milestone is one day; a bar with one date is one day long. */
function datesOf( row: TimelineRowData ): Dates | null {
	const start = row.start || row.end;
	const end = row.kind === 'milestone' ? start : row.end || row.start;
	return start && end ? { start, end: end < start ? start : end } : null;
}

function shift( dates: Dates, mode: Mode, days: number ): Dates {
	if ( mode === 'start' ) {
		const start = addDays( dates.start, days );
		return { start: start > dates.end ? dates.end : start, end: dates.end };
	}
	if ( mode === 'end' ) {
		const end = addDays( dates.end, days );
		return {
			start: dates.start,
			end: end < dates.start ? dates.start : end,
		};
	}
	return {
		start: addDays( dates.start, days ),
		end: addDays( dates.end, days ),
	};
}

interface BarProps {
	flat: Flat;
	left: number;
	width: number;
	ghost?: { left: number; width: number };
	/** The bar runs past the window's start or end. */
	cut: { start: boolean; end: boolean };
	tabbable: boolean;
	editable: boolean;
	lifted: boolean;
	held: boolean;
	label: string;
	tip: string;
	warning?: string;
	isHeld: () => boolean;
	onKeyDown: ( event: KeyboardEvent< HTMLElement > ) => void;
	onFocus: () => void;
	onOpen?: ( row: TimelineRowData ) => void;
}

/** The bar: a button or link with resize handles; `editable` wires dnd kit in. */
function Bar( props: BarProps ) {
	return props.editable ? (
		<DraggableBar { ...props } />
	) : (
		<BarView { ...props } />
	);
}

function DraggableBar( props: BarProps ) {
	const id = props.flat.row.id;
	const move = useDraggable( { id: `move:${ id }` } );
	const start = useDraggable( { id: `start:${ id }` } );
	const end = useDraggable( { id: `end:${ id }` } );
	return <BarView { ...props } drag={ { move, start, end } } />;
}

type Draggable = ReturnType< typeof useDraggable >;

interface Listeners {
	onKeyDown?: ( event: KeyboardEvent< HTMLElement > ) => void;
	onPointerDown?: ( event: PointerEvent< HTMLElement > ) => void;
}

/** Narrower than this (px), a bar's label sits after it (R865). */
const LABEL_INSIDE_MIN = 112;

function BarView( {
	flat,
	left,
	width,
	ghost,
	cut,
	tabbable,
	lifted,
	held,
	label,
	tip,
	warning,
	isHeld,
	onKeyDown,
	onFocus,
	onOpen,
	drag,
}: BarProps & {
	drag?: { move: Draggable; start: Draggable; end: Draggable };
} ) {
	const { row } = flat;
	const Tag = row.href ? 'a' : 'div';
	// dnd kit types its listeners as `Function`s.
	const listeners = drag?.move.listeners as Listeners | undefined;
	const handle = ( which: 'start' | 'end' ) => {
		const handler = ( drag?.[ which ].listeners as Listeners | undefined )
			?.onPointerDown;
		return handler
			? ( event: PointerEvent< HTMLElement > ) => {
					event.stopPropagation();
					handler( event );
			  }
			: undefined;
	};
	// A campaign's colour, or the screen's "Colour by" choice on a task or milestone.
	const tint = campaignColor( row.color );
	// Too short for its words: the label sits just after the bar instead of being cut
	// to a letter (R865).
	const outside = row.kind !== 'milestone' && width < LABEL_INSIDE_MIN;
	const style = {
		insetInlineStart: left,
		width,
		...( tint ? { '--eo-timeline-tint': tint } : {} ),
	} as CSSProperties;
	return (
		<>
			{ ghost && (
				<span
					className={ cx(
						'eo-timeline__ghost',
						`eo-timeline__ghost--${ row.kind }`
					) }
					style={ {
						insetInlineStart: ghost.left,
						width: ghost.width,
					} }
					aria-hidden="true"
				/>
			) }
			<Tag
				ref={ drag?.move.setNodeRef }
				role={ row.href ? undefined : 'button' }
				href={ row.href }
				// A link is natively draggable, and dropping it navigates to it.
				draggable={ drag ? false : undefined }
				aria-describedby={ drag?.move.attributes[ 'aria-describedby' ] }
				tabIndex={ tabbable ? 0 : -1 }
				data-tl-cell={ `${ row.id }:bar` }
				className={ cx(
					'eo-timeline__bar',
					`eo-timeline__bar--${ row.kind }`,
					!! tint && 'eo-timeline__bar--tinted',
					!! drag && 'eo-timeline__bar--editable',
					cut.start && 'eo-timeline__bar--cut-start',
					cut.end && 'eo-timeline__bar--cut-end',
					lifted && 'eo-timeline__bar--lifted',
					held && 'eo-timeline__bar--held',
					outside && 'eo-timeline__bar--label-outside'
				) }
				style={ style }
				onPointerDown={ listeners?.onPointerDown }
				onKeyDown={ ( event: KeyboardEvent< HTMLElement > ) => {
					listeners?.onKeyDown?.( event );
					if ( event.defaultPrevented || isHeld() ) {
						return;
					}
					onKeyDown( event );
					if (
						! event.defaultPrevented &&
						event.key === 'Enter' &&
						! row.href
					) {
						event.preventDefault();
						onOpen?.( row );
					}
				} }
				onFocus={ onFocus }
				onClick={ row.href ? undefined : () => onOpen?.( row ) }
			>
				{ /* Named by this hidden text, not an aria-label: what the bar shows
				(title, health or flag, dates) is visible text inside it, and an aria-label
				in another order failed WCAG 2.5.3 Label in Name (axe
				label-content-name-mismatch). Everything visible below is aria-hidden. */ }
				<span className="eo-visually-hidden">{ label }</span>
				{ row.kind === 'milestone' ? (
					<>
						<span
							className="eo-timeline__diamond"
							aria-hidden="true"
						/>
						<span
							className="eo-timeline__milestone-label"
							aria-hidden="true"
						>
							{ row.label }
						</span>
					</>
				) : (
					<TimelineBar
						row={ row }
						count={
							flat.hasChildren && ! flat.open
								? flat.descendants
								: undefined
						}
						aria-hidden="true"
					/>
				) }
				{ warning && (
					<span className="eo-timeline__warning" aria-hidden="true">
						!
					</span>
				) }
				{ drag && row.kind !== 'milestone' && (
					<>
						<span
							className="eo-timeline__handle eo-timeline__handle--start"
							aria-hidden="true"
							ref={ drag.start.setNodeRef }
							onPointerDown={ handle( 'start' ) }
						/>
						<span
							className="eo-timeline__handle eo-timeline__handle--end"
							aria-hidden="true"
							ref={ drag.end.setNodeRef }
							onPointerDown={ handle( 'end' ) }
						/>
					</>
				) }
				<span
					className={ cx(
						'eo-timeline__tip',
						lifted && 'eo-timeline__tip--live'
					) }
					aria-hidden="true"
				>
					{ tip }
				</span>
			</Tag>
		</>
	);
}

export const Timeline = forwardRef< HTMLDivElement, TimelineProps >(
	function Timeline(
		{
			rows,
			range: rangeProp,
			onRangeChange,
			zoom: zoomProp,
			onZoomChange,
			expanded: expandedProp,
			onExpandedChange,
			onChange,
			onOpen,
			moveMenu,
			onCreate,
			emptyState,
			actions,
			busy = false,
			label,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const adapter = useDateAdapter();
		const announce = useAnnounce();
		const toast = useToast();
		const locale = adapter.locale;
		const weekStartsOn = adapter.weekStartsOn;
		const today = adapter.today();

		const rootRef = useRef< HTMLDivElement | null >( null );
		const scrollRef = useRef< HTMLDivElement | null >( null );
		const mergedScrollRef = useMergedRef( ref, scrollRef );
		const narrow = useNarrow( rootRef );

		const [ zoom, setZoomState ] = useControllableState< TimelineZoom >(
			zoomProp,
			'month'
		);
		const dayWidth = DAY_WIDTH[ zoom ];

		// The window: controlled by `range`, else kept here (`null`: the zoom's default).
		const [ innerRange, setInnerRange ] = useState< Dates | null >( null );
		const range = useMemo( () => {
			const raw = rangeProp
				? {
						start: toDay( rangeProp.start ),
						end: toDay( rangeProp.end ),
				  }
				: innerRange ?? defaultRange( today, zoom, weekStartsOn );
			return snapRange( raw.start, raw.end, zoom, weekStartsOn );
		}, [ rangeProp, innerRange, today, zoom, weekStartsOn ] );
		const setRange = useCallback(
			( next: Dates ) => {
				setInnerRange( next );
				onRangeChange?.( next );
			},
			[ onRangeChange ]
		);
		const totalDays = diffDays( range.start, range.end ) + 1;
		const chartWidth = totalDays * dayWidth;
		const x = ( day: string ) => diffDays( range.start, day ) * dayWidth;
		const columns = useMemo(
			() => scalePeriods( range.start, range.end, zoom, locale ),
			[ range.start, range.end, zoom, locale ]
		);

		const [ expanded, setExpandedState ] = useControllableState< string[] >(
			expandedProp,
			// Uncontrolled: every campaign starts open.
			useMemo( () => allParents( rows ), [] ) // eslint-disable-line react-hooks/exhaustive-deps
		);
		const setExpanded = ( next: string[] ) => {
			setExpandedState( next );
			onExpandedChange?.( next );
		};

		// Optimistic changes until the screen's rows catch up (or the save fails).
		const [ overrides, setOverrides ] = useState<
			Record< string, Override >
		>( {} );
		useEffect( () => {
			setOverrides( ( current ) => {
				const kept = Object.entries( current ).filter(
					( [ , value ] ) => ! value.settled
				);
				return kept.length === Object.keys( current ).length
					? current
					: Object.fromEntries( kept );
			} );
		}, [ rows ] );

		const flat = useMemo( () => {
			const list: Flat[] = [];
			const walk = (
				items: TimelineRowData[],
				level: number,
				parent?: TimelineRowData
			) => {
				for ( const row of items ) {
					const hasChildren = !! row.children?.length;
					const open = hasChildren && expanded.includes( row.id );
					list.push( {
						row,
						level,
						parent,
						hasChildren,
						open,
						descendants: countAll( row.children ),
					} );
					if ( open ) {
						walk( row.children ?? [], level + 1, row );
					}
				}
			};
			walk( rows, 1 );
			return list;
		}, [ rows, expanded ] );
		const hierarchy = rows.some( ( row ) => row.children?.length );

		const effective = useCallback(
			( row: TimelineRowData ): Dates | null => {
				const override = overrides[ row.id ];
				return override
					? { start: override.start, end: override.end }
					: datesOf( row );
			},
			[ overrides ]
		);
		const findFlat = ( id: string ) =>
			flat.find( ( entry ) => entry.row.id === id );
		const canEdit = ( row: TimelineRowData ) =>
			!! onChange && row.editable !== false && !! datesOf( row );

		const words = useCallback(
			( dates: Dates ) =>
				rangeWords(
					dates.start,
					dates.end,
					locale,
					messages.timelineRange
				),
			[ locale, messages.timelineRange ]
		);

		// Roving focus: one cell of one row.
		const [ focus, setFocus ] = useState< {
			id: string;
			col: Column;
		} | null >( null );
		let roving: { id: string; col: Column } | null = null;
		if ( focus && findFlat( focus.id ) ) {
			roving = focus;
		} else if ( flat[ 0 ] ) {
			roving = { id: flat[ 0 ].row.id, col: 'bar' };
		}
		const focusRequest = useRef< string | null >( null );
		const scrollRequest = useRef< string | null >( null );
		useLayoutEffect( () => {
			const root = rootRef.current;
			if ( focusRequest.current && root ) {
				root
					.querySelector< HTMLElement >(
						`[data-tl-cell="${ focusRequest.current }"]`
					)
					?.focus();
				focusRequest.current = null;
			}
			const scroller = scrollRef.current;
			if ( scrollRequest.current && scroller ) {
				const day = scrollRequest.current;
				scrollRequest.current = null;
				const visible = scroller.clientWidth - LABEL_WIDTH;
				const offset = Math.max( 0, x( day ) - visible * 0.25 );
				scroller.scrollLeft = isRtl( scroller ) ? -offset : offset;
			}
		} );
		// Opens with today a quarter of the way across, and again on each zoom.
		useLayoutEffect( () => {
			scrollRequest.current = today;
		}, [ zoom ] ); // eslint-disable-line react-hooks/exhaustive-deps

		const moveFocus = ( id: string, col: Column ) => {
			setFocus( { id, col } );
			focusRequest.current = `${ id }:${ col }`;
		};

		const scrollToToday = () => {
			if ( today < range.start || today > range.end ) {
				const span = diffDays( range.start, range.end );
				const start = addDays( today, -Math.round( span / 4 ) );
				setRange(
					snapRange(
						start,
						addDays( start, span ),
						zoom,
						weekStartsOn
					)
				);
			}
			scrollRequest.current = today;
			// Re-render so the layout effect runs even when nothing else changed.
			setFocus( ( current ) => ( current ? { ...current } : current ) );
		};

		/** `←`/`→` on a bar: scroll the scale by one period, or move the window at its edge. */
		const scrollBy = ( step: 1 | -1 ) => {
			const scroller = scrollRef.current;
			const width = periodDays( zoom, range.start ) * dayWidth;
			const rtl = isRtl( scroller );
			if ( scroller && scroller.scrollWidth > scroller.clientWidth ) {
				const before = scroller.scrollLeft;
				scroller.scrollLeft = before + ( rtl ? -step : step ) * width;
				if ( scroller.scrollLeft !== before ) {
					return;
				}
			}
			const days = periodDays( zoom, range.start );
			setRange( {
				start: addDays( range.start, step * days ),
				end: addDays( range.end, step * days ),
			} );
		};

		// Keyboard pick-up and pointer drags: the bar shows where it would land.
		const [ held, setHeldState ] = useState< Held | null >( null );
		const heldRef = useRef< Held | null >( null );
		const setHeld = ( next: Held | null ) => {
			heldRef.current = next;
			setHeldState( next );
		};
		const isHeld = useCallback( () => heldRef.current !== null, [] );
		const draggedAt = useRef( 0 );
		const wasDragged = useCallback(
			() => Date.now() - draggedAt.current < 300,
			[]
		);
		// dnd kit stops the click that ends a drag at the document, before the bar's own
		// handler runs, so a link bar would still navigate: cancel it from the window.
		useEffect( () => {
			const cancel = ( event: MouseEvent ) => {
				if (
					wasDragged() &&
					rootRef.current?.contains( event.target as Node )
				) {
					event.preventDefault();
				}
			};
			window.addEventListener( 'click', cancel, true );
			return () => window.removeEventListener( 'click', cancel, true );
		}, [ wasDragged ] );
		const [ dragging, setDragging ] = useState< Dragging | null >( null );

		const commit = (
			id: string,
			dates: Dates,
			kind: 'move' | 'resize'
		) => {
			if ( ! onChange ) {
				return;
			}
			setOverrides( ( current ) => ( {
				...current,
				[ id ]: { ...dates, settled: false },
			} ) );
			announce(
				formatMessage(
					kind === 'move'
						? messages.timelineMovedTo
						: messages.timelineChanged,
					{ range: words( dates ) }
				)
			);
			onChange( id, dates ).then(
				() =>
					setOverrides( ( current ) =>
						current[ id ]
							? {
									...current,
									[ id ]: { ...current[ id ], settled: true },
							  }
							: current
					),
				( reason: unknown ) => {
					setOverrides( ( current ) => {
						const { [ id ]: _removed, ...others } = current;
						return others;
					} );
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

		const parseId = (
			value: string | number
		): { mode: Mode; id: string } => {
			const text = String( value );
			const at = text.indexOf( ':' );
			return {
				mode: text.slice( 0, at ) as Mode,
				id: text.slice( at + 1 ),
			};
		};

		const onDragStart = ( event: DragStartEvent ) => {
			const { mode, id } = parseId( event.active.id );
			const entry = findFlat( id );
			const dates = entry && effective( entry.row );
			if ( ! entry || ! dates ) {
				return;
			}
			if ( isKeyboardStart( event ) ) {
				setHeld( { id, origin: dates, dates } );
				announce(
					formatMessage( messages.timelinePickedUp, {
						label: entry.row.label,
						range: words( dates ),
					} )
				);
				return;
			}
			// Until the drop: the click that ends a drag mustn't open the row.
			draggedAt.current = Number.MAX_SAFE_INTEGER;
			setDragging( { id, mode, origin: dates, dates } );
		};

		const onDragMove = ( event: DragMoveEvent ) => {
			setDragging( ( current ) => {
				if ( ! current ) {
					return current;
				}
				const sign = isRtl( rootRef.current ) ? -1 : 1;
				const days = Math.round( ( sign * event.delta.x ) / dayWidth );
				const dates = shift( current.origin, current.mode, days );
				return dates.start === current.dates.start &&
					dates.end === current.dates.end
					? current
					: { ...current, dates };
			} );
		};

		const onKeyboardMove = (
			key: MoveKey,
			event: globalThis.KeyboardEvent
		) => {
			const current = heldRef.current;
			if ( ! current ) {
				return;
			}
			const visual = visualKey( key, isRtl( rootRef.current ) );
			if ( visual !== 'left' && visual !== 'right' ) {
				return;
			}
			const step = visual === 'left' ? -1 : 1;
			const entry = findFlat( current.id );
			const resize = event.altKey && entry?.row.kind !== 'milestone';
			const dates = shift(
				current.dates,
				resize ? 'end' : 'move',
				step * ( event.shiftKey && ! resize ? 7 : 1 )
			);
			if (
				dates.start === current.dates.start &&
				dates.end === current.dates.end
			) {
				return;
			}
			setHeld( { ...current, dates } );
			announce( words( dates ) );
		};

		const onDragEnd = ( event: DragEndEvent ) => {
			const current = heldRef.current;
			if ( current ) {
				setHeld( null );
				focusRequest.current = `${ current.id }:bar`;
				if (
					current.dates.start === current.origin.start &&
					current.dates.end === current.origin.end
				) {
					announce( messages.moveCancelled );
				} else {
					commit(
						current.id,
						current.dates,
						diffDays( current.dates.start, current.dates.end ) ===
							diffDays( current.origin.start, current.origin.end )
							? 'move'
							: 'resize'
					);
				}
				return;
			}
			const drag = dragging;
			setDragging( null );
			if ( draggedAt.current === Number.MAX_SAFE_INTEGER ) {
				draggedAt.current = Date.now();
			}
			if ( ! drag || event.active.id === undefined ) {
				return;
			}
			if (
				drag.dates.start !== drag.origin.start ||
				drag.dates.end !== drag.origin.end
			) {
				commit(
					drag.id,
					drag.dates,
					drag.mode === 'move' ? 'move' : 'resize'
				);
			}
		};

		const onDragCancel = () => {
			if ( draggedAt.current === Number.MAX_SAFE_INTEGER ) {
				draggedAt.current = Date.now();
			}
			if ( heldRef.current ) {
				announce( messages.moveCancelled );
				focusRequest.current = `${ heldRef.current.id }:bar`;
				setHeld( null );
			}
			setDragging( null );
		};

		const menuTriggers = useRef(
			new Map< string, HTMLButtonElement | null >()
		);
		const shortRange = ( dates: Dates ) =>
			rangeShort( dates.start, dates.end, locale );

		const menuFor = ( entry: Flat ): MenuEntry[] | undefined => {
			const { row } = entry;
			const dates = effective( row );
			const extra = moveMenu?.( row ) ?? [];
			if ( ! canEdit( row ) || ! dates ) {
				return extra.length ? extra : undefined;
			}
			const step = ( text: string, mode: Mode, days: number ) => {
				const next = shift( dates, mode, days );
				const same =
					next.start === dates.start && next.end === dates.end;
				return {
					label: text,
					description: shortRange( next ),
					disabled: same,
					onSelect: () =>
						commit(
							row.id,
							next,
							mode === 'move' ? 'move' : 'resize'
						),
				};
			};
			const entries: MenuEntry[] = [
				{
					group: messages.dateGroup,
					items: [
						step( messages.previousDay, 'move', -1 ),
						step( messages.nextDay, 'move', 1 ),
						step( messages.previousWeek, 'move', -7 ),
						step( messages.nextWeek, 'move', 7 ),
					],
				},
			];
			if ( row.kind !== 'milestone' ) {
				entries.push( {
					group: messages.endDateGroup,
					items: [
						step( messages.previousDay, 'end', -1 ),
						step( messages.nextDay, 'end', 1 ),
					],
				} );
			}
			if ( extra.length ) {
				entries.push( 'separator', ...extra );
			}
			return entries;
		};

		const index = ( id: string ) =>
			flat.findIndex( ( entry ) => entry.row.id === id );

		/** Keys shared by a row's two cells; returns true when handled. */
		const commonKeys = (
			event: KeyboardEvent< HTMLElement >,
			entry: Flat,
			col: Column
		) => {
			if ( event.altKey || event.ctrlKey || event.metaKey ) {
				return false;
			}
			const at = index( entry.row.id );
			if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
				const next =
					flat[ at + ( event.key === 'ArrowDown' ? 1 : -1 ) ];
				if ( next ) {
					moveFocus( next.row.id, col );
				}
				return true;
			}
			if ( event.key === 'Home' || event.key === 'End' ) {
				moveFocus(
					entry.row.id,
					event.key === 'Home' ? 'label' : 'bar'
				);
				return true;
			}
			if ( event.key === 't' || event.key === 'T' ) {
				scrollToToday();
				return true;
			}
			if ( isMoveMenuKey( event ) ) {
				const trigger = menuTriggers.current.get( entry.row.id );
				if ( trigger ) {
					openMenu( trigger );
				}
				return true;
			}
			return false;
		};

		const onLabelKeyDown = (
			event: KeyboardEvent< HTMLElement >,
			entry: Flat
		) => {
			if ( event.target !== event.currentTarget ) {
				return;
			}
			if ( commonKeys( event, entry, 'label' ) ) {
				event.preventDefault();
				return;
			}
			if (
				event.altKey ||
				event.ctrlKey ||
				event.metaKey ||
				event.shiftKey
			) {
				return;
			}
			const rtl = isRtl( event.currentTarget );
			const key =
				event.key === 'ArrowRight' || event.key === 'ArrowLeft'
					? visualKey(
							event.key === 'ArrowRight' ? 'right' : 'left',
							rtl
					  )
					: null;
			if ( key === 'right' ) {
				event.preventDefault();
				if ( entry.hasChildren && ! entry.open ) {
					setExpanded( [ ...expanded, entry.row.id ] );
				} else {
					moveFocus( entry.row.id, 'bar' );
				}
			} else if ( key === 'left' ) {
				event.preventDefault();
				if ( entry.open ) {
					setExpanded(
						expanded.filter( ( id ) => id !== entry.row.id )
					);
				} else if ( entry.parent ) {
					moveFocus( entry.parent.id, 'label' );
				}
			} else if ( event.key === 'Enter' ) {
				event.preventDefault();
				if ( entry.row.href ) {
					rootRef.current
						?.querySelector< HTMLElement >(
							`[data-tl-cell="${ entry.row.id }:bar"]`
						)
						?.click();
				} else {
					onOpen?.( entry.row );
				}
			}
		};

		const onBarKeyDown = (
			event: KeyboardEvent< HTMLElement >,
			entry: Flat
		) => {
			if ( commonKeys( event, entry, 'bar' ) ) {
				event.preventDefault();
				return;
			}
			if ( event.key !== 'ArrowLeft' && event.key !== 'ArrowRight' ) {
				return;
			}
			if ( event.altKey || event.ctrlKey || event.metaKey ) {
				return;
			}
			event.preventDefault();
			const visual = visualKey(
				event.key === 'ArrowRight' ? 'right' : 'left',
				isRtl( event.currentTarget )
			);
			const step = visual === 'right' ? 1 : -1;
			const dates = effective( entry.row );
			if ( event.shiftKey ) {
				// Shift + ←/→: the end date a day earlier or later, saved at once.
				if (
					dates &&
					canEdit( entry.row ) &&
					entry.row.kind !== 'milestone'
				) {
					const next = shift( dates, 'end', step );
					if ( next.end !== dates.end ) {
						commit( entry.row.id, next, 'resize' );
					}
				}
				return;
			}
			scrollBy( step );
		};

		const ariaLabel = (
			entry: Flat,
			dates: Dates | null,
			warning?: string
		) => {
			const parts = [ entry.row.label ];
			parts.push( dates ? words( dates ) : messages.timelineNoDates );
			if ( entry.row.kind === 'campaign' && entry.row.health ) {
				parts.push(
					{
						'on-track': messages.healthOnTrack,
						'at-risk': messages.flagAtRisk,
						'off-track': messages.flagOffTrack,
					}[ entry.row.health ]
				);
			}
			// The flag pill the bar shows ("Overdue") is part of its name too.
			if ( entry.row.kind === 'task' && entry.row.flag ) {
				parts.push( messages[ FLAG_WORDS[ entry.row.flag ] ] );
			}
			if ( entry.hasChildren && ! entry.open ) {
				parts.push(
					entry.descendants === 1
						? messages.taskCountOne
						: formatMessage( messages.taskCount, {
								count: entry.descendants,
						  } )
				);
			}
			if ( warning ) {
				parts.push( warning );
			}
			return parts.join( ', ' );
		};

		const warningOf = ( entry: Flat, dates: Dates | null ) => {
			if ( entry.row.warning ) {
				return entry.row.warning;
			}
			const parent = entry.parent && effective( entry.parent );
			return dates &&
				parent &&
				( dates.start < parent.start || dates.end > parent.end )
				? messages.timelineOutsideParent
				: undefined;
		};

		/** Pixels inside the window: a bar that runs past an edge is cut there. */
		const geometry = ( dates: Dates, kind: TimelineRowData[ 'kind' ] ) => {
			const from = x( dates.start );
			const to =
				kind === 'milestone'
					? from + dayWidth
					: from +
					  Math.max(
							MIN_BAR,
							( diffDays( dates.start, dates.end ) + 1 ) *
								dayWidth
					  );
			const left = Math.min( Math.max( from, 0 ), chartWidth - MIN_BAR );
			const right = Math.max(
				Math.min( to, chartWidth ),
				left + MIN_BAR
			);
			return {
				left,
				width: kind === 'milestone' ? dayWidth : right - left,
				cut: { start: from < 0, end: to > chartWidth },
			};
		};

		const todayIn = today >= range.start && today <= range.end;
		const todayX = x( today ) + dayWidth / 2;
		const empty = ! busy && rows.length === 0;

		const header = (
			<div role="row" className="eo-timeline__row eo-timeline__head">
				<div
					role="columnheader"
					className="eo-timeline__label eo-timeline__label--head"
				>
					{ messages.timelineName }
				</div>
				<div
					className="eo-timeline__scale"
					style={ { width: chartWidth } }
				>
					{ columns.map( ( period ) => (
						<div
							key={ period.start }
							role="columnheader"
							aria-label={ period.name }
							className={ cx(
								'eo-timeline__period',
								period.start === today &&
									'eo-timeline__period--today'
							) }
							style={ { width: period.days * dayWidth } }
						>
							{ period.label }
						</div>
					) ) }
					{ todayIn && (
						<span
							className="eo-timeline__today-label"
							style={ { insetInlineStart: todayX } }
							aria-hidden="true"
						>
							{ messages.today }
						</span>
					) }
				</div>
			</div>
		);

		const skeletonRows = Array.from( { length: 4 }, ( _, row ) => (
			<div
				key={ row }
				role="row"
				className="eo-timeline__row"
				aria-hidden="true"
			>
				<div role="rowheader" className="eo-timeline__label">
					<Skeleton variant="text" width={ `${ 60 - row * 8 }%` } />
				</div>
				<div
					role="gridcell"
					className="eo-timeline__cell"
					style={ { width: chartWidth } }
				>
					<Skeleton
						variant="block"
						height={ MIN_BAR }
						className="eo-timeline__skeleton"
						style={ {
							insetInlineStart:
								( ( row * 3 + 2 ) % 9 ) * ( chartWidth / 14 ),
							width: chartWidth / ( 3 + row ),
						} }
					/>
				</div>
			</div>
		) );

		const body = flat.map( ( entry ) => {
			const { row } = entry;
			const base = effective( row );
			let dates = base;
			let origin: Dates | undefined;
			let lifted = false;
			let isHeldRow = false;
			if ( held?.id === row.id ) {
				dates = held.dates;
				origin = held.origin;
				lifted = true;
				isHeldRow = true;
			} else if ( dragging?.id === row.id ) {
				dates = dragging.dates;
				origin = dragging.origin;
				lifted = true;
			}
			const warning = warningOf( entry, dates );
			const editable = canEdit( row );
			const items = menuFor( entry );
			const geo = dates ? geometry( dates, row.kind ) : null;
			const ghost = origin ? geometry( origin, row.kind ) : undefined;
			const labelTabbable =
				roving?.id === row.id && roving.col === 'label';
			const barTabbable = roving?.id === row.id && roving.col === 'bar';
			const toggle = () =>
				setExpanded(
					entry.open
						? expanded.filter( ( id ) => id !== row.id )
						: [ ...expanded, row.id ]
				);
			return (
				<div
					key={ row.id }
					role="row"
					aria-level={ hierarchy ? entry.level : undefined }
					aria-expanded={ entry.hasChildren ? entry.open : undefined }
					data-row-id={ row.id }
					className={ cx(
						'eo-timeline__row',
						`eo-timeline__row--${ row.kind }`
					) }
				>
					<div
						role="rowheader"
						tabIndex={ labelTabbable ? 0 : -1 }
						data-tl-cell={ `${ row.id }:label` }
						className="eo-timeline__label"
						style={ {
							paddingInlineStart: `calc(var(--eo-space-3) + ${
								( entry.level - 1 ) * 20
							}px)`,
						} }
						onKeyDown={ ( event ) =>
							onLabelKeyDown( event, entry )
						}
						onFocus={ () =>
							setFocus( { id: row.id, col: 'label' } )
						}
					>
						{ entry.hasChildren ? (
							// Pointer only: the keyboard folds with ←/→ on the name.
							<span
								className={ cx(
									'eo-timeline__chevron',
									! entry.open &&
										'eo-timeline__chevron--closed'
								) }
								aria-hidden="true"
								onClick={ toggle }
							>
								<IconChevronDown
									size={ 16 }
									strokeWidth={ 1.75 }
								/>
							</span>
						) : (
							hierarchy && (
								<span
									className="eo-timeline__chevron-space"
									aria-hidden="true"
								/>
							)
						) }
						<span className="eo-timeline__name">{ row.label }</span>
						{ items && (
							<Menu
								placement="bottom-end"
								trigger={
									<IconButton
										ref={ ( node ) => {
											menuTriggers.current.set(
												row.id,
												node
											);
										} }
										icon={ IconMore }
										label={ messages.changeDates }
										size="sm"
										tabIndex={ -1 }
										className="eo-timeline__menu"
									/>
								}
								items={ items }
							/>
						) }
					</div>
					{ dates ? (
						<div
							role="gridcell"
							aria-readonly={ editable ? undefined : true }
							className="eo-timeline__cell"
							style={ { width: chartWidth } }
						>
							{ dates && geo && (
								<Bar
									flat={ entry }
									left={ geo.left }
									width={ geo.width }
									cut={ geo.cut }
									ghost={ ghost }
									tabbable={ barTabbable }
									editable={ editable }
									lifted={ lifted }
									held={ isHeldRow }
									label={ ariaLabel( entry, dates, warning ) }
									tip={ shortRange( dates ) }
									warning={ warning }
									isHeld={ isHeld }
									onKeyDown={ ( event ) =>
										onBarKeyDown( event, entry )
									}
									onFocus={ () =>
										setFocus( { id: row.id, col: 'bar' } )
									}
									onOpen={ onOpen }
								/>
							) }
						</div>
					) : (
						// No dates: the cell itself is the row's second stop.
						<div
							role="gridcell"
							aria-label={ ariaLabel( entry, null ) }
							tabIndex={ barTabbable ? 0 : -1 }
							data-tl-cell={ `${ row.id }:bar` }
							className="eo-timeline__cell"
							style={ { width: chartWidth } }
							onKeyDown={ ( event ) => {
								if (
									event.target === event.currentTarget &&
									commonKeys( event, entry, 'bar' )
								) {
									event.preventDefault();
								}
							} }
							onFocus={ () =>
								setFocus( { id: row.id, col: 'bar' } )
							}
						/>
					) }
				</div>
			);
		} );

		const lines = (
			<div
				className="eo-timeline__lines"
				style={ { width: chartWidth } }
				aria-hidden="true"
			>
				{ columns.slice( 1 ).map( ( period ) => (
					<span
						key={ period.start }
						className="eo-timeline__line"
						style={ { insetInlineStart: x( period.start ) } }
					/>
				) ) }
				{ zoom === 'week' &&
					columns
						.filter( ( period ) => {
							const weekday = new Date(
								`${ period.start }T00:00:00Z`
							).getUTCDay();
							return weekday === 0 || weekday === 6;
						} )
						.map( ( period ) => (
							<span
								key={ `w${ period.start }` }
								className="eo-timeline__weekend"
								style={ {
									insetInlineStart: x( period.start ),
									width: dayWidth,
								} }
							/>
						) ) }
				{ todayIn && (
					<span
						className="eo-timeline__today"
						style={ { insetInlineStart: todayX } }
					/>
				) }
			</div>
		);

		const pageLabels = {
			week: [ messages.previousWeek, messages.nextWeek ],
			month: [ messages.previousMonth, messages.nextMonth ],
			quarter: [ messages.previousQuarter, messages.nextQuarter ],
		}[ zoom ];
		const titleId = useRef(
			`eo-timeline-${ Math.random().toString( 36 ).slice( 2, 9 ) }`
		).current;

		const listView = (
			<div className="eo-timeline__list" aria-busy={ busy || undefined }>
				{ busy && (
					<Skeleton
						variant="block"
						height={ 120 }
						label={ messages.loading }
					/>
				) }
				{ ! busy && (
					<NarrowList
						rows={ rows }
						effective={ effective }
						words={ words }
						noDates={ messages.timelineNoDates }
						onOpen={ onOpen }
					/>
				) }
			</div>
		);

		return (
			<div
				ref={ rootRef }
				className={ cx(
					'eo-timeline',
					narrow && 'eo-timeline--list',
					className
				) }
				{ ...rest }
			>
				<div className="eo-timeline__toolbar">
					<div className="eo-timeline__nav">
						<Button
							variant="secondary"
							size="sm"
							onClick={ scrollToToday }
						>
							{ messages.today }
						</Button>
						<IconButton
							icon={ IconChevronLeft }
							label={ pageLabels[ 0 ] }
							size="sm"
							className="eo-timeline__step"
							onClick={ () =>
								setRange(
									pageRange( range, zoom, -1, weekStartsOn )
								)
							}
						/>
						<IconButton
							icon={ IconChevronRight }
							label={ pageLabels[ 1 ] }
							size="sm"
							className="eo-timeline__step"
							onClick={ () =>
								setRange(
									pageRange( range, zoom, 1, weekStartsOn )
								)
							}
						/>
						<h2 id={ titleId } className="eo-timeline__title">
							{ rangeTitle( range.start, range.end, locale ) }
						</h2>
					</div>
					<div className="eo-timeline__actions">
						{ actions }
						{ onZoomChange && (
							<SegmentedControl
								label={ messages.timelineZoom }
								size="sm"
								value={ zoom }
								onChange={ ( value ) => {
									setZoomState( value as TimelineZoom );
									setInnerRange( null );
									onZoomChange( value as TimelineZoom );
								} }
								options={ [
									{
										value: 'week',
										label: messages.timelineWeek,
									},
									{
										value: 'month',
										label: messages.timelineMonth,
									},
									{
										value: 'quarter',
										label: messages.timelineQuarter,
									},
								] }
							/>
						) }
					</div>
				</div>
				{ narrow ? (
					listView
				) : (
					<MoveContext
						instructions={ messages.moveInstructions }
						onKeyboardMove={ onKeyboardMove }
						onDragStart={ onDragStart }
						onDragMove={ onDragMove }
						onDragEnd={ onDragEnd }
						onDragCancel={ onDragCancel }
					>
						<div
							ref={ mergedScrollRef }
							// With no rows to focus, the region itself scrolls from the keyboard.
							// eslint-disable-next-line jsx-a11y/no-noninteractive-tabindex
							tabIndex={ flat.length === 0 ? 0 : undefined }
							className="eo-timeline__scroll"
						>
							<div
								role={ hierarchy ? 'treegrid' : 'grid' }
								aria-label={ label }
								aria-describedby={ titleId }
								aria-busy={ busy || undefined }
								className="eo-timeline__grid"
								style={ { width: LABEL_WIDTH + chartWidth } }
							>
								{ lines }
								{ header }
								{ busy && rows.length === 0
									? skeletonRows
									: body }
							</div>
						</div>
					</MoveContext>
				) }
				{ empty &&
					( emptyState ?? (
						<EmptyState
							size="inline"
							message={ messages.timelineEmpty }
							action={
								onCreate ? (
									<Button
										variant="secondary"
										onClick={ onCreate }
									>
										{ messages.timelineNewCampaign }
									</Button>
								) : undefined
							}
						/>
					) ) }
			</div>
		);
	}
);

/** Under 600px: one group per campaign with each row's dates in words. */
function NarrowList( {
	rows,
	effective,
	words,
	noDates,
	onOpen,
}: {
	rows: TimelineRowData[];
	effective: ( row: TimelineRowData ) => Dates | null;
	words: ( dates: Dates ) => string;
	noDates: string;
	onOpen?: ( row: TimelineRowData ) => void;
} ) {
	const marker = ( row: TimelineRowData ) => {
		if ( row.health ) {
			return (
				<StatusPill status={ row.health } variant="health" size="sm" />
			);
		}
		return row.flag ? (
			<StatusPill flag={ row.flag } size="sm" />
		) : undefined;
	};
	const item = ( row: TimelineRowData ) => {
		const dates = effective( row );
		return (
			<ListItem
				key={ row.id }
				href={ row.href }
				title={
					row.href || ! onOpen ? (
						row.label
					) : (
						<button
							type="button"
							className="eo-timeline__list-open"
							onClick={ () => onOpen( row ) }
						>
							{ row.label }
						</button>
					)
				}
				secondary={ dates ? words( dates ) : noDates }
				leading={
					row.kind === 'task' && row.status ? (
						<StatusPill
							status={ row.status }
							color={ row.statusColor }
							label={ row.statusLabel }
							variant="dot"
						/>
					) : undefined
				}
				meta={ marker( row ) }
			/>
		);
	};
	const flatten = ( items: TimelineRowData[] = [] ): TimelineRowData[] =>
		items.flatMap( ( row ) => [ row, ...flatten( row.children ) ] );
	const loose = rows.filter( ( row ) => ! row.children?.length );
	const groups = rows.filter( ( row ) => row.children?.length );
	return (
		<>
			{ loose.length > 0 && <List>{ loose.map( item ) }</List> }
			{ groups.map( ( group ) => {
				const dates = effective( group );
				return (
					<ListGroup
						key={ group.id }
						label={
							dates
								? `${ group.label } · ${ words( dates ) }`
								: group.label
						}
						headingLevel={ 3 }
					>
						<List>
							{ [ group, ...flatten( group.children ) ].map(
								item
							) }
						</List>
					</ListGroup>
				);
			} ) }
		</>
	);
}
