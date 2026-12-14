/*
 * The editor's client-side schema (M1-T79, R107): the same names as the server's DocSchema,
 * and the same refusals before a save is sent.
 *
 * @covers TC-WF-024h a doc with an unknown node, and a 2.1 MB doc, are refused client-side.
 */
import { readFileSync } from 'node:fs';
import path from 'node:path';
import {
	DOC_SCHEMA,
	MAX_DOC_BYTES,
	docBytes,
	emptyDoc,
	readMinutes,
	validateDoc,
	wordCount,
} from '../schema';

const DOC_SCHEMA_PHP = path.resolve(
	__dirname,
	'../../../../src/Modules/Workflows/Editor/DocSchema.php'
);

/**
 * Node and mark names in DocSchema::defaults(), read from the PHP source.
 *
 * @return {{nodes: string[], marks: string[]}} Names.
 */
function serverNames() {
	const source = readFileSync( DOC_SCHEMA_PHP, 'utf8' );
	const body = source.slice(
		source.indexOf( "'nodes' => array(" ),
		source.indexOf( 'public function schema()' )
	);
	const marksAt = body.indexOf( "'marks' => array(" );
	const names = ( text ) =>
		[ ...text.matchAll( /^\t{4}'([A-Za-z]+)'\s*=>/gm ) ].map(
			( match ) => match[ 1 ]
		);
	return {
		nodes: names( body.slice( 0, marksAt ) ),
		marks: names( body.slice( marksAt ) ),
	};
}

describe( 'DOC_SCHEMA', () => {
	it( 'has exactly the nodes and marks of DocSchema::defaults()', () => {
		const server = serverNames();
		expect( server.nodes.length ).toBeGreaterThan( 10 );
		expect( Object.keys( DOC_SCHEMA.nodes ).sort() ).toEqual(
			server.nodes.sort()
		);
		expect( Object.keys( DOC_SCHEMA.marks ).sort() ).toEqual(
			server.marks.sort()
		);
	} );
} );

