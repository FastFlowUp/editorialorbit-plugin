/*
 * The editor doc diff (M1-T84, EO-WF-027) on fixture pairs.
 *
 * @covers TC-WF-027d Jest diff on two docs (text, list, image change): the expected insert
 *         and delete ranges, and an image change marked as replaced.
 */
import {
	diffDocs,
	diffTokens,
	flatten,
	lcs,
	similarity,
	tokenize,
} from '../diff';

const text = ( value, marks ) =>
	marks
		? { type: 'text', text: value, marks }
		: { type: 'text', text: value };
const p = ( ...content ) => ( { type: 'paragraph', content } );
const h = ( level, value ) => ( {
	type: 'heading',
	attrs: { level },
	content: [ text( value ) ],
} );
const doc = ( ...content ) => ( { type: 'doc', content } );
const bullets = ( ...items ) => ( {
	type: 'bulletList',
	content: items.map( ( value ) => ( {
		type: 'listItem',
		content: [ p( text( value ) ) ],
	} ) ),
} );
const image = ( attrs ) => ( {
	type: 'image',
	attrs: { src: 'https://x.test/a.jpg', alt: 'A cat', id: 5, ...attrs },
} );

/**
 * Inline segments as a compact string: `=text`, `+text`, `-text`, `~text`.
 *
 * @param {Object[]} segments Segments.
 * @return {string} Text.
 */
const show = ( segments ) =>
	segments
		.map( ( segment ) => {
			const sign = { equal: '=', insert: '+', delete: '-', format: '~' }[
				segment.op
			];
			return `${ sign }${ segment.text }`;
		} )
		.join( '|' );

describe( 'diffDocs: text', () => {
	it( 'finds the words inserted and deleted inside a paragraph', () => {
		const before = doc(
			p( text( 'New customers spent eleven days on average before.' ) )
		);
		const after = doc(
			p( text( 'New customers spent eleven days (median) before.' ) )
		);
		const { blocks, stats } = diffDocs( before, after );
		expect( blocks ).toHaveLength( 1 );
		expect( blocks[ 0 ].op ).toBe( 'changed' );
		expect( show( blocks[ 0 ].segments ) ).toBe(
			'=New customers spent eleven days |-on average|+(median)|= before.'
		);
		expect( stats ).toEqual( {
			wordsAdded: 1,
			wordsRemoved: 2,
			changes: 1,
		} );
	} );

	it( 'shows a sentence added at the end as one insertion', () => {
		const { blocks, stats } = diffDocs(
			doc( p( text( 'We replaced 140 reports.' ) ) ),
			doc(
				p(
					text(
						'We replaced 140 reports. Each comes with a short video.'
					)
				)
			)
		);
		expect( show( blocks[ 0 ].segments ) ).toBe(
			'=We replaced 140 reports.|+ Each comes with a short video.'
		);
		expect( stats.wordsAdded ).toBe( 6 );
		expect( stats.wordsRemoved ).toBe( 0 );
	} );

	it( 'keeps unchanged paragraphs equal and adds or removes whole ones', () => {
		const { blocks, stats } = diffDocs(
			doc(
				p( text( 'One.' ) ),
				p( text( 'Two words.' ) ),
				p( text( 'Three.' ) )
			),
			doc(
				p( text( 'One.' ) ),
				p( text( 'Three.' ) ),
				p( text( 'Four is new.' ) )
			)
		);
		expect( blocks.map( ( block ) => block.op ) ).toEqual( [
			'equal',
			'removed',
			'equal',
			'added',
		] );
		expect( stats ).toEqual( {
			wordsAdded: 3,
			wordsRemoved: 2,
			changes: 2,
		} );
		expect( show( blocks[ 1 ].segments ) ).toBe( '-Two words.' );
		expect( show( blocks[ 3 ].segments ) ).toBe( '+Four is new.' );
	} );

	it( 'marks text whose formatting changed, not as removed and added', () => {
		const { blocks, stats } = diffDocs(
			doc( p( text( 'Make this bold now.' ) ) ),
			doc(
				p(
					text( 'Make this ' ),
					text( 'bold', [ { type: 'bold' } ] ),
					text( ' now.' )
				)
			)
		);
		expect( show( blocks[ 0 ].segments ) ).toBe(
			'=Make this |~bold|= now.'
		);
		const format = blocks[ 0 ].segments[ 1 ];
		expect( format.marks ).toEqual( [ { type: 'bold' } ] );
		expect( format.before ).toEqual( [] );
		expect( stats.wordsAdded + stats.wordsRemoved ).toBe( 0 );
		expect( stats.changes ).toBe( 1 );
	} );

	it( 'counts a link target change as a formatting change', () => {
		const link = ( href ) => [ { type: 'link', attrs: { href } } ];
		const { blocks } = diffDocs(
			doc(
				p( text( 'Read ' ), text( 'this', link( 'https://a.test' ) ) )
			),
			doc(
				p( text( 'Read ' ), text( 'this', link( 'https://b.test' ) ) )
			)
		);
		expect( blocks[ 0 ].segments[ 1 ] ).toMatchObject( {
			op: 'format',
			marks: [ { type: 'link', href: 'https://b.test' } ],
			before: [ { type: 'link', href: 'https://a.test' } ],
		} );
	} );

	it( 'ignores comment and suggestion marks', () => {
		const { stats } = diffDocs(
			doc( p( text( 'Same text.' ) ) ),
			doc(
				p(
					text( 'Same', [
						{ type: 'eoComment', attrs: { mark_id: 'c1' } },
					] ),
					text( ' text.' )
				)
			)
		);
		expect( stats.changes ).toBe( 0 );
	} );

	it( 'notes a paragraph that became a heading', () => {
		const { blocks } = diffDocs(
			doc( p( text( 'What we changed' ) ) ),
			doc( h( 2, 'What we changed' ) )
		);
		expect( blocks[ 0 ] ).toMatchObject( { op: 'changed', retyped: true } );
		expect( show( blocks[ 0 ].segments ) ).toBe( '=What we changed' );
	} );

	it( 'compares the titles when both are given', () => {
		const { blocks } = diffDocs(
			doc( p( text( 'Body' ) ) ),
			doc( p( text( 'Body' ) ) ),
			{
				before: 'Old title',
				after: 'New title',
			}
		);
		expect( blocks[ 0 ].before.type ).toBe( 'title' );
		expect( show( blocks[ 0 ].segments ) ).toBe( '-Old|+New|= title' );
		expect( blocks[ 1 ].op ).toBe( 'equal' );
	} );
} );

