/**
 * Plan › Timeline (M1-T51; SCR-PLAN-04; EO-PLAN-014, EO-PLAN-021): campaigns,
 * sub-campaigns and their tasks as bars on Orbit UI's Timeline, with the Plan page's filters
 * and search (the `query` prop).
 *
 * - Data: the campaign tree (`GET /campaigns?tree=1`, every status) and the tasks planned in
 *   the window (`GET /tasks` with `start`/`end`, through the Plan store so the other views
 *   see every change).
 * - Zoom (Week · Month · Quarter) and folded campaigns are remembered per user in
 *   `eorb_plan_prefs` (`timeline_zoom`, `timeline_collapsed`). "Show campaign hierarchy" and
 *   "Colour by" live in the URL (`hierarchy`, `colour`).
 * - Dragging or resizing a bar saves at once: `PATCH /campaigns/{id}` with `start_date` and
 *   `end_date` (`eorb_manage_campaigns`), or `PATCH /tasks/{id}` with the planned and due
 *   dates (people who can edit the task). Each change offers Undo; a refused one snaps back
 *   with "Couldn't change the dates. Try again." Keyboard moves come from Orbit UI.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Button,
	ConfirmDialog,
	EmptyState,
	Select,
	Toggle,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { Timeline } from '@editorialorbit/ui/timeline';
import { apiFromBoot } from '../common/api';
import { useStore } from '../common/stores/createStore';
import { useTasks } from '../common/stores/plan';
import { shortDate } from '../common/dates';
import {
	narrowRange,
	rangeBounds,
} from '../plan/views/calendar/calendar-dates';
import { loadCampaignTree } from '../campaign-hierarchy/tree';
import {
	COLOUR_BY,
	changeErrorMessage,
	collapsedFrom,
	defaultWindow,
	expandedFrom,
	findCampaign,
	parseRowId,
	patchTree,
	taskChanges,
	taskUndo,
	timelineRows,
	zoomFrom,
} from './timeline-rows';

/** `GET /tasks` maximum: the window's tasks in one request (Plan rule 9). */
const PER_PAGE = 500;

/**
 * "Show campaign hierarchy" and "Colour by" from the URL.
 *
 * @param {string} search `location.search`.
 * @return {{hierarchy: boolean, colour: string}} State.
 */
export function readTimelineUrl( search ) {
	const params = new URLSearchParams( search );
	const colour = params.get( 'colour' ) || '';
	return {
		hierarchy: params.get( 'hierarchy' ) !== '0',
		colour: COLOUR_BY.includes( colour ) ? colour : 'campaign',
	};
}

/**
 * Write one Timeline parameter into the URL (replace: not a history step).
 *
 * @param {string}      name  Parameter.
 * @param {string|null} value Value, or null to drop it.
 */
function writeParam( name, value ) {
	const url = new URL( window.location.href );
	if ( value === null ) {
		url.searchParams.delete( name );
	} else {
		url.searchParams.set( name, value );
	}
	if ( url.toString() !== window.location.href ) {
		window.history.replaceState( window.history.state, '', url.toString() );
	}
}

/** The sentence for a refused change (SCR-PLAN-04 "Error"). */
const failedText = () => changeErrorMessage( null );

/**
 * @param {Object}   props
 * @param {Object}   props.store        Plan store.
 * @param {Object}   props.query        `GET /tasks` filter parameters.
 * @param {boolean}  props.hasFilters   Filters or search on.
 * @param {Function} props.clearFilters Clears them.
 * @param {Object}   props.meta         `GET /tasks/filters`.
 * @param {Object}   props.boot         Boot data.
 */
