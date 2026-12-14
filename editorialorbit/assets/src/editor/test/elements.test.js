/*
 * Shortcodes and rich elements in the editor (M9-T02, EO-WF-047, EO-WF-048): the nodes in a
 * real Tiptap editor, the shortcode and block markup helpers, "Add a block" and the preview.
 *
 * @covers TC-WF-047b "Add a block" lists the blocks and the shortcodes by source and searches them.
 * @covers TC-WF-047d typed and pasted shortcodes become chips; the form reads and writes shortcodes.
 * @covers TC-WF-048f the element nodes keep their attributes and markup through the editor.
 * @covers TC-WF-047e (unit part) the preview document allows no scripts.
 */
import { Editor } from '@tiptap/core';
import { NodeSelection } from '@tiptap/pm/state';
import { createExtensions } from '../extensions';
import { DOC_SCHEMA, validateDoc } from '../schema';
import {
	blockParts,
	buildShortcode,
	createElementsBridge,
	describeElement,
	findShortcodes,
	insertPullquote,
	isSimpleAttrs,
	parseShortcode,
	selectedElement,
	serializeBlockAttrs,
	shortcodeProblem,
	sourceText,
	withBlockAttrs,
} from '../elements';

jest.mock(
	'@editorialorbit/ui',
	() =>
		new Proxy(
			{},
			{
				get: ( target, key ) =>
					key === '__esModule' ? false : () => null,
			}
		),
	{ virtual: true }
);

// eslint-disable-next-line import/first -- after the mock.
import { attrValue, insertChoices, previewDocument } from '../ElementDialogs';

const CAROUSEL =
	'<!-- wp:acme/carousel {"autoplay":true,"slides":3} -->\n<div class="wp-block-acme-carousel"></div>\n<!-- /wp:acme/carousel -->';

const SHORTCODES = [
	{
		tag: 'lumen_button',
		label: 'Lumen button',
		source: { type: 'theme', slug: 'lumen', name: 'Lumen' },
	},
	{
		tag: 'contact-form-7',
		label: 'Contact form 7',
		source: {
			type: 'plugin',
			slug: 'contact-form-7',
			name: 'Contact Form 7',
		},
	},
	{
		tag: 'gallery',
		label: 'Gallery',
		source: { type: 'wordpress', slug: 'wordpress', name: 'WordPress' },
	},
];

function makeEditor( content, bridge = createElementsBridge() ) {
	return new Editor( {
		element: document.createElement( 'div' ),
		extensions: createExtensions( { elements: { bridge } } ),
		content,
	} );
}

const doc = ( ...content ) => ( { type: 'doc', content } );

