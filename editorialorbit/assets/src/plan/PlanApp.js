/**
 * The one Plan page (M1-T66; R43, R48; EO-PLAN-001, 004, 005, 007, 008):
 * `admin.php?page=eorb-plan&view=calendar|board|list|timeline`.
 *
 * Page header (no primary button: "+ New" in the admin bar and "+ Add" in place create
 * tasks), view tabs Calendar · Board · List · Timeline (keys 1–4), the "View ▾" menu for saved
 * views (SCR-PLAN-09), the shared FilterBar (search `/`, Filters panel `F`, chips; every
 * filter in the URL, EO-PLAN-007), then the chosen view, loaded on demand
 * (views/registry.js). The last view is remembered per user in `eorb_plan_prefs.last_view`.
 */
import {
	Suspense,
	createElement,
	useCallback,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	IconCalendar,
	IconColumns,
	IconList,
	IconPlan,
	IconPlus,
	IconTimeline,
	PageHeader,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	useOrbit,
	useToast,
} from '@editorialorbit/ui';
import { FilterBar } from '@editorialorbit/ui/filters';
import { DatePicker } from '@editorialorbit/ui/date';
import { useStore } from '../common/stores/createStore';
import { getPlanStore } from '../common/stores/plan';
import {
	PLAN_VIEWS,
	activeSearch,
	filtersToParams,
	knownFilters,
	planFilterDefs,
} from '../common/plan-filters';
import { QuickCreateDialog } from '../common/components/QuickCreate';
import { apiFromBoot, errorMessage } from '../common/api';
import { parseRef, resolveRef } from '../common/refs';
import { usePlanUrl } from './usePlanUrl';
import { hasView, useViewRegistry, viewComponent } from './views/registry';
import { ViewLoading } from './views/ViewStates';
import { INITIAL_SEARCH, useViewsMenu } from './saved-views/slot';
import { applyPlanState, capturePlanState } from './saved-views/plan-state';
import './plan.scss';

/** An icon before each view's name in the view switcher (R867). */
const VIEW_ICONS = {
	calendar: IconCalendar,
	board: IconColumns,
	list: IconList,
	timeline: IconTimeline,
};

/**
 * Tab labels.
 *
 * @return {Object<string, string>} View → label.
 */
const viewLabels = () => ( {
	calendar: __( 'Calendar', 'editorialorbit' ),
	board: __( 'Board', 'editorialorbit' ),
	list: __( 'List', 'editorialorbit' ),
	timeline: __( 'Timeline', 'editorialorbit' ),
} );

/**
 * The date-range editor in the filter popover: DatePicker from the lazy date chunk.
 *
 * @param {Object}   props
 * @param {Object}   props.value    `{from, to}`.
 * @param {Function} props.onChange Called with `{from, to}` or undefined.
 */
function DateRangeEditor( { value, onChange } ) {
	return (
		<DatePicker
			mode="range"
			inline
			value={
				value?.from || value?.to
					? { start: value.from || '', end: value.to || '' }
					: null
			}
			onChange={ ( next ) =>
				onChange(
					next && typeof next === 'object'
						? {
								from: next.start || undefined,
								to: next.end || undefined,
						  }
						: undefined
				)
			}
		/>
	);
}

/**
 * Whether the address asks for the Timeline someone doesn't have (TC-PLAN-014b). Read once,
 * at the first render: the URL hook replaces `view=timeline` with the view it opened in its
 * first effect, before any later effect could read it.
 *
 * @param {string}  search      `location.search`.
 * @param {boolean} hasTimeline The Timeline view is registered.
 * @return {boolean} Show "You don't have access to Timeline".
 */
export function asksForMissingTimeline( search, hasTimeline ) {
	return (
		! hasTimeline &&
		new URLSearchParams( search ).get( 'view' ) === 'timeline'
	);
}

/**
 * Whether a key press is a view shortcut (1–4) outside text fields.
 *
 * @param {KeyboardEvent} event Key event.
 * @return {number} 0–3, or -1.
 */
export function viewShortcut( event ) {
	if (
		event.defaultPrevented ||
		event.ctrlKey ||
		event.metaKey ||
		event.altKey
	) {
		return -1;
	}
	const index = [ '1', '2', '3', '4' ].indexOf( event.key );
	if ( index < 0 ) {
		return -1;
	}
	const target = event.target;
	if (
		target?.isContentEditable ||
		target?.closest?.(
			'input, textarea, select, [role="dialog"], [role="menu"], [role="listbox"]'
		)
	) {
		return -1;
	}
	return index;
}

