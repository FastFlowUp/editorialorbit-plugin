/**
 * The List view's own URL state (SCR-PLAN-03, EO-PLAN-005): sort and page live next to the
 * Plan filters, so a sorted, paged list can be bookmarked and reloaded.
 *
 * URL: `…&view=list&orderby=planned_at&order=desc&paged=2&per_page=100`. `page` is taken by
 * wp-admin (`page=eorb-plan`), hence `paged`, as on WordPress list screens.
 * `&hierarchy=1` shows campaign hierarchy rows (EO-PLAN-026); without it the user's saved
 * choice applies.
 */

/** Rows per page offered (SCR-PLAN-03 "Pagination"). */
export const PER_PAGE_OPTIONS = [ 25, 50, 100 ];

/** Rows per page by default (EO-PLAN-005). */
export const DEFAULT_PER_PAGE = 50;

/** `orderby` values of `GET /tasks` (rest-api.md §3). */
export const ORDERBY = [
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

const KEYS = [ 'orderby', 'order', 'paged', 'per_page', 'hierarchy' ];

/**
 * Read the list state from a query string; unknown values fall back to the defaults.
 *
 * @param {string} search `location.search`.
 * @return {{orderby: string, order: string, paged: number, perPage: number, hierarchy: boolean|null}} State; `orderby` is '' for the server's default order; `hierarchy` is null when the URL doesn't say.
 */
export function readListUrl( search ) {
	const params = new URLSearchParams( search );
	const orderby = params.get( 'orderby' ) || '';
	const order = params.get( 'order' ) === 'desc' ? 'desc' : 'asc';
	const paged = parseInt( params.get( 'paged' ) || '1', 10 );
	const perPage = parseInt( params.get( 'per_page' ) || '', 10 );
	const hierarchy = params.get( 'hierarchy' );
	return {
		orderby: ORDERBY.includes( orderby ) ? orderby : '',
		order,
		paged: Number.isFinite( paged ) && paged > 0 ? paged : 1,
		perPage: PER_PAGE_OPTIONS.includes( perPage )
			? perPage
			: DEFAULT_PER_PAGE,
		hierarchy: { 1: true, 0: false }[ hierarchy ] ?? null,
	};
}

/**
 * Write the list state into a URL, keeping every other parameter. Defaults are left out.
 *
 * @param {string}   href              Current URL.
 * @param {Object}   state             The state.
 * @param {string}   state.orderby     `orderby` ('' for the default order).
 * @param {string}   state.order       `asc` or `desc`.
 * @param {number}   state.paged       Page.
 * @param {number}   state.perPage     Rows per page.
 * @param {?boolean} [state.hierarchy] Campaign hierarchy rows on (`hierarchy=1`); otherwise left out.
 * @return {string} New URL.
 */
export function writeListUrl(
	href,
	{ orderby, order, paged, perPage, hierarchy }
) {
	const url = new URL( href );
	KEYS.forEach( ( key ) => url.searchParams.delete( key ) );
	if ( orderby ) {
		url.searchParams.set( 'orderby', orderby );
		url.searchParams.set( 'order', order === 'desc' ? 'desc' : 'asc' );
	}
	if ( paged > 1 ) {
		url.searchParams.set( 'paged', String( paged ) );
	}
	if ( perPage && perPage !== DEFAULT_PER_PAGE ) {
		url.searchParams.set( 'per_page', String( perPage ) );
	}
	if ( hierarchy === true ) {
		url.searchParams.set( 'hierarchy', '1' );
	}
	return url.toString();
}

/**
 * DataTable `sorting` from the list state.
 *
 * @param {string}                 orderby  `orderby` ('' for none).
 * @param {string}                 order    `asc` or `desc`.
 * @param {Object<string, string>} sortKeys Column ID → `orderby`.
 * @return {Array<{id: string, desc: boolean}>} Sorting state.
 */
export function toSorting( orderby, order, sortKeys ) {
	const id = Object.keys( sortKeys ).find(
		( column ) => sortKeys[ column ] === orderby
	);
	return id ? [ { id, desc: order === 'desc' } ] : [];
}

/**
 * `{orderby, order}` from a DataTable sorting state.
 *
 * @param {Array<{id: string, desc: boolean}>} sorting  Sorting state.
 * @param {Object<string, string>}             sortKeys Column ID → `orderby`.
 * @return {{orderby: string, order: string}} Sort.
 */
export function fromSorting( sorting, sortKeys ) {
	const first = sorting?.[ 0 ];
	const orderby = first ? sortKeys[ first.id ] || '' : '';
	return {
		orderby,
		order: orderby && first.desc ? 'desc' : 'asc',
	};
}

/**
 * "1–50 of 120": the first and last row shown.
 *
 * @param {number} paged   Page (from 1).
 * @param {number} perPage Rows per page.
 * @param {number} total   Rows in all.
 * @return {{from: number, to: number, pages: number}} Range and page count.
 */
export function pageRange( paged, perPage, total ) {
	const pages = Math.max( 1, Math.ceil( total / perPage ) );
	if ( total <= 0 ) {
		return { from: 0, to: 0, pages };
	}
	const page = Math.min( Math.max( 1, paged ), pages );
	const from = ( page - 1 ) * perPage + 1;
	return { from, to: Math.min( total, page * perPage ), pages };
}
