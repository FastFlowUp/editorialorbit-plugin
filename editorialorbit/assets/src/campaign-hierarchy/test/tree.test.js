/*
 * Campaign hierarchy (M1-T103, EO-PLAN-026): List rows and the drawer's tree.
 *
 * @covers TC-PLAN-026  (unit part) the drawer's tree: every level open, child counts, health at the row end, links.
 * @covers TC-PLAN-026b (unit part) parent rows with task counts, sub-campaigns and tasks nested, each task once.
 */
import {
	NO_CAMPAIGN,
	campaignKey,
	hierarchyRows,
	loadCampaignTree,
	treeIds,
	treeItems,
	treeSize,
} from '../tree';

const campaign = ( id, props = {} ) => ( {
	id,
	title: `Campaign ${ id }`,
	status: 'active',
	child_count: ( props.children || [] ).length,
	page_url: `admin.php?page=eorb-campaigns&campaign=${ id }`,
	children: [],
	...props,
} );

const task = ( id, campaignId ) => ( {
	id,
	title: `Task ${ id }`,
	campaign: campaignId
		? { id: campaignId, title: `Campaign ${ campaignId }` }
		: null,
} );

// Q4 (1) › Launch week (2) › Webinars (3); Brand (4) on its own; Old (5) completed.
const TREE = [
	campaign( 1, {
		title: 'Q4 Product Launch',
		children: [
			campaign( 2, {
				title: 'Launch week',
				children: [ campaign( 3, { title: 'Webinars' } ) ],
			} ),
		],
	} ),
	campaign( 4, { title: 'Brand' } ),
	campaign( 5, { title: 'Old', status: 'completed' } ),
];

const keys = ( rows ) =>
	rows.map( ( row ) => ( row.hierarchy ? row.hierarchy.key : row.id ) );

describe( 'hierarchyRows', () => {
	it( 'nests tasks under their campaigns with counts across every level', () => {
		const tasks = [
			task( 10, 1 ),
			task( 11, 2 ),
			task( 12, 3 ),
			task( 13, 3 ),
			task( 14, null ),
		];
		const { rows, campaigns } = hierarchyRows( tasks, TREE );

		// Completed campaigns without tasks are left out; the rest stay without filters.
		expect( keys( rows ) ).toEqual( [ 'c1', 'c4', NO_CAMPAIGN ] );
		expect( campaigns ).toBe( 4 );

		const q4 = rows[ 0 ];
		expect( q4.hierarchy ).toMatchObject( {
			key: 'c1',
			campaignId: 1,
			label: 'Q4 Product Launch',
			count: 4,
			depth: 0,
		} );
		// Own tasks first, then sub-campaigns.
		expect( keys( q4.children ) ).toEqual( [ 10, 'c2' ] );
		const week = q4.children[ 1 ];
		expect( week.hierarchy.count ).toBe( 3 );
		expect( keys( week.children ) ).toEqual( [ 11, 'c3' ] );
		expect( keys( week.children[ 1 ].children ) ).toEqual( [ 12, 13 ] );

		expect( rows[ 1 ].hierarchy.count ).toBe( 0 );
		expect( rows[ 1 ].children ).toEqual( [] );

		expect( rows[ 2 ].hierarchy ).toMatchObject( {
			key: NO_CAMPAIGN,
			campaignId: null,
			label: 'No campaign',
			count: 1,
		} );
		expect( keys( rows[ 2 ].children ) ).toEqual( [ 14 ] );
	} );

	it( 'shows only campaigns holding matching tasks while filters are on', () => {
		const { rows, campaigns } = hierarchyRows( [ task( 12, 3 ) ], TREE, {
			hasFilters: true,
			noCampaign: 'Sin campaña',
		} );
		expect( keys( rows ) ).toEqual( [ 'c1' ] );
		expect( campaigns ).toBe( 3 );
		expect( rows[ 0 ].hierarchy.count ).toBe( 1 );
		expect( keys( rows[ 0 ].children ) ).toEqual( [ 'c2' ] );
	} );

	it( 'keeps a completed campaign with tasks, and puts tasks of unknown campaigns in No campaign', () => {
		const { rows } = hierarchyRows(
			[ task( 20, 5 ), task( 21, 99 ) ],
			TREE,
			{ hasFilters: true, noCampaign: 'No campaign' }
		);
		expect( keys( rows ) ).toEqual( [ 'c5', NO_CAMPAIGN ] );
		expect( keys( rows[ 1 ].children ) ).toEqual( [ 21 ] );
	} );

	it( 'copes with nothing loaded', () => {
		expect( hierarchyRows( [], [] ) ).toEqual( { rows: [], campaigns: 0 } );
		expect( hierarchyRows( null, null ) ).toEqual( {
			rows: [],
			campaigns: 0,
		} );
		expect( campaignKey( 7 ) ).toBe( 'c7' );
	} );
} );

describe( 'the drawer tree', () => {
	it( 'lists every campaign, top first, and makes TreeList items', () => {
		const root = TREE[ 0 ];
		expect( treeIds( root ) ).toEqual( [ 1, 2, 3 ] );
		expect( treeSize( root ) ).toBe( 3 );
		expect( treeIds( null ) ).toEqual( [] );

		const items = treeItems( root, ( node ) => `health of ${ node.id }` );
		expect( items ).toHaveLength( 1 );
		expect( items[ 0 ] ).toMatchObject( {
			id: '1',
			label: 'Q4 Product Launch',
			href: 'admin.php?page=eorb-campaigns&campaign=1',
			count: 1,
			trailing: 'health of 1',
		} );
		const leaf = items[ 0 ].children[ 0 ].children[ 0 ];
		expect( leaf ).toMatchObject( { id: '3', label: 'Webinars' } );
		expect( leaf.count ).toBeUndefined();
		expect( leaf.children ).toBeUndefined();
		expect( treeItems( null ) ).toEqual( [] );
	} );

	it( 'loads the List tree with every status', async () => {
		const api = jest.fn().mockResolvedValue( TREE );
		await expect( loadCampaignTree( api ) ).resolves.toBe( TREE );
		expect( api ).toHaveBeenCalledWith( '/campaigns', {
			query: { tree: 1, status: 'all', per_page: 500 },
		} );
	} );
} );
