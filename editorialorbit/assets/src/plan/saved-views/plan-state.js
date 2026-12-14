/**
 * What a saved view stores and how it is put back (EO-PLAN-015, data-model.md §3.12):
 *
 *   state = { filters, search?, sort?: {orderby, order}, zoom?, mode?, lanes?, per_page?, columns? }
 *
 * `filters` uses the Plan filter IDs and FilterBar values (the `f[…]` URL keys, plan-filters.js).
 * The layout's own choices come from the URL each view keeps (Calendar `mode` and `range`,
 * Board `lanes`, List `orderby`, `order`, `per_page`) and from the Plan preferences
 * (`list_columns`, `timeline_zoom`). Putting a view back writes all of them to the URL (and the
 * preferences); the views pick the URL up on `popstate`.
 */
import { PLAN_VIEWS, writePlanUrl } from '../../common/plan-filters';

/** Layout parameters the views keep in the URL; a saved view replaces them all. */
export const LAYOUT_PARAMS = [
	'mode',
	'range',
	'lanes',
	'orderby',
	'order',
	'per_page',
	'paged',
];

/**
 * The saved view parameter (IA: `eorb-plan&saved={id}`). Core lists `saved` in
 * `wp_removable_query_args()`; the plugin takes it off that list on the Plan page (R153).
 */
export const SAVED_PARAM = 'saved';

const SORTS = [
	'title',
	'status',
	'post_type',
	'assignee',
	'step',
	'planned_at',
	'due_at',
	'campaign',
	'updated_at',
];

/**
 * The saved view ID in a query string, or 0.
 *
 * @param {string} search `location.search`.
 * @return {number} ID.
 */
export function savedIdIn( search ) {
	const id = parseInt(
		new URLSearchParams( search ).get( SAVED_PARAM ) || '',
		10
	);
	return Number.isFinite( id ) && id > 0 ? id : 0;
}

/**
 * The view and state to save for what's on screen.
 *
 * @param {Object} args
 * @param {string} args.view    Layout.
 * @param {Object} args.filters FilterBar value.
 * @param {string} args.search  Search text.
 * @param {string} args.href    Current URL.
 * @param {Object} [args.prefs] Plan preferences.
 * @return {{view_type: string, state: Object}} What `POST /saved-views` takes.
 */
export function capturePlanState( {
	view,
	filters,
	search,
	href,
	prefs = {},
} ) {
	const params = new URL( href ).searchParams;
	const state = { filters: { ...( filters || {} ) } };
	if ( search && search.trim() ) {
		state.search = search.trim();
	}
	if ( view === 'calendar' ) {
		if ( [ 'planning', 'scheduled' ].includes( params.get( 'mode' ) ) ) {
			state.mode = params.get( 'mode' );
		}
		if ( [ 'month', 'week' ].includes( params.get( 'range' ) ) ) {
			state.zoom = params.get( 'range' );
		}
	} else if ( view === 'board' ) {
		const lanes = params.get( 'lanes' );
		if ( lanes && /^[a-z0-9_:-]{1,40}$/i.test( lanes ) ) {
			state.lanes = lanes;
		}
	} else if ( view === 'list' ) {
		const orderby = params.get( 'orderby' );
		if ( SORTS.includes( orderby ) ) {
			state.sort = {
				orderby,
				order: params.get( 'order' ) === 'desc' ? 'desc' : 'asc',
			};
		}
		const perPage = parseInt( params.get( 'per_page' ) || '', 10 );
		if ( [ 25, 50, 100 ].includes( perPage ) ) {
			state.per_page = perPage;
		}
		if (
			Array.isArray( prefs.list_columns ) &&
			prefs.list_columns.length
		) {
			state.columns = [ ...prefs.list_columns ];
		}
	} else if ( view === 'timeline' ) {
		if (
			[ 'day', 'week', 'month', 'quarter' ].includes(
				prefs.timeline_zoom
			)
		) {
			state.zoom = prefs.timeline_zoom;
		}
	}
	return {
		view_type: PLAN_VIEWS.includes( view ) ? view : 'list',
		state,
	};
}

/**
 * The URL (and preference changes) that show a saved view; with no ID, all tasks in the
 * current layout.
 *
 * @param {string}        href      Current URL.
 * @param {string}        viewType  Layout.
 * @param {Object}        state     Saved state.
 * @param {number|string} [savedId] Saved view ID.
 * @return {{href: string, prefs: Object}} New URL and preferences to save (may be empty).
 */
export function planStateTarget( href, viewType, state = {}, savedId = 0 ) {
	const url = new URL( href );
	[ ...LAYOUT_PARAMS, SAVED_PARAM ].forEach( ( name ) =>
		url.searchParams.delete( name )
	);
	const filters =
		state.filters && typeof state.filters === 'object' ? state.filters : {};
	const next = new URL(
		writePlanUrl( url.toString(), {
			view: PLAN_VIEWS.includes( viewType ) ? viewType : 'list',
			filters,
			search: typeof state.search === 'string' ? state.search : '',
		} )
	);
	const prefs = {};
	if ( viewType === 'calendar' ) {
		if ( state.mode ) {
			next.searchParams.set( 'mode', state.mode );
		}
		if ( state.zoom === 'month' || state.zoom === 'week' ) {
			next.searchParams.set( 'range', state.zoom );
		}
	} else if ( viewType === 'board' && state.lanes ) {
		next.searchParams.set( 'lanes', state.lanes );
	} else if ( viewType === 'list' ) {
		if ( state.sort?.orderby ) {
			next.searchParams.set( 'orderby', state.sort.orderby );
			next.searchParams.set(
				'order',
				state.sort.order === 'desc' ? 'desc' : 'asc'
			);
		}
		if ( state.per_page ) {
			next.searchParams.set( 'per_page', String( state.per_page ) );
		}
		if ( Array.isArray( state.columns ) && state.columns.length ) {
			prefs.list_columns = state.columns;
		}
	} else if ( viewType === 'timeline' && state.zoom ) {
		prefs.timeline_zoom = state.zoom;
	}
	if ( savedId ) {
		next.searchParams.set( SAVED_PARAM, String( savedId ) );
	}
	return { href: next.toString(), prefs };
}

/**
 * Show a saved view: a new history entry (Back returns to the previous one), the preferences
 * it carries, then `popstate` so the Plan shell and the views read the URL again.
 *
 * @param {Object}        args
 * @param {string}        args.viewType Layout.
 * @param {Object}        args.state    Saved state.
 * @param {number|string} [args.id]     Saved view ID.
 * @param {Object}        [args.store]  Plan store (for `savePrefs`).
 */
export function applyPlanState( { viewType, state, id, store } ) {
	const target = planStateTarget( window.location.href, viewType, state, id );
	if ( store && Object.keys( target.prefs ).length ) {
		store.savePrefs( target.prefs );
	}
	if ( target.href !== window.location.href ) {
		window.history.pushState( window.history.state, '', target.href );
	}
	window.dispatchEvent( new window.PopStateEvent( 'popstate' ) );
}
