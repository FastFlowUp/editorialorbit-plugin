/**
 * Pure helpers for Settings › Activity log (SCR-CORE-03): the filters ⇄ URL ⇄ REST query,
 * date ranges, day groups and the parts of each event sentence.
 */

/** Date-range presets of the "When" filter, in days (today counts as one). */
export const RANGE_DAYS = Object.freeze( {
	today: 1,
	'7d': 7,
	'30d': 30,
	'90d': 90,
	'365d': 365,
} );

/** The default range (SCR-CORE-03: `range=7d`). */
export const DEFAULT_RANGE = '7d';

/** URL keys that hold lists (comma-separated) and the filter they fill. */
const LIST_KEYS = Object.freeze( {
	user: 'people',
	type: 'type',
	workflow: 'workflow',
	campaign: 'campaign',
} );

/**
 * `YYYY-MM-DD` of a day `offset` days from `day`.
 *
 * @param {string} day    `YYYY-MM-DD`.
 * @param {number} offset Days to add (negative for earlier).
 * @return {string} The day.
 */
export function addDays( day, offset ) {
	const [ year, month, date ] = String( day )
		.split( '-' )
		.map( ( part ) => parseInt( part, 10 ) );
	const value = new Date( Date.UTC( year, month - 1, date + offset ) );
	return value.toISOString().slice( 0, 10 );
}

/**
 * The first and last day of a preset range, ending today (site time).
 *
 * @param {string} range Preset key (`7d`); unknown keys mean no limit.
 * @param {string} today `YYYY-MM-DD`.
 * @return {{from?: string, to?: string}} Days.
 */
export function rangeDates( range, today ) {
	const days = RANGE_DAYS[ range ];
	if ( ! days || ! today ) {
		return {};
	}
	return { from: addDays( today, 1 - days ), to: today };
}

/**
 * The screen state from the URL: `range`, `from`, `to`, `user`, `type`, `workflow`,
 * `campaign` (comma lists) and `q`. With no range and no dates, the range is the default.
 *
 * @param {string} search `window.location.search`.
 * @return {{filters: Object, search: string}} FilterBar value and search text.
 */
export function stateFromSearch( search ) {
	const params = new URLSearchParams( search || '' );
	const filters = {};

	const from = params.get( 'from' ) || '';
	const to = params.get( 'to' ) || '';
	if ( isDay( from ) || isDay( to ) ) {
		filters.dates = {
			...( isDay( from ) ? { from } : {} ),
			...( isDay( to ) ? { to } : {} ),
		};
	}

	const range = params.get( 'range' );
	if ( range !== null ) {
		if ( RANGE_DAYS[ range ] ) {
			filters.when = range;
		}
	} else if ( ! filters.dates ) {
		filters.when = DEFAULT_RANGE;
	}

	for ( const [ key, id ] of Object.entries( LIST_KEYS ) ) {
		const list = ( params.get( key ) || '' )
			.split( ',' )
			.map( ( item ) => item.trim() )
			.filter( Boolean );
		if ( list.length ) {
			filters[ id ] = list;
		}
	}

	if ( params.get( 'agent' ) === '1' ) {
		filters.agent = true;
	}

	return { filters, search: params.get( 'q' ) || '' };
}

/**
 * Write the state into a URL, keeping its other parameters (`page`, `tab`).
 *
 * @param {string} href    Current URL.
 * @param {Object} filters FilterBar value.
 * @param {string} search  Search text.
 * @return {string} The new URL.
 */
export function urlWithState( href, filters, search ) {
	const url = new URL( href );
	for ( const key of [
		'range',
		'from',
		'to',
		...Object.keys( LIST_KEYS ),
		'agent',
		'q',
	] ) {
		url.searchParams.delete( key );
	}

	// An explicit empty range keeps "all time" from falling back to the default.
	url.searchParams.set( 'range', filters.when || '' );
	if ( filters.dates?.from ) {
		url.searchParams.set( 'from', filters.dates.from );
	}
	if ( filters.dates?.to ) {
		url.searchParams.set( 'to', filters.dates.to );
	}
	for ( const [ key, id ] of Object.entries( LIST_KEYS ) ) {
		if ( Array.isArray( filters[ id ] ) && filters[ id ].length ) {
			url.searchParams.set( key, filters[ id ].join( ',' ) );
		}
	}
	if ( filters.agent === true ) {
		url.searchParams.set( 'agent', '1' );
	}
	if ( search ) {
		url.searchParams.set( 'q', search );
	}
	return url.toString();
}

