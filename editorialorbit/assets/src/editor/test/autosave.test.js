/*
 * Autosave (M1-T79, EO-WF-024 AC3 and AC4) with fake timers and a fake PUT.
 *
 * @covers TC-WF-024b (unit part) a save goes out 2 s after typing stops, or at once on
 *         Ctrl/Cmd+S, with `expected_version`; the state ends "saved".
 * @covers TC-WF-024c (unit part) offline: the draft stays on this device, the state is
 *         offline, and it saves when the browser is back online.
 * @covers TC-WF-024e (unit part) `409 eorb_conflict`: nothing more is saved and the text is
 *         kept until the person chooses; "Keep my version" saves on the newer version.
 * @covers TC-WF-029 (unit part) the SEO panel's fields go out with the next save.
 */
import {
	MAX_FAILURES,
	SAVE_DELAY,
	createAutosaver,
	draftStore,
} from '../autosave';

const doc = ( text ) => ( {
	type: 'doc',
	content: [ { type: 'paragraph', content: [ { type: 'text', text } ] } ],
} );

function memoryStorage() {
	const map = new Map();
	return {
		getItem: ( key ) => ( map.has( key ) ? map.get( key ) : null ),
		setItem: ( key, value ) => map.set( key, String( value ) ),
		removeItem: ( key ) => map.delete( key ),
		map,
	};
}

function setup( { save, online = true, validate } = {} ) {
	const storage = memoryStorage();
	const draft = draftStore( 9, 1, storage );
	const states = [];
	const listeners = {};
	const win = {
		addEventListener: ( type, fn ) => ( listeners[ type ] = fn ),
		removeEventListener: () => {},
	};
	const state = { online };
	const saver = createAutosaver( {
		version: 7,
		save,
		draft,
		validate,
		onStatus: ( status ) => states.push( status ),
		isOnline: () => state.online,
		win,
	} );
	return { saver, draft, storage, states, listeners, state };
}

/** Let pending promise callbacks run. */
const flushPromises = async () => {
	for ( let index = 0; index < 5; index++ ) {
		await Promise.resolve();
	}
};

beforeEach( () => jest.useFakeTimers() );
afterEach( () => jest.useRealTimers() );