describe( 'diffDocs: lists', () => {
	it( 'finds an added list item and a changed one', () => {
		const { blocks, stats } = diffDocs(
			doc( bullets( 'Apples', 'Pears are green' ) ),
			doc( bullets( 'Apples', 'Pears are yellow', 'Plums' ) )
		);
		expect( blocks.map( ( block ) => block.op ) ).toEqual( [
			'equal',
			'changed',
			'added',
		] );
		expect( show( blocks[ 1 ].segments ) ).toBe(
			'=Pears are |-green|+yellow'
		);
		expect( blocks[ 2 ].after.marker ).toBe( '•' );
		expect( stats ).toEqual( {
			wordsAdded: 2,
			wordsRemoved: 1,
			changes: 2,
		} );
	} );

	it( 'treats a paragraph moved into a list as changed, not removed and added', () => {
		const { blocks } = diffDocs(
			doc( p( text( 'Plan the launch' ) ) ),
			doc( bullets( 'Plan the launch' ) )
		);
		expect( blocks ).toHaveLength( 1 );
		expect( blocks[ 0 ] ).toMatchObject( { op: 'changed', retyped: true } );
	} );

	it( 'numbers ordered list items from the list start', () => {
		const blocks = flatten(
			doc( {
				type: 'orderedList',
				attrs: { start: 3 },
				content: [
					{
						type: 'listItem',
						content: [ p( text( 'a' ) ), p( text( 'b' ) ) ],
					},
					{ type: 'listItem', content: [ p( text( 'c' ) ) ] },
				],
			} )
		);
		expect( blocks.map( ( block ) => block.marker ) ).toEqual( [
			'3.',
			undefined,
			'4.',
		] );
	} );
} );