describe( 'shortcode text', () => {
	it( 'reads attributes the way WordPress does, in order', () => {
		expect(
			parseShortcode(
				`[contact-form-7 id="12" title='Talk to us' size=large "positional" bare]`
			)
		).toEqual( {
			tag: 'contact-form-7',
			attrs: [
				{ name: 'id', value: '12' },
				{ name: 'title', value: 'Talk to us' },
				{ name: 'size', value: 'large' },
				{ name: '', value: 'positional' },
				{ name: '', value: 'bare' },
			],
			content: null,
			selfClosing: false,
		} );
	} );

	it( 'reads enclosed content and nested shortcodes whole', () => {
		const parts = parseShortcode(
			'[tabs][tab title="Plans"]One plan.[/tab][tab]Two[/tab][/tabs]'
		);
		expect( parts.tag ).toBe( 'tabs' );
		expect( parts.content ).toBe(
			'[tab title="Plans"]One plan.[/tab][tab]Two[/tab]'
		);
		expect( parseShortcode( '[tabs]open' ) ).toBeNull();
		expect( parseShortcode( 'not one' ) ).toBeNull();
	} );

	it( 'writes a shortcode back and quotes values safely', () => {
		expect(
			buildShortcode( {
				tag: 'btn',
				attrs: [
					{ name: 'url', value: 'https://example.com/?a=1&b=2' },
					{ name: 'label', value: 'Say "hi"' },
					{ name: 'note', value: `it's "fine"` },
					{ name: '', value: 'solo' },
					{ name: '', value: '' },
				],
			} )
		).toBe(
			`[btn url="https://example.com/?a=1&b=2" label='Say "hi"' note="it's &quot;fine&quot;" solo]`
		);
		expect(
			buildShortcode( { tag: 'box', attrs: [], content: 'Hi' } )
		).toBe( '[box]Hi[/box]' );
		const round = '[gallery ids="1,2" columns="3"]';
		expect( buildShortcode( parseShortcode( round ) ) ).toBe( round );
	} );

	it( 'explains what is wrong with a shortcode', () => {
		expect( shortcodeProblem( '[gallery ids="1"]' ) ).toBe( '' );
		expect( shortcodeProblem( '' ) ).not.toBe( '' );
		expect( shortcodeProblem( 'gallery' ) ).not.toBe( '' );
		expect( shortcodeProblem( '[x a="[y]"]' ) ).not.toBe( '' );
		expect( shortcodeProblem( '[x a="<!--"]' ) ).not.toBe( '' );
	} );

	it( 'finds registered shortcodes in text, not escaped ones', () => {
		const known = ( tag ) => [ 'phone', 'btn' ].includes( tag );
		expect(
			findShortcodes(
				'Call [phone] or [[phone]] or [other] [btn a="x]"]',
				known
			)
		).toEqual( [
			{ index: 5, text: '[phone]' },
			{ index: 37, text: '[btn a="x]"]' },
		] );
	} );
} );

describe( 'block markup', () => {
	it( 'reads a block’s name and attributes', () => {
		expect( blockParts( CAROUSEL ) ).toEqual( {
			name: 'acme/carousel',
			attrs: { autoplay: true, slides: 3 },
			isVoid: false,
		} );
		expect(
			blockParts( '<!-- wp:latest-posts {"postsToShow":3} /-->' )
		).toEqual( {
			name: 'core/latest-posts',
			attrs: { postsToShow: 3 },
			isVoid: true,
		} );
		expect( blockParts( '<p>no</p>' ) ).toBeNull();
	} );

	it( 'writes attributes escaped like WordPress and keeps the rest of the markup', () => {
		expect( serializeBlockAttrs( { label: 'A & B <x> -- "q"' } ) ).toBe(
			'{"label":"A \\u0026 B \\u003cx\\u003e \\u002d\\u002d \\u0022q\\u0022"}'
		);
		expect(
			withBlockAttrs( CAROUSEL, { autoplay: false, slides: 5 } )
		).toBe(
			CAROUSEL.replace(
				'{"autoplay":true,"slides":3}',
				'{"autoplay":false,"slides":5}'
			)
		);
		expect(
			withBlockAttrs( '<!-- wp:latest-posts {"postsToShow":3} /-->', {} )
		).toBe( '<!-- wp:latest-posts /-->' );
		expect( isSimpleAttrs( { a: 1, b: 'x', c: true } ) ).toBe( true );
		expect( isSimpleAttrs( { slides: [ 1 ] } ) ).toBe( false );
		expect( attrValue( 3, '7' ) ).toBe( 7 );
		expect( attrValue( 3, 'x' ) ).toBe( 3 );
		expect( attrValue( 'a', 'b' ) ).toBe( 'b' );
	} );

	it( 'names cards from the server lists: "Carousel · from Acme Sliders"', () => {
		const bridge = createElementsBridge();
		bridge.setCatalog( {
			shortcodes: SHORTCODES,
			blocks: [
				{
					name: 'acme/carousel',
					title: 'Carousel',
					source: {
						type: 'plugin',
						slug: 'acme',
						name: 'Acme Sliders',
					},
					dynamic: false,
				},
			],
		} );
		expect(
			describeElement(
				{
					type: 'wpBlock',
					attrs: { name: 'acme/carousel', raw: CAROUSEL },
				},
				bridge
			)
		).toEqual( {
			title: 'Carousel',
			meta: 'Block · from Acme Sliders',
			detail: 'autoplay: true · slides: 3',
		} );
		expect(
			describeElement(
				{
					type: 'shortcode',
					attrs: { text: '[lumen_button url="x"]' },
				},
				bridge
			).meta
		).toBe( 'Shortcode · from your theme (Lumen)' );
		expect(
			describeElement(
				{
					type: 'wpBlock',
					attrs: { name: 'other/thing-box', raw: '' },
				},
				createElementsBridge()
			).title
		).toBe( 'Thing box' );
		expect( sourceText( { type: 'wordpress', name: 'WordPress' } ) ).toBe(
			'from WordPress'
		);
	} );
} );