describe( 'createAutosaver', () => {
	it( 'saves 2 seconds after the last change, with expected_version', async () => {
		const save = jest
			.fn()
			.mockResolvedValue( { version: 8, sync_state: 'ok' } );
		const { saver, draft } = setup( { save } );

		saver.change( doc( 'H' ) );
		expect( draft.read().doc ).toEqual( doc( 'H' ) );
		expect( saver.status().state ).toBe( 'saving' );
		jest.advanceTimersByTime( SAVE_DELAY - 100 );
		saver.change( doc( 'He' ) );
		jest.advanceTimersByTime( SAVE_DELAY - 100 );
		expect( save ).not.toHaveBeenCalled();

		jest.advanceTimersByTime( 100 );
		await flushPromises();
		expect( save ).toHaveBeenCalledTimes( 1 );
		expect( save ).toHaveBeenCalledWith( {
			doc: doc( 'He' ),
			expected_version: 7,
		} );
		expect( saver.status() ).toMatchObject( {
			state: 'saved',
			dirty: false,
			version: 8,
			syncState: 'ok',
		} );
		// Saved: the device copy is gone.
		expect( draft.read() ).toBeNull();
	} );

	it( 'saves at once on saveNow (Ctrl/Cmd+S) and uses the new version next time', async () => {
		const save = jest
			.fn()
			.mockResolvedValueOnce( { version: 8 } )
			.mockResolvedValueOnce( { version: 9 } );
		const { saver } = setup( { save } );

		saver.change( doc( 'A' ) );
		await saver.saveNow();
		expect( save ).toHaveBeenCalledTimes( 1 );

		saver.change( doc( 'AB' ) );
		await saver.saveNow();
		expect( save ).toHaveBeenLastCalledWith( {
			doc: doc( 'AB' ),
			expected_version: 8,
		} );
		expect( saver.status().version ).toBe( 9 );
	} );

	it( 'saves edits made during a save right after it', async () => {
		let finish;
		const save = jest
			.fn()
			.mockImplementationOnce(
				() => new Promise( ( resolve ) => ( finish = resolve ) )
			)
			.mockResolvedValueOnce( { version: 9 } );
		const { saver } = setup( { save } );

		saver.change( doc( 'A' ) );
		const first = saver.saveNow();
		saver.change( doc( 'AB' ) );
		const second = saver.saveNow();
		finish( { version: 8 } );
		await first;
		await second;
		expect( save ).toHaveBeenCalledTimes( 2 );
		expect( save.mock.calls[ 1 ][ 0 ] ).toEqual( {
			doc: doc( 'AB' ),
			expected_version: 8,
		} );
		expect( saver.status() ).toMatchObject( {
			state: 'saved',
			dirty: false,
		} );
	} );

	it( 'keeps the draft offline and saves when back online', async () => {
		const save = jest
			.fn()
			.mockRejectedValueOnce( { code: 'fetch_error', message: 'Failed' } )
			.mockResolvedValueOnce( { version: 8 } );
		const { saver, draft, listeners, state } = setup( {
			save,
			online: false,
		} );

		saver.change( doc( 'Offline text' ) );
		await saver.saveNow();
		expect( saver.status().state ).toBe( 'offline' );
		expect( draft.read().doc ).toEqual( doc( 'Offline text' ) );

		state.online = true;
		listeners.online();
		await flushPromises();
		expect( save ).toHaveBeenCalledTimes( 2 );
		expect( saver.status().state ).toBe( 'saved' );
		expect( draft.read() ).toBeNull();
	} );

	it( 'retries other failures and gives up after 3 until Try again', async () => {
		const save = jest.fn().mockRejectedValue( {
			code: 'internal_error',
			data: { status: 500 },
		} );
		const { saver, draft } = setup( { save } );

		saver.change( doc( 'X' ) );
		await saver.saveNow();
		expect( saver.status().state ).toBe( 'retrying' );
		for ( let attempt = 1; attempt < MAX_FAILURES; attempt++ ) {
			jest.advanceTimersByTime( 30000 );
			await flushPromises();
		}
		expect( save ).toHaveBeenCalledTimes( MAX_FAILURES );
		expect( saver.status().state ).toBe( 'error' );
		jest.advanceTimersByTime( 60000 );
		await flushPromises();
		expect( save ).toHaveBeenCalledTimes( MAX_FAILURES );
		expect( draft.read().doc ).toEqual( doc( 'X' ) );

		save.mockResolvedValueOnce( { version: 8 } );
		await saver.retry();
		expect( saver.status().state ).toBe( 'saved' );
	} );

	it( 'stops on 409 eorb_conflict, keeps the text, and saves over on "Keep my version"', async () => {
		const save = jest
			.fn()
			.mockRejectedValueOnce( {
				code: 'eorb_conflict',
				data: { status: 409, version: 11 },
			} )
			.mockResolvedValueOnce( { version: 12 } );
		const { saver, draft } = setup( { save } );

		saver.change( doc( 'Mine' ) );
		await saver.saveNow();
		expect( saver.status() ).toMatchObject( {
			state: 'conflict',
			conflictVersion: 11,
			dirty: true,
		} );

		// More typing is kept but not sent.
		saver.change( doc( 'Mine, more' ) );
		jest.advanceTimersByTime( SAVE_DELAY * 3 );
		await flushPromises();
		expect( save ).toHaveBeenCalledTimes( 1 );
		expect( draft.read().doc ).toEqual( doc( 'Mine, more' ) );

		await saver.keepMine();
		expect( save ).toHaveBeenLastCalledWith( {
			doc: doc( 'Mine, more' ),
			expected_version: 11,
		} );
		expect( saver.status() ).toMatchObject( {
			state: 'saved',
			version: 12,
		} );
	} );

	it( '"Load their version" starts again from the server and drops the device copy', () => {
		const save = jest.fn();
		const { saver, draft } = setup( { save } );
		saver.change( doc( 'Mine' ) );
		saver.reset( 11 );
		expect( saver.status() ).toMatchObject( {
			state: 'saved',
			dirty: false,
			version: 11,
		} );
		expect( draft.read() ).toBeNull();
		jest.advanceTimersByTime( SAVE_DELAY * 2 );
		expect( save ).not.toHaveBeenCalled();
	} );

	it( 'never sends a doc that fails the schema check', async () => {
		const save = jest.fn();
		const { saver } = setup( {
			save,
			validate: () => ( { ok: false, reason: 'too_large', path: 'doc' } ),
		} );
		saver.change( doc( 'Huge' ) );
		await saver.saveNow();
		expect( save ).not.toHaveBeenCalled();
		expect( saver.status().state ).toBe( 'invalid' );
	} );

	it( 'sends other fields (the SEO panel) with the doc, and keeps them after a failure', async () => {
		const save = jest
			.fn()
			.mockRejectedValueOnce( { code: 'server_error' } )
			.mockResolvedValue( { version: 8, sync_state: 'ok' } );
		const { saver } = setup( { save } );

		saver.changeFields( { seo: { title: 'Search' } }, doc( 'Loaded' ) );
		saver.changeFields( { excerpt: 'Short' }, doc( 'Loaded' ) );
		await saver.saveNow();
		await flushPromises();
		expect( save ).toHaveBeenLastCalledWith( {
			seo: { title: 'Search' },
			excerpt: 'Short',
			doc: doc( 'Loaded' ),
			expected_version: 7,
		} );

		saver.change( doc( 'Typed' ) );
		await saver.retry();
		await flushPromises();
		expect( save ).toHaveBeenLastCalledWith( {
			seo: { title: 'Search' },
			excerpt: 'Short',
			doc: doc( 'Typed' ),
			expected_version: 7,
		} );
		expect( saver.status().state ).toBe( 'saved' );

		saver.change( doc( 'Again' ) );
		await saver.saveNow();
		expect( save.mock.calls[ 2 ][ 0 ] ).toEqual( {
			doc: doc( 'Again' ),
			expected_version: 8,
		} );
	} );

	it( 'keeps drafts per user and task', () => {
		const storage = memoryStorage();
		draftStore( 9, 1, storage ).write( doc( 'A' ), 3 );
		expect( draftStore( 9, 2, storage ).read() ).toBeNull();
		expect( draftStore( 9, 1, storage ).read() ).toMatchObject( {
			doc: doc( 'A' ),
			base_version: 3,
		} );
		expect( draftStore( 9, 1, storage ).key ).toBe( 'eorb_draft_1_9' );
	} );
} );
