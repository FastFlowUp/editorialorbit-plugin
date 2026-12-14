/*
 * The builder's checklist rules (M1-T45, EO-WF-015).
 *
 * @covers TC-WF-015 (unit part) each rule keeps Blocking/Warning only and Before
 *         approval/Before publishing, and goes to the server as `settings.checklist`.
 * @covers TC-AI-012i (unit part) "AI search readiness at least N" takes a 0–100 score.
 */
import {
	checklistFromServer,
	checklistProblems,
	checklistToServer,
	newRule,
	ruleSummary,
} from './checklist';
import { sameDraft } from './utils';

const catalogue = [
	{
		key: 'featured_image',
		name: 'Featured image set',
		args: 'none',
		available: true,
	},
	{ key: 'word_count', name: 'Word count', args: 'range', available: true },
	{
		key: 'required_labels',
		name: 'Required labels',
		args: 'label_types',
		available: true,
	},
	{
		key: 'required_fields',
		name: 'Required custom fields',
		args: 'fields',
		available: true,
	},
];

describe( 'builder checklist', () => {
	it( 'round-trips stored rules and drops empty arguments', () => {
		const stored = [
			{
				rule: 'featured_image',
				mode: 'blocking',
				when: 'before_publish',
				args: {},
			},
			{
				rule: 'word_count',
				mode: 'advisory',
				when: 'before_approval',
				args: { min: 600, max: 2000 },
			},
		];
		const rows = checklistFromServer( stored );
		expect( rows.every( ( row ) => row.uid ) ).toBe( true );
		expect( checklistToServer( rows ) ).toEqual( stored );

		expect(
			checklistToServer( [
				{ ...rows[ 1 ], args: { min: 600, max: '' } },
			] )[ 0 ].args
		).toEqual( { min: 600 } );
		expect(
			checklistFromServer( [
				{ rule: 'x', mode: 'odd', when: 'odd' },
			] )[ 0 ]
		).toMatchObject( {
			mode: 'blocking',
			when: 'before_approval',
			args: {},
		} );
		expect( checklistFromServer( null ) ).toEqual( [] );
	} );

	it( 'starts a new rule as Blocking before approval', () => {
		expect( newRule( catalogue[ 1 ] ) ).toMatchObject( {
			rule: 'word_count',
			mode: 'blocking',
			when: 'before_approval',
			args: { min: 300 },
		} );
	} );

	it( 'marks rules that need settings', () => {
		const rows = [
			{ uid: 'a', rule: 'word_count', args: {} },
			{ uid: 'b', rule: 'word_count', args: { min: 10, max: 5 } },
			{ uid: 'c', rule: 'required_labels', args: { types: [] } },
			{ uid: 'd', rule: 'required_fields', args: {} },
			{ uid: 'e', rule: 'featured_image', args: {} },
			{ uid: 'f', rule: 'word_count', args: { max: 900 } },
		];
		expect( Object.keys( checklistProblems( rows, catalogue ) ) ).toEqual( [
			'a',
			'b',
			'c',
			'd',
		] );
	} );

	it( 'names a word count by its range', () => {
		const words = catalogue[ 1 ];
		expect(
			ruleSummary(
				{ rule: 'word_count', args: { min: 600, max: 2000 } },
				words
			)
		).toBe( 'Between 600 and 2000 words' );
		expect(
			ruleSummary( { rule: 'word_count', args: { min: 300 } }, words )
		).toBe( 'At least 300 words' );
		expect(
			ruleSummary( { rule: 'word_count', args: { max: 900 } }, words )
		).toBe( 'Up to 900 words' );
		expect(
			ruleSummary( { rule: 'featured_image' }, catalogue[ 0 ] )
		).toBe( 'Featured image set' );
	} );

	it( 'counts a changed checklist as unsaved', () => {
		const base = {
			name: 'Blog',
			resetOnEdit: true,
			postTypes: [],
			steps: [],
			checklist: [],
		};
		expect( sameDraft( base, { ...base, checklist: [] } ) ).toBe( true );
		expect(
			sameDraft( base, {
				...base,
				checklist: [ newRule( catalogue[ 0 ] ) ],
			} )
		).toBe( false );
	} );
} );

describe( 'AI search readiness rule', () => {
	const geo = {
		key: 'geo_score',
		name: 'AI search readiness',
		args: 'score',
		available: true,
	};

	it( 'starts at 50 and reads as "at least N"', () => {
		const row = newRule( geo );
		expect( row.args ).toEqual( { min: 50 } );
		expect( ruleSummary( { ...row, args: { min: 70 } }, geo ) ).toBe(
			'AI search readiness at least 70'
		);
	} );

	it( 'refuses a score outside 0–100', () => {
		const rows = [
			{ uid: 'a', rule: 'geo_score', args: { min: 120 } },
			{ uid: 'b', rule: 'geo_score', args: { min: 70 } },
		];
		expect( Object.keys( checklistProblems( rows, [ geo ] ) ) ).toEqual( [
			'a',
		] );
	} );
} );