describe( 'validateDoc', () => {
	const doc = ( ...content ) => ( { type: 'doc', content } );
	const text = ( value, marks ) =>
		marks
			? { type: 'text', text: value, marks }
			: { type: 'text', text: value };

	it( 'accepts the empty doc and every built-in node', () => {
		expect( validateDoc( emptyDoc() ) ).toEqual( { ok: true } );
		expect(
			validateDoc(
				doc(
					{
						type: 'heading',
						attrs: { level: 2 },
						content: [ text( 'Hi' ) ],
					},
					{
						type: 'paragraph',
						content: [
							text( 'Bold', [ { type: 'bold' } ] ),
							{ type: 'hardBreak' },
							text( 'link', [
								{
									type: 'link',
									attrs: {
										href: 'https://example.com',
										target: null,
										rel: null,
										class: null,
									},
								},
							] ),
						],
					},
					{
						type: 'orderedList',
						attrs: { start: 1, type: null },
						content: [
							{
								type: 'listItem',
								content: [
									{
										type: 'paragraph',
										content: [ text( 'One' ) ],
									},
								],
							},
						],
					},
					{
						type: 'codeBlock',
						attrs: { language: null },
						content: [ text( 'x = 1' ) ],
					},
					{ type: 'horizontalRule' },
					{
						type: 'image',
						attrs: {
							src: 'https://example.com/a.jpg',
							alt: 'A',
							id: 4,
							width: 800,
							height: null,
						},
					},
					{
						type: 'table',
						content: [
							{
								type: 'tableRow',
								content: [
									{
										type: 'tableHeader',
										attrs: {
											colspan: 1,
											rowspan: 1,
											colwidth: null,
										},
										content: [ { type: 'paragraph' } ],
									},
								],
							},
						],
					},
					{
						type: 'embed',
						attrs: {
							url: 'https://youtu.be/x',
							provider: 'youtube',
						},
					},
					{ type: 'htmlBlock', attrs: { html: '<div>x</div>' } }
				)
			)
		).toEqual( { ok: true } );
	} );

	it( 'refuses an unknown node with its path', () => {
		expect(
			validateDoc( doc( { type: 'paragraph' }, { type: 'callout' } ) )
		).toEqual( { ok: false, reason: 'schema', path: 'doc.content[1]' } );
	} );

	it( 'refuses unknown marks, attributes, wrong types and misplaced children', () => {
		expect(
			validateDoc(
				doc( {
					type: 'paragraph',
					content: [ text( 'x', [ { type: 'highlight' } ] ) ],
				} )
			).ok
		).toBe( false );
		expect(
			validateDoc(
				doc( {
					type: 'heading',
					attrs: { level: 2, textAlign: 'left' },
				} )
			).path
		).toBe( 'doc.content[0].attrs.textAlign' );
		expect(
			validateDoc( doc( { type: 'heading', attrs: { level: '2' } } ) ).ok
		).toBe( false );
		// `wpAttrs` (R947): a string or null on paragraphs and headings only.
		expect(
			validateDoc(
				doc(
					{
						type: 'paragraph',
						attrs: { wpAttrs: '{"block":"core/paragraph"}' },
					},
					{ type: 'heading', attrs: { level: 3, wpAttrs: null } }
				)
			)
		).toEqual( { ok: true } );
		expect(
			validateDoc( doc( { type: 'paragraph', attrs: { wpAttrs: {} } } ) )
				.path
		).toBe( 'doc.content[0].attrs.wpAttrs' );
		expect(
			validateDoc(
				doc( {
					type: 'blockquote',
					attrs: { wpAttrs: '{}' },
					content: [ { type: 'paragraph' } ],
				} )
			).path
		).toBe( 'doc.content[0].attrs.wpAttrs' );
		expect(
			validateDoc(
				doc( {
					type: 'bulletList',
					content: [ { type: 'paragraph' } ],
				} )
			).ok
		).toBe( false );
		expect(
			validateDoc(
				doc( {
					type: 'codeBlock',
					content: [ text( 'x', [ { type: 'bold' } ] ) ],
				} )
			).ok
		).toBe( false );
		expect(
			validateDoc(
				doc( {
					type: 'paragraph',
					content: [ { type: 'text', text: '' } ],
				} )
			).ok
		).toBe( false );
		expect( validateDoc( { type: 'paragraph' } ).ok ).toBe( false );
		expect( validateDoc( null ).ok ).toBe( false );
	} );

	it( 'refuses a doc over 2 MB (a 2.1 MB doc)', () => {
		const big = doc( {
			type: 'paragraph',
			content: [ text( 'x'.repeat( 2.1 * 1024 * 1024 ) ) ],
		} );
		expect( docBytes( big ) ).toBeGreaterThan( MAX_DOC_BYTES );
		expect( validateDoc( big ) ).toEqual( {
			ok: false,
			reason: 'too_large',
			path: 'doc',
		} );
	} );

	it( 'counts multi-byte text in UTF-8 bytes like the server', () => {
		expect( docBytes( { t: 'é' } ) ).toBe(
			JSON.stringify( { t: 'é' } ).length + 1
		);
	} );

	it( 'refuses nesting deeper than 40', () => {
		let node = { type: 'paragraph' };
		for ( let index = 0; index < 41; index++ ) {
			node = { type: 'blockquote', content: [ node ] };
		}
		expect( validateDoc( doc( node ) ).ok ).toBe( false );
	} );
} );

describe( 'word count', () => {
	it( 'counts like DocSchema::word_count() and rounds the read time', () => {
		const words = wordCount( {
			type: 'doc',
			content: [
				{
					type: 'paragraph',
					content: [ { type: 'text', text: 'Two words' } ],
				},
				{
					type: 'paragraph',
					content: [ { type: 'text', text: 'and three' } ],
				},
			],
		} );
		expect( words ).toBe( 4 );
		expect( wordCount( emptyDoc() ) ).toBe( 0 );
		expect( readMinutes( 0 ) ).toBe( 0 );
		expect( readMinutes( 10 ) ).toBe( 1 );
		expect( readMinutes( 1182 ) ).toBe( 5 );
	} );
} );
