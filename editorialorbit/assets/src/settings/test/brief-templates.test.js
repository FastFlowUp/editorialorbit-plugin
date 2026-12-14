/*
 * Settings › Templates › Brief templates helpers (M1-T48, SCR-BRF-03).
 *
 * @covers TC-BRF-003 (unit part) hide two sections, mark Audience required, Move up, add a
 *         custom section; the list line reads "Landing page brief · Pages · 8 + 2 custom".
 * @covers TC-BRF-003e (unit part) the Standard brief has no Delete and keeps its place.
 * @covers TC-BRF-003g (unit part) a custom section with an empty label is refused inline;
 *         server field errors map back to the template's fields.
 */
import {
	STANDARD,
	changeSection,
	hiddenText,
	listWith,
	moveSection,
	newCustomSection,
	newTemplate,
	sectionsSummary,
	templateErrors,
	templateLine,
	typesSummary,
	validateTemplate,
} from '../sections/brief-templates-utils';

const KEYS = [
	'objective',
	'audience',
	'key_messages',
	'primary_keyword',
	'secondary_keywords',
	'content_type',
	'target_word_count',
	'links',
	'requirements',
	'notes',
];

const STANDARD_TEMPLATE = {
	key: STANDARD,
	name: 'Standard brief',
	post_types: [],
	target: 'task',
	sections: KEYS.map( ( key, position ) => ( {
		key,
		label: key,
		help: '',
		required: key === 'objective',
		enabled: true,
		position,
		custom: false,
	} ) ),
};

describe( 'brief template helpers', () => {
	it( 'builds "Landing page brief · Pages · 8 + 2 custom"', () => {
		let draft = newTemplate( STANDARD_TEMPLATE );
		expect( draft.key ).toBe( '' );
		expect( draft.sections ).toHaveLength( 10 );

		draft = {
			...draft,
			name: 'Landing page brief',
			post_types: [ 'page' ],
		};
		const at = ( key ) =>
			draft.sections.findIndex( ( section ) => section.key === key );
		draft.sections = changeSection( draft.sections, at( 'notes' ), {
			enabled: false,
		} );
		draft.sections = changeSection(
			draft.sections,
			at( 'secondary_keywords' ),
			{ enabled: false }
		);
		draft.sections = changeSection( draft.sections, at( 'audience' ), {
			required: true,
		} );
		draft.sections = moveSection(
			draft.sections,
			at( 'key_messages' ),
			-1
		);
		expect( draft.sections.slice( 0, 3 ).map( ( s ) => s.key ) ).toEqual( [
			'objective',
			'key_messages',
			'audience',
		] );
		draft.sections = [
			...draft.sections,
			{ ...newCustomSection(), label: 'Legal notes', required: true },
			{ ...newCustomSection(), label: 'Offer and CTA' },
		];

		expect( validateTemplate( draft ) ).toEqual( {} );
		expect( sectionsSummary( draft ) ).toBe( '8 + 2 custom' );
		expect( hiddenText( draft ) ).toBe( '2 sections hidden' );
		expect( templateLine( draft, { page: 'Pages' } ) ).toBe(
			'Landing page brief · Pages · 8 + 2 custom'
		);
		expect( typesSummary( STANDARD_TEMPLATE ) ).toBe( 'Default' );
		expect( sectionsSummary( STANDARD_TEMPLATE ) ).toBe( '10' );

		const body = listWith( [ STANDARD_TEMPLATE ], draft );
		expect( body ).toHaveLength( 2 );
		expect( body[ 0 ].key ).toBe( STANDARD );
		expect( body[ 1 ].key ).toBeUndefined();
		expect( body[ 1 ].sections.at( -2 ) ).toEqual( {
			key: undefined,
			label: 'Legal notes',
			help: '',
			required: true,
			enabled: true,
		} );
	} );

	it( 'keeps Objective shown and required', () => {
		const sections = changeSection( STANDARD_TEMPLATE.sections, 0, {
			enabled: false,
			required: false,
		} );
		expect( sections[ 0 ] ).toBe( STANDARD_TEMPLATE.sections[ 0 ] );

		const hidden = changeSection( STANDARD_TEMPLATE.sections, 1, {
			enabled: false,
		} );
		expect( hidden[ 1 ].required ).toBe( false );
		const required = changeSection( hidden, 1, { required: true } );
		expect( required[ 1 ].enabled ).toBe( true );
	} );

	it( 'moves only within the list', () => {
		const list = [ 'a', 'b', 'c' ];
		expect( moveSection( list, 0, -1 ) ).toBe( list );
		expect( moveSection( list, 2, 1 ) ).toBe( list );
		expect( moveSection( list, 1, 1 ) ).toEqual( [ 'a', 'c', 'b' ] );
	} );

	it( 'refuses an empty name or custom label', () => {
		const draft = {
			...newTemplate( STANDARD_TEMPLATE ),
			sections: [ { ...newCustomSection(), label: '  ' } ],
		};
		expect( validateTemplate( draft ) ).toEqual( {
			name: 'Give the template a name.',
			'sections.0.label': 'Give the section a label.',
		} );
		// The Standard brief has no name field.
		expect( validateTemplate( STANDARD_TEMPLATE ) ).toEqual( {} );
	} );

	it( 'maps server errors to the template, and removes by index', () => {
		const error = {
			code: 'rest_invalid_param',
			data: {
				params: {
					'templates.1.sections.10.label':
						'Give the section a label.',
					'templates.1.post_types':
						'Each content type can follow only one brief template.',
					'templates.2.name': 'Not this one',
				},
			},
		};
		expect( templateErrors( error, 1 ) ).toEqual( {
			'sections.10.label': 'Give the section a label.',
			post_types: 'Each content type can follow only one brief template.',
		} );
		expect(
			templateErrors(
				{
					data: {
						params: {
							templates:
								'The Standard brief is built in and can’t be deleted.',
						},
					},
				},
				0
			)
		).toEqual( {
			form: 'The Standard brief is built in and can’t be deleted.',
		} );
		expect( templateErrors( { message: 'x' }, 0 ) ).toEqual( {} );

		const other = { ...STANDARD_TEMPLATE, key: 'other', name: 'Other' };
		expect(
			listWith( [ STANDARD_TEMPLATE, other ], null, 1 ).map(
				( t ) => t.key
			)
		).toEqual( [ STANDARD ] );
	} );
} );
