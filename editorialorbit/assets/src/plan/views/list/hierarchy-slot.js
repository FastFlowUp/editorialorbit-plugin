/**
 * The List's "Show campaign hierarchy" slot (SCR-PLAN-03, EO-PLAN-026). Campaign hierarchy is
 * The Plan page only leaves this slot, and the `campaign-hierarchy` bundle fills it:
 *
 *   window.editorialOrbit.plan.registerListHierarchy( def );
 *
 * The bundle may load before or after the Plan bundle: a def set on
 * `window.editorialOrbit.plan.listHierarchy` before load is taken too. Without it (or with
 * "Campaigns, timeline, saved views" off) nothing registers and the toggle doesn't show.
 *
 * The def (ListHierarchyDef):
 *   load( api )        → Promise of the campaign tree (`GET /campaigns?tree=1`).
 *   rows( tasks, campaigns, { hasFilters } ) → `{ rows, campaigns }`: top-level rows and the
 *                       number of campaign rows. A grouping row carries `hierarchy`
 *                       (`{ key, label, count, campaignId }`) and `children` (tasks, then
 *                       sub-campaign rows); every other row is a task from `GET /tasks`.
 *   Cell               Component `{ columnId, row, dates }` drawing a grouping row's cells.
 */
import { useEffect, useState } from '@wordpress/element';

/**
 * @typedef {Object} ListHierarchyDef
 * @property {Function}                      load Loads the campaign tree.
 * @property {Function}                      rows Builds the rows.
 * @property {import('react').ComponentType} Cell Draws grouping rows.
 */

let registered = null;
const listeners = new Set();

/**
 * Whether a value is a usable def.
 *
 * @param {*} def Value.
 * @return {boolean} Usable.
 */
function usable( def ) {
	return (
		!! def &&
		typeof def.load === 'function' &&
		typeof def.rows === 'function' &&
		typeof def.Cell === 'function'
	);
}

/**
 * Fill the slot.
 *
 * @param {ListHierarchyDef|null} def The hierarchy, or null to empty the slot.
 */
export function registerListHierarchy( def ) {
	registered = usable( def ) ? def : null;
	listeners.forEach( ( listener ) => listener( registered ) );
}

/**
 * The registered hierarchy, kept current when its bundle registers after the page mounted.
 *
 * @return {ListHierarchyDef|null} Def.
 */
export function useListHierarchy() {
	const [ def, setDef ] = useState( () => registered );
	useEffect( () => {
		const listener = ( next ) => setDef( next );
		listeners.add( listener );
		if ( registered !== def ) {
			listener( registered );
		}
		return () => listeners.delete( listener );
		// Subscribe once.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
	return def;
}

/**
 * Put `registerListHierarchy` on `window.editorialOrbit.plan` and take a def set before load.
 */
export function exposeListHierarchySlot() {
	const root = ( window.editorialOrbit = window.editorialOrbit || {} );
	const queued = root.plan?.listHierarchy;
	root.plan = { ...( root.plan || {} ), registerListHierarchy };
	if ( queued ) {
		registerListHierarchy( queued );
	}
}
