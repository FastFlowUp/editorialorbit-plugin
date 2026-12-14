/**
 * The Views menu slot of the Plan page (SCR-PLAN-09). Saved views have their own bundle (EO-PLAN-015): the
 * Plan page only leaves this slot, and the `saved-views` bundle fills it:
 *
 *   window.editorialOrbit.plan.registerViewsMenu( SavedViewsMenu );
 *
 * The bundle may load before or after the Plan bundle: a menu set on
 * `window.editorialOrbit.plan.viewsMenu` before load is taken too. Without it (or with
 * "Campaigns, timeline, saved views" off) nothing registers and no menu shows.
 *
 * The component gets ViewsMenuProps:
 *   view, filters, search  The Plan state now.
 *   defs                   FilterBar definitions (filters the site still offers).
 *   meta                   `GET /tasks/filters` (users…), or null.
 *   boot                   Boot data.
 *   initialSearch          `location.search` as the page opened (before the Plan rewrote it).
 *   capture()              → `{view_type, state}` of what's on screen (plan-state.js).
 *   apply( view_type, state, savedId ) Shows a saved view (or, with no ID, all tasks).
 */
import { useEffect, useState } from '@wordpress/element';

/** The query string the page opened with (`&view=saved`, `&saved=5`). */
export const INITIAL_SEARCH =
	typeof window === 'undefined' ? '' : window.location.search;

let registered = null;
const listeners = new Set();

/**
 * Fill the slot.
 *
 * @param {import('react').ComponentType|null} component The menu, or null to empty it.
 */
export function registerViewsMenu( component ) {
	registered = typeof component === 'function' ? component : null;
	listeners.forEach( ( listener ) => listener( registered ) );
}

/**
 * The registered menu, kept current when its bundle registers after the page mounted.
 *
 * @return {import('react').ComponentType|null} Component.
 */
export function useViewsMenu() {
	const [ component, setComponent ] = useState( () => registered );
	useEffect( () => {
		const listener = ( next ) => setComponent( () => next );
		listeners.add( listener );
		if ( registered !== component ) {
			listener( registered );
		}
		return () => listeners.delete( listener );
		// Subscribe once.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
	return component;
}

/**
 * Put `registerViewsMenu` on `window.editorialOrbit.plan` and take a menu set before load.
 */
export function exposeViewsMenuSlot() {
	const root = ( window.editorialOrbit = window.editorialOrbit || {} );
	const queued = root.plan?.viewsMenu;
	root.plan = { ...( root.plan || {} ), registerViewsMenu };
	if ( typeof queued === 'function' ) {
		registerViewsMenu( queued );
	}
}
