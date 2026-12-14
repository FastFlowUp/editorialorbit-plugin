/*
 * Disclosure matching and rule checks in the browser (EO-SET-018).
 *
 * @covers TC-SET-018d (unit) the note counts as present whatever the case, spacing or punctuation.
 * @covers TC-SET-018 (unit part) 6 values and 1,001 characters are refused before saving.
 * @covers TC-SET-018g (unit part) "Needs" lines: ticked once present, "Add it for me" counts as added.
 */
import {
	docText,
	howText,
	move,
	needs,
	normalise,
	present,
	ruleErrors,
	valueCount,
	whenSummary,
} from '../disclosures';

const when = ( values ) => ( {
	match: 'any',
	rules: [ { field: 'category', key: '', op: 'in', value: values } ],
} );

describe( 'normalise and present', () => {
	it( 'ignores case, spacing, punctuation and tags', () => {
		expect(
			normalise( 'This post is <a href="#">Sponsored</a>,  by Lumen.' )
		).toBe( 'this post is sponsored by lumen' );
		const rule = { text: 'This post is sponsored by Lumen.' };
		expect(
			present( rule, 'Intro\nTHIS post  is sponsored by lumen' )
		).toBe( true );
		expect( present( rule, 'This post is sponsored' ) ).toBe( false );
		expect( present( { text: '' }, 'anything' ) ).toBe( false );
	} );

	it( 'matches whole words only', () => {
		expect( present( { text: 'Ad' }, 'Read more' ) ).toBe( false );
		expect( present( { text: 'Ad' }, 'An ad.' ) ).toBe( true );
	} );
} );

describe( 'docText', () => {
	it( 'reads blocks as lines and leaves out pending insertions', () => {
		const doc = {
			type: 'doc',
			content: [
				{
					type: 'paragraph',
					content: [ { type: 'text', text: 'One' } ],
				},
				{
					type: 'paragraph',
					content: [
						{ type: 'text', text: 'Two ' },
						{
							type: 'text',
							text: 'new',
							marks: [ { type: 'eoInsertion' } ],
						},
					],
				},
			],
		};
		expect( docText( doc ) ).toBe( 'One\nTwo' );
		expect( docText( null ) ).toBe( '' );
	} );
} );

describe( 'ruleErrors', () => {
	it( 'refuses 6 values, 1,001 characters and a missing name', () => {
		const errors = ruleErrors( {
			name: '',
			when: when( [ 'a', 'b', 'c', 'd', 'e', 'f' ] ),
			text: 'x'.repeat( 1001 ),
		} );
		expect( Object.keys( errors ).sort() ).toEqual( [
			'name',
			'text',
			'when',
		] );
		expect(
			ruleErrors( {
				name: 'Sponsored note',
				when: when( [ 'sponsored' ] ),
				text: 'Paid.',
			} )
		).toEqual( {} );
		expect(
			ruleErrors( { name: 'A', when: when( [] ), text: 'B' } ).when
		).toBeTruthy();
		expect( valueCount( when( [ 'a', 'b' ] ) ) ).toBe( 2 );
	} );
} );

describe( 'summaries', () => {
	it( 'names the field and values', () => {
		expect(
			whenSummary(
				{
					rules: [
						{
							field: 'label',
							key: 'content_type',
							value: [ 'sponsored' ],
						},
						{ field: 'campaign', key: '', value: [ '7' ] },
					],
				},
				{
					labelTypes: { content_type: 'Content type' },
					values: {
						'label:content_type:sponsored': 'Sponsored',
						'campaign::7': 'Q4 launch',
					},
				}
			)
		).toBe( 'Content type: Sponsored · Campaign: Q4 launch' );
		expect( howText( { mode: 'insert', position: 'start' } ) ).toBe(
			'Add it for me · start'
		);
		expect( howText( { mode: 'check' } ) ).toBe( 'Check it’s in the post' );
	} );
} );

describe( 'needs', () => {
	it( 'ticks present notes and counts insert rules as added', () => {
		const lines = needs(
			[
				{
					id: 1,
					name: 'Sponsored note',
					mode: 'check',
					text: 'Paid by Lumen',
				},
				{ id: 2, name: 'Finance', mode: 'insert', text: 'Not advice' },
			],
			'Body. Paid by Lumen.'
		);
		expect( lines.map( ( line ) => [ line.present, line.added ] ) ).toEqual(
			[
				[ true, false ],
				[ true, true ],
			]
		);
		expect(
			needs( [ { id: 1, mode: 'check', text: 'Paid' } ], 'Nothing' )[ 0 ]
				.present
		).toBe( false );
	} );
} );

describe( 'move', () => {
	it( 'moves one up or down and stays put at the ends', () => {
		expect( move( [ 1, 2, 3 ], 2, -1 ) ).toEqual( [ 2, 1, 3 ] );
		expect( move( [ 1, 2, 3 ], 2, 1 ) ).toEqual( [ 1, 3, 2 ] );
		expect( move( [ 1, 2, 3 ], 1, -1 ) ).toEqual( [ 1, 2, 3 ] );
		expect( move( [ 1, 2, 3 ], 9, 1 ) ).toEqual( [ 1, 2, 3 ] );
	} );
} );
