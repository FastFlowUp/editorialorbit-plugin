/**
 * Plan › Calendar (SCR-PLAN-01; M1-T26, M1-T27, M1-T67): the Orbit UI Calendar in month and
 * week ranges, Planning ↔ Scheduled, drag (and keyboard) to reschedule, and the "No date"
 * tray.
 *
 * - URL: `&mode=planning|scheduled&range=month|week&date=…` (calendar/calendar-url.js), so
 *   every period can be bookmarked; mode and range are remembered for next time.
 * - Loads `GET /tasks` for the days on screen (`start`/`end` in the site time zone, narrowed
 *   by the Filters date range), with `scheduled_mode=1` in Scheduled mode, and the tray with
 *   `unscheduled=1`. Filters and search come from the Plan page (EO-PLAN-007).
 * - A drop is `PATCH /tasks/{id}` `{planned_at, planned_all_day}` with the time of day kept
 *   (null from the tray side clears it). Past days ask "Set a date in the past?" first. The
 *   chip moves at once and snaps back with the reason when the save fails (EO-PLAN-003).
 *   In Scheduled mode the same change moves the linked post's publish date (Plan rule 3).
 *
 * Keep the default export and the PlanViewProps contract (views/registry.js).
 */
import {
	Suspense,
	lazy,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	ConfirmDialog,
	EmptyState,
	IconPanelClose,
	IconPanelOpen,
	IconPlus,
	SegmentedControl,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { useStore } from '../../common/stores/createStore';
import { useTasks } from '../../common/stores/plan';
import { QuickCreateDialog } from '../../common/components/QuickCreate';
import { localDay, shortDate } from '../../common/dates';
import { ViewError, ViewLoading } from './ViewStates';
import {
	narrowRange,
	plannedOnDay,
	rangeBounds,
	visibleDays,
	wallTime,
} from './calendar/calendar-dates';
import {
	moveErrorMessage,
	movedMessage,
	toEvents,
	trayEvents,
} from './calendar/calendar-events';
import {
	readCalendarUrl,
	startState,
	writeCalendarUrl,
} from './calendar/calendar-url';
import { PlanChip } from './calendar/PlanChip';
import './calendar/calendar.scss';

const CalendarCanvas = lazy( () =>
	import(
		/* webpackChunkName: "plan-calendar-canvas" */ './calendar/CalendarCanvas'
	)
);

/** `GET /tasks` page size for a month: the most the route returns (Plan rule 9). */
const RANGE_PER_PAGE = 500;
/** Tray page size: newest first, the rest stays reachable through List. */
const TRAY_PER_PAGE = 200;

/**
 * Where this browser keeps the calendar mode and tray choice until the server's Plan
 * preferences store them (`eorb_plan_prefs.calendar_mode`, `calendar_tray`).
 *
 * @param {number} userId User ID.
 * @return {string} Storage key.
 */
const storageKey = ( userId ) => `eorb_plan_calendar_${ userId || 0 }`;

/**
 * The remembered calendar choices: the server's Plan preferences, else this browser's.
 *
 * @param {Object} prefs  `eorb_plan_prefs`.
 * @param {number} userId User ID.
 * @return {{mode?: string, range?: string, tray?: boolean}} Choices.
 */
export function rememberedChoices( prefs, userId ) {
	let local = {};
	try {
		local =
			JSON.parse(
				window.localStorage?.getItem( storageKey( userId ) ) || '{}'
			) || {};
	} catch {
		local = {};
	}
	return {
		mode: prefs?.calendar_mode || local.mode,
		range: prefs?.calendar_view || local.range,
		tray:
			typeof prefs?.calendar_tray === 'boolean'
				? prefs.calendar_tray
				: local.tray,
	};
}

/**
 * Remember calendar choices: in the Plan preferences when the server knows the key, and in
 * this browser.
 *
 * @param {Object} store  Plan store.
 * @param {number} userId User ID.
 * @param {Object} change `{mode?, range?, tray?}`.
 */
function remember( store, userId, change ) {
	try {
		const key = storageKey( userId );
		const current = JSON.parse(
			window.localStorage?.getItem( key ) || '{}'
		);
		window.localStorage?.setItem(
			key,
			JSON.stringify( { ...current, ...change } )
		);
	} catch {
		// Private mode or storage full: the URL still holds the choice.
	}
	const prefs = store.getState().prefs || {};
	const saved = {};
	if ( change.range ) {
		saved.calendar_view = change.range;
	}
	if ( change.mode && 'calendar_mode' in prefs ) {
		saved.calendar_mode = change.mode;
	}
	if ( typeof change.tray === 'boolean' && 'calendar_tray' in prefs ) {
		saved.calendar_tray = change.tray;
	}
	if ( Object.keys( saved ).length ) {
		store.savePrefs( saved );
	}
}

/**
 * "November 2026" for the month of a day.
 *
 * @param {string} day    `YYYY-MM-DD`.
 * @param {string} locale Locale.
 * @return {string} Month name.
 */
function monthName( day, locale ) {
	try {
		return new Intl.DateTimeFormat( locale || undefined, {
			month: 'long',
			timeZone: 'UTC',
		} ).format( new Date( `${ day.slice( 0, 7 ) }-01T12:00:00Z` ) );
	} catch {
		return day.slice( 0, 7 );
	}
}

/**
 * The one-sentence empty state of a period (TC-PLAN-001h).
 *
 * @param {Object} state Calendar state.
 * @param {string} month Month name.
 * @return {string} Sentence.
 */
function emptySentence( state, month ) {
	if ( state.range === 'week' ) {
		return state.mode === 'scheduled'
			? __( 'Nothing scheduled this week.', 'editorialorbit' )
			: __( 'Nothing planned this week.', 'editorialorbit' );
	}
	return state.mode === 'scheduled'
		? sprintf(
				/* translators: %s: month name, e.g. "November". */
				__( 'Nothing scheduled for %s.', 'editorialorbit' ),
				month
		  )
		: sprintf(
				/* translators: %s: month name, e.g. "November". */
				__( 'Nothing planned for %s.', 'editorialorbit' ),
				month
		  );
}

/**
 * Kept for the Plan shell's test of the interim list (plan/test/plan-page.test.js): tasks
 * grouped by planned (else due) day, undated last.
 *
 * @param {Object[]} tasks Tasks.
 * @param {Object}   dates Date adapter.
 * @return {Array<{day: string, tasks: Object[]}>} Groups.
 */
export function groupByDay( tasks, dates ) {
	const groups = new Map();
	tasks.forEach( ( task ) => {
		const day = localDay( dates, task.planned_at || task.due_at );
		groups.set( day, [ ...( groups.get( day ) || [] ), task ] );
	} );
	return [ ...groups.entries() ]
		.sort( ( [ a ], [ b ] ) => {
			if ( ! a || ! b ) {
				return a ? -1 : 1;
			}
			return a.localeCompare( b );
		} )
		.map( ( [ day, list ] ) => ( { day, tasks: list } ) );
}

export default function CalendarView( props ) {
	const {
		store,
		query,
		hasFilters,
		clearFilters,
		meta,
		boot,
		canCreate,
		onTaskCreated,
	} = props;
	const dates = useDateAdapter();
	const toast = useToast();
	const prefs = useStore( store, ( current ) => current.prefs );
	const userId = boot?.user?.id || 0;
	const today = dates.today();
	const timeZone = dates.timeZone;

	const [ state, setState ] = useState( () =>
		startState(
			readCalendarUrl( window.location.search ),
			rememberedChoices( prefs, userId ),
			today
		)
	);
	const [ trayOpen, setTrayOpen ] = useState(
		() => rememberedChoices( prefs, userId ).tray !== false
	);
	const [ creating, setCreating ] = useState( null );
	const [ pastPrompt, setPastPrompt ] = useState( null );
	const [ revision, setRevision ] = useState( 0 );
	const { mode, range } = state;

	// The URL follows the calendar (replace: paging isn't a history step).
	useEffect( () => {
		const next = writeCalendarUrl( window.location.href, state );
		if ( next !== window.location.href ) {
			window.history.replaceState( window.history.state, '', next );
		}
	}, [ state ] );

	// Back and Forward between Plan URLs.
	useEffect( () => {
		const sync = () => {
			const read = readCalendarUrl( window.location.search );
			setState( ( current ) => ( {
				mode: read.mode || current.mode,
				range: read.range || current.range,
				date: read.date || current.date,
			} ) );
		};
		window.addEventListener( 'popstate', sync );
		return () => window.removeEventListener( 'popstate', sync );
	}, [] );

	const days = visibleDays( state.date, range, dates.weekStartsOn );
	const bounds = narrowRange(
		{ start: query.start, end: query.end },
		rangeBounds( days, timeZone )
	);
	const params = useMemo(
		() => ( {
			...query,
			start: bounds.start,
			end: bounds.end,
			...( mode === 'scheduled' ? { scheduled_mode: true } : {} ),
			per_page: RANGE_PER_PAGE,
		} ),
		[ query, bounds.start, bounds.end, mode ]
	);
	const { tasks, status, truncated, reload } = useTasks( store, params );

	const showTray = mode === 'planning' && trayOpen;
	const trayParams = useMemo( () => {
		const { start, end, ...rest } = query;
		return { ...rest, unscheduled: true, per_page: TRAY_PER_PAGE };
	}, [ query ] );
	const tray = useTasks( store, trayParams, { enabled: showTray } );
	const trayTasks = showTray ? tray.tasks : [];

	// One list for both, so a task dropped between the tray and a day shows on its new
	// side straight away (the store updates it before either query reloads).
	const options = useMemo(
		() => ( { mode, timeZone, statuses: meta?.statuses || [] } ),
		[ mode, timeZone, meta ]
	);
	const events = useMemo( () => {
		const seen = new Set();
		const all = [ ...tasks, ...trayTasks ].filter( ( task ) => {
			if ( seen.has( task.id ) ) {
				return false;
			}
			seen.add( task.id );
			return true;
		} );
		return {
			days: toEvents( all, options ),
			tray: showTray ? trayEvents( all, options ) : [],
		};
		// `revision` drops the Calendar's kept position after a cancelled move.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ tasks, trayTasks, options, showTray, revision ] );

	const types = useMemo( () => {
		const map = {};
		( meta?.post_types || [] ).forEach( ( type ) => {
			map[ type.slug ] = type.label;
		} );
		return map;
	}, [ meta ] );

	const showTime = range === 'week' || mode === 'scheduled';
	const renderChip = useCallback(
		( event ) => (
			<PlanChip event={ event } types={ types } showTime={ showTime } />
		),
		[ types, showTime ]
	);

	const change = ( next ) => {
		setState( ( current ) => ( { ...current, ...next } ) );
		if ( next.mode || next.range ) {
			remember( store, userId, { mode: next.mode, range: next.range } );
		}
	};

	// "Set a date in the past?" as a promise the move waits on.
	const pastResolver = useRef( null );
	const askPast = () =>
		new Promise( ( resolve ) => {
			pastResolver.current = resolve;
			setPastPrompt( { open: true } );
		} );
	const answerPast = ( answer ) => {
		const resolve = pastResolver.current;
		pastResolver.current = null;
		setPastPrompt( null );
		resolve?.( answer );
	};

	/** After a cancelled move: let Calendar drop the chip's kept position. */
	const putBack = () =>
		window.setTimeout( () => setRevision( ( n ) => n + 1 ) );

	const onMove = async ( id, day ) => {
		const task = store.getState().tasks[ Number( id ) ];
		if ( ! task ) {
			throw new Error( moveErrorMessage( null ) );
		}
		if (
			day === null &&
			[ 'scheduled', 'published' ].includes( task.status )
		) {
			throw new Error(
				__(
					'Scheduled and published tasks keep their date.',
					'editorialorbit'
				)
			);
		}
		const changes =
			day === null
				? { planned_at: null }
				: plannedOnDay( task, day, timeZone );

		let confirmed = false;
		if ( day && day < today ) {
			confirmed = await askPast();
			if ( ! confirmed ) {
				putBack();
				return;
			}
		}

		const attempt = ( confirm ) =>
			store.updateTask(
				task.id,
				confirm ? { ...changes, confirm_past_date: true } : changes
			);
		let saved;
		try {
			try {
				saved = await attempt( confirmed );
			} catch ( error ) {
				// A time earlier today: the server is the judge of "past".
				if ( error?.code !== 'eorb_confirm_required' || confirmed ) {
					throw error;
				}
				if ( ! ( await askPast() ) ) {
					putBack();
					return;
				}
				saved = await attempt( true );
			}
		} catch ( error ) {
			throw new Error( moveErrorMessage( error ) );
		}

		// Moved by someone who can't publish: the date moved and the task left Scheduled
		// (TC-PLAN-003d). Only a publisher can put it back, so there is no Undo.
		if ( saved?.gate_refused ) {
			toast.show( {
				variant: 'neutral',
				message:
					saved.gate_refused.message ||
					__( 'Needs approval before publishing', 'editorialorbit' ),
			} );
			return;
		}

		const time =
			changes.planned_at && ! changes.planned_all_day
				? wallTime( changes.planned_at, timeZone )?.time.slice( 0, 5 )
				: '';
		toast.show( {
			variant: 'undo',
			message: movedMessage(
				task,
				day ? shortDate( dates, day ) : null,
				time || ''
			),
			action: {
				label: __( 'Undo', 'editorialorbit' ),
				onAction: () =>
					store
						.updateTask( task.id, {
							planned_at: task.planned_at,
							planned_all_day: !! task.planned_all_day,
							confirm_past_date: true,
						} )
						.then(
							() => undefined,
							( error ) => {
								throw new Error( moveErrorMessage( error ) );
							}
						),
			},
		} );
	};

	if ( status === 'error' ) {
		return <ViewError onRetry={ reload } />;
	}

	const month = monthName( state.date, dates.locale );
	const createOnDay =
		canCreate && mode === 'planning'
			? ( day ) => setCreating( { day } )
			: undefined;

	const emptyState = hasFilters ? (
		<EmptyState
			size="inline"
			kind="filtered"
			message={ __( 'No tasks match these filters.', 'editorialorbit' ) }
			onClearFilters={ clearFilters }
		/>
	) : (
		<EmptyState
			size="inline"
			kind="first"
			message={ emptySentence( state, month ) }
			action={
				createOnDay ? (
					<Button
						icon={ IconPlus }
						onClick={ () =>
							setCreating( {
								day: state.date < today ? today : state.date,
							} )
						}
					>
						{ __( 'New task', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
		/>
	);

	const actions = (
		<>
			<SegmentedControl
				size="sm"
				label={ __( 'Date shown', 'editorialorbit' ) }
				value={ mode }
				onChange={ ( next ) => change( { mode: next } ) }
				options={ [
					{
						value: 'planning',
						label: __( 'Planning', 'editorialorbit' ),
					},
					{
						value: 'scheduled',
						label: __( 'Scheduled', 'editorialorbit' ),
					},
				] }
			/>
			<SegmentedControl
				size="sm"
				label={ __( 'Calendar range', 'editorialorbit' ) }
				value={ range }
				onChange={ ( next ) =>
					change( {
						range: next,
						// Week from a month: today's week when it's that month.
						...( next === 'week' &&
						state.date.slice( 0, 7 ) === today.slice( 0, 7 )
							? { date: today }
							: {} ),
					} )
				}
				options={ [
					{ value: 'month', label: __( 'Month', 'editorialorbit' ) },
					{ value: 'week', label: __( 'Week', 'editorialorbit' ) },
				] }
			/>
			{ mode === 'planning' && (
				<Button
					variant="secondary"
					size="sm"
					icon={ trayOpen ? IconPanelClose : IconPanelOpen }
					aria-pressed={ trayOpen }
					onClick={ () => {
						setTrayOpen( ! trayOpen );
						remember( store, userId, { tray: ! trayOpen } );
					} }
				>
					{ __( 'No date', 'editorialorbit' ) }
				</Button>
			) }
		</>
	);

	return (
		<div className="eo-plan-calendar">
			{ mode === 'scheduled' && (
				<p className="eo-plan-calendar__hint">
					{ __(
						'Scheduled shows each post at its publish time. Tasks without a publish time are hidden.',
						'editorialorbit'
					) }
				</p>
			) }
			{ truncated && (
				<Banner kind="warning" placement="inline">
					{ __(
						'Showing the first 500 tasks. Narrow the filters to see the rest.',
						'editorialorbit'
					) }
				</Banner>
			) }
			<Suspense fallback={ <ViewLoading /> }>
				<CalendarCanvas
					className="eo-plan-calendar__grid"
					view={ range }
					date={ state.date }
					onDateChange={ ( date ) => change( { date } ) }
					events={ events.days }
					renderChip={ renderChip }
					onMove={ onMove }
					onCreate={ createOnDay }
					tray={
						showTray
							? {
									label: __( 'No date', 'editorialorbit' ),
									events: events.tray,
							  }
							: undefined
					}
					busy={ status !== 'ready' && ! tasks.length }
					actions={ actions }
					emptyState={ emptyState }
				/>
			</Suspense>
			{ canCreate && (
				<QuickCreateDialog
					open={ !! creating }
					onOpenChange={ ( open ) => ! open && setCreating( null ) }
					defaults={ creating || undefined }
					store={ store }
					onCreated={ onTaskCreated }
				/>
			) }
			<ConfirmDialog
				open={ !! pastPrompt }
				onOpenChange={ ( open ) => ! open && answerPast( false ) }
				title={ __( 'Set a date in the past?', 'editorialorbit' ) }
				description={ __(
					'The task will show as planned for a day that has gone.',
					'editorialorbit'
				) }
				size="sm"
				primaryAction={ {
					label: __( 'Set date', 'editorialorbit' ),
					onAction: () => answerPast( true ),
				} }
			/>
		</div>
	);
}
