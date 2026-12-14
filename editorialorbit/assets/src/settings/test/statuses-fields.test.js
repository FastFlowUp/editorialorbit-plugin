/*
 * General › Statuses and Fields & labels logic (M1-T17, M1-T20).
 *
 * @covers TC-SET-002 (unit part) the built-ins keep their token look until recoloured; no
 *         delete for built-ins is decided by `builtin`, Needs changes is derived.
 * @covers TC-SET-002d (unit part) duplicate, badly formed, over-long and reserved keys are
 *         refused before saving, as `PUT /statuses` does.
 * @covers TC-SET-002e (unit part) replacements leave out the status itself, Needs changes and
 *         the statuses only the approval check reaches.
 * @covers TC-SET-002g (unit part) moving rows changes the order sent with `PUT /statuses`.
 * @covers TC-SET-006d (unit part) duplicate and badly formed keys are refused before saving.
 * @covers TC-SET-006h (unit part) "Use WordPress categories" is offered while no field maps
 *         Categories, and sends a free key.
 */
// Bundled as the `wp-api-fetch` script handle; not installed for Jest.
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import {
	errorsByStatus,
	keyFromName,
	moveRow,
	replacementOptions,
	statusesChanged,
	toPayload,
	usesTokenColor,
	validateStatus,
} from '../sections/statuses-utils';
import {
	categoriesLabelType,
	choicesDiff,
	choicesSummary,
	keyFromName as fieldKeyFromName,
	mappableOptions,
	matchesSearch,
	objectTypeOptions,
	offersCategories,
	placesSummary,
	validateField,
	withQuery,
	wpRoot,
} from '../sections/fields-utils';
import { combineForms } from '../sections/form-group';

const BUILTIN_ROWS = [
	{ slug: 'draft', label: 'Draft', color: '#7F8A9C', builtin: true },
	{ slug: 'in-review', label: 'In review', color: '#B97A14', builtin: true },
	{
		slug: 'needs-changes',
		label: 'Needs changes',
		color: '#C2402F',
		builtin: true,
		derived: true,
	},
	{ slug: 'approved', label: 'Approved', color: '#2F80D0', builtin: true },
	{ slug: 'scheduled', label: 'Scheduled', color: '#5E7396', builtin: true },
	{ slug: 'published', label: 'Published', color: '#0F8A5C', builtin: true },
];

