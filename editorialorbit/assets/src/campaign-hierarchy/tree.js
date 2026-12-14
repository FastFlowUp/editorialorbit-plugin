/**
 * Campaign hierarchy (M1-T103, EO-PLAN-026): the pure parts of the List's hierarchy rows and
 * the hierarchy drawer, so they can be tested without a page.
 */

/** Key of the row holding tasks without a campaign. */
export const NO_CAMPAIGN = 'none';

/**
 * The grouping row key of a campaign.
 *
 * @param {number} id Campaign ID.
 * @return {string} `c12`.
 */
export function campaignKey( id ) {
	return `c${ id }`;
}

/**
 * The campaign tree for the List: every status, so a task of a completed campaign still sits
 * under it (`GET /campaigns?tree=1`, top-level campaigns with `children`).
 *
 * @param {Function} api REST client.
 * @return {Promise<Array>} Top-level campaigns.
 */
export function loadCampaignTree( api ) {
	return api( '/campaigns', {
		query: { tree: 1, status: 'all', per_page: 500 },
	} );
}

/**
 * Nest the tasks under their campaigns (SCR-PLAN-03 "Show campaign hierarchy").
 *
 * - A task sits under its primary campaign only, so it's counted once.
 * - A campaign row holds its own tasks (in the order they came), then its sub-campaigns; its
 *   count is every task in it and below it.
 * - Campaigns without tasks show while no filter is on, unless they're completed; with a
 *   filter only campaigns holding matching tasks show.
 * - Tasks without a campaign (or whose campaign isn't in the tree) go in a last "No
 *   campaign" row.
 *
 * @param {Array}   tasks                Tasks from `GET /tasks`.
 * @param {Array}   campaigns            Top-level campaigns with `children`.
 * @param {Object}  [options]
 * @param {boolean} [options.hasFilters] Whether filters or search are on.
 * @param {string}  [options.noCampaign] Label of the last row.
 * @return {{rows: Array, campaigns: number}} Top-level rows and the number of campaign rows.
 */
export function hierarchyRows(
	tasks,
	campaigns,
	{ hasFilters = false, noCampaign = 'No campaign' } = {}
) {
	const byCampaign = new Map();
	const known = new Set();
	const collect = ( list ) =>
		( list || [] ).forEach( ( campaign ) => {
			known.add( campaign.id );
			collect( campaign.children );
		} );
	collect( campaigns );

	const loose = [];
	( tasks || [] ).forEach( ( task ) => {
		const id = task?.campaign?.id;
		if ( id && known.has( id ) ) {
			if ( ! byCampaign.has( id ) ) {
				byCampaign.set( id, [] );
			}
			byCampaign.get( id ).push( task );
		} else {
			loose.push( task );
		}
	} );

	let shown = 0;
	const build = ( campaign, depth ) => {
		const subs = ( campaign.children || [] )
			.map( ( child ) => build( child, depth + 1 ) )
			.filter( Boolean );
		const own = byCampaign.get( campaign.id ) || [];
		const count =
			own.length +
			subs.reduce( ( sum, row ) => sum + row.hierarchy.count, 0 );
		const keep =
			count > 0 ||
			subs.length > 0 ||
			( ! hasFilters && campaign.status !== 'completed' );
		if ( ! keep ) {
			return null;
		}
		shown += 1;
		return {
			hierarchy: {
				key: campaignKey( campaign.id ),
				campaignId: campaign.id,
				label: campaign.title || '',
				count,
				depth,
				campaign,
			},
			children: [ ...own, ...subs ],
		};
	};

	const rows = ( campaigns || [] )
		.map( ( campaign ) => build( campaign, 0 ) )
		.filter( Boolean );

	if ( loose.length ) {
		rows.push( {
			hierarchy: {
				key: NO_CAMPAIGN,
				campaignId: null,
				label: noCampaign,
				count: loose.length,
				depth: 0,
				campaign: null,
			},
			children: loose,
		} );
	}

	return { rows, campaigns: shown };
}

/**
 * Every campaign ID in a tree node and below it.
 *
 * @param {Object|null} node Tree node (`{id, children}`).
 * @return {number[]} IDs, top first.
 */
export function treeIds( node ) {
	if ( ! node ) {
		return [];
	}
	return [
		node.id,
		...( node.children || [] ).flatMap( ( child ) => treeIds( child ) ),
	];
}

/**
 * Campaigns in a tree node and below it.
 *
 * @param {Object|null} node Tree node.
 * @return {number} Count, the node included.
 */
export function treeSize( node ) {
	return treeIds( node ).length;
}

/**
 * Orbit UI TreeList items from the drawer's tree.
 *
 * @param {Object|null} node       The root (`include[]=tree`).
 * @param {Function}    [trailing] `( campaign ) => ReactNode` at the row end.
 * @return {Array} TreeList items.
 */
export function treeItems( node, trailing ) {
	if ( ! node ) {
		return [];
	}
	const toItem = ( campaign ) => {
		const children = ( campaign.children || [] ).map( toItem );
		return {
			id: String( campaign.id ),
			label: campaign.title || '',
			href: campaign.page_url,
			count: campaign.child_count > 0 ? campaign.child_count : undefined,
			trailing: trailing ? trailing( campaign ) : undefined,
			children: children.length ? children : undefined,
		};
	};
	return [ toItem( node ) ];
}
