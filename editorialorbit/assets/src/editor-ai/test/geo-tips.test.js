/*
 * Get AI tips (M4-T38, EO-AI-012) and the editor insert they use.
 *
 * @covers TC-AI-012g (unit part) a tip is added as whole blocks in one undoable edit with the AI mark.
 */
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import { Editor } from '@tiptap/core';
import { createExtensions } from '../../editor/extensions';
import { AiMark, textTools } from '../../editor/text-tools';
import { tipBlocks, tipChars } from '../GeoTips';

describe( 'AI tips', () => {
	let editor;
	afterEach( () => editor?.destroy() );

	it( 'turns tips into blocks', () => {
		expect( tipBlocks( 'summary', 'Short answer.' ) ).toEqual( [
			{ type: 'paragraph', text: 'Short answer.' },
		] );
		expect( tipBlocks( 'heading', 'Why now?' ) ).toEqual( [
			{ type: 'heading', level: 2, text: 'Why now?' },
		] );
		const faq = tipBlocks( 'faq', { q: 'Is it free?', a: 'Yes.' } );
		expect( faq.map( ( b ) => b.type ) ).toEqual( [
			'heading',
			'paragraph',
		] );
		expect( tipChars( faq ) ).toBe( 15 );
	} );

	it( 'adds them at the top or the end, with the AI mark, undoable', () => {
		editor = new Editor( {
			element: document.createElement( 'div' ),
			extensions: [ ...createExtensions(), AiMark ],
			content: {
				type: 'doc',
				content: [
					{
						type: 'paragraph',
						content: [ { type: 'text', text: 'Body.' } ],
					},
				],
			},
		} );
		const tools = textTools( editor );
		expect(
			tools.insertAiBlocks( tipBlocks( 'summary', 'Answer first.' ), {
				ai: 'ai-1',
				at: 'start',
			} )
		).toBe( true );
		expect(
			tools.insertAiBlocks( tipBlocks( 'faq', { q: 'Q?', a: 'A.' } ), {
				ai: 'ai-2',
				at: 'end',
			} )
		).toBe( true );
		const json = editor.getJSON();
		expect( json.content.map( ( n ) => n.type ) ).toEqual( [
			'paragraph',
			'paragraph',
			'heading',
			'paragraph',
		] );
		expect( json.content[ 0 ].content[ 0 ] ).toMatchObject( {
			text: 'Answer first.',
			marks: [ { type: 'eoAi', attrs: { pid: 'ai-1' } } ],
		} );
		expect( json.content[ 2 ].attrs.level ).toBe( 3 );
		expect(
			tools.insertAiBlocks( [ { type: 'paragraph', text: ' ' } ] )
		).toBe( false );
	} );
} );
