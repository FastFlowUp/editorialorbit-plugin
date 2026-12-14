/*
 * Alt text on an image node in the EditorialOrbit editor (EO-AI-005, M3-T27): the editor API
 * finds the selected image and sets its alt text as one undoable edit.
 *
 * @covers TC-AI-005m (unit part) the saved alt text is on the image node.
 */
import { Editor } from '@tiptap/core';
import { createExtensions } from '../extensions';
import { textTools } from '../text-tools';

const doc = {
	type: 'doc',
	content: [
		{ type: 'paragraph', content: [ { type: 'text', text: 'Intro' } ] },
		{ type: 'image', attrs: { src: 'https://example.com/a.jpg', id: 12 } },
		{
			type: 'image',
			attrs: { src: 'https://example.com/b.jpg', alt: 'B' },
		},
	],
};

describe( 'image tools', () => {
	let editor;
	afterEach( () => editor?.destroy() );

	it( 'lists images, follows the selection and sets alt text', () => {
		editor = new Editor( {
			element: document.createElement( 'div' ),
			extensions: createExtensions(),
			content: doc,
		} );
		const tools = textTools( editor );
		const images = tools.images();
		expect( images.map( ( i ) => [ i.id, i.alt ] ) ).toEqual( [
			[ 12, '' ],
			[ 0, 'B' ],
		] );
		expect( tools.selectedImage() ).toBeNull();

		const seen = jest.fn();
		const stop = tools.onSelectionChange( seen );
		editor.commands.setNodeSelection( images[ 0 ].pos );
		expect( seen ).toHaveBeenCalled();
		expect( tools.selectedImage() ).toMatchObject( { id: 12, alt: '' } );

		expect( tools.setImageAlt( images[ 0 ].pos, 'A dashboard' ) ).toBe(
			true
		);
		expect( tools.images()[ 0 ].alt ).toBe( 'A dashboard' );
		expect( tools.setImageAlt( 1, 'not an image' ) ).toBe( false );
		editor.commands.undo();
		expect( tools.images()[ 0 ].alt ).toBe( '' );
		stop();
	} );
} );
