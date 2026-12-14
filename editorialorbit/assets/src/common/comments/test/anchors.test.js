/*
 * What the Write tab and the Comments panel share about comments anchored to text
 * (M1-T81, EO-WF-025).
 *
 * @covers TC-WF-025 (unit part) a comment anchored in the editor is handed to the panel and
 *         its anchor becomes open (highlighted).
 * @covers TC-WF-025b (unit part) the mark IDs in the text are tracked, so a deleted passage
 *         can be told apart.
 * @covers TC-WF-025c (unit part) resolved comments aren't open anchors; reopening makes them
 *         open again.
 */
import {
	anchorIdsOf,
	anchorStore,
	newMarkId,
	openAnchorsOf,
	resetAnchorStores,
} from '../anchors';

const doc = ( ...ids ) => ( {
	type: 'doc',
	content: [
		{
			type: 'paragraph',
			content: ids.map( ( id ) => ( {
				type: 'text',
				text: `text ${ id }`,
				marks: [
					{ type: 'bold' },
					{ type: 'eoComment', attrs: { mark_id: id } },
				],
			} ) ),
		},
		{ type: 'paragraph' },
	],
} );

afterEach( resetAnchorStores );

describe( 'anchors', () => {
	it( 'finds the mark IDs in a doc', () => {
		expect( [ ...anchorIdsOf( doc( 'c_1', 'c_2' ) ) ] ).toEqual( [
			'c_1',
			'c_2',
		] );
		expect( anchorIdsOf( null ).size ).toBe( 0 );
	} );

	it( 'lists open anchors: anchored, not resolved, not deleted', () => {
		const open = openAnchorsOf( [
			{ id: 1, anchor: { mark_id: 'c_1' }, resolved_at: null },
			{
				id: 2,
				anchor: { mark_id: 'c_2' },
				resolved_at: '2026-12-04T10:00:00Z',
			},
			{ id: 3, anchor: null },
			{ id: 4, anchor: { mark_id: 'c_4' }, deleted: true },
		] );
		expect( [ ...open ] ).toEqual( [ [ 'c_1', 1 ] ] );
	} );

	it( 'makes mark IDs the server accepts', () => {
		const ids = new Set( Array.from( { length: 50 }, newMarkId ) );
		expect( ids.size ).toBe( 50 );
		ids.forEach( ( id ) => expect( id ).toMatch( /^c_[a-z0-9]{10}$/ ) );
	} );

	it( 'keeps one store per task and tells listeners what changed', () => {
		const store = anchorStore( 9 );
		expect( anchorStore( '9' ) ).toBe( store );
		expect( anchorStore( 10 ) ).not.toBe( store );

		const events = [];
		const stop = store.subscribe( ( state, event ) =>
			events.push( [ event.type, event.markId ?? null ] )
		);

		store.setPresent( new Set( [ 'c_1' ] ) );
		store.setPresent( new Set( [ 'c_1' ] ) ); // Same: nothing new.
		store.setOpen( new Map( [ [ 'c_1', 5 ] ] ) );
		store.toggle( 'c_1', null ); // Resolved.
		expect( store.getState().open.size ).toBe( 0 );
		store.toggle( 'c_1', 5 ); // Reopened.
		store.focus( 'c_1', 'editor' );
		store.added( { id: 6, anchor: { mark_id: 'c_2' } } );

		expect( events ).toEqual( [
			[ 'present', null ],
			[ 'open', null ],
			[ 'open', null ],
			[ 'open', null ],
			[ 'focus', 'c_1' ],
			[ 'added', 'c_2' ],
		] );
		expect( [ ...store.getState().open ] ).toEqual( [
			[ 'c_1', 5 ],
			[ 'c_2', 6 ],
		] );
		expect( store.getState().active ).toBe( 'c_2' );

		stop();
		store.focus( null, 'panel' );
		expect( events ).toHaveLength( 6 );
	} );
} );