describe( 'element nodes in the editor', () => {
	let editor;
	afterEach( () => editor?.destroy() );

	const elementsDoc = doc(
		{ type: 'shortcode', attrs: { text: '[tabs][tab]A[/tab][/tabs]' } },
		{
			type: 'paragraph',
			content: [
				{ type: 'text', text: 'Call ' },
				{ type: 'shortcodeInline', attrs: { text: '[phone]' } },
				{ type: 'text', text: ' today.' },
			],
		},
		{
			type: 'gallery',
			attrs: {
				images: [
					{
						id: 1,
						src: 'https://example.com/a.jpg',
						alt: 'A',
						href: 'https://example.com/a-full.jpg',
					},
					{ id: 2, src: 'https://example.com/b.jpg', alt: '' },
				],
				linkTo: 'media',
				align: 'wide',
				raw: '<!-- wp:gallery {"linkTo":"media","align":"wide"} -->…<!-- /wp:gallery -->',
			},
		},
		{
			type: 'pullquote',
			attrs: { raw: '<!-- wp:pullquote -->…<!-- /wp:pullquote -->' },
			content: [
				{
					type: 'pullquoteText',
					content: [ { type: 'text', text: 'Simple is kind.' } ],
				},
				{
					type: 'pullquoteCitation',
					content: [ { type: 'text', text: 'Maya' } ],
				},
			],
		},
		{
			type: 'video',
			attrs: {
				src: 'https://example.com/v.mp4',
				id: 9,
				muted: true,
				raw: '<!-- wp:video {"id":9} -->…<!-- /wp:video -->',
			},
		},
		{ type: 'wpBlock', attrs: { name: 'acme/carousel', raw: CAROUSEL } }
	);

	it( 'are all in DocSchema and keep their attributes and markup', () => {
		editor = makeEditor( elementsDoc );
		[
			'shortcode',
			'shortcodeInline',
			'gallery',
			'pullquote',
			'pullquoteText',
			'pullquoteCitation',
			'video',
			'wpBlock',
		].forEach( ( name ) =>
			expect( DOC_SCHEMA.nodes ).toHaveProperty( name )
		);
		const json = editor.getJSON();
		expect( validateDoc( json ) ).toEqual( { ok: true } );
		expect( json.content.map( ( node ) => node.type ) ).toEqual( [
			'shortcode',
			'paragraph',
			'gallery',
			'pullquote',
			'video',
			'wpBlock',
		] );
		expect( json.content[ 1 ].content[ 1 ].attrs.text ).toBe( '[phone]' );
		expect( json.content[ 2 ].attrs.images[ 0 ].href ).toBe(
			'https://example.com/a-full.jpg'
		);
		expect( json.content[ 2 ].attrs.raw ).toBe(
			elementsDoc.content[ 2 ].attrs.raw
		);
		expect( json.content[ 3 ].attrs.raw ).toBe(
			elementsDoc.content[ 3 ].attrs.raw
		);
		expect( json.content[ 5 ].attrs.raw ).toBe( CAROUSEL );
		expect( editor.getText() ).toContain( 'Call [phone] today.' );
	} );

	it( 'shows cards that name what they are, with an Edit button that calls the bridge', () => {
		const bridge = createElementsBridge();
		const edits = [];
		bridge.onEdit = ( target ) => edits.push( target );
		editor = makeEditor( elementsDoc, bridge );
		const cards = editor.view.dom.querySelectorAll( '.eo-el' );
		expect(
			[ ...cards ].map( ( card ) =>
				card.getAttribute( 'data-eo-element' )
			)
		).toEqual( [ 'shortcode', 'gallery', 'video', 'wpBlock' ] );
		expect( cards[ 1 ].querySelectorAll( 'img' ) ).toHaveLength( 2 );
		expect( cards[ 3 ].querySelector( '.eo-el__title' ).textContent ).toBe(
			'Carousel'
		);

		bridge.setCatalog( {
			blocks: [
				{
					name: 'acme/carousel',
					title: 'Image carousel',
					source: { type: 'plugin', name: 'Acme Sliders' },
				},
			],
		} );
		expect( cards[ 3 ].querySelector( '.eo-el__meta' ).textContent ).toBe(
			'Block · from Acme Sliders'
		);
		expect( cards[ 3 ].querySelector( '.eo-el__title' ).textContent ).toBe(
			'Image carousel'
		);

		cards[ 3 ].querySelector( 'button' ).click();
		expect( edits ).toHaveLength( 1 );
		expect( edits[ 0 ].node.type.name ).toBe( 'wpBlock' );

		const chip = editor.view.dom.querySelector( '.eo-chip' );
		expect( chip.textContent ).toBe( 'phone' );
		chip.click();
		expect( edits[ 1 ].node.attrs.text ).toBe( '[phone]' );
	} );

	it( 'selecting a card or chip is what Enter opens', () => {
		editor = makeEditor( elementsDoc );
		const { state } = editor;
		editor.view.dispatch(
			state.tr.setSelection( NodeSelection.create( state.doc, 0 ) )
		);
		expect( selectedElement( editor.state ).node.type.name ).toBe(
			'shortcode'
		);
		editor.commands.setTextSelection( 3 );
		expect( selectedElement( editor.state ) ).toBeNull();
	} );

	it( 'turns a typed registered shortcode into a chip, but not unknown ones or in code', () => {
		const bridge = createElementsBridge();
		bridge.setCatalog( { shortcodes: SHORTCODES } );
		editor = makeEditor( doc( { type: 'paragraph' } ), bridge );
		const type = ( text ) => {
			for ( const char of text ) {
				const { from, to } = editor.state.selection;
				const handled = editor.view.someProp(
					'handleTextInput',
					( handler ) => handler( editor.view, from, to, char )
				);
				if ( ! handled ) {
					editor.view.dispatch(
						editor.state.tr.insertText( char, from, to )
					);
				}
			}
		};
		editor.commands.focus( 'end' );
		type( 'Press [lumen_button url="x"] or [nothing]' );
		const para = editor.getJSON().content[ 0 ].content;
		expect( para.map( ( node ) => node.type ) ).toEqual( [
			'text',
			'shortcodeInline',
			'text',
		] );
		expect( para[ 1 ].attrs.text ).toBe( '[lumen_button url="x"]' );
		expect( para[ 2 ].text ).toBe( ' or [nothing]' );

		editor.commands.setContent( doc( { type: 'codeBlock' } ) );
		editor.commands.focus( 'end' );
		type( '[gallery]' );
		expect( editor.getJSON().content[ 0 ].content[ 0 ].text ).toBe(
			'[gallery]'
		);

		bridge.canTransform = () => false; // Suggesting.
		editor.commands.setContent( doc( { type: 'paragraph' } ) );
		editor.commands.focus( 'end' );
		type( '[gallery]' );
		expect( editor.getJSON().content[ 0 ].content[ 0 ].type ).toBe(
			'text'
		);
	} );

	it( 'turns pasted registered shortcodes into chips', () => {
		// jsdom has no clipboard events.
		global.DataTransfer ??= class {
			constructor() {
				this.data = {};
			}
			setData( key, value ) {
				this.data[ key ] = value;
			}
			getData( key ) {
				return this.data[ key ] || '';
			}
		};
		global.ClipboardEvent ??= class extends Event {
			constructor( type, init = {} ) {
				super( type );
				this.clipboardData = init.clipboardData || null;
			}
		};
		const bridge = createElementsBridge();
		bridge.setCatalog( { shortcodes: SHORTCODES } );
		editor = makeEditor( doc( { type: 'paragraph' } ), bridge );
		editor.commands.focus( 'end' );
		editor.view.pasteText( 'See [gallery ids="1,2"] and [[gallery]].' );
		const para = editor.getJSON().content[ 0 ].content;
		expect(
			para
				.filter( ( node ) => node.type === 'shortcodeInline' )
				.map( ( node ) => node.attrs.text )
		).toEqual( [ '[gallery ids="1,2"]' ] );
		expect( editor.getText() ).toContain( '[[gallery]]' );
	} );

	it( 'inserts a pull quote with the caret in it; Enter moves to the citation, then out', () => {
		editor = makeEditor( doc( { type: 'paragraph' } ) );
		editor.commands.focus( 'end' );
		expect( insertPullquote( editor ) ).toBe( true );
		expect( editor.state.selection.$from.parent.type.name ).toBe(
			'pullquoteText'
		);
		// A real key press (the keyboardShortcut command keeps steps, not selections).
		const enter = () =>
			editor.view.someProp( 'handleKeyDown', ( handler ) =>
				handler(
					editor.view,
					new window.KeyboardEvent( 'keydown', { key: 'Enter' } )
				)
			);
		editor.commands.insertContent( 'Kind pricing.' );
		enter();
		expect( editor.state.selection.$from.parent.type.name ).toBe(
			'pullquoteCitation'
		);
		editor.commands.insertContent( 'Maya' );
		enter();
		expect( editor.state.selection.$from.parent.type.name ).toBe(
			'paragraph'
		);
		const json = editor.getJSON();
		expect( validateDoc( json ) ).toEqual( { ok: true } );
		expect(
			json.content[ 0 ].content.map( ( part ) => part.content[ 0 ].text )
		).toEqual( [ 'Kind pricing.', 'Maya' ] );
	} );
} );