/**
 * @param {Object} props
 * @param {Object} props.boot Boot data.
 */
export function PlanApp( { boot } ) {
	// Timeline shows once its bundle registered it (EO-PLAN-014); re-render if that comes late.
	useViewRegistry();
	const hasTimeline = hasView( 'timeline' );
	const canCreate = !! boot.can?.create_tasks;
	const store = useMemo( () => getPlanStore(), [] );
	const toast = useToast();
	const { shortcutsEnabled } = useOrbit();
	const prefs = useStore( store, ( state ) => state.prefs );
	const meta = useStore( store, ( state ) => state.meta );
	const metaStatus = useStore( store, ( state ) => state.metaStatus );
	// Read before usePlanUrl's first effect writes the view it opened (Calendar) to the URL.
	const [ timelineRefused ] = useState( () =>
		asksForMissingTimeline( window.location.search, hasTimeline )
	);
	const { view, filters, search, setView, setFilters, setSearch } =
		usePlanUrl( {
			remembered: boot.plan?.prefs?.last_view || '',
			hasTimeline,
		} );
	const [ creating, setCreating ] = useState(
		() =>
			canCreate &&
			new URLSearchParams( window.location.search ).get( 'new' ) ===
				'task'
	);
	const labels = viewLabels();

	useEffect( () => {
		store.loadMeta();
	}, [ store ] );

	const defs = useMemo(
		() => planFilterDefs( meta, { renderDateEditor: DateRangeEditor } ),
		[ meta ]
	);

	// Drop filters the site no longer offers (a label type deleted, a module turned off).
	useEffect( () => {
		if ( metaStatus !== 'ready' ) {
			return;
		}
		const known = knownFilters( filters, defs );
		if ( Object.keys( known ).length !== Object.keys( filters ).length ) {
			setFilters( known );
		}
	}, [ metaStatus, defs, filters, setFilters ] );

	// Search filters from 2 characters (TC-PLAN-007f): one letter changes nothing.
	const searching = activeSearch( search );
	const query = useMemo(
		() => filtersToParams( filters, searching ),
		[ filters, searching ]
	);
	const hasFilters = Object.keys( filters ).length > 0 || searching !== '';

	const chooseView = useCallback(
		( next ) => {
			if ( ! PLAN_VIEWS.includes( next ) || next === view ) {
				return;
			}
			setView( next );
		},
		[ view, setView ]
	);

	// Remember the last view, however it was opened (tab, key, link, Back).
	useEffect( () => {
		if ( view && view !== prefs.last_view ) {
			store.savePrefs( { last_view: view } );
		}
		// Only when the view changes.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ view ] );

	// Keys 1–4 switch views (SCR-PLAN-01 "View tabs").
	useEffect( () => {
		if ( ! shortcutsEnabled ) {
			return undefined;
		}
		const onKey = ( event ) => {
			const index = viewShortcut( event );
			const next = PLAN_VIEWS[ index ];
			if ( next && ( hasTimeline || next !== 'timeline' ) ) {
				event.preventDefault();
				chooseView( next );
			}
		};
		document.addEventListener( 'keydown', onKey );
		return () => document.removeEventListener( 'keydown', onKey );
	}, [ shortcutsEnabled, chooseView, hasTimeline ] );

	// `view=timeline` without the Timeline: Calendar opens instead, with a notice (TC-PLAN-014b).
	useEffect( () => {
		if ( timelineRefused ) {
			toast.show( {
				variant: 'neutral',
				message: __(
					'You don’t have access to Timeline',
					'editorialorbit'
				),
			} );
		}
		// Once, on the first render.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// Enter on a reference in the search opens it (EO-PLAN-032): `TSK-41` → the task page.
	const openTypedRef = useCallback(
		( event ) => {
			const field = event.target;
			if (
				event.key !== 'Enter' ||
				field?.tagName !== 'INPUT' ||
				! field.closest?.( '.eo-filter-bar__search' ) ||
				! parseRef( field.value )
			) {
				return;
			}
			event.preventDefault();
			resolveRef( apiFromBoot(), field.value )
				.then( ( found ) => window.location.assign( found.url ) )
				.catch( ( error ) =>
					toast.show( {
						variant: 'error',
						message: errorMessage(
							error,
							__(
								'No task or campaign matches that.',
								'editorialorbit'
							)
						),
					} )
				);
		},
		[ toast ]
	);

	const clearFilters = useCallback( () => {
		setFilters( {} );
		setSearch( '' );
	}, [ setFilters, setSearch ] );

	// Saved views (SCR-PLAN-09) fill the Views menu slot (saved-views/slot.js).
	const ViewsMenu = useViewsMenu();
	const captureView = useCallback(
		() =>
			capturePlanState( {
				view,
				filters,
				search,
				href: window.location.href,
				prefs: store.getState().prefs,
			} ),
		[ view, filters, search, store ]
	);
	const applyView = useCallback(
		( viewType, state, id ) =>
			applyPlanState( { viewType, state, id, store } ),
		[ store ]
	);

	const onTaskCreated = useCallback(
		( task ) =>
			toast.show( {
				variant: 'success',
				message: __( 'Task created', 'editorialorbit' ),
				action: task?.page_url
					? {
							label: __( 'Open', 'editorialorbit' ),
							onAction: () =>
								window.location.assign( task.page_url ),
					  }
					: undefined,
			} ),
		[ toast ]
	);

	const closeCreate = ( open ) => {
		setCreating( open );
		if ( ! open ) {
			const url = new URL( window.location.href );
			if ( url.searchParams.has( 'new' ) ) {
				url.searchParams.delete( 'new' );
				window.history.replaceState(
					window.history.state,
					'',
					url.toString()
				);
			}
		}
	};

	const viewProps = {
		store,
		query,
		filters,
		search,
		hasFilters,
		clearFilters,
		meta,
		boot,
		canCreate,
		onTaskCreated,
	};

	const tabs = PLAN_VIEWS.filter(
		( id ) => id !== 'timeline' || hasTimeline
	);

	return (
		<div className="eo-plan">
			<PageHeader
				title={ __( 'Plan', 'editorialorbit' ) }
				icon={ IconPlan }
				description={ __(
					'Everything your team is working on, by date, status or campaign.',
					'editorialorbit'
				) }
				primaryAction={
					canCreate ? (
						<Button
							variant="primary"
							icon={ IconPlus }
							onClick={ () => setCreating( true ) }
						>
							{ __( 'New task', 'editorialorbit' ) }
						</Button>
					) : undefined
				}
			/>
			<Tabs selectedId={ view } onSelect={ chooseView }>
				<div className="eo-plan__toolbar">
					<TabList
						aria-label={ __( 'Plan views', 'editorialorbit' ) }
					>
						{ tabs.map( ( id ) => (
							<Tab key={ id } id={ id }>
								{ VIEW_ICONS[ id ] &&
									createElement( VIEW_ICONS[ id ], {
										size: 15,
										strokeWidth: 1.75,
										'aria-hidden': true,
									} ) }
								{ labels[ id ] }
							</Tab>
						) ) }
					</TabList>
					{ ViewsMenu && (
						<ViewsMenu
							view={ view }
							filters={ filters }
							search={ search }
							defs={ defs }
							meta={ meta }
							boot={ boot }
							initialSearch={ INITIAL_SEARCH }
							capture={ captureView }
							apply={ applyView }
						/>
					) }
				</div>
				<FilterBar
					className="eo-plan__filters"
					aria-label={ __( 'Filter tasks', 'editorialorbit' ) }
					filters={ defs }
					value={ filters }
					onChange={ setFilters }
					search={ search }
					onSearchChange={ setSearch }
					searchPlaceholder={ __( 'Search tasks', 'editorialorbit' ) }
					onKeyDown={ openTypedRef }
					panel
				/>
				{ tabs.map( ( id ) => {
					const View = viewComponent( id );
					return (
						<TabPanel
							key={ id }
							tabId={ id }
							className="eo-plan__view"
						>
							{ id === view && View && (
								<Suspense fallback={ <ViewLoading /> }>
									<View { ...viewProps } />
								</Suspense>
							) }
						</TabPanel>
					);
				} ) }
			</Tabs>
			{ canCreate && (
				<QuickCreateDialog
					open={ creating }
					onOpenChange={ closeCreate }
					store={ store }
					onCreated={ onTaskCreated }
				/>
			) }
		</div>
	);
}
