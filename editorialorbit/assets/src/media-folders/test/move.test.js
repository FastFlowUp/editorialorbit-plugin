/*
 * Optimistic moves (EO-LIB-002).
 *
 * @covers TC-LIB-002
 * @covers TC-LIB-002b
 * @covers TC-LIB-002f
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import { batches, optimisticMove } from '../move';
import { createFolderStore } from '../store';

const folders = [
	{ id: 1, name: 'Campaigns', parent: 0, count: 2, count_with_children: 88 },
	{ id: 3, name: 'Q4 Launch', parent: 1, count: 86, count_with_children: 86 },
];

function holder( initial ) {
	let state = initial;
	return {
		getState: () => state,
		setState: ( next ) => {
			state = next;
		},
	};
}

describe( 'optimisticMove', () => {
	it( 'updates counts at once and keeps them on success', async () => {
		const store = holder( { folders, unfiled: 12, total: 100 } );
		let during;
		const result = await optimisticMove( {
			ids: [ 5, 6, 6, 7 ],
			to: 3,
			from: 0,
			...store,
			request: async ( ids, to ) => {
				during = store.getState();
				expect( ids ).toEqual( [ 5, 6, 7 ] );
				expect( to ).toBe( 3 );
				return { moved: 3, counts: { 3: 89 } };
			},
		} );
		expect( during.unfiled ).toBe( 9 );
		expect( during.folders.find( ( f ) => f.id === 3 ).count ).toBe( 89 );
		expect( result ).toEqual( { ok: true, moved: 3, counts: { 3: 89 } } );
		expect( store.getState().unfiled ).toBe( 9 );
	} );

	it( 'puts counts and tiles back when the request fails', async () => {
		const before = { folders, unfiled: 12, total: 100 };
		const store = holder( before );
		const restore = jest.fn();
		const hide = jest.fn( () => restore );
		const error = { code: 'internal_server_error', data: { status: 500 } };
		const result = await optimisticMove( {
			ids: [ 5, 6 ],
			to: 3,
			from: 1,
			...store,
			hide,
			request: () => Promise.reject( error ),
		} );
		expect( hide ).toHaveBeenCalledWith( [ 5, 6 ] );
		expect( restore ).toHaveBeenCalled();
		expect( store.getState() ).toBe( before );
		expect( result ).toEqual( { ok: false, moved: 0, error } );
	} );

	it( 'does nothing without files', async () => {
		const request = jest.fn();
		const result = await optimisticMove( {
			ids: [],
			to: 3,
			getState: () => ( {} ),
			setState: jest.fn(),
			request,
		} );
		expect( request ).not.toHaveBeenCalled();
		expect( result.moved ).toBe( 0 );
	} );
} );

describe( 'batches', () => {
	it( 'splits at 500 files per request', () => {
		const ids = Array.from( { length: 1001 }, ( _, i ) => i + 1 );
		expect( batches( ids ).map( ( batch ) => batch.length ) ).toEqual( [
			500, 500, 1,
		] );
	} );
} );

describe( 'folder store', () => {
	const headers = new Map( [
		[ 'X-EO-Total-Files', '120' ],
		[ 'X-EO-Unfiled', '30' ],
	] );
	const client = Object.assign( jest.fn(), {
		list: jest.fn( async () => ( {
			data: folders,
			headers: { get: ( key ) => headers.get( key ) },
		} ) ),
	} );

	it( 'loads folders with the total and Unfiled counts', async () => {
		const store = createFolderStore( client );
		await store.load();
		expect( store.getState() ).toMatchObject( {
			status: 'ready',
			total: 120,
			unfiled: 30,
		} );
		expect( store.getState().folders ).toHaveLength( 2 );
	} );

	it( 'moves in batches and applies the returned counts', async () => {
		const store = createFolderStore( client );
		await store.load();
		client.mockResolvedValue( { moved: 2, counts: { 3: 88 } } );
		const result = await store.move( [ 4, 5 ], 3 );
		expect( client ).toHaveBeenCalledWith( '/assets/move', {
			method: 'POST',
			data: { ids: [ 4, 5 ], folder_id: 3 },
		} );
		expect( result.moved ).toBe( 2 );
		expect( result.counts ).toEqual( { 3: 88 } );
		// Unfiled isn't in the counts: the list is read again.
		expect( client.list ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'adds a created folder and renames in place', async () => {
		const store = createFolderStore( client );
		await store.load();
		client.mockResolvedValueOnce( {
			id: 8,
			name: 'Screenshots',
			parent: 1,
			count: 0,
		} );
		await store.create( 'Screenshots', 1 );
		expect( store.getState().folders.map( ( f ) => f.id ) ).toContain( 8 );
		client.mockResolvedValueOnce( { id: 8, name: 'Shots', parent: 1 } );
		await store.rename( 8, 'Shots' );
		expect(
			store.getState().folders.find( ( f ) => f.id === 8 ).name
		).toBe( 'Shots' );
	} );
} );