describe( 'diffDocs: images and other blocks', () => {
	it( 'marks an image with another file as replaced', () => {
		const { blocks, stats } = diffDocs(
			doc( p( text( 'Intro' ) ), image() ),
			doc(
				p( text( 'Intro' ) ),
				image( { src: 'https://x.test/b.jpg', id: 6 } )
			)
		);
		expect( blocks[ 1 ].op ).toBe( 'replaced' );
		expect( blocks[ 1 ].before.attrs.src ).toBe( 'https://x.test/a.jpg' );
		expect( blocks[ 1 ].after.attrs.src ).toBe( 'https://x.test/b.jpg' );
		expect( stats.changes ).toBe( 1 );
	} );

	it( 'lists the attributes changed on the same image', () => {
		const { blocks } = diffDocs(
			doc( image() ),
			doc( image( { alt: 'A sleeping cat', caption: 'Nap time' } ) )
		);
		expect( blocks[ 0 ] ).toMatchObject( {
			op: 'changed',
			attrs: [
				{ name: 'alt', before: 'A cat', after: 'A sleeping cat' },
				{ name: 'caption', before: null, after: 'Nap time' },
			],
		} );
	} );

	it( 'adds and removes images, separators and embeds as blocks', () => {
		const { blocks } = diffDocs(
			doc( { type: 'horizontalRule' }, p( text( 'x' ) ) ),
			doc( p( text( 'x' ) ), {
				type: 'embed',
				attrs: { url: 'https://v.test/1' },
			} )
		);
		expect(
			blocks.map(
				( block ) =>
					`${ block.op }:${ ( block.after || block.before ).type }`
			)
		).toEqual( [
			'removed:horizontalRule',
			'equal:paragraph',
			'added:embed',
		] );
	} );

	it( 'diffs table rows cell by cell', () => {
		const row = ( ...cells ) => ( {
			type: 'tableRow',
			content: cells.map( ( value ) => ( {
				type: 'tableCell',
				content: [ p( text( value ) ) ],
			} ) ),
		} );
		const table = ( ...rows ) => ( { type: 'table', content: rows } );
		const { blocks } = diffDocs(
			doc( table( row( 'Plan', 'Price' ), row( 'Free', '0 dollars' ) ) ),
			doc( table( row( 'Plan', 'Price' ), row( 'Free', '5 dollars' ) ) )
		);
		expect( blocks.map( ( block ) => block.op ) ).toEqual( [
			'equal',
			'changed',
		] );
		const segments = blocks[ 1 ].segments;
		expect( segments.filter( ( segment ) => segment.sep ) ).toHaveLength(
			1
		);
		expect( show( segments.filter( ( segment ) => ! segment.sep ) ) ).toBe(
			'=Free|-0|+5|= dollars'
		);
	} );

	it( 'handles empty and missing docs', () => {
		expect( diffDocs( null, null ).stats.changes ).toBe( 0 );
		const { blocks } = diffDocs( null, doc( p( text( 'Hello there' ) ) ) );
		expect( blocks[ 0 ].op ).toBe( 'added' );
	} );
} );

describe( 'diff helpers', () => {
	it( 'tokenizes words, spaces and punctuation with marks', () => {
		expect(
			tokenize( [ text( 'Hi, you' ), { type: 'hardBreak' } ] ).map(
				( token ) => token.text
			)
		).toEqual( [ 'Hi', ',', ' ', 'you', '\n' ] );
	} );

	it( 'aligns the longest common subsequence', () => {
		expect(
			lcs( [ ...'abcde' ], [ ...'xbcdy' ], ( a, b ) => a === b )
		).toEqual( [
			[ 1, 1 ],
			[ 2, 2 ],
			[ 3, 3 ],
		] );
	} );

	it( 'rates word overlap', () => {
		const block = ( value ) => ( {
			tokens: tokenize( [ text( value ) ] ),
		} );
		expect( similarity( block( 'a b c d' ), block( 'a b c d' ) ) ).toBe(
			1
		);
		expect( similarity( block( 'a b' ), block( 'c d' ) ) ).toBe( 0 );
	} );

	it( 'puts a run’s deletions before its insertions', () => {
		const segments = diffTokens(
			tokenize( [ text( 'one two three' ) ] ),
			tokenize( [ text( 'one four three' ) ] )
		);
		expect( show( segments ) ).toBe( '=one |-two|+four|= three' );
	} );
} );