describe( 'Add a block', () => {
	it( 'lists the blocks, then shortcodes grouped by source', () => {
		const groups = insertChoices( { shortcodes: SHORTCODES } );
		expect( groups.map( ( group ) => group.label ) ).toEqual( [
			'Blocks',
			'Your theme · Lumen',
			'Contact Form 7',
			'WordPress',
		] );
		expect( groups[ 0 ].items.map( ( item ) => item.kind ) ).toEqual( [
			'gallery',
			'pullquote',
			'video',
			'shortcode',
		] );
		expect( groups[ 2 ].items[ 0 ] ).toMatchObject( {
			kind: 'shortcode',
			tag: 'contact-form-7',
			label: 'Contact form 7',
			meta: '[contact-form-7]',
		} );
	} );

	it( 'searches names, tags and sources, and leaves out Library blocks without the Library', () => {
		expect(
			insertChoices( { shortcodes: SHORTCODES, query: 'form' } ).flatMap(
				( group ) => group.items.map( ( item ) => item.id )
			)
		).toEqual( [ 'sc-contact-form-7' ] );
		expect(
			insertChoices( { shortcodes: SHORTCODES, query: 'lumen' } )[ 0 ]
				.items[ 0 ].tag
		).toBe( 'lumen_button' );
		expect(
			insertChoices( { shortcodes: [], canMedia: false } )[ 0 ].items.map(
				( item ) => item.kind
			)
		).toEqual( [ 'pullquote', 'shortcode' ] );
	} );
} );

describe( 'preview document', () => {
	it( 'allows no scripts, frames or connections and keeps only web stylesheets', () => {
		const html = previewDocument( {
			html: '<div class="slider"></div><script>alert(1)</script>',
			styles: [ 'https://example.com/theme.css', 'javascript:alert(1)' ],
			css: 'body{color:red}</style><script>x</script>',
		} );
		expect( html ).toContain( `default-src 'none'` );
		expect( html ).not.toMatch( /script-src/ );
		expect( html ).toContain(
			'<link rel="stylesheet" href="https://example.com/theme.css">'
		);
		expect( html ).not.toContain( 'javascript:' );
		expect( html ).not.toContain( '</style><script>' );
	} );
} );
