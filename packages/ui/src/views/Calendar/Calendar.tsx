/**
 * Calendar (components/calendar.md, SCR-PLAN-01, SCR-PLAN-13): the month and week grid
 * of Plan › Calendar, with an agenda list under 600px (EO-DS-009, EO-DS-003).
 *
 * - Dates are site dates (`YYYY-MM-DD`) through the provider's `dateAdapter`: today,
 *   the week start and every name come from it, and the maths runs in UTC so no time
 *   zone or daylight saving change moves a day.
 * - `role="grid"` with one tab stop: exactly one day has `tabindex="0"` (roving).
 *   Arrows move by day and week (mirrored in RTL), `Home`/`End` to the week's ends,
 *   `Page Up`/`Page Down` by month (week view: by week), `T` to today, `Enter` quick
 *   creates on the day, `Tab` steps into the day's chips (TC-DS-009).
 * - Chips drag with the pointer (dnd kit, lazy `dnd` chunk). From the keyboard: `Space`
 *   picks up, arrows choose the day, `Space` drops, `Esc` cancels; every step is
 *   announced ("Moved to Tuesday 10 November"). `M` or the chip's ⋯ opens "Move to…"
 *   with the same moves plus the screen's own (TC-DS-009d).
 * - A drop is optimistic: the chip moves at once and `onMove` saves it. A rejected
 *   promise puts it back and shows the reason in an error Toast (EO-PLAN-003).
 * - Month: up to `dayLimit` chips a day; a fuller day shows one fewer and "+N more"
 *   (EO-PLAN-001). Week: an "All day" row, then one row per hour on the site's clock
 *   (08:00 to 18:00, widened to fit the week's tasks), with the hours down the side
 *   (EO-PLAN-002). Rows line up across days through CSS subgrid.
 *
 * Lives in the lazy `calendar` chunk: the core comes through `@editorialorbit/ui` and
 * dnd kit through `@editorialorbit/ui/dnd`, so the page keeps one copy of each.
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
	IconChevronLeft,
	IconChevronRight,
	IconMore,
	IconPlus,
	List,
	ListGroup,
	ListItem,
	Menu,
	Popover,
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
	DragOverlay,
	MoveContext,
	isKeyboardStart,
	pointerWithin,
	useDraggable,
	useDroppable,
	visualKey,
} from '@editorialorbit/ui/dnd';
import type {
	DragEndEvent,
	DragStartEvent,
	MoveKey,
} from '@editorialorbit/ui/dnd';
import {
	addDays,
	addMonths,
	formatYmd,
	monthGrid,
	startOfWeek,
	toYmd,
} from '../../components/DatePicker/dates';
import { cx } from '../../internal/cx';
import { isMoveMenuKey, openMenu } from '../../internal/openMenu';
import { useMergedRef } from '../../internal/useMergedRef';
import { CalendarChip } from './CalendarChip';
import type { CalendarEvent } from './CalendarChip';
import './Calendar.css';
import { dateTimeFormat } from '../../internal/intl';

export interface CalendarProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' > {
	/** `month` (6 × 7), `week` (7 tall columns) or `agenda` (a list by day). */
	view?: 'month' | 'week' | 'agenda';
	/** The visible period: any day in it, `YYYY-MM-DD` (or a `Date`). Defaults to today. */
	date?: string | Date;
	/** Today, ‹ › and keyboard paging: the new day, `YYYY-MM-DD`. */
	onDateChange?: ( date: string ) => void;
	events: CalendarEvent[];
	/** The chip's content; defaults to `CalendarChip`. */
	renderChip?: ( event: CalendarEvent ) => ReactNode;
	/** Enables drag and "Move to…"; `date` is `null` for the tray. Reject to snap back. */
	onMove?: ( id: string, date: string | null ) => Promise< void >;
	/** "+" on a day and `Enter` on a focused day: quick create. */
	onCreate?: ( date: string ) => void;
	/** Opens a chip without `href` (click or `Enter`). */
	onOpen?: ( event: CalendarEvent ) => void;
	/** The screen's "Move to…" items (status, campaign), after the date steps. */
	moveMenu?: ( event: CalendarEvent ) => MenuEntry[];
	/** "No date" side list: a drop source and target (`onMove( id, null )`). */
	tray?: { label: string; events: CalendarEvent[] };
	/** 0 = Sunday; defaults to the site's `start_of_week` from the `dateAdapter`. */
	weekStartsOn?: number;
	/** `YYYY-MM-DD`: days outside are greyed and aren't drop targets. */
	min?: string;
	max?: string;
	/** Skeleton chips while the screen loads tasks. */
	busy?: boolean;
	/** The screen's controls at the end of the toolbar (Planning ↔ Scheduled, Month ↔ Week). */
	actions?: ReactNode;
	/** Shown above the grid when the period has no events; defaults to one sentence. */
	emptyState?: ReactNode;
	/**
	 * Month view: a day with up to this many events shows them all; a fuller day shows
	 * one fewer and "+N more" (EO-PLAN-001: more than 4 → 3 and "+N more").
	 */
	dayLimit?: number;
	/** Appended to `eo-calendar`; the ref is forwarded to the grid. */
	className?: string;
}

