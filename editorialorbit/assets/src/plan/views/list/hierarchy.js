/**
 * "Show campaign hierarchy" in the List (SCR-PLAN-03, EO-PLAN-026): the state the free List
 * keeps around the def (hierarchy-slot.js).
 *
 * - On or off: `&hierarchy=1` in the URL wins; otherwise the user's saved choice
 *   (`eorb_plan_prefs.list_hierarchy`). Turning it on or off saves the choice.
 * - Open campaign rows are saved per user too (`list_expanded`, campaign IDs); the
 *   "No campaign" row stays open or shut for this page only.
 * - With hierarchy on, the List asks for up to HIERARCHY_LIMIT tasks at once (no pages): the
 *   rows nest them under their campaigns, so paging would split campaigns.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/** Tasks fetched at once with hierarchy on (the `GET /tasks` maximum). */
export const HIERARCHY_LIMIT = 500;

/**
 * "48 tasks", or "48 tasks in 4 campaigns" with hierarchy rows.
 *
 * @param {number}      total     Tasks.
 * @param {number|null} campaigns Campaign rows, or null without hierarchy.
 * @return {string} Text.
 */
export function totalText( total, campaigns ) {
	const tasks = sprintf(
		/* translators: %d: number of tasks. */
		_n( '%d task', '%d tasks', total, 'editorialorbit' ),
		total
	);
	if ( campaigns === null || campaigns === undefined ) {
		return tasks;
	}
	return sprintf(
		/* translators: 1: "48 tasks", 2: "4 campaigns". */
		__( '%1$s in %2$s', 'editorialorbit' ),
		tasks,
		sprintf(
			/* translators: %d: number of campaigns. */
			_n( '%d campaign', '%d campaigns', campaigns, 'editorialorbit' ),
			campaigns
		)
	);
}

/**
 * Whether hierarchy rows show.
 *
 * @param {boolean}      available The hierarchy bundle registered.
 * @param {boolean|null} fromUrl   `hierarchy` in the URL (null when absent).
 * @param {Object}       prefs     Plan preferences.
 * @return {boolean} On.
 */
export function hierarchyOn( available, fromUrl, prefs ) {
	if ( ! available ) {
		return false;
	}
	return fromUrl ?? !! prefs?.list_hierarchy;
}

/**
 * Grouping row key → campaign ID, for every grouping row in the tree.
 *
 * @param {Array} rows Rows from the def.
 * @return {Object<string, number|null>} Map.
 */
export function groupKeys( rows ) {
	const out = {};
	const walk = ( list ) =>
		( list || [] ).forEach( ( row ) => {
			if ( row?.hierarchy ) {
				out[ row.hierarchy.key ] = row.hierarchy.campaignId ?? null;
				walk( row.children );
			}
		} );
	walk( rows );
	return out;
}

/**
 * DataTable `expanded` from the saved campaign IDs (and the page-only rows).
 *
 * @param {Object<string, number|null>} keys     Grouping row key → campaign ID.
 * @param {number[]}                    saved    Saved open campaign IDs.
 * @param {Object<string, boolean>}     pageOnly Open rows without a campaign.
 * @return {Object<string, boolean>} Expanded state.
 */
export function expandedState( keys, saved, pageOnly = {} ) {
	const open = new Set( ( saved || [] ).map( Number ) );
	const out = {};
	Object.entries( keys ).forEach( ( [ key, id ] ) => {
		if ( id ? open.has( id ) : pageOnly[ key ] ) {
			out[ key ] = true;
		}
	} );
	return out;
}

/**
 * What to save after the open rows changed: saved IDs whose rows aren't on screen stay
 * (a filter may hide them for now), on-screen ones follow the new state.
 *
 * @param {Object<string, number|null>} keys  Grouping row key → campaign ID.
 * @param {number[]}                    saved Saved open campaign IDs.
 * @param {Object<string, boolean>}     next  New expanded state.
 * @return {{ids: number[], pageOnly: Object<string, boolean>}} Campaign IDs to save, and the rest.
 */
export function nextExpanded( keys, saved, next ) {
	const shown = new Set( Object.values( keys ).filter( ( id ) => id ) );
	const ids = ( saved || [] )
		.map( Number )
		.filter( ( id ) => ! shown.has( id ) );
	const pageOnly = {};
	Object.entries( next || {} ).forEach( ( [ key, open ] ) => {
		if ( ! open || ! ( key in keys ) ) {
			return;
		}
		if ( keys[ key ] ) {
			ids.push( keys[ key ] );
		} else {
			pageOnly[ key ] = true;
		}
	} );
	return { ids: [ ...new Set( ids ) ].slice( -500 ), pageOnly };
}

/**
 * The campaign tree from the def, loaded while hierarchy is on.
 *
 * @param {Object|null} def     The registered def.
 * @param {Function}    api     REST client.
 * @param {boolean}     enabled Hierarchy on.
 * @return {{campaigns: Array|null, failed: boolean, reload: Function}} Tree (null while loading).
 */
export function useHierarchyCampaigns( def, api, enabled ) {
	const [ campaigns, setCampaigns ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const [ version, setVersion ] = useState( 0 );

	useEffect( () => {
		if ( ! enabled || ! def ) {
			return undefined;
		}
		let live = true;
		setFailed( false );
		Promise.resolve()
			.then( () => def.load( api ) )
			.then( ( tree ) => {
				if ( live ) {
					setCampaigns( Array.isArray( tree ) ? tree : [] );
				}
			} )
			.catch( () => {
				if ( live ) {
					setFailed( true );
				}
			} );
		return () => {
			live = false;
		};
	}, [ def, api, enabled, version ] );

	const reload = useCallback(
		() => setVersion( ( value ) => value + 1 ),
		[]
	);

	return useMemo(
		() => ( { campaigns, failed, reload } ),
		[ campaigns, failed, reload ]
	);
}
