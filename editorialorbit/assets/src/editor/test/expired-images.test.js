/*
 * Expired images in the EditorialOrbit editor (EO-LIB-005 AC3, EO-LIB-010): a real editor in
 * jsdom; the media frame is a stub with attachment models like `wp.media.attachment()`.
 *
 * @covers TC-LIB-010 (unit part) an expired image in the Write tab carries the red "Expired" badge.
 * @covers TC-LIB-005e (unit part) the attachment JSON's `eorb_expiry` gives the warning date.
 */
import { Editor } from '@tiptap/core';
import { createExtensions } from '../extensions';
import { ExpiredImages, imageIds, setExpiredImages } from '../expired-images';
import { fetchExpiry } from '../media';

const doc = {
	type: 'doc',
	content: [
		{ type: 'paragraph', content: [ { type: 'text', text: 'Intro' } ] },
		{ type: 'image', attrs: { src: 'https://example.com/a.jpg', id: 12 } },
		{ type: 'image', attrs: { src: 'https://example.com/b.jpg', id: 13 } },
		{ type: 'image', attrs: { src: 'https://example.com/c.jpg' } },
	],
};

function makeEditor() {
	return new Editor( {
		element: document.createElement( 'div' ),
		extensions: [ ...createExtensions(), ExpiredImages ],
		content: doc,
	} );
}

describe( 'expired images', () => {
	let editor;
	afterEach( () => editor?.destroy() );

	it( 'lists the attachment IDs of a doc and of its JSON', () => {
		editor = makeEditor();
		expect( imageIds( editor.state.doc ) ).toEqual( [ 12, 13 ] );
		expect( imageIds( doc ) ).toEqual( [ 12, 13 ] );
	} );

	it( 'badges only the expired image, and keeps the badge through edits', () => {
		editor = makeEditor();
		const before = JSON.stringify( editor.getJSON() );
		setExpiredImages( editor, { 12: '2026-11-30' } );

		const badges = editor.view.dom.querySelectorAll(
			'.eo-editor__expired'
		);
		expect( badges ).toHaveLength( 1 );
		expect( badges[ 0 ].textContent ).toBe( 'Expired' );
		expect( badges[ 0 ].getAttribute( 'title' ) ).toBe(
			'This asset’s license expired on 30 Nov 2026'
		);
		const images = editor.view.dom.querySelectorAll( 'img' );
		expect( images[ 0 ].classList.contains( 'is-expired' ) ).toBe( true );
		expect( images[ 1 ].classList.contains( 'is-expired' ) ).toBe( false );
		// Decorations only: the saved doc doesn't change.
		expect( JSON.stringify( editor.getJSON() ) ).toBe( before );

		editor.commands.insertContentAt( 1, 'New ' );
		expect(
			editor.view.dom.querySelectorAll( '.eo-editor__expired' )
		).toHaveLength( 1 );

		setExpiredImages( editor, {} );
		expect(
			editor.view.dom.querySelectorAll( '.eo-editor__expired' )
		).toHaveLength( 0 );
	} );
} );

describe( 'fetchExpiry', () => {
	function stubWindow( data ) {
		const fetched = [];
		return {
			fetched,
			wp: {
				media: Object.assign( () => ( {} ), {
					attachment: ( id ) => {
						let json = { id };
						return {
							get: ( key ) => json[ key ],
							toJSON: () => json,
							fetch: () => {
								fetched.push( id );
								if ( ! data[ id ] ) {
									return Promise.reject(
										new Error( 'gone' )
									);
								}
								json = { id, ...data[ id ] };
								return Promise.resolve( json );
							},
						};
					},
				} ),
			},
		};
	}

	it( 'returns the expiry of files that have one', async () => {
		const win = stubWindow( {
			12: { eorb_expiry: { expires_on: '2026-11-30', expired: true } },
			13: { eorb_expiry: null },
		} );
		await expect( fetchExpiry( [ 12, 13, 14 ], win ) ).resolves.toEqual( {
			12: { expiresOn: '2026-11-30', expired: true },
		} );
		expect( win.fetched ).toEqual( [ 12, 13, 14 ] );
	} );

	it( 'returns nothing without the media frame', async () => {
		await expect( fetchExpiry( [ 12 ], {} ) ).resolves.toEqual( {} );
	} );
} );