describe( 'statuses', () => {
	it( 'makes a key from a name', () => {
		expect( keyFromName( 'Legal check' ) ).toBe( 'legal-check' );
		expect( keyFromName( '  Révision légale!! ' ) ).toBe(
			'revision-legale'
		);
		expect( keyFromName( 'A very long status name here' ) ).toBe(
			'a-very-long-sta'
		);
		expect(
			keyFromName( 'A very long st-atus' ).length
		).toBeLessThanOrEqual( 15 );
	} );

	it( 'refuses bad keys, names and colours', () => {
		const ok = {
			slug: 'legal-check',
			label: 'Legal check',
			color: '#123456',
		};
		expect( validateStatus( ok, BUILTIN_ROWS, true ) ).toEqual( {} );

		expect(
			validateStatus( { ...ok, slug: 'Legal_Check' }, BUILTIN_ROWS, true )
				.slug
		).toBeTruthy();
		expect(
			validateStatus(
				{ ...ok, slug: 'a-key-that-is-too-long' },
				BUILTIN_ROWS,
				true
			).slug
		).toBeTruthy();
		expect(
			validateStatus( { ...ok, slug: 'publish' }, BUILTIN_ROWS, true )
				.slug
		).toBeTruthy();
		expect(
			validateStatus( { ...ok, slug: 'draft' }, BUILTIN_ROWS, true ).slug
		).toBeTruthy();
		expect(
			validateStatus(
				{ ...ok, slug: 'legal-check' },
				[ ...BUILTIN_ROWS, ok ],
				true
			).slug
		).toBeTruthy();
		expect(
			validateStatus( { ...ok, label: ' ' }, BUILTIN_ROWS, true ).label
		).toBeTruthy();
		expect(
			validateStatus( { ...ok, label: 'draft' }, BUILTIN_ROWS, true )
				.label
		).toBeTruthy();
		expect(
			validateStatus( { ...ok, color: 'red' }, BUILTIN_ROWS, true ).color
		).toBeTruthy();
		// Renaming keeps the key: it isn't checked again.
		expect(
			validateStatus(
				{ ...BUILTIN_ROWS[ 0 ], label: 'Writing' },
				BUILTIN_ROWS.slice( 1 ),
				false
			)
		).toEqual( {} );
	} );

	it( 'keeps the token look for built-ins until recoloured', () => {
		expect( usesTokenColor( BUILTIN_ROWS[ 0 ] ) ).toBe( true );
		expect(
			usesTokenColor( { ...BUILTIN_ROWS[ 0 ], color: '#7f8a9c' } )
		).toBe( true );
		expect(
			usesTokenColor( { ...BUILTIN_ROWS[ 0 ], color: '#000000' } )
		).toBe( false );
		expect(
			usesTokenColor( { slug: 'legal-check', color: '#7F8A9C' } )
		).toBe( false );
	} );

	it( 'moves rows and sends the new order', () => {
		const moved = moveRow( BUILTIN_ROWS, 1, 0 );
		expect( moved.map( ( row ) => row.slug ).slice( 0, 2 ) ).toEqual( [
			'in-review',
			'draft',
		] );
		expect( moveRow( BUILTIN_ROWS, 0, -1 ) ).toBe( BUILTIN_ROWS );
		expect( moveRow( BUILTIN_ROWS, 0, 6 ) ).toBe( BUILTIN_ROWS );
		expect( toPayload( moved )[ 0 ] ).toEqual( {
			slug: 'in-review',
			label: 'In review',
			color: '#B97A14',
			position: 0,
		} );
		expect( statusesChanged( moved, BUILTIN_ROWS ) ).toBe( true );
		expect( statusesChanged( [ ...BUILTIN_ROWS ], BUILTIN_ROWS ) ).toBe(
			false
		);
		expect(
			statusesChanged(
				BUILTIN_ROWS.map( ( row ) => ( {
					...row,
					color: row.color.toLowerCase(),
				} ) ),
				BUILTIN_ROWS
			)
		).toBe( false );
	} );

	it( 'offers only hand-picked statuses as replacements', () => {
		const saved = [
			...BUILTIN_ROWS,
			{ slug: 'legal-check', label: 'Legal check', color: '#123456' },
			{ slug: 'fact-check', label: 'Fact check', color: '#654321' },
		];
		expect(
			replacementOptions( saved, 'legal-check' ).map(
				( option ) => option.value
			)
		).toEqual( [ 'draft', 'in-review', 'fact-check' ] );
	} );

	it( 'puts server errors on the status they belong to', () => {
		const sent = [ BUILTIN_ROWS[ 0 ], { slug: 'legal-check' } ];
		expect(
			errorsByStatus(
				{
					'statuses[1].slug': 'Taken.',
					'statuses[1].label': 'Too long.',
					statuses: 'Built-ins can’t be removed.',
				},
				sent
			)
		).toEqual( {
			rows: { 'legal-check': [ 'Taken.', 'Too long.' ] },
			general: [ 'Built-ins can’t be removed.' ],
		} );
		expect( errorsByStatus( null, sent ) ).toEqual( {
			rows: {},
			general: [],
		} );
	} );
} );

