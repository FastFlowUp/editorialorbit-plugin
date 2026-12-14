/*
 * Write tab helpers (M1-T79, SCR-WF-05).
 *
 * @covers TC-WF-024c (unit part) offline shows as "Offline" in the toolbar; a kept draft is
 *         reopened when the server hasn't changed since.
 * @covers TC-WF-024e (unit part) a draft older than the server's version is never picked for
 *         the person; a conflict shows as an error state.
 * @covers TC-WF-024f (unit part) no edit rights, or a detached post, makes the canvas read-only.
 */
import {
	draftChoice,
	editability,
	sameDoc,
	toolbarSaveState,
	wordsText,
} from '../model';

const doc = ( text ) => ( {
	type: 'doc',
	content: [ { type: 'paragraph', content: [ { type: 'text', text } ] } ],
} );

describe( 'toolbarSaveState', () => {
	it( 'maps the autosave states to the toolbar’s four', () => {
		expect( toolbarSaveState( { state: 'saved', dirty: false } ) ).toBe(
			'saved'
		);
		expect( toolbarSaveState( { state: 'saved', dirty: true } ) ).toBe(
			'saving'
		);
		expect( toolbarSaveState( { state: 'retrying' } ) ).toBe( 'saving' );
		expect( toolbarSaveState( { state: 'offline' } ) ).toBe( 'offline' );
		[ 'error', 'invalid', 'conflict', 'detached' ].forEach( ( state ) =>
			expect( toolbarSaveState( { state } ) ).toBe( 'error' )
		);
	} );
} );

describe( 'draftChoice', () => {
	const content = { version: 7, doc: doc( 'Server' ) };

	it( 'ignores no draft or a draft equal to the server', () => {
		expect( draftChoice( null, content ) ).toBe( 'none' );
		expect(
			draftChoice( { doc: doc( 'Server' ), base_version: 3 }, content )
		).toBe( 'none' );
	} );

	it( 'reopens a draft made on the current version', () => {
		expect(
			draftChoice( { doc: doc( 'Mine' ), base_version: 7 }, content )
		).toBe( 'restore' );
	} );

	it( 'asks when someone saved since the draft', () => {
		expect(
			draftChoice( { doc: doc( 'Mine' ), base_version: 6 }, content )
		).toBe( 'ask' );
	} );

	it( 'compares docs without caring about key order', () => {
		expect(
			sameDoc(
				{ type: 'doc', content: [] },
				{ content: [], type: 'doc' }
			)
		).toBe( true );
	} );
} );

describe( 'editability', () => {
	it( 'is read-only without edit rights, for detached posts and under a lock', () => {
		expect( editability( { can_edit: true } ) ).toEqual( {
			editable: true,
			reason: '',
		} );
		expect( editability( { can_edit: false } ).reason ).toBe(
			'no_permission'
		);
		expect(
			editability( { can_edit: true, detached: { at: 'x' } } ).reason
		).toBe( 'detached' );
		expect(
			editability( { can_edit: true }, { readOnly: true } ).reason
		).toBe( 'locked' );
	} );
} );

describe( 'wordsText', () => {
	it( 'shows words and read time', () => {
		expect( wordsText( 0, 0 ) ).toBe( '0 words' );
		expect( wordsText( 1, 1 ) ).toBe( '1 word · 1 min read' );
		expect( wordsText( 1182, 5 ) ).toBe( '1,182 words · 5 min read' );
	} );
} );