const TRAY = 'eorb-calendar-tray';
const DAY = 'day:';
/** Month view: a day shows all its chips up to this many (`dayLimit`). */
const DAY_LIMIT = 4;
/** Week view: the hours always shown (08:00 up to 18:00), widened to fit the tasks. */
const FIRST_HOUR = 8;
const LAST_HOUR = 18;

const WALL = /^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?)?$/;

interface Held {
	id: string;
	origin: string | null;
	target: string;
}

interface Override {
	date: string | null;
	settled: boolean;
}

const toDay = ( value: string | Date ): string =>
	typeof value === 'string' ? value.slice( 0, 10 ) : toYmd( value );

const HH_MM = /^\d{2}:\d{2}/;

/**
 * `HH:mm` of an instant on the site's clock, or null when the zone can't be read.
 * @param value
 * @param timeZone
 */
function clockTime( value: string, timeZone: string ): string | null {
	const instant = new Date( value );
	if ( Number.isNaN( instant.getTime() ) ) {
		return null;
	}
	try {
		const parts = dateTimeFormat( 'en-GB', {
			timeZone,
			hour: '2-digit',
			minute: '2-digit',
			hourCycle: 'h23',
		} ).formatToParts( instant );
		const part = ( type: string ) =>
			parts.find( ( entry ) => entry.type === type )?.value ?? '00';
		return `${ part( 'hour' ) }:${ part( 'minute' ) }`;
	} catch {
		return null;
	}
}

/**
 * Week view: the event's `HH:mm` on the site's clock, or null for the "All day" row.
 * @param event
 * @param timeZone
 */
export function eventTime(
	event: Pick< CalendarEvent, 'date' | 'time' >,
	timeZone: string
): string | null {
	if ( typeof event.time === 'string' ) {
		return HH_MM.test( event.time ) ? event.time.slice( 0, 5 ) : null;
	}
	if ( ! event.date || /^\d{4}-\d{2}-\d{2}$/.test( event.date ) ) {
		return null;
	}
	return WALL.test( event.date )
		? event.date.slice( 11, 16 )
		: clockTime( event.date, timeZone );
}

/**
 * Week view rows: every hour from 08:00 to 17:00, widened to the earliest and latest task.
 * @param times
 */
export function weekHours( times: Array< string | null > ): number[] {
	let first = FIRST_HOUR;
	let last = LAST_HOUR - 1;
	for ( const time of times ) {
		if ( time ) {
			const hour = Number( time.slice( 0, 2 ) );
			first = Math.min( first, hour );
			last = Math.max( last, hour );
		}
	}
	return Array.from( { length: last - first + 1 }, ( _, i ) => first + i );
}

/**
 * A day's chips, "+" and "+N more", in order.
 * @param cell
 */
const cellItems = ( cell: HTMLElement ) =>
	Array.from( cell.querySelectorAll< HTMLElement >( '[data-cell-item]' ) );

const isRtl = ( element: Element | null ) =>
	element?.closest( '[dir]' )?.getAttribute( 'dir' ) === 'rtl';

/**
 * Narrower than `--eo-breakpoint-sm`: the agenda replaces the grid.
 * @param ref
 */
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

interface ChipProps {
	event: CalendarEvent;
	menuItems?: MenuEntry[];
	renderChip?: ( event: CalendarEvent ) => ReactNode;
	onOpen?: ( event: CalendarEvent ) => void;
	/** In the grid the chip is reached with `Tab` from its day, not on its own. */
	tabbable: boolean;
	held?: boolean;
	moveLabel: string;
	isHeld: () => boolean;
	drag?: ReturnType< typeof useDraggable >;
}

/**
 * A chip's link or button and its "Move to…" ⋯; `drag` wires dnd kit in.
 * @param root0
 * @param root0.event
 * @param root0.menuItems
 * @param root0.renderChip
 * @param root0.onOpen
 * @param root0.tabbable
 * @param root0.held
 * @param root0.moveLabel
 * @param root0.isHeld
 * @param root0.drag
 */
