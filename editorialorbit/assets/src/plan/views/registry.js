/**
 * The Plan views (R43): one lazily loaded component per tab, so a view's code arrives only
 * when someone opens it. Calendar, Board and List are filled by M1-T26, M1-T28 and M1-T29:
 * replace the file the entry points to (keep the default export). Timeline has its own bundle.
 *
 * Every view gets the same props (PlanViewProps):
 *
 *   store        The Plan store (common/stores/plan.js). Fetch with
 *                `useTasks( store, { ...query, start, end } )`; change with
 *                `store.updateTask( id, changes )` (optimistic, rolls back on error).
 *   query        `GET /tasks` parameters for the filters and search (memoised). Add the view's
 *                own (`start`/`end`, `orderby`, `page`…) on top; never drop these.
 *   filters      FilterBar value; `search` the search text.
 *   hasFilters   Whether any filter or search is on (for "No tasks match these filters.").
 *   clearFilters Clears filters and search.
 *   meta         `GET /tasks/filters` (statuses in Settings order, users, campaigns…), or null.
 *   boot         Boot data (`can`, `plan.prefs`, `user`).
 *   canCreate    Whether quick create may show (`eorb_create_tasks`).
 *   onTaskCreated Call with a task after quick create (shows the "Task created" toast).
 *
 * A bundle can add or replace a view before the page mounts:
 *   window.editorialOrbit.plan.registerView( 'timeline', { component: lazy( … ) } );
 *
 * Timeline has no built-in view: its tab shows only once its bundle registers it (EO-PLAN-014,
 * TC-PLAN-014i). The `plan-timeline` bundle loads before this one and registers only for
 * people with `eorb_view_timeline` while "Campaigns, timeline, saved views" is on; a view
 * queued on `window.editorialOrbit.plan.views` before load is taken too.
 */
import { lazy, useEffect, useState } from '@wordpress/element';

/**
 * @typedef {Object} PlanViewDef
 * @property {import('react').ComponentType} component The view (React.lazy is fine).
 */

/** @type {Object<string, PlanViewDef>} */
const views = {
	calendar: {
		component: lazy( () =>
			import( /* webpackChunkName: "plan-calendar" */ './CalendarView' )
		),
	},
	board: {
		component: lazy( () =>
			import( /* webpackChunkName: "plan-board" */ './BoardView' )
		),
	},
	list: {
		component: lazy( () =>
			import( /* webpackChunkName: "plan-list" */ './ListView' )
		),
	},
};

const listeners = new Set();

/**
 * Add or replace a view.
 *
 * @param {string}      id  `calendar`, `board`, `list` or `timeline`.
 * @param {PlanViewDef} def The view.
 */
export function registerView( id, def ) {
	if ( id && def?.component ) {
		views[ id ] = { ...views[ id ], ...def };
		listeners.forEach( ( listener ) => listener() );
	}
}

/**
 * Whether a view is available (Timeline: only once its bundle registered it).
 *
 * @param {string} id View.
 * @return {boolean} Registered.
 */
export function hasView( id ) {
	return !! views[ id ]?.component;
}

/**
 * Re-render when a view is registered after the page mounted.
 *
 * @return {number} A counter that changes on each registration.
 */
export function useViewRegistry() {
	const [ revision, setRevision ] = useState( 0 );
	useEffect( () => {
		const listener = () => setRevision( ( n ) => n + 1 );
		listeners.add( listener );
		return () => listeners.delete( listener );
	}, [] );
	return revision;
}

/**
 * A view's component.
 *
 * @param {string} id View.
 * @return {import('react').ComponentType|null} Component.
 */
export function viewComponent( id ) {
	return views[ id ]?.component || null;
}

/**
 * Expose the registry on `window.editorialOrbit.plan` and take views queued before load.
 */
export function exposeRegistry() {
	const root = ( window.editorialOrbit = window.editorialOrbit || {} );
	const queued = root.plan?.views || {};
	Object.entries( queued ).forEach( ( [ id, def ] ) =>
		registerView( id, def )
	);
	root.plan = { ...( root.plan || {} ), registerView };
}
