/**
 * Saved view helpers (SCR-PLAN-09, EO-PLAN-015): menu groups, labels and the notice for
 * filters a view had that are gone. Pure functions, unit tested in test/saved-views.test.js.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Longest name (EO-PLAN-015). */
export const NAME_MAX = 80;

/**
 * Layout names as the tabs show them.
 *
 * @return {Object<string, string>} Layout → label.
 */
export function layoutLabels() {
	return {
		calendar: __( 'Calendar', 'editorialorbit' ),
		board: __( 'Board', 'editorialorbit' ),
		list: __( 'List', 'editorialorbit' ),
		timeline: __( 'Timeline', 'editorialorbit' ),
	};
}

/**
 * Sort views by name (locale-aware) for display.
 *
 * @param {Array} views Views.
 * @return {Array} Sorted copy.
 */
function byName( views ) {
	return [ ...views ].sort( ( a, b ) =>
		String( a.name ).localeCompare( String( b.name ), undefined, {
			sensitivity: 'base',
		} )
	);
}

/**
 * The menu's groups: pinned first, then team views (shared), then the user's own
 * (SCR-PLAN-09 "Pinned views first, then team views, then mine"). Each view shows once.
 *
 * @param {Array} views `GET /saved-views`.
 * @return {{pinned: Array, team: Array, mine: Array}} Groups.
 */
export function groupViews( views = [] ) {
	const pinned = byName( views.filter( ( view ) => view.pinned ) );
	const rest = views.filter( ( view ) => ! view.pinned );
	return {
		pinned,
		team: byName( rest.filter( ( view ) => view.is_shared ) ),
		mine: byName(
			rest.filter( ( view ) => ! view.is_shared && view.is_owner )
		),
	};
}

/**
 * "Who sees it" for one view.
 *
 * @param {Object} view  View.
 * @param {Array}  roles `{slug, name}` roles that can open Plan.
 * @return {string} "Only me", "Editors, Authors and 2 people", "Shared by Maya Chen".
 */
export function audienceLabel( view, roles = [] ) {
	if ( ! view.is_owner ) {
		return sprintf(
			/* translators: %s: name of the person who shared the view. */
			__( 'Shared by %s', 'editorialorbit' ),
			view.owner?.name || __( 'a teammate', 'editorialorbit' )
		);
	}
	if ( ! view.is_shared ) {
		return __( 'Only me', 'editorialorbit' );
	}
	const names = ( view.shared_roles || [] ).map(
		( slug ) => roles.find( ( role ) => role.slug === slug )?.name || slug
	);
	const people = ( view.shared_users || [] ).length;
	if ( people ) {
		names.push(
			sprintf(
				/* translators: %d: number of people. */
				_n( '%d person', '%d people', people, 'editorialorbit' ),
				people
			)
		);
	}
	return names.join( ', ' );
}

/**
 * The trigger label: "View: All tasks" or "View: Q4 launch".
 *
 * @param {Object|null} current Selected view.
 * @return {string} Label.
 */
export function triggerLabel( current ) {
	return current
		? sprintf(
				/* translators: %s: saved view name. */
				__( 'View: %s', 'editorialorbit' ),
				current.name
		  )
		: __( 'View: All tasks', 'editorialorbit' );
}

/**
 * Filters a view can't use any more: values the server dropped (`dropped_filters[]`) and
 * whole filters this site no longer offers (a module off, a label type deleted).
 *
 * @param {Object} view View.
 * @param {Array}  defs FilterBar definitions (`{id}`).
 * @return {{count: number, unknownIds: string[], state: Object}} What's dropped and the state without the unknown filters.
 */
export function usableState( view, defs = [] ) {
	const state = { ...( view.state || {} ) };
	const filters = { ...( state.filters || {} ) };
	const known = new Set( defs.map( ( def ) => def.id ) );
	const unknownIds = defs.length
		? Object.keys( filters ).filter( ( id ) => ! known.has( id ) )
		: [];
	unknownIds.forEach( ( id ) => delete filters[ id ] );
	state.filters = filters;
	return {
		count: ( view.dropped_filters || [] ).length + unknownIds.length,
		unknownIds,
		state,
	};
}

/**
 * The notice when a view is opened without some of its filters (EO-PLAN-015 AC4).
 *
 * @param {number} count Values or filters left out.
 * @return {string} Notice, '' for none.
 */
export function droppedNotice( count ) {
	if ( ! count ) {
		return '';
	}
	return sprintf(
		/* translators: %d: number of filter values. */
		_n(
			'%d filter in this view no longer exists, so it was left out.',
			'%d filters in this view no longer exist, so they were left out.',
			count,
			'editorialorbit'
		),
		count
	);
}

/**
 * Check a name; '' when fine.
 *
 * @param {string} name Name.
 * @return {string} Error.
 */
export function nameError( name ) {
	const trimmed = String( name || '' ).trim();
	if ( ! trimmed ) {
		return __( 'Give the view a name.', 'editorialorbit' );
	}
	if ( trimmed.length > NAME_MAX ) {
		return sprintf(
			/* translators: %d: maximum number of characters. */
			__( 'Use %d characters or fewer.', 'editorialorbit' ),
			NAME_MAX
		);
	}
	return '';
}

/**
 * Whether the screen still shows a saved view as saved (same layout, filters and search),
 * for the "edited" mark.
 *
 * @param {Object} view     Saved view.
 * @param {Object} captured `{view_type, state}` of the screen.
 * @return {boolean} Unchanged.
 */
export function matchesScreen( view, captured ) {
	if ( ! view || ! captured || view.view_type !== captured.view_type ) {
		return false;
	}
	const canon = ( value ) =>
		JSON.stringify( value ?? null, ( key, item ) =>
			item && typeof item === 'object' && ! Array.isArray( item )
				? Object.keys( item )
						.sort()
						.reduce( ( out, k ) => {
							out[ k ] = item[ k ];
							return out;
						}, {} )
				: item
		);
	return (
		canon( view.state?.filters || {} ) ===
			canon( captured.state?.filters || {} ) &&
		( view.state?.search || '' ) === ( captured.state?.search || '' )
	);
}
