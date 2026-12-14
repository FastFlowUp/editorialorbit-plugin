/*
 * Folder tree helpers (EO-LIB-001, EO-LIB-002).
 *
 * @covers TC-LIB-001
 * @covers TC-LIB-002
 * @covers TC-LIB-002c
 */
import {
	applyCounts,
	buildTree,
	flattenTree,
	folderPath,
	levelOf,
	normaliseFolder,
	planMove,
	rollUp,
	withDescendants,
} from '../tree';

const flat = [
	{ id: 1, name: 'Campaigns', parent: 0, count: 2, count_with_children: 88 },
	{ id: 3, name: 'Q4 Launch', parent: 1, count: 86, count_with_children: 86 },
	{
		id: 4,
		name: 'Black Friday',
		parent: 1,
		count: 0,
		count_with_children: 0,
	},
	{ id: 2, name: 'brand', parent: 0, count: 5, count_with_children: 5 },
].map( normaliseFolder );

describe( 'buildTree', () => {
	it( 'nests children under parents, sorted by name without case', () => {
		const tree = buildTree( flat );
		expect( tree.map( ( node ) => node.name ) ).toEqual( [
			'brand',
			'Campaigns',
		] );
		const campaigns = tree[ 1 ];
		expect( campaigns.level ).toBe( 1 );
		expect( campaigns.children.map( ( node ) => node.name ) ).toEqual( [
			'Black Friday',
			'Q4 Launch',
		] );
		expect( campaigns.children[ 0 ].level ).toBe( 2 );
	} );

	it( 'puts a folder whose parent is missing at the top', () => {
		const tree = buildTree( [
			normaliseFolder( { id: 9, name: 'Orphan', parent: 77, count: 1 } ),
		] );
		expect( tree ).toHaveLength( 1 );
		expect( tree[ 0 ].level ).toBe( 1 );
	} );

	it( 'survives a cycle', () => {
		const tree = buildTree( [
			normaliseFolder( { id: 1, name: 'A', parent: 2 } ),
			normaliseFolder( { id: 2, name: 'B', parent: 1 } ),
		] );
		expect( tree ).toEqual( [] );
	} );
} );

describe( 'counts', () => {
	it( 'rolls direct counts up to every parent', () => {
		const next = rollUp(
			flat.map( ( folder ) =>
				folder.id === 4 ? { ...folder, count: 10 } : folder
			)
		);
		expect( next.find( ( f ) => f.id === 1 ).count_with_children ).toBe(
			98
		);
		expect( next.find( ( f ) => f.id === 4 ).count_with_children ).toBe(
			10
		);
	} );

	it( 'applies the counts POST /assets/move returns', () => {
		const next = applyCounts( flat, { 3: 80, 4: 6 } );
		expect( next.find( ( f ) => f.id === 3 ).count ).toBe( 80 );
		expect( next.find( ( f ) => f.id === 1 ).count_with_children ).toBe(
			88
		);
		expect( applyCounts( flat, null ) ).toBe( flat );
	} );

	it( 'plans a move between folders and from Unfiled', () => {
		const state = { folders: flat, unfiled: 20, total: 113 };
		const toQ4 = planMove( state, { n: 12, from: 0, to: 3 } );
		expect( toQ4.unfiled ).toBe( 8 );
		expect( toQ4.folders.find( ( f ) => f.id === 3 ).count ).toBe( 98 );
		expect(
			toQ4.folders.find( ( f ) => f.id === 1 ).count_with_children
		).toBe( 100 );
		expect( toQ4.total ).toBe( 113 );

		const back = planMove( state, { n: 2, from: 1, to: 0 } );
		expect( back.unfiled ).toBe( 22 );
		expect( back.folders.find( ( f ) => f.id === 1 ).count ).toBe( 0 );

		// Source unknown: only the target grows until the server answers.
		const unknown = planMove( state, { n: 3, from: null, to: 2 } );
		expect( unknown.unfiled ).toBe( 20 );
		expect( unknown.folders.find( ( f ) => f.id === 2 ).count ).toBe( 8 );
	} );

	it( 'leaves the state alone for a move to the same place', () => {
		const state = { folders: flat, unfiled: 3, total: 10 };
		expect( planMove( state, { n: 4, from: 3, to: 3 } ) ).toBe( state );
		expect( planMove( state, { n: 0, from: 1, to: 3 } ) ).toBe( state );
	} );

	it( 'never counts below zero', () => {
		const state = { folders: flat, unfiled: 1, total: 10 };
		const next = planMove( state, { n: 5, from: 0, to: 4 } );
		expect( next.unfiled ).toBe( 0 );
	} );
} );

describe( 'paths and levels', () => {
	it( 'lists a folder and its descendants', () => {
		expect( withDescendants( flat, 1 ).sort() ).toEqual( [ 1, 3, 4 ] );
		expect( withDescendants( flat, 2 ) ).toEqual( [ 2 ] );
	} );

	it( 'gives levels and display paths', () => {
		expect( levelOf( flat, 3 ) ).toBe( 2 );
		expect( levelOf( flat, 99 ) ).toBe( 0 );
		expect( folderPath( flat, 3 ) ).toBe( 'Campaigns › Q4 Launch' );
	} );

	it( 'flattens the tree in display order for a picker', () => {
		expect(
			flattenTree( flat ).map( ( row ) => [ row.name, row.level ] )
		).toEqual( [
			[ 'brand', 1 ],
			[ 'Campaigns', 1 ],
			[ 'Black Friday', 2 ],
			[ 'Q4 Launch', 2 ],
		] );
	} );
} );