/**
 * The REST query for `GET /activity-log` and `POST /activity-log/export`. Chosen dates win
 * over the "When" preset.
 *
 * @param {Object} filters FilterBar value.
 * @param {string} search  Search text.
 * @param {string} today   `YYYY-MM-DD`, site time.
 * @return {Object} Query parameters.
 */
export function queryFromState( filters, search, today ) {
	const dates =
		filters.dates && ( filters.dates.from || filters.dates.to )
			? filters.dates
			: rangeDates( filters.when, today );

	const query = {};
	if ( dates.from ) {
		query.from = dates.from;
	}
	if ( dates.to ) {
		query.to = dates.to;
	}
	const ints = ( list ) =>
		( Array.isArray( list ) ? list : [] )
			.map( ( item ) => parseInt( item, 10 ) )
			.filter( ( item ) => Number.isFinite( item ) && item >= 0 );

	const people = ints( filters.people );
	if ( people.length ) {
		query.user = people;
	}
	if ( Array.isArray( filters.type ) && filters.type.length ) {
		query.type = [ ...filters.type ];
	}
	const workflows = ints( filters.workflow ).filter( ( id ) => id > 0 );
	if ( workflows.length ) {
		query.workflow = workflows;
	}
	const campaigns = ints( filters.campaign ).filter( ( id ) => id > 0 );
	if ( campaigns.length ) {
		query.campaign = campaigns;
	}
	// "By agent": only changes made through an AI agent (EO-AGT-009).
	if ( filters.agent === true ) {
		query.source = [ 'agent' ];
	}
	const text = String( search || '' ).trim();
	if ( text ) {
		query.q = text.slice( 0, 100 );
	}
	return query;
}

/**
 * Whether the filters differ from a fresh screen (the default range and no search).
 *
 * @param {Object} filters FilterBar value.
 * @param {string} search  Search text.
 * @return {boolean} Whether something is narrowed beyond the default.
 */
export function isFiltered( filters, search ) {
	const keys = Object.keys( filters || {} ).filter(
		( key ) => ! ( key === 'when' && filters.when === DEFAULT_RANGE )
	);
	return keys.length > 0 || Boolean( String( search || '' ).trim() );
}

/**
 * Entries grouped by day, in their order (newest first).
 *
 * @param {Array<Object>} entries Entries with `created_at`.
 * @param {Function}      dayOf   ISO time → `YYYY-MM-DD` in site time.
 * @return {Array<{day: string, entries: Array<Object>}>} Groups.
 */
export function groupByDay( entries, dayOf ) {
	const groups = [];
	for ( const entry of entries || [] ) {
		const day = dayOf( entry.created_at );
		const last = groups[ groups.length - 1 ];
		if ( last && last.day === day ) {
			last.entries.push( entry );
		} else {
			groups.push( { day, entries: [ entry ] } );
		}
	}
	return groups;
}

/**
 * The parts of one event sentence: what happened, on what, and why (for "without approval").
 *
 * @param {Object} entry An entry from `GET /activity-log`.
 * @return {{label: string, object: ({title: string, ref: string, url?: string}|null), reason: string}} Parts.
 */
export function eventParts( entry ) {
	let object = null;
	if ( entry?.task ) {
		object = {
			title: entry.task.title,
			ref: entry.task.ref,
			url: entry.task.url,
		};
	} else if ( entry?.campaign ) {
		object = { title: entry.campaign.title, ref: entry.campaign.ref };
	}

	const reason =
		entry?.meta && typeof entry.meta.reason === 'string'
			? entry.meta.reason
			: '';

	return { label: String( entry?.label || '' ), object, reason };
}

/**
 * The name to show for who made the change.
 *
 * @param {Object} actor `{id, name, avatar}` or `{label}`.
 * @return {string} Name.
 */
export function actorName( actor ) {
	return String( actor?.name || actor?.label || '' );
}

/**
 * A before or after value as short text for the details row.
 *
 * @param {any} value Stored value.
 * @return {string} Text; empty when there is nothing to show.
 */
export function valueText( value ) {
	if ( value === null || value === undefined || value === '' ) {
		return '';
	}
	if ( typeof value === 'string' || typeof value === 'number' ) {
		return String( value );
	}
	if ( typeof value === 'boolean' ) {
		return value ? 'true' : 'false';
	}
	try {
		return JSON.stringify( value );
	} catch {
		return '';
	}
}

/**
 * @param {string} value Text.
 * @return {boolean} Whether it is `YYYY-MM-DD`.
 */
function isDay( value ) {
	return /^\d{4}-\d{2}-\d{2}$/.test( String( value || '' ) );
}