describe( 'fields', () => {
	const types = [
		{
			id: 1,
			slug: 'audience',
			name: 'Audience',
			taxonomy: 'eorb_lbl_audience',
		},
		{ id: 2, slug: 'topics', name: 'Topics', taxonomy: 'category' },
	];

	it( 'makes a key from a name', () => {
		expect( fieldKeyFromName( 'Content pillar' ) ).toBe( 'content_pillar' );
		expect(
			fieldKeyFromName( 'A really very long field name, indeed' )
		).toHaveLength( 23 );
	} );

	it( 'refuses bad input before sending', () => {
		const ok = {
			name: 'Content pillar',
			slug: 'content_pillar',
			helper_text: '',
			object_types: [ 'post' ],
		};
		expect( validateField( ok, types, true ) ).toEqual( {} );
		expect(
			validateField( { ...ok, slug: 'Pillar!' }, types, true ).slug
		).toBeTruthy();
		expect(
			validateField( { ...ok, slug: 'audience' }, types, true ).slug
		).toBeTruthy();
		expect(
			validateField( { ...ok, name: '' }, types, true ).name
		).toBeTruthy();
		expect(
			validateField( { ...ok, object_types: [] }, types, true )
				.object_types
		).toBeTruthy();
		expect(
			validateField(
				{ ...ok, mapping: true, map_taxonomy: '' },
				types,
				true
			).map_taxonomy
		).toBeTruthy();
		expect(
			validateField(
				{ ...ok, helper_text: 'x'.repeat( 256 ) },
				types,
				true
			).helper_text
		).toBeTruthy();
		// The key can't change, so editing doesn't check it.
		expect(
			validateField( { ...ok, slug: 'audience' }, types, false )
		).toEqual( {} );
	} );

	it( 'summarises choices and places', () => {
		expect( choicesSummary( [], 0 ) ).toBe( '–' );
		expect( choicesSummary( [ 'A', 'B' ], 2 ) ).toBe( 'A, B' );
		expect( choicesSummary( [ 'A', 'B', 'C', 'D', 'E' ], 6 ) ).toBe(
			'A, B, C +3'
		);
		const places = objectTypeOptions( {
			post: { slug: 'post', name: 'Posts' },
			attachment: { slug: 'attachment', name: 'Media' },
			wp_block: { slug: 'wp_block', name: 'Patterns' },
			nav_menu_item: { slug: 'nav_menu_item', name: 'Menu items' },
			hidden: {
				slug: 'hidden',
				name: 'Hidden',
				visibility: { show_ui: false },
			},
		} );
		expect( places.map( ( place ) => place.value ) ).toEqual( [
			'post',
			'attachment',
			'task',
			'campaign',
		] );
		expect(
			objectTypeOptions( {} ).map( ( place ) => place.value )
		).toEqual( [ 'task', 'campaign' ] );
		expect( placesSummary( [ 'post', 'task' ], places ) ).toBe(
			'Posts, Tasks without a post'
		);
		expect( placesSummary( [], places ) ).toBe( '–' );
	} );

	it( 'offers existing label lists that no field uses yet', () => {
		const options = mappableOptions(
			{
				category: { slug: 'category', name: 'Categories' },
				post_tag: { slug: 'post_tag', name: 'Tags' },
				nav_menu: { slug: 'nav_menu', name: 'Menus' },
				eorb_lbl_audience: {
					slug: 'eorb_lbl_audience',
					name: 'Audience',
				},
				wp_pattern_category: {
					slug: 'wp_pattern_category',
					name: 'Pattern categories',
				},
			},
			types
		);
		expect( options ).toEqual( [ { value: 'post_tag', label: 'Tags' } ] );
	} );

	it( 'works out which choices to add and remove', () => {
		const before = [
			{ id: 1, name: 'Analysts', count: 3 },
			{ id: 2, name: 'Finance', count: 0 },
		];
		expect(
			choicesDiff( before, [
				{ id: 1, name: 'Analysts' },
				{ name: 'Data leaders' },
				{ name: 'finance' },
			] )
		).toEqual( {
			add: [ 'Data leaders' ],
			remove: [ { id: 2, name: 'Finance', count: 0 } ],
		} );
	} );

	it( 'searches name, key and choices', () => {
		expect( matchesSearch( types[ 0 ], [ 'Analysts' ], 'analy' ) ).toBe(
			true
		);
		expect( matchesSearch( types[ 0 ], [], 'AUDI' ) ).toBe( true );
		expect( matchesSearch( types[ 0 ], [], 'pillar' ) ).toBe( false );
		expect( matchesSearch( types[ 0 ], [], '' ) ).toBe( true );
	} );

	it( 'builds wp/v2 URLs for pretty and plain permalinks', () => {
		expect( wpRoot( 'http://x.test/wp-json/editorialorbit/v1/' ) ).toBe(
			'http://x.test/wp-json/wp/v2'
		);
		expect(
			wpRoot( 'http://x.test/index.php?rest_route=/editorialorbit/v1' )
		).toBe( 'http://x.test/index.php?rest_route=/wp/v2' );
		expect(
			withQuery( 'http://x.test/wp-json/wp/v2/tags', { per_page: '100' } )
		).toBe( 'http://x.test/wp-json/wp/v2/tags?per_page=100' );
		expect(
			withQuery( 'http://x.test/?rest_route=/wp/v2/tags', {
				force: 'true',
			} )
		).toBe( 'http://x.test/?rest_route=/wp/v2/tags&force=true' );
	} );
} );

