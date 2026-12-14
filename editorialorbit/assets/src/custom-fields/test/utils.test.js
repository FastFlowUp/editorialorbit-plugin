/*
 * Custom fields on Settings › Fields & labels (EO-SET-007, SCR-SET-11, M1-T21).
 *
 * @covers TC-SET-007  (unit part) every type can be chosen; targets, limit and choices are sent.
 * @covers TC-SET-007b (unit part) a key like `Target-Market` or a duplicate key is refused.
 */
import {
	allowedTypeOptions,
	bodyFrom,
	choicesText,
	draftFrom,
	filtersText,
	keyFromName,
	placesText,
	typeLabel,
	typeOptions,
	validateDraft,
	withQuery,
} from '../utils';

const postTypes = [
	{ value: 'post', label: 'Posts' },
	{ value: 'page', label: 'Pages' },
];

describe( 'custom field helpers', () => {
	it( 'offers all nine types in plain words', () => {
		expect( typeOptions().map( ( option ) => option.value ) ).toEqual( [
			'text',
			'textarea',
			'number',
			'checkbox',
			'date',
			'dropdown',
			'multi_select',
			'image',
			'url',
		] );
		expect( typeLabel( 'checkbox' ) ).toBe( 'Yes / no' );
		expect( typeLabel( 'multi_select' ) ).toBe( 'List, pick several' );
	} );

	it( 'locks the type once values exist, except pick one → pick several', () => {
		expect( allowedTypeOptions( null ) ).toHaveLength( 9 );
		expect(
			allowedTypeOptions( { type: 'text', value_count: 3 } ).map(
				( option ) => option.value
			)
		).toEqual( [ 'text' ] );
		expect(
			allowedTypeOptions( { type: 'dropdown', value_count: 3 } ).map(
				( option ) => option.value
			)
		).toEqual( [ 'dropdown', 'multi_select' ] );
		expect(
			allowedTypeOptions( { type: 'text', value_count: 0 } )
		).toHaveLength( 9 );
	} );

	it( 'makes keys from names', () => {
		expect( keyFromName( 'Target market' ) ).toBe( 'target_market' );
		expect( keyFromName( '  Café – Région! ' ) ).toBe( 'cafe_region' );
	} );

	it( 'refuses bad and duplicate keys', () => {
		const draft = {
			...draftFrom( null, postTypes ),
			label: 'Target market',
			key: 'Target-Market',
		};
		expect( validateDraft( draft, [], true ).key ).toMatch( /lower-case/ );
		expect(
			validateDraft(
				{ ...draft, key: 'target_market' },
				[ { key: 'target_market' } ],
				true
			).key
		).toMatch( /already exists/ );
		expect(
			validateDraft( { ...draft, key: 'target_market' }, [], true )
		).toEqual( {} );
	} );

	it( 'needs choices for lists and somewhere to appear', () => {
		const draft = {
			...draftFrom( null, postTypes ),
			label: 'Region',
			key: 'region',
			type: 'dropdown',
			post_types: [],
		};
		const errors = validateDraft( draft, [], true );
		expect( errors.choices ).toBeDefined();
		expect( errors.targets ).toBeDefined();
	} );

	it( 'checks the character limit', () => {
		const draft = {
			...draftFrom( null, postTypes ),
			label: 'Tagline',
			key: 'tagline',
			char_limit: '0',
		};
		expect( validateDraft( draft, [], true ).char_limit ).toBeDefined();
		expect(
			validateDraft( { ...draft, char_limit: '50' }, [], true )
		).toEqual( {} );
	} );

	it( 'builds the request body', () => {
		const draft = {
			...draftFrom( null, postTypes ),
			label: ' Target market ',
			key: 'target_market',
			type: 'dropdown',
			choices: [ 'EMEA', 'APAC' ],
			char_limit: '20',
			campaigns: true,
			show_in_filters: [ 'plan' ],
		};
		expect( bodyFrom( draft, true ) ).toEqual( {
			key: 'target_market',
			label: 'Target market',
			type: 'dropdown',
			helper_text: '',
			char_limit: null,
			choices: [ 'EMEA', 'APAC' ],
			targets: { post_types: [ 'post' ], campaigns: true },
			show_in_filters: [ 'plan' ],
			group_label: '',
			acf_field_key: null,
			include_in_feeds: false,
			is_active: true,
			show_by_default: false,
		} );
		// "Show by default" goes back as it was set (R257).
		expect(
			bodyFrom( { ...draft, show_by_default: true }, false )
				.show_by_default
		).toBe( true );
		// Long text can't be a filter; the key is never sent on a change.
		const notes = bodyFrom(
			{ ...draft, type: 'textarea', show_in_filters: [ 'plan' ] },
			false
		);
		expect( notes.show_in_filters ).toEqual( [] );
		expect( notes.key ).toBeUndefined();
		expect( notes.char_limit ).toBe( 20 );
	} );

	it( 'reads back a saved field', () => {
		const draft = draftFrom(
			{
				label: 'Region',
				key: 'region',
				type: 'multi_select',
				char_limit: null,
				choices: [ 'EMEA' ],
				targets: { post_types: [ 'page' ], campaigns: false },
				show_in_filters: [ 'plan', 'reports' ],
				acf_field_key: 'field_123',
				is_active: false,
				show_by_default: true,
			},
			postTypes
		);
		expect( draft ).toMatchObject( {
			show_by_default: true,
			post_types: [ 'page' ],
			use_acf: true,
			acf_field_key: 'field_123',
			is_active: false,
			char_limit: '',
		} );
	} );

	it( 'summarises a row', () => {
		expect( choicesText( [ 'A', 'B', 'C', 'D', 'E' ] ) ).toBe(
			'A, B, C +2'
		);
		expect( choicesText( [] ) ).toBe( '' );
		expect(
			placesText( { post_types: [ 'post' ], campaigns: true }, postTypes )
		).toBe( 'Posts, Campaigns' );
		expect( filtersText( [ 'reports', 'plan' ] ) ).toBe( 'Plan, Reports' );
	} );

	it( 'adds query parameters for both permalink styles', () => {
		expect(
			withQuery( 'https://x.test/wp-json/editorialorbit/v1', '/fields', {
				context: 'edit',
			} )
		).toBe( '/fields?context=edit' );
		expect(
			withQuery(
				'https://x.test/?rest_route=/editorialorbit/v1',
				'/fields',
				{ context: 'edit' }
			)
		).toBe( '/fields&context=edit' );
	} );
} );
