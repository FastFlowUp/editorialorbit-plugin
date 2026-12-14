/*
 * The Write tab's soft edit lock (M1-T80, EO-WF-024 AC4).
 *
 * @covers TC-WF-024d (unit part) the heartbeat (`POST …/content/lock`) runs at once and every
 *         30 s; when someone else holds the lock the hook names them and is read-only; Take
 *         over sends `take_over`; losing the lock says who took it; leaving releases it.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, renderHook } from '@testing-library/react';
import {
	HEARTBEAT_MS,
	nextLockState,
	otherHolder,
	useEditLock,
} from '../useEditLock';

const ana = { id: 2, name: 'Ana Reyes' };
const me = { id: 1, name: 'Admin' };
const empty = {
	holder: null,
	others: [],
	lostTo: null,
	mine: false,
	version: null,
};

describe( 'otherHolder', () => {
	it( 'is the holder only when it is someone else', () => {
		expect( otherHolder( null, 1 ) ).toBeNull();
		expect( otherHolder( { user: me }, 1 ) ).toBeNull();
		expect( otherHolder( { user: ana }, 1 ) ).toEqual( ana );
	} );
} );

describe( 'nextLockState', () => {
	it( 'holds the lock when the answer names me', () => {
		const next = nextLockState(
			empty,
			{ editing: { user: me }, others: [ ana ], version: 3 },
			1
		);
		expect( next ).toMatchObject( {
			holder: null,
			mine: true,
			lostTo: null,
			version: 3,
		} );
		expect( next.others ).toEqual( [ ana ] );
	} );

	it( 'names who took over after I had it', () => {
		const mine = { ...empty, mine: true };
		const next = nextLockState(
			mine,
			{ editing: { user: ana }, others: [ ana ], version: 4 },
			1
		);
		expect( next.holder ).toEqual( ana );
		expect( next.lostTo ).toEqual( ana );
	} );

	it( 'is a plain "is editing" when I never had it', () => {
		const next = nextLockState(
			empty,
			{ editing: { user: ana }, others: [ ana ], version: 4 },
			1
		);
		expect( next.lostTo ).toBeNull();
	} );
} );

function fakeLockApi( holderFor ) {
	const api = jest.fn( async ( path, options = {} ) => {
		if ( options.method === 'DELETE' ) {
			return { released: true };
		}
		const holder = holderFor( options.data );
		return {
			editing: { user: holder, at: '2026-12-04T10:00:00Z' },
			others: holder.id === 1 ? [] : [ holder ],
			version: 7,
		};
	} );
	return api;
}

const content = { version: 7, can_edit: true, editing: null };

describe( 'useEditLock', () => {
	beforeEach( () => jest.useFakeTimers() );
	afterEach( () => jest.useRealTimers() );

	it( 'sends a heartbeat at once and every 30 s, and is free when I hold it', async () => {
		const api = fakeLockApi( () => me );
		const { result } = renderHook( () =>
			useEditLock( { taskId: 9, content, enabled: true, api, userId: 1 } )
		);
		await act( async () => {} );
		expect( api ).toHaveBeenCalledTimes( 1 );
		expect( api.mock.calls[ 0 ][ 0 ] ).toBe( '/tasks/9/content/lock' );
		expect( result.current.readOnly ).toBe( false );

		await act( async () => {
			jest.advanceTimersByTime( HEARTBEAT_MS );
		} );
		expect( api ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'is read-only and names the holder when someone else edits', async () => {
		const api = fakeLockApi( () => ana );
		const { result } = renderHook( () =>
			useEditLock( { taskId: 9, content, enabled: true, api, userId: 1 } )
		);
		await act( async () => {} );
		expect( result.current.readOnly ).toBe( true );
		expect( result.current.holder ).toEqual( ana );
		expect( result.current.lostTo ).toBeNull();
	} );

	it( 'starts read-only from GET /content before the first answer', () => {
		const api = jest.fn( () => new Promise( () => {} ) );
		const { result } = renderHook( () =>
			useEditLock( {
				taskId: 9,
				content: { ...content, editing: { user: ana } },
				enabled: true,
				api,
				userId: 1,
			} )
		);
		expect( result.current.readOnly ).toBe( true );
	} );

	it( 'takes over with take_over, and says who took it back', async () => {
		let holder = ana;
		const api = fakeLockApi( ( data ) => {
			if ( data?.take_over ) {
				holder = me;
			}
			return holder;
		} );
		const { result } = renderHook( () =>
			useEditLock( { taskId: 9, content, enabled: true, api, userId: 1 } )
		);
		await act( async () => {} );
		expect( result.current.readOnly ).toBe( true );

		await act( async () => {
			await result.current.takeOver();
		} );
		expect(
			api.mock.calls.some(
				( [ , options ] ) => options?.data?.take_over === true
			)
		).toBe( true );
		expect( result.current.readOnly ).toBe( false );

		holder = ana;
		await act( async () => {
			jest.advanceTimersByTime( HEARTBEAT_MS );
		} );
		expect( result.current.readOnly ).toBe( true );
		expect( result.current.lostTo ).toEqual( ana );
	} );

	it( 'never beats without edit rights, and releases when it unmounts', async () => {
		const api = fakeLockApi( () => me );
		const view = renderHook(
			( { enabled } ) =>
				useEditLock( { taskId: 9, content, enabled, api, userId: 1 } ),
			{ initialProps: { enabled: false } }
		);
		await act( async () => {} );
		expect( api ).not.toHaveBeenCalled();

		view.rerender( { enabled: true } );
		await act( async () => {} );
		expect( api ).toHaveBeenCalledTimes( 1 );

		view.unmount();
		expect( api.mock.calls.pop()[ 1 ].method ).toBe( 'DELETE' );
	} );

	it( 'keeps the state when a heartbeat fails', async () => {
		let fail = false;
		const api = jest.fn( async () => {
			if ( fail ) {
				throw { code: 'fetch_error' };
			}
			return { editing: { user: ana }, others: [ ana ], version: 7 };
		} );
		const { result } = renderHook( () =>
			useEditLock( { taskId: 9, content, enabled: true, api, userId: 1 } )
		);
		await act( async () => {} );
		fail = true;
		await act( async () => {
			jest.advanceTimersByTime( HEARTBEAT_MS );
		} );
		expect( result.current.holder ).toEqual( ana );
	} );
} );
