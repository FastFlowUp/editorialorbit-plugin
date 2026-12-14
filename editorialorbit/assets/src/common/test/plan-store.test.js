/*
 * The Plan store (M1-T11, M1-T25): one copy of each task for every view.
 *
 * @covers TC-PLAN-008d (unit part) a created task shows in the views on screen without a reload.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import { TASK_CREATED_EVENT, createPlanStore, queryKey } from '../stores/plan';

const task = ( id, extra = {} ) => ( {
	id,
	title: `Task ${ id }`,
	status: 'draft',
	updated_at: '2026-12-04T10:00:00Z',
	...extra,
} );

/**
 * A fake client: `list()` answers from `lists`, `api()` from `handler`.
 *
 * @param {Function} handler ( path, options ) => value or throws.
 * @param {Array}    lists   Tasks `list()` returns.
 * @return {Function} Client.
 */
function fakeApi( handler, lists = [] ) {
	const api = jest.fn( async ( path, options ) => handler( path, options ) );
	api.list = jest.fn( async () => ( {
		data: lists,
		total: lists.length,
		totalPages: 1,
		truncated: false,
	} ) );
	return api;
}

describe( 'createPlanStore', () => {
	it( 'keys queries by their parameters in a stable order', () => {
		expect( queryKey( { b: 1, a: [ 'x' ] } ) ).toBe(
			queryKey( { a: [ 'x' ], b: 1 } )
		);
	} );

	it( 'loads a query and keeps tasks by ID', async () => {
		const api = fakeApi( () => null, [ task( 1 ), task( 2 ) ] );
		const store = createPlanStore( { api, listen: false } );
		const result = await store.fetchTasks( { status: [ 'draft' ] } );
		expect( result ).toMatchObject( {
			ids: [ 1, 2 ],
			total: 2,
			status: 'ready',
		} );
		expect( store.getState().tasks[ 2 ].title ).toBe( 'Task 2' );
		expect( api.list ).toHaveBeenCalledWith( '/tasks', {
			query: { status: [ 'draft' ] },
		} );
	} );

	it( 'shows a new task in every query on screen at once and tells the page', async () => {
		const rows = [ task( 1 ) ];
		const api = fakeApi( () => {
			// The server lists the new task first from now on.
			rows.unshift( task( 9 ) );
			return task( 9 );
		}, rows );
		const store = createPlanStore( { api, listen: false } );
		const untrack = store.track( {} );
		await store.fetchTasks( {} );
		const heard = jest.fn();
		window.addEventListener( TASK_CREATED_EVENT, heard );

		const created = await store.createTask( { title: 'Task 9' } );

		expect( created.id ).toBe( 9 );
		expect( api ).toHaveBeenCalledWith( '/tasks', {
			method: 'POST',
			data: { title: 'Task 9' },
		} );
		expect( store.getState().queries[ queryKey( {} ) ].ids[ 0 ] ).toBe( 9 );
		expect( heard ).toHaveBeenCalledTimes( 1 );
		window.removeEventListener( TASK_CREATED_EVENT, heard );
		untrack();
	} );

	it( 'rolls an optimistic change back when the server refuses it', async () => {
		const refusal = {
			code: 'eorb_publish_gate',
			message: 'Needs approval before publishing',
		};
		const api = fakeApi( () => {
			throw refusal;
		}, [ task( 1 ) ] );
		const store = createPlanStore( { api, listen: false } );
		await store.fetchTasks( {} );

		const saving = store.updateTask( 1, { status: 'published' } );
		expect( store.getState().tasks[ 1 ].status ).toBe( 'published' );
		await expect( saving ).rejects.toBe( refusal );
		expect( store.getState().tasks[ 1 ].status ).toBe( 'draft' );
	} );

	it( 'saves Plan preferences and keeps the server answer', async () => {
		const api = fakeApi( () => ( {
			plan: { last_view: 'board', list_columns: [] },
		} ) );
		const store = createPlanStore( {
			api,
			listen: false,
			prefs: { last_view: 'calendar' },
		} );
		const saving = store.savePrefs( { last_view: 'board' } );
		expect( store.getState().prefs.last_view ).toBe( 'board' );
		await saving;
		expect( api ).toHaveBeenCalledWith( '/me/preferences', {
			method: 'PATCH',
			data: { plan: { last_view: 'board' } },
		} );
	} );

	it( 'picks up tasks created by another bundle on the page', () => {
		const store = createPlanStore( { api: fakeApi( () => null ) } );
		store.track( {} );
		window.dispatchEvent(
			new window.CustomEvent( TASK_CREATED_EVENT, {
				detail: { task: task( 5 ) },
			} )
		);
		expect( store.getState().tasks[ 5 ] ).toBeDefined();
	} );
} );
