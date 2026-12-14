/*
 * The Tiptap extensions against DocSchema (M1-T79, R107): a real editor in jsdom, so what it
 * saves is what the server accepts.
 *
 * @covers TC-WF-024 (unit part) the editor supports paragraph, headings, lists, image, quote,
 *         table, embed, separator, links, bold, italic and code with DocSchema's names.
 * @covers TC-WF-024h (unit part) every doc the editor produces passes the schema check.
 * @covers TC-WF-048i (unit part) a styled block's `wpAttrs` is kept, never rendered, not
 *         copied to a new block or onto a heading made from the paragraph (R947).
 */
import { Editor } from '@tiptap/core';
import { DOC_SCHEMA, validateDoc } from '../schema';
import {
	createExtensions,
	embedProvider,
	insertBlock,
	isWebUrl,
} from '../extensions';
import { imageAttrs } from '../media';

function makeEditor( content ) {
	return new Editor( {
		element: document.createElement( 'div' ),
		extensions: createExtensions(),
		content,
	} );
}

describe( 'editor extensions', () => {
	let editor;
	afterEach( () => editor?.destroy() );

	it( 'only knows nodes and marks DocSchema has', () => {
		editor = makeEditor();
		const nodes = Object.keys( editor.schema.nodes );
		const marks = Object.keys( editor.schema.marks );
		nodes.forEach( ( name ) =>
			expect( DOC_SCHEMA.nodes ).toHaveProperty( name )
		);
		marks.forEach( ( name ) =>
			expect( DOC_SCHEMA.marks ).toHaveProperty( name )
		);
		// The ones EO-WF-024 AC1 names are all there.
		expect( nodes ).toEqual(
			expect.arrayContaining( [
				'paragraph',
				'heading',
				'bulletList',
				'orderedList',
				'listItem',
				'image',
				'blockquote',
				'table',
				'tableRow',
				'tableHeader',
				'tableCell',
				'embed',
				'horizontalRule',
				'codeBlock',
				'htmlBlock',
			] )
		);
		expect( marks ).toEqual(
			expect.arrayContaining( [
				'link',
				'bold',
				'italic',
				'code',
				'underline',
				'strike',
			] )
		);
	} );

	it( 'only gives nodes and marks attributes DocSchema allows', () => {
		editor = makeEditor();
		Object.entries( editor.schema.nodes ).forEach( ( [ name, type ] ) =>
			Object.keys( type.spec.attrs || {} ).forEach( ( attr ) =>
				expect( DOC_SCHEMA.nodes[ name ].attrs ).toHaveProperty( attr )
			)
		);
		Object.entries( editor.schema.marks ).forEach( ( [ name, type ] ) =>
			Object.keys( type.spec.attrs || {} ).forEach( ( attr ) =>
				expect( DOC_SCHEMA.marks[ name ].attrs ).toHaveProperty( attr )
			)
		);
	} );

	it( 'saves a doc with every formatting option that passes the schema', () => {
		editor = makeEditor(
			'<h2>Title</h2><p><strong>B</strong> <em>I</em> <u>U</u> <s>S</s> <code>c</code> <a href="https://example.com">link</a></p>' +
				'<ul><li><p>one</p></li></ul><ol start="3"><li><p>three</p></li></ol>' +
				'<blockquote><p>quote</p></blockquote><pre><code>let x;</code></pre><hr>' +
				'<img src="https://example.com/a.jpg" alt="A" data-id="12" width="800">'
		);
		editor.commands.focus( 'end' );
		insertBlock( editor, {
			type: 'embed',
			attrs: { url: 'https://youtu.be/abc', provider: 'youtube' },
		} );
		insertBlock( editor, {
			type: 'htmlBlock',
			attrs: { html: '<div class="x">kept</div>' },
		} );
		editor.commands.insertTable( {
			rows: 2,
			cols: 2,
			withHeaderRow: true,
		} );
		const json = editor.getJSON();
		expect( validateDoc( json ) ).toEqual( { ok: true } );

		const types = JSON.stringify( json );
		[
			'"heading"',
			'"bold"',
			'"italic"',
			'"underline"',
			'"strike"',
			'"code"',
			'"link"',
			'"bulletList"',
			'"orderedList"',
			'"blockquote"',
			'"codeBlock"',
			'"horizontalRule"',
			'"image"',
			'"table"',
			'"tableHeader"',
			'"tableCell"',
			'"embed"',
			'"htmlBlock"',
		].forEach( ( type ) => expect( types ).toContain( type ) );
		// Links don't open new tabs or turn nofollow.
		expect( types ).not.toContain( '_blank' );
		expect( types ).not.toContain( 'nofollow' );
		// The image keeps its attachment ID.
		expect( types ).toContain( '"id":12' );
	} );

	it( 'opens a stored doc and gives the same doc back', () => {
		const stored = {
			type: 'doc',
			content: [
				{
					type: 'heading',
					attrs: { level: 2 },
					content: [ { type: 'text', text: 'Hello' } ],
				},
				{
					type: 'paragraph',
					content: [
						{ type: 'text', text: 'Some ' },
						{
							type: 'text',
							marks: [ { type: 'bold' } ],
							text: 'bold',
						},
					],
				},
				{
					type: 'embed',
					attrs: {
						url: 'https://vimeo.com/1',
						provider: 'vimeo',
						type: null,
						caption: null,
					},
				},
			],
		};
		editor = makeEditor( stored );
		// Paragraphs and headings have `wpAttrs` (R947), null for a plain one.
		const expected = JSON.parse( JSON.stringify( stored ) );
		expected.content[ 0 ].attrs.wpAttrs = null;
		expected.content[ 1 ].attrs = { wpAttrs: null };
		expect( editor.getJSON() ).toEqual( expected );
	} );

	describe( "a styled block's wpAttrs (R947)", () => {
		const styled =
			'{"block":"core/paragraph","attrs":{"align":"center"},"html":" id=\\"intro\\" class=\\"has-text-align-center\\""}';
		const heading =
			'{"block":"core/heading","attrs":{"level":3},"html":" class=\\"wp-block-heading x\\""}';
		const stored = {
			type: 'doc',
			content: [
				{
					type: 'paragraph',
					attrs: { wpAttrs: styled },
					content: [ { type: 'text', text: 'Lead' } ],
				},
				{
					type: 'heading',
					attrs: { level: 3, wpAttrs: heading },
					content: [ { type: 'text', text: 'Prices' } ],
				},
			],
		};

		it( 'keeps it through edits and getJSON(), and it passes the schema', () => {
			editor = makeEditor( stored );
			editor.commands.setTextSelection( 5 );
			editor.commands.insertContent( ' text' );
			const json = editor.getJSON();
			expect( json.content[ 0 ].attrs.wpAttrs ).toBe( styled );
			expect( json.content[ 0 ].content[ 0 ].text ).toBe( 'Lead text' );
			expect( json.content[ 1 ].attrs ).toEqual( {
				level: 3,
				wpAttrs: heading,
			} );
			expect( validateDoc( json ) ).toEqual( { ok: true } );
		} );

		it( 'never reaches the editing DOM or comes from pasted HTML', () => {
			editor = makeEditor( stored );
			expect( editor.view.dom.innerHTML ).not.toContain( 'intro' );
			expect( editor.view.dom.innerHTML ).not.toContain( 'wpattrs' );
			editor.commands.setContent(
				'<p wpattrs="x" data-wp-attrs="y" id="z" class="has-text-align-center">Pasted</p>'
			);
			expect( editor.getJSON().content[ 0 ].attrs ).toEqual( {
				wpAttrs: null,
			} );
		} );

		it( 'is not copied to the new paragraph Enter makes', () => {
			editor = makeEditor( stored );
			editor.commands.setTextSelection( 5 ); // End of "Lead".
			editor.commands.enter();
			editor.commands.insertContent( 'Next' );
			const json = editor.getJSON();
			expect( json.content[ 0 ].attrs.wpAttrs ).toBe( styled );
			expect( json.content[ 1 ].type ).toBe( 'paragraph' );
			expect( json.content[ 1 ].attrs.wpAttrs ).toBeNull();
		} );

		it( 'still names the paragraph block on a paragraph turned into a heading', () => {
			editor = makeEditor( stored );
			editor.commands.setTextSelection( 2 );
			editor.commands.setNode( 'heading', { level: 2 } );
			const json = editor.getJSON();
			expect( json.content[ 0 ].type ).toBe( 'heading' );
			// Tiptap copies the attributes; the `block` stays core/paragraph, so the server
			// writes a plain heading (ContentSync uses only a `wpAttrs` naming the node's block).
			expect( JSON.parse( json.content[ 0 ].attrs.wpAttrs ).block ).toBe(
				'core/paragraph'
			);
			expect( validateDoc( json ) ).toEqual( { ok: true } );
		} );
	} );

	it( 'leaves the caret in a paragraph after an inserted image, so typing keeps it', () => {
		editor = makeEditor( '<p>Intro</p>' );
		editor.commands.focus( 'end' );
		insertBlock( editor, {
			type: 'image',
			attrs: { src: 'https://example.com/a.jpg', alt: 'A' },
		} );
		editor.commands.insertContent( 'After' );
		const content = editor.getJSON().content;
		expect( content.map( ( node ) => node.type ) ).toEqual( [
			'paragraph',
			'image',
			'paragraph',
		] );
		expect( content[ 2 ].content[ 0 ].text ).toBe( 'After' );
	} );

	it( 'shows HTML blocks as text, never as markup', () => {
		editor = makeEditor( {
			type: 'doc',
			content: [
				{
					type: 'htmlBlock',
					attrs: { html: '<img src=x onerror="alert(1)">' },
				},
			],
		} );
		expect( editor.view.dom.querySelector( 'img' ) ).toBeNull();
		expect( editor.view.dom.textContent ).toContain( 'onerror' );
	} );
} );

describe( 'embed and media helpers', () => {
	it( 'names the provider of an embed URL', () => {
		expect( embedProvider( 'https://www.youtube.com/watch?v=1' ) ).toBe(
			'youtube'
		);
		expect( embedProvider( 'https://youtu.be/1' ) ).toBe( 'youtube' );
		expect( embedProvider( 'https://twitter.com/a/status/1' ) ).toBe( 'x' );
		expect( embedProvider( 'javascript:alert(1)' ) ).toBeNull();
		expect( isWebUrl( 'ftp://x' ) ).toBe( false );
	} );

	it( 'turns a Media Library image into image attributes', () => {
		expect(
			imageAttrs( {
				id: 7,
				type: 'image',
				url: 'https://example.com/full.jpg',
				alt: 'Chart',
				caption: '',
				sizes: {
					large: {
						url: 'https://example.com/large.jpg',
						width: 1024,
						height: 512,
					},
				},
			} )
		).toEqual( {
			src: 'https://example.com/large.jpg',
			alt: 'Chart',
			title: null,
			id: 7,
			caption: null,
			width: 1024,
			height: 512,
		} );
		expect( imageAttrs( { type: 'video', url: 'x' } ) ).toBeNull();
	} );
} );