function ChipView( {
	event,
	menuItems,
	renderChip,
	onOpen,
	tabbable,
	held = false,
	moveLabel,
	isHeld,
	drag,
}: ChipProps ) {
	const moveRef = useRef< HTMLButtonElement | null >( null );
	const Tag = event.href ? 'a' : 'div';
	const tabIndex = tabbable ? 0 : -1;
	// dnd kit types its listeners as `Function`s.
	const listeners = drag?.listeners as
		| {
				onKeyDown?: ( event: KeyboardEvent< HTMLElement > ) => void;
				onPointerDown?: ( event: PointerEvent< HTMLElement > ) => void;
		  }
		| undefined;

	const onKeyDown = ( keyEvent: KeyboardEvent< HTMLElement > ) => {
		listeners?.onKeyDown?.( keyEvent );
		if ( keyEvent.defaultPrevented || isHeld() ) {
			return;
		}
		if ( isMoveMenuKey( keyEvent ) && moveRef.current ) {
			keyEvent.preventDefault();
			openMenu( moveRef.current );
		} else if ( keyEvent.key === 'Enter' && ! event.href ) {
			keyEvent.preventDefault();
			onOpen?.( event );
		}
	};

	return (
		<div
			className={ cx(
				'eo-calendar__chip-row',
				drag?.isDragging && ! held && 'eo-calendar__chip-row--source',
				held && 'eo-calendar__chip-row--held'
			) }
		>
			<Tag
				ref={ drag?.setNodeRef }
				// Links keep their role; others are buttons that open the task.
				role={ event.href ? undefined : 'button' }
				aria-describedby={ drag?.attributes[ 'aria-describedby' ] }
				tabIndex={ tabIndex }
				href={ event.href }
				data-cell-item=""
				data-event-chip={ event.id }
				className={ cx(
					'eo-calendar__chip',
					!! drag && 'eo-calendar__chip--draggable'
				) }
				onPointerDown={ listeners?.onPointerDown }
				onKeyDown={ onKeyDown }
				onClick={ event.href ? undefined : () => onOpen?.( event ) }
			>
				{ renderChip ? (
					renderChip( event )
				) : (
					<CalendarChip event={ event } />
				) }
			</Tag>
			{ menuItems && (
				<Menu
					placement="bottom-end"
					trigger={
						<IconButton
							ref={ moveRef }
							icon={ IconMore }
							label={ moveLabel }
							size="sm"
							tabIndex={ tabIndex }
							data-cell-item=""
							className="eo-calendar__chip-move"
						/>
					}
					items={ menuItems }
				/>
			) }
		</div>
	);
}

function DraggableChip( props: Omit< ChipProps, 'drag' > ) {
	const drag = useDraggable( { id: props.event.id } );
	return <ChipView { ...props } drag={ drag } />;
}

interface DayProps {
	day: string;
	label: string;
	dayNumber: string;
	events: CalendarEvent[];
	limit: number;
	/** Week view: the hour rows, the label of each and each event's time. */
	week?: {
		hours: number[];
		hourLabel: ( hour: number ) => string;
		allDayLabel: string;
		timeOf: ( event: CalendarEvent ) => string | null;
	};
	focused: boolean;
	today: boolean;
	outside: boolean;
	weekend: boolean;
	disabled: boolean;
	target: boolean;
	busy: boolean;
	heldId?: string;
	chip: ( event: CalendarEvent, options: { tabbable: boolean } ) => ReactNode;
	moreLabel: ( count: number ) => string;
	addLabel?: string;
	onAdd?: () => void;
	onKeyDown: ( event: KeyboardEvent< HTMLDivElement > ) => void;
	onFocus: () => void;
}