describe( 'one save bar for several forms', () => {
	const form = ( overrides = {} ) => ( {
		dirty: false,
		saving: false,
		ready: true,
		save: jest.fn( async () => true ),
		discard: jest.fn(),
		...overrides,
	} );

	it( 'is null without forms', () => {
		expect( combineForms( {} ) ).toBeNull();
	} );

	it( 'combines state and saves only the dirty forms, main first', async () => {
		const main = form( { dirty: true } );
		const statuses = form( { dirty: true, ready: false } );
		const other = form();
		const combined = combineForms( { statuses, other, main } );
		expect( combined.dirty ).toBe( true );
		expect( combined.ready ).toBe( false );

		const order = [];
		main.save.mockImplementation( async () => order.push( 'main' ) > 0 );
		statuses.save.mockImplementation(
			async () => order.push( 'statuses' ) > 0
		);
		await expect( combined.save() ).resolves.toBe( true );
		expect( order ).toEqual( [ 'main', 'statuses' ] );
		expect( statuses.save ).toHaveBeenCalledWith( { quiet: true } );
		expect( other.save ).not.toHaveBeenCalled();

		combined.discard();
		[ main, statuses, other ].forEach( ( item ) =>
			expect( item.discard ).toHaveBeenCalled()
		);
	} );

	it( 'reports a failed save', async () => {
		const combined = combineForms( {
			main: form( { dirty: true, save: async () => false } ),
			statuses: form( { dirty: true } ),
		} );
		await expect( combined.save() ).resolves.toBe( false );
	} );
} );

describe( 'Use WordPress categories (R954)', () => {
	it( 'is offered while no field uses Categories', () => {
		expect( offersCategories( [] ) ).toBe( true );
		expect(
			offersCategories( [ { taxonomy: 'eorb_lbl_audience' } ] )
		).toBe( true );
		expect( offersCategories( [ { taxonomy: 'category' } ] ) ).toBe(
			false
		);
	} );

	it( 'maps Categories as they are, with a free key', () => {
		const body = categoriesLabelType(
			[ { slug: 'categories' } ],
			'Rubrics'
		);
		expect( body ).toMatchObject( {
			name: 'Rubrics',
			slug: 'categories_2',
			single_value: false,
			show_by_default: true,
			object_types: [ 'post', 'task' ],
			map_taxonomy: 'category',
		} );
		expect( categoriesLabelType( [] ).slug ).toBe( 'categories' );
	} );
} );
