/*
 * Plan · List "Show campaign hierarchy" (M1-T103, EO-PLAN-026): the List's side of the hierarchy slot.
 *
 * @covers TC-PLAN-026b (unit part) the toggle only exists once the hierarchy bundle registers; the choice and the open rows are remembered.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, renderHook } from '@testing-library/react';
import {
	expandedState,
	groupKeys,
	hierarchyOn,
	nextExpanded,
	totalText,
} from '../hierarchy';
import {
	exposeListHierarchySlot,
	registerListHierarchy,
	useListHierarchy,
} from '../hierarchy-slot';

const def = {
	load: () => Promise.resolve( [] ),
	rows: () => ( { rows: [], campaigns: 0 } ),
	Cell: () => null,
};

// Q4 (c1) › Launch week (c2); No campaign (none).
const ROWS = [
	{
		hierarchy: { key: 'c1', campaignId: 1 },
		children: [
			{ id: 10 },
			{ hierarchy: { key: 'c2', campaignId: 2 }, children: [] },
		],
	},
	{ hierarchy: { key: 'none', campaignId: null }, children: [ { id: 11 } ] },
];

describe( 'hierarchyOn', () => {
	it( 'is off until registered, follows the URL first, then the saved choice', () => {
		expect( hierarchyOn( false, true, { list_hierarchy: true } ) ).toBe(
			false
		);
		expect( hierarchyOn( true, null, { list_hierarchy: true } ) ).toBe(
			true
		);
		expect( hierarchyOn( true, null, {} ) ).toBe( false );
		expect( hierarchyOn( true, false, { list_hierarchy: true } ) ).toBe(
			false
		);
		expect( hierarchyOn( true, true, { list_hierarchy: false } ) ).toBe(
			true
		);
	} );
} );

describe( 'open rows', () => {
	const keys = groupKeys( ROWS );

	it( 'maps every grouping row to its campaign', () => {
		expect( keys ).toEqual( { c1: 1, c2: 2, none: null } );
		expect( groupKeys( undefined ) ).toEqual( {} );
	} );

	it( 'opens the saved campaigns and the page-only rows', () => {
		expect( expandedState( keys, [ 2, 99 ], { none: true } ) ).toEqual( {
			c2: true,
			none: true,
		} );
		expect( expandedState( keys, [], {} ) ).toEqual( {} );
	} );

	it( 'saves campaign IDs, keeps saved ones hidden by filters, and keeps No campaign for the page', () => {
		expect(
			nextExpanded( keys, [ 2, 99 ], { c1: true, none: true } )
		).toEqual( { ids: [ 99, 1 ], pageOnly: { none: true } } );
		expect( nextExpanded( keys, [ 1, 2 ], { c2: false } ) ).toEqual( {
			ids: [],
			pageOnly: {},
		} );
	} );
} );

describe( 'the slot', () => {
	afterEach( () => {
		act( () => registerListHierarchy( null ) );
		delete window.editorialOrbit;
	} );

	it( 'takes a def queued before the Plan bundle and ignores unusable ones', () => {
		window.editorialOrbit = { plan: { listHierarchy: def } };
		exposeListHierarchySlot();
		expect( typeof window.editorialOrbit.plan.registerListHierarchy ).toBe(
			'function'
		);
		const { result } = renderHook( () => useListHierarchy() );
		expect( result.current ).toBe( def );

		act( () => registerListHierarchy( { load: () => {} } ) );
		expect( result.current ).toBe( null );
	} );

	it( 'updates a mounted List when the hierarchy registers later', () => {
		const { result } = renderHook( () => useListHierarchy() );
		expect( result.current ).toBe( null );
		act( () => registerListHierarchy( def ) );
		expect( result.current ).toBe( def );
	} );
} );

describe( 'totalText', () => {
	it( 'says how many tasks, and in how many campaigns with hierarchy rows', () => {
		expect( totalText( 48, null ) ).toBe( '48 tasks' );
		expect( totalText( 1, null ) ).toBe( '1 task' );
		expect( totalText( 48, 4 ) ).toBe( '48 tasks in 4 campaigns' );
		expect( totalText( 2, 1 ) ).toBe( '2 tasks in 1 campaign' );
	} );
} );