export default function PlanTimeline( {
	store,
	query,
	hasFilters,
	clearFilters,
	meta,
	boot,
} ) {
	const dates = useDateAdapter();
	const toast = useToast();
	const api = useMemo( () => apiFromBoot(), [] );
	const prefs = useStore( store, ( state ) => state.prefs );
	const timeZone = dates.timeZone;
	const today = dates.today();
	const canManage = !! boot?.can?.manage_campaigns;

	const zoom = zoomFrom( prefs?.timeline_zoom );
	const collapsed = useMemo(
		() =>
			Array.isArray( prefs?.timeline_collapsed )
				? prefs.timeline_collapsed
				: [],
		[ prefs?.timeline_collapsed ]
	);

	const [ url, setUrl ] = useState( () =>
		readTimelineUrl( window.location.search )
	);
	useEffect( () => {
		const sync = () => setUrl( readTimelineUrl( window.location.search ) );
		window.addEventListener( 'popstate', sync );
		return () => window.removeEventListener( 'popstate', sync );
	}, [] );

	const [ range, setRange ] = useState( () =>
		defaultWindow( today, zoom, dates.weekStartsOn )
	);
	const zoomRef = useRef( zoom );
	useEffect( () => {
		// A zoom from elsewhere (a saved view): open its window.
		if ( zoomRef.current !== zoom ) {
			zoomRef.current = zoom;
			setRange( defaultWindow( today, zoom, dates.weekStartsOn ) );
		}
	}, [ zoom, today, dates.weekStartsOn ] );

	// Campaigns: the whole tree once; changed in place after each save.
	const [ tree, setTree ] = useState( { status: 'loading', campaigns: [] } );
	const loadTree = useCallback(
		() =>
			loadCampaignTree( api ).then(
				( campaigns ) =>
					setTree( {
						status: 'ready',
						campaigns: Array.isArray( campaigns ) ? campaigns : [],
					} ),
				() => setTree( { status: 'error', campaigns: [] } )
			),
		[ api ]
	);
	useEffect( () => {
		loadTree();
	}, [ loadTree ] );

	const bounds = narrowRange(
		{ start: query.start, end: query.end },
		rangeBounds( { first: range.start, last: range.end }, timeZone )
	);
	const params = useMemo(
		() => ( {
			...query,
			start: bounds.start,
			end: bounds.end,
			per_page: PER_PAGE,
		} ),
		[ query, bounds.start, bounds.end ]
	);
	const { tasks, status, truncated, reload } = useTasks( store, params );

	// Bumped to rebuild the rows when a change is called off, so the bar goes back.
	const [ revision, setRevision ] = useState( 0 );
	const rows = useMemo(
		() =>
			timelineRows( tasks, tree.campaigns, {
				hierarchy: url.hierarchy,
				hasFilters,
				range,
				timeZone,
				colourBy: url.colour,
				canManage,
				meta,
			} ),
		// `revision` only forces new rows.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[
			tasks,
			tree.campaigns,
			url,
			hasFilters,
			range,
			timeZone,
			canManage,
			meta,
			revision,
		]
	);
	const expanded = useMemo(
		() => expandedFrom( rows, collapsed ),
		[ rows, collapsed ]
	);

	const onZoomChange = ( next ) => {
		zoomRef.current = next;
		setRange( defaultWindow( today, next, dates.weekStartsOn ) );
		store.savePrefs( { timeline_zoom: next } );
	};
	const onExpandedChange = ( next ) =>
		store.savePrefs( {
			timeline_collapsed: collapsedFrom( rows, next, collapsed ),
		} );
	const setHierarchy = ( on ) => {
		writeParam( 'hierarchy', on ? '1' : '0' );
		setUrl( ( current ) => ( { ...current, hierarchy: on } ) );
	};
	const setColour = ( colour ) => {
		writeParam( 'colour', colour === 'campaign' ? null : colour );
		setUrl( ( current ) => ( { ...current, colour } ) );
	};

	// "Set a date in the past?" as a promise the change waits on.
	const [ pastPrompt, setPastPrompt ] = useState( false );
	const pastResolver = useRef( null );
	const askPast = () =>
		new Promise( ( resolve ) => {
			pastResolver.current = resolve;
			setPastPrompt( true );
		} );
	const answerPast = ( answer ) => {
		const resolve = pastResolver.current;
		pastResolver.current = null;
		setPastPrompt( false );
		resolve?.( answer );
	};
	const putBack = () => setRevision( ( n ) => n + 1 );

	const rangeText = ( start, end ) =>
		start === end
			? shortDate( dates, start )
			: sprintf(
					/* translators: 1: start date, 2: end date, e.g. "2 Nov", "15 Nov". */
					__( '%1$s – %2$s', 'editorialorbit' ),
					shortDate( dates, start ),
					shortDate( dates, end )
			  );

	const changeCampaign = async ( id, next ) => {
		const before = findCampaign( tree.campaigns, id );
		if ( ! before ) {
			throw new Error( failedText() );
		}
		const send = ( change ) => {
			setTree( ( current ) => ( {
				...current,
				campaigns: patchTree( current.campaigns, id, change ),
			} ) );
			return api( `/campaigns/${ id }`, {
				method: 'PATCH',
				data: change,
			} ).then(
				( saved ) => {
					setTree( ( current ) => ( {
						...current,
						campaigns: patchTree( current.campaigns, id, {
							start_date: saved?.start_date ?? change.start_date,
							end_date: saved?.end_date ?? change.end_date,
							health: saved?.health ?? before.health,
							updated_at: saved?.updated_at,
						} ),
					} ) );
					return saved;
				},
				( error ) => {
					setTree( ( current ) => ( {
						...current,
						campaigns: patchTree( current.campaigns, id, {
							start_date: before.start_date,
							end_date: before.end_date,
						} ),
					} ) );
					throw error;
				}
			);
		};
		let saved;
		try {
			saved = await send( {
				start_date: next.start,
				end_date: next.end,
			} );
		} catch ( error ) {
			throw new Error( changeErrorMessage( error ) );
		}
		const outside = Array.isArray( saved?.children_outside_dates )
			? saved.children_outside_dates.length
			: 0;
		toast.show( {
			variant: 'undo',
			message: outside
				? sprintf(
						/* translators: %d: number of sub-campaigns. */
						_n(
							'Campaign dates updated. %d sub-campaign is now outside these dates.',
							'Campaign dates updated. %d sub-campaigns are now outside these dates.',
							outside,
							'editorialorbit'
						),
						outside
				  )
				: __( 'Campaign dates updated', 'editorialorbit' ),
			action: {
				label: __( 'Undo', 'editorialorbit' ),
				onAction: () =>
					send( {
						start_date: before.start_date,
						end_date: before.end_date,
					} ).then(
						() => undefined,
						() => {
							throw new Error( failedText() );
						}
					),
			},
		} );
	};

	const changeTask = async ( id, next ) => {
		const task = store.getState().tasks[ id ];
		const changes = task ? taskChanges( task, next, timeZone ) : null;
		if ( ! task || ! changes ) {
			putBack();
			return;
		}
		const plannedDay = changes.planned_at ? next.end : null;
		const earliest =
			changes.due_at && next.start < ( plannedDay || next.end )
				? next.start
				: plannedDay;
		let confirmed = false;
		if ( earliest && earliest < today ) {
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
			throw new Error( changeErrorMessage( error ) );
		}
		// Moved by someone who can't publish: it left Scheduled; only a publisher can put
		// it back, so there is no Undo (TC-PLAN-003d).
		if ( saved?.gate_refused ) {
			toast.show( {
				variant: 'neutral',
				message:
					saved.gate_refused.message ||
					__( 'Needs approval before publishing', 'editorialorbit' ),
			} );
			return;
		}
		toast.show( {
			variant: 'undo',
			message: sprintf(
				/* translators: %s: new dates, e.g. "2 Nov – 10 Nov". */
				__( 'Dates changed to %s', 'editorialorbit' ),
				rangeText( changes.due_at ? next.start : next.end, next.end )
			),
			action: {
				label: __( 'Undo', 'editorialorbit' ),
				onAction: () =>
					store.updateTask( task.id, taskUndo( task, changes ) ).then(
						() => undefined,
						( error ) => {
							throw new Error( changeErrorMessage( error ) );
						}
					),
			},
		} );
	};

	const onChange = ( rowKey, next ) => {
		const target = parseRowId( rowKey );
		if ( ! target ) {
			return Promise.reject( new Error( failedText() ) );
		}
		return target.kind === 'campaign'
			? changeCampaign( target.id, next )
			: changeTask( target.id, next );
	};

	if ( status === 'error' || tree.status === 'error' ) {
		return (
			<EmptyState
				size="inline"
				message={ __(
					'Couldn’t load the timeline. Check your connection and try again.',
					'editorialorbit'
				) }
				action={
					<Button
						onClick={ () => {
							reload();
							loadTree();
						} }
					>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			/>
		);
	}
	const busy =
		status === 'loading' || status === 'idle' || tree.status === 'loading';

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
			message={ __(
				'Nothing planned in these weeks.',
				'editorialorbit'
			) }
		/>
	);

	const actions = (
		<>
			<Toggle
				size="sm"
				checked={ url.hierarchy }
				onChange={ setHierarchy }
				label={ __( 'Show campaign hierarchy', 'editorialorbit' ) }
			/>
			<Select
				size="sm"
				variant="compact"
				inlineLabel={ __( 'Colour by', 'editorialorbit' ) }
				value={ url.colour }
				onChange={ setColour }
				options={ [
					{
						value: 'campaign',
						label: __( 'Campaign', 'editorialorbit' ),
					},
					{
						value: 'status',
						label: __( 'Status', 'editorialorbit' ),
					},
					{
						value: 'label',
						label: __( 'Label', 'editorialorbit' ),
					},
					{
						value: 'assignee',
						label: __( 'Assignee', 'editorialorbit' ),
					},
				] }
			/>
		</>
	);

	return (
		<div className="eo-plan-timeline">
			{ truncated && (
				<p className="eo-plan-timeline__note">
					{ __(
						'Showing the first 500 tasks in these weeks. Narrow the filters to see the rest.',
						'editorialorbit'
					) }
				</p>
			) }
			<Timeline
				label={ __( 'Timeline', 'editorialorbit' ) }
				rows={ rows }
				range={ range }
				onRangeChange={ setRange }
				zoom={ zoom }
				onZoomChange={ onZoomChange }
				expanded={ expanded }
				onExpandedChange={ onExpandedChange }
				onChange={ onChange }
				busy={ busy }
				emptyState={ emptyState }
				actions={ actions }
			/>
			<ConfirmDialog
				open={ pastPrompt }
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