function Day( {
	day,
	label,
	dayNumber,
	events,
	limit,
	week,
	focused,
	today,
	outside,
	weekend,
	disabled,
	target,
	busy,
	chip,
	moreLabel,
	addLabel,
	onAdd,
	onKeyDown,
	onFocus,
}: DayProps ) {
	const { setNodeRef, isOver } = useDroppable( {
		id: DAY + day,
		disabled,
	} );
	const shown =
		events.length > limit
			? events.slice( 0, Math.max( 1, limit - 1 ) )
			: events;
	const hidden = events.length - shown.length;
	const head = (
		<div className="eo-calendar__cell-head">
			<span className="eo-calendar__day" aria-hidden="true">
				{ dayNumber }
			</span>
			{ onAdd && addLabel && ! disabled && (
				<IconButton
					icon={ IconPlus }
					label={ addLabel }
					size="sm"
					tabIndex={ -1 }
					data-cell-item=""
					className="eo-calendar__add"
					onClick={ onAdd }
				/>
			) }
		</div>
	);
	const skeleton = (
		<div className="eo-calendar__chips" aria-hidden="true">
			<Skeleton variant="block" height={ 24 } />
			<Skeleton variant="block" height={ 24 } width="70%" />
		</div>
	);
	const list = ( items: CalendarEvent[] ) =>
		items.map( ( event ) => (
			<div key={ event.id }>{ chip( event, { tabbable: false } ) }</div>
		) );

	let body: ReactNode;
	if ( week ) {
		const allDay: CalendarEvent[] = [];
		const byHour = new Map< number, CalendarEvent[] >();
		for ( const event of events ) {
			const time = week.timeOf( event );
			if ( time ) {
				const hour = Number( time.slice( 0, 2 ) );
				byHour.set( hour, [ ...( byHour.get( hour ) ?? [] ), event ] );
			} else {
				allDay.push( event );
			}
		}
		body = (
			<>
				<div className="eo-calendar__allday">
					{ head }
					{ busy && skeleton }
					{ ! busy && allDay.length > 0 && (
						<div
							role="group"
							aria-label={ week.allDayLabel }
							className="eo-calendar__chips"
						>
							{ list( allDay ) }
						</div>
					) }
				</div>
				{ week.hours.map( ( hour ) => {
					const timed = busy ? [] : byHour.get( hour ) ?? [];
					return (
						<div
							key={ hour }
							data-hour={ hour }
							className="eo-calendar__slot"
						>
							{ timed.length > 0 && (
								<div
									role="group"
									aria-label={ week.hourLabel( hour ) }
									className="eo-calendar__chips"
								>
									{ list( timed ) }
								</div>
							) }
						</div>
					);
				} ) }
			</>
		);
	} else {
		body = (
			<>
				{ head }
				{ busy
					? skeleton
					: shown.length > 0 && (
							<div className="eo-calendar__chips">
								{ list( shown ) }
							</div>
					  ) }
			</>
		);
	}
	return (
		<div
			ref={ setNodeRef }
			role="gridcell"
			tabIndex={ focused ? 0 : -1 }
			aria-current={ today ? 'date' : undefined }
			aria-disabled={ disabled || undefined }
			data-date={ day }
			className={ cx(
				'eo-calendar__cell',
				outside && 'eo-calendar__cell--outside',
				weekend && 'eo-calendar__cell--weekend',
				today && 'eo-calendar__cell--today',
				disabled && 'eo-calendar__cell--disabled',
				( target || ( isOver && ! disabled ) ) &&
					'eo-calendar__cell--target'
			) }
			onKeyDown={ onKeyDown }
			onFocus={ onFocus }
		>
			{ /* The cell is named by its content, date first (no aria-label): its tasks
			are visible text inside it, and an aria-label that left them out failed
			WCAG 2.5.3 Label in Name (axe label-content-name-mismatch). */ }
			<span className="eo-visually-hidden">{ label }</span>
			{ body }
			{ ! busy && ! week && hidden > 0 && (
				<Popover
					title={ label }
					size="sm"
					placement="bottom-start"
					trigger={
						<button
							type="button"
							tabIndex={ -1 }
							data-cell-item=""
							className="eo-calendar__more"
						>
							{ moreLabel( hidden ) }
						</button>
					}
				>
					<div className="eo-calendar__more-list">
						{ events.map( ( event ) => (
							<div key={ event.id }>
								{ chip( event, { tabbable: true } ) }
							</div>
						) ) }
					</div>
				</Popover>
			) }
		</div>
	);
}

function Tray( {
	label,
	count,
	children,
}: {
	label: string;
	count: number;
	children: ReactNode;
} ) {
	const { setNodeRef, isOver } = useDroppable( { id: TRAY } );
	return (
		<section
			ref={ setNodeRef }
			className={ cx(
				'eo-calendar__tray',
				isOver && 'eo-calendar__tray--target'
			) }
			aria-label={ label }
		>
			<h3 className="eo-calendar__tray-title">
				{ label }
				<span className="eo-calendar__tray-count">{ count }</span>
			</h3>
			<div className="eo-calendar__tray-list">{ children }</div>
		</section>
	);
}

export const Calendar = forwardRef< HTMLDivElement, CalendarProps >(
	function Calendar(
		{
			view = 'month',
			date: dateProp,
			onDateChange,
			events,
			renderChip,
			onMove,
			onCreate,
			onOpen,
			moveMenu,
			tray,
			weekStartsOn: weekStartsOnProp,
			min,
			max,
			busy = false,
			actions,
			emptyState,
			dayLimit = DAY_LIMIT,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const adapter = useDateAdapter();
		const announce = useAnnounce();
		const toast = useToast();
		const weekStartsOn = weekStartsOnProp ?? adapter.weekStartsOn;
		const locale = adapter.locale;
		const today = adapter.today();

		const rootRef = useRef< HTMLDivElement | null >( null );
		const gridRef = useRef< HTMLDivElement | null >( null );
		const mergedGridRef = useMergedRef( ref, gridRef );
		const narrow = useNarrow( rootRef );
		const agenda = view === 'agenda' || narrow;
		const week = view === 'week';

		// The visible period: controlled by `date`, or kept here.
		const [ innerDate, setInnerDate ] = useState( () =>
			dateProp ? toDay( dateProp ) : today
		);
		const anchor = dateProp ? toDay( dateProp ) : innerDate;
		const setAnchor = useCallback(
			( next: string ) => {
				setInnerDate( next );
				onDateChange?.( next );
			},
			[ onDateChange ]
		);

		const weeks = useMemo(
			() =>
				week
					? [
							Array.from( { length: 7 }, ( _, index ) =>
								addDays(
									startOfWeek( anchor, weekStartsOn ),
									index
								)
							),
					  ]
					: monthGrid( anchor, weekStartsOn ),
			[ anchor, week, weekStartsOn ]
		);
		const first = weeks[ 0 ][ 0 ];
		const last = weeks[ weeks.length - 1 ][ 6 ];
		const inGrid = ( day: string ) => day >= first && day <= last;
		const unavailable = ( day: string ) =>
			( !! min && day < min ) || ( !! max && day > max );

		const fullDate = useCallback(
			( day: string ) =>
				formatYmd( day, locale, {
					weekday: 'long',
					day: 'numeric',
					month: 'long',
				} ),
			[ locale ]
		);
		const shortDate = ( day: string ) =>
			formatYmd( day, locale, {
				weekday: 'short',
				day: 'numeric',
				month: 'short',
			} );

		// Optimistic moves until the screen's data catches up (or the save fails).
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
		}, [ events, tray ] );

		const dayOf = useCallback(
			( value: string ) =>
				WALL.test( value )
					? value.slice( 0, 10 )
					: adapter.toLocalDate( value ),
			[ adapter ]
		);

		const all = useMemo( () => {
			const list: Array< { event: CalendarEvent; day: string | null } > =
				[];
			for ( const event of events ) {
				list.push( { event, day: dayOf( event.date ) } );
			}
			for ( const event of tray?.events ?? [] ) {
				list.push( { event, day: null } );
			}
			return list.map( ( entry ) =>
				overrides[ entry.event.id ]
					? { ...entry, day: overrides[ entry.event.id ].date }
					: entry
			);
		}, [ events, tray, overrides, dayOf ] );

		const byDay = useMemo( () => {
			const map = new Map< string, CalendarEvent[] >();
			for ( const { event, day } of all ) {
				if ( day ) {
					map.set( day, [ ...( map.get( day ) ?? [] ), event ] );
				}
			}
			return map;
		}, [ all ] );
		const trayEvents = all
			.filter( ( entry ) => entry.day === null )
			.map( ( entry ) => entry.event );
		const find = ( id: string ) =>
			all.find( ( entry ) => entry.event.id === id );

		// Roving focus: the focused day, else today, else the anchor.
		const [ focusDate, setFocusDate ] = useState< string | null >( null );
		let roving = anchor;
		if ( focusDate && inGrid( focusDate ) ) {
			roving = focusDate;
		} else if ( inGrid( today ) ) {
			roving = today;
		}
		const focusRequest = useRef< string | null >( null );
		const chipFocusRequest = useRef< string | null >( null );
		useLayoutEffect( () => {
			const root = rootRef.current;
			if ( focusRequest.current && gridRef.current ) {
				gridRef.current
					.querySelector< HTMLElement >(
						`[data-date="${ focusRequest.current }"]`
					)
					?.focus();
				focusRequest.current = null;
			}
			if ( chipFocusRequest.current && root ) {
				root
					.querySelector< HTMLElement >(
						`[data-event-chip="${ chipFocusRequest.current }"]`
					)
					?.focus();
				chipFocusRequest.current = null;
			}
		} );

		const moveFocus = ( day: string ) => {
			setFocusDate( day );
			focusRequest.current = day;
			if ( ! inGrid( day ) ) {
				setAnchor( day );
			}
		};

		const pageBy = ( day: string, step: 1 | -1 ) =>
			week ? addDays( day, 7 * step ) : addMonths( day, step );

		const stepFrom = ( day: string, key: MoveKey ): string => {
			switch ( key ) {
				case 'left':
					return addDays( day, -1 );
				case 'right':
					return addDays( day, 1 );
				case 'up':
					return addDays( day, -7 );
				case 'down':
					return addDays( day, 7 );
				case 'home':
					return startOfWeek( day, weekStartsOn );
				case 'end':
					return addDays( startOfWeek( day, weekStartsOn ), 6 );
				case 'pageUp':
					return pageBy( day, -1 );
				case 'pageDown':
					return pageBy( day, 1 );
			}
			return day;
		};

		// Keyboard pick-up: the held chip and the day it would land on.
		const [ held, setHeldState ] = useState< Held | null >( null );
		const heldRef = useRef< Held | null >( null );
		const setHeld = ( next: Held | null ) => {
			heldRef.current = next;
			setHeldState( next );
		};
		const isHeld = useCallback( () => heldRef.current !== null, [] );
		const [ dragging, setDragging ] = useState< string | null >( null );

		const commit = ( id: string, day: string | null ) => {
			if ( ! onMove ) {
				return;
			}
			setOverrides( ( current ) => ( {
				...current,
				[ id ]: { date: day, settled: false },
			} ) );
			if ( day ) {
				setFocusDate( day );
				if ( ! inGrid( day ) ) {
					setAnchor( day );
				}
			}
			chipFocusRequest.current = id;
			announce(
				formatMessage( messages.calendarMovedTo, {
					date: day ? fullDate( day ) : messages.noDate,
				} )
			);
			onMove( id, day ).then(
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

		const onDragStart = ( event: DragStartEvent ) => {
			const id = String( event.active.id );
			const entry = find( id );
			if ( ! entry ) {
				return;
			}
			if ( ! isKeyboardStart( event ) ) {
				setDragging( id );
				return;
			}
			const target = entry.day ?? roving;
			setHeld( { id, origin: entry.day, target } );
			announce(
				formatMessage( messages.calendarPickedUp, {
					title: entry.event.title,
					date: entry.day ? fullDate( entry.day ) : tray?.label ?? '',
				} )
			);
		};

		const onKeyboardMove = ( key: MoveKey ) => {
			const current = heldRef.current;
			if ( ! current ) {
				return;
			}
			const next = stepFrom(
				current.target,
				visualKey( key, isRtl( rootRef.current ) )
			);
			if ( next === current.target || unavailable( next ) ) {
				return;
			}
			setHeld( { ...current, target: next } );
			if ( ! inGrid( next ) ) {
				setAnchor( next );
			}
			announce(
				formatMessage( messages.calendarOver, {
					date: fullDate( next ),
				} )
			);
		};

		const onDragEnd = ( event: DragEndEvent ) => {
			const current = heldRef.current;
			if ( current ) {
				setHeld( null );
				if ( current.target === current.origin ) {
					announce( messages.moveCancelled );
				} else {
					commit( current.id, current.target );
				}
				return;
			}
			setDragging( null );
			const overId = event.over ? String( event.over.id ) : '';
			if ( ! overId ) {
				return;
			}
			const id = String( event.active.id );
			const day = overId === TRAY ? null : overId.slice( DAY.length );
			if ( find( id )?.day !== day ) {
				commit( id, day );
			}
		};

		const onDragCancel = () => {
			if ( heldRef.current ) {
				announce( messages.moveCancelled );
				const id = heldRef.current.id;
				setHeld( null );
				chipFocusRequest.current = id;
			}
			setDragging( null );
		};

		const menuFor = ( event: CalendarEvent, day: string | null ) => {
			if ( ! onMove || event.movable === false ) {
				return moveMenu ? moveMenu( event ) : undefined;
			}
			const base = day ?? roving;
			const step = ( label: string, offset: number ) => {
				const next = addDays( base, offset );
				return {
					label,
					description: shortDate( next ),
					disabled: unavailable( next ),
					onSelect: () => commit( event.id, next ),
				};
			};
			const entries: MenuEntry[] = [
				{
					group: messages.dateGroup,
					items: day
						? [
								step( messages.previousDay, -1 ),
								step( messages.nextDay, 1 ),
								step( messages.previousWeek, -7 ),
								step( messages.nextWeek, 7 ),
						  ]
						: [
								{
									label: shortDate( base ),
									disabled: unavailable( base ),
									onSelect: () => commit( event.id, base ),
								},
						  ],
				},
			];
			if ( tray && day ) {
				entries.push( {
					label: tray.label,
					onSelect: () => commit( event.id, null ),
				} );
			}
			const extra = moveMenu?.( event );
			if ( extra?.length ) {
				entries.push( 'separator', ...extra );
			}
			return entries;
		};

		// Grid and tray chips drag; the "+N more" list repeats the day's chips without
		// registering them twice.
		const chip =
			( day: string | null ) =>
			( event: CalendarEvent, { tabbable }: { tabbable: boolean } ) => {
				const props = {
					event,
					menuItems: menuFor( event, day ),
					renderChip,
					onOpen,
					tabbable,
					held: held?.id === event.id,
					moveLabel: messages.moveTo,
					isHeld,
				};
				const draggable =
					!! onMove &&
					event.movable !== false &&
					( day === null || ! tabbable );
				return draggable ? (
					<DraggableChip { ...props } />
				) : (
					<ChipView { ...props } />
				);
			};

		const onCellKeyDown = (
			event: KeyboardEvent< HTMLDivElement >,
			day: string
		) => {
			if ( heldRef.current ) {
				return;
			}
			const cell = event.currentTarget;
			if ( event.target !== cell ) {
				// Tab and Shift + Tab step through the day's chips and buttons.
				if ( event.key !== 'Tab' ) {
					return;
				}
				const items = cellItems( cell );
				const index = items.findIndex( ( item ) =>
					item.contains( event.target as Node )
				);
				if ( index < 0 ) {
					return;
				}
				if ( event.shiftKey ) {
					event.preventDefault();
					( items[ index - 1 ] ?? cell ).focus();
				} else if ( index < items.length - 1 ) {
					event.preventDefault();
					items[ index + 1 ].focus();
				}
				return;
			}
			if ( event.altKey || event.ctrlKey || event.metaKey ) {
				return;
			}
			const rtl = isRtl( cell );
			const keys: Record< string, MoveKey > = {
				ArrowLeft: 'left',
				ArrowRight: 'right',
				ArrowUp: 'up',
				ArrowDown: 'down',
				Home: 'home',
				End: 'end',
				PageUp: 'pageUp',
				PageDown: 'pageDown',
			};
			let next: string | undefined;
			if ( keys[ event.key ] ) {
				next = stepFrom( day, visualKey( keys[ event.key ], rtl ) );
			} else if ( event.key === 't' || event.key === 'T' ) {
				next = today;
			} else if ( event.key === 'Enter' ) {
				event.preventDefault();
				if ( onCreate && ! unavailable( day ) ) {
					onCreate( day );
				}
				return;
			} else if ( event.key === 'Tab' && ! event.shiftKey ) {
				const [ firstItem ] = cellItems( cell );
				if ( firstItem ) {
					event.preventDefault();
					firstItem.focus();
				}
				return;
			}
			if ( next ) {
				event.preventDefault();
				moveFocus( next );
			}
		};

		const count = ( n: number ) =>
			n === 1
				? messages.taskCountOne
				: formatMessage( messages.taskCount, { count: n } );

		const title = week
			? dateTimeFormat( locale, {
					day: 'numeric',
					month: 'long',
					year: 'numeric',
					timeZone: 'UTC',
			  } ).formatRange(
					new Date( `${ first }T00:00:00Z` ),
					new Date( `${ last }T00:00:00Z` )
			  )
			: formatYmd( anchor, locale, { month: 'long', year: 'numeric' } );
		const titleId = useRef(
			`eo-calendar-${ Math.random().toString( 36 ).slice( 2, 9 ) }`
		).current;

		const inPeriod = ( day: string ) =>
			week ? inGrid( day ) : day.slice( 0, 7 ) === anchor.slice( 0, 7 );
		const periodDays = [ ...byDay.keys() ].filter( inPeriod ).sort();
		const empty = ! busy && periodDays.length === 0;

		const activeEntry = dragging ? find( dragging ) : undefined;

		const weekdays = weeks[ 0 ].map( ( day ) => ( {
			day,
			short: formatYmd( day, locale, { weekday: 'short' } ),
			long: formatYmd( day, locale, { weekday: 'long' } ),
		} ) );

		// Week view: the hour rows fit every timed task of the week.
		const timeZone = adapter.timeZone;
		const timeOf = useCallback(
			( event: CalendarEvent ) => eventTime( event, timeZone ),
			[ timeZone ]
		);
		const hours = week
			? weekHours(
					weeks[ 0 ].flatMap( ( day ) =>
						( byDay.get( day ) ?? [] ).map( timeOf )
					)
			  )
			: [];
		const hourLabel = ( hour: number ) =>
			dateTimeFormat( locale, {
				hour: 'numeric',
				minute: '2-digit',
				timeZone: 'UTC',
			} ).format( Date.UTC( 2000, 0, 1, hour ) );
		const weekLayout = week
			? {
					hours,
					hourLabel,
					allDayLabel: messages.allDay,
					timeOf,
			  }
			: undefined;

		const grid = (
			<div
				ref={ mergedGridRef }
				role="grid"
				aria-labelledby={ titleId }
				aria-busy={ busy || undefined }
				className="eo-calendar__grid"
			>
				<div role="row" className="eo-calendar__row eo-calendar__head">
					{ week && (
						<div
							aria-hidden="true"
							className="eo-calendar__weekday eo-calendar__corner"
						/>
					) }
					{ weekdays.map( ( weekday ) => (
						<div
							key={ weekday.day }
							role="columnheader"
							aria-label={ weekday.long }
							className="eo-calendar__weekday"
						>
							{ weekday.short }
						</div>
					) ) }
				</div>
				{ weeks.map( ( days ) => (
					<div
						key={ days[ 0 ] }
						role="row"
						className="eo-calendar__row"
						style={
							week
								? ( {
										'--eo-calendar-hours': hours.length,
								  } as CSSProperties )
								: undefined
						}
					>
						{ week && (
							<div
								aria-hidden="true"
								className="eo-calendar__gutter"
							>
								<div className="eo-calendar__gutter-allday">
									{ messages.allDay }
								</div>
								{ hours.map( ( hour ) => (
									<div
										key={ hour }
										className="eo-calendar__hour"
									>
										{ hourLabel( hour ) }
									</div>
								) ) }
							</div>
						) }
						{ days.map( ( day ) => {
							const dayEvents = byDay.get( day ) ?? [];
							const weekday = new Date(
								`${ day }T00:00:00Z`
							).getUTCDay();
							return (
								<Day
									key={ day }
									day={ day }
									label={
										dayEvents.length
											? `${ fullDate( day ) }, ${ count(
													dayEvents.length
											  ) }`
											: fullDate( day )
									}
									dayNumber={ String(
										Number( day.slice( 8 ) )
									) }
									events={ dayEvents }
									limit={ week ? Infinity : dayLimit }
									week={ weekLayout }
									focused={ day === roving }
									today={ day === today }
									outside={ ! week && ! inPeriod( day ) }
									weekend={ weekday === 0 || weekday === 6 }
									disabled={ unavailable( day ) }
									target={ held?.target === day }
									busy={ busy }
									chip={ chip( day ) }
									moreLabel={ ( n ) =>
										formatMessage( messages.calendarMore, {
											count: n,
										} )
									}
									addLabel={ formatMessage(
										messages.addTaskOn,
										{
											date: fullDate( day ),
										}
									) }
									onAdd={
										onCreate
											? () => onCreate( day )
											: undefined
									}
									onKeyDown={ ( event ) =>
										onCellKeyDown( event, day )
									}
									onFocus={ () => setFocusDate( day ) }
								/>
							);
						} ) }
					</div>
				) ) }
			</div>
		);

		const agendaList = (
			<div
				className="eo-calendar__agenda"
				aria-busy={ busy || undefined }
			>
				{ busy && (
					<Skeleton
						variant="block"
						height={ 120 }
						label={ messages.loading }
					/>
				) }
				{ ! busy &&
					periodDays.map( ( day ) => {
						const dayEvents = byDay.get( day ) ?? [];
						return (
							<ListGroup
								key={ day }
								label={ fullDate( day ) }
								count={ dayEvents.length }
								headingLevel={ 3 }
							>
								<List>
									{ dayEvents.map( ( event ) => {
										const items = menuFor( event, day );
										return (
											<ListItem
												key={ event.id }
												href={ event.href }
												title={
													event.href || ! onOpen ? (
														event.title
													) : (
														<button
															type="button"
															className="eo-calendar__agenda-open"
															onClick={ () =>
																onOpen( event )
															}
														>
															{ event.title }
														</button>
													)
												}
												leading={
													<StatusPill
														status={ event.status }
														color={
															event.statusColor
														}
														label={
															event.statusLabel
														}
														variant="dot"
													/>
												}
												meta={
													event.flag ? (
														<StatusPill
															flag={ event.flag }
															size="sm"
														/>
													) : undefined
												}
												actions={
													items ? (
														<Menu
															placement="bottom-end"
															trigger={
																<IconButton
																	icon={
																		IconMore
																	}
																	label={
																		messages.moveTo
																	}
																	size="sm"
																/>
															}
															items={ items }
														/>
													) : undefined
												}
											/>
										);
									} ) }
								</List>
							</ListGroup>
						);
					} ) }
			</div>
		);

		return (
			<div
				ref={ rootRef }
				className={ cx(
					'eo-calendar',
					`eo-calendar--${ agenda ? 'agenda' : view }`,
					className
				) }
				{ ...rest }
			>
				<div className="eo-calendar__toolbar">
					<div className="eo-calendar__nav">
						<Button
							variant="secondary"
							size="sm"
							onClick={ () => {
								setFocusDate( today );
								setAnchor( today );
							} }
						>
							{ messages.today }
						</Button>
						<IconButton
							icon={ IconChevronLeft }
							label={
								week
									? messages.previousWeek
									: messages.previousMonth
							}
							size="sm"
							className="eo-calendar__step"
							onClick={ () => setAnchor( pageBy( anchor, -1 ) ) }
						/>
						<IconButton
							icon={ IconChevronRight }
							label={
								week ? messages.nextWeek : messages.nextMonth
							}
							size="sm"
							className="eo-calendar__step"
							onClick={ () => setAnchor( pageBy( anchor, 1 ) ) }
						/>
						<h2 id={ titleId } className="eo-calendar__title">
							{ title }
						</h2>
					</div>
					{ actions && (
						<div className="eo-calendar__actions">{ actions }</div>
					) }
				</div>
				{ empty &&
					( emptyState ?? (
						<EmptyState
							size="inline"
							message={
								week
									? messages.calendarEmptyWeek
									: messages.calendarEmptyMonth
							}
						/>
					) ) }
				<MoveContext
					instructions={ messages.moveInstructions }
					onKeyboardMove={ onKeyboardMove }
					onDragStart={ onDragStart }
					onDragEnd={ onDragEnd }
					onDragCancel={ onDragCancel }
					collisionDetection={ pointerWithin }
				>
					<div className="eo-calendar__body">
						{ tray && (
							<Tray
								label={ tray.label }
								count={ trayEvents.length }
							>
								{ trayEvents.map( ( event ) => (
									<div key={ event.id }>
										{ chip( null )( event, {
											tabbable: true,
										} ) }
									</div>
								) ) }
							</Tray>
						) }
						<div className="eo-calendar__scroll">
							{ agenda ? agendaList : grid }
						</div>
					</div>
					<DragOverlay dropAnimation={ null }>
						{ activeEntry ? (
							<div className="eo-calendar__chip eo-calendar__chip--lifted">
								{ renderChip ? (
									renderChip( activeEntry.event )
								) : (
									<CalendarChip event={ activeEntry.event } />
								) }
							</div>
						) : null }
					</DragOverlay>
				</MoveContext>
			</div>
		);
	}
);
