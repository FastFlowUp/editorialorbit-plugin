/*
 * Unified Plan filters (EO-PLAN-007, SCR-PLAN-16).
 *
 * @covers TC-PLAN-007 (unit part) filters are written to the URL and survive a view switch;
 *         every label type appears as its own filter with no setup (R42).
 * @covers TC-PLAN-025 (unit part) "Include sub-campaigns" is on unless the filter says 0.
 * @covers TC-PLAN-025b (unit part) switching it off is kept in the URL as `include_sub_campaigns=0`.
 * @covers TC-PLAN-030b (unit part) a "No campaign" filter is offered (`no_campaign=1`).
 * @covers TC-PLAN-007f (unit part) search below 2 characters is not sent and does not count as a filter.
 */
import {
	activeSearch,
	filtersToParams,
	knownFilters,
	planFilterDefs,
	readPlanUrl,
	writePlanUrl,
} from '../plan-filters';

describe( 'Plan URL', () => {
	it( 'round-trips the view, filters and search', () => {
		const state = {
			view: 'board',
			filters: {
				status: [ 'draft', 'in-review' ],
				overdue: true,
				dates: { from: '2026-12-01', to: '2026-12-31' },
				step: 'approval',
				'label:audience': [ 'smb' ],
			},
			search: 'launch',
		};
		const href = writePlanUrl(
			'https://site/wp-admin/admin.php?page=eorb-plan&f[old]=1',
			state
		);
		expect( href ).toContain( 'page=eorb-plan' );
		expect( href ).not.toContain( 'old' );
		expect( readPlanUrl( new URL( href ).search ) ).toEqual( state );
	} );

	it( 'ignores unknown views and filters', () => {
		expect( readPlanUrl( '?view=gantt&f[nope]=1&f[overdue]=0' ) ).toEqual( {
			view: '',
			filters: {},
			search: '',
		} );
	} );

	it( 'keeps the view when switching and drops cleared filters', () => {
		const href = writePlanUrl(
			'https://site/?page=eorb-plan&view=list&f[status]=draft',
			{
				view: 'calendar',
				filters: {},
				search: '',
			}
		);
		expect( readPlanUrl( new URL( href ).search ) ).toEqual( {
			view: 'calendar',
			filters: {},
			search: '',
		} );
	} );
} );

describe( 'filtersToParams', () => {
	it( 'maps filters to GET /tasks parameters', () => {
		expect(
			filtersToParams(
				{
					status: [ 'draft' ],
					assignee: [ '4' ],
					mine: true,
					watched: false,
					dates: { from: '2026-12-01' },
					campaign: [ '3' ],
					'label:audience': [ 'smb', 'ent' ],
				},
				' a'
			)
		).toEqual( {
			status: [ 'draft' ],
			assignee: [ '4' ],
			mine: true,
			start: '2026-12-01T00:00:00Z',
			campaign: [ '3' ],
			label: [ 'audience:smb', 'audience:ent' ],
		} );
	} );

	it( 'sends search from two characters', () => {
		expect( filtersToParams( {}, 'q' ) ).toEqual( {} );
		expect( filtersToParams( {}, ' faq ' ) ).toEqual( { search: 'faq' } );
		expect( activeSearch( ' p ' ) ).toBe( '' );
		expect( activeSearch( ' pr' ) ).toBe( 'pr' );
	} );
} );

describe( 'planFilterDefs', () => {
	const meta = {
		statuses: [ { slug: 'draft', label: 'Draft' } ],
		post_types: [ { slug: 'post', label: 'Post' } ],
		users: [ { id: 4, name: 'Daniel Okafor' } ],
		categories: [],
		workflows: [],
		label_types: [
			{
				slug: 'audience',
				name: 'Audience',
				terms: [ { slug: 'smb', name: 'Small business' } ],
			},
		],
	};

	it( 'adds one filter per label type and leaves out what the site lacks', () => {
		const ids = planFilterDefs( meta ).map( ( def ) => def.id );
		expect( ids ).toContain( 'label:audience' );
		expect( ids ).not.toContain( 'campaign' );
		expect( ids ).not.toContain( 'post_type' );
		expect( ids ).not.toContain( 'site' );
	} );

	it( 'offers campaigns', () => {
		const defs = planFilterDefs( {
			...meta,
			campaigns: [ { id: 3, title: 'Launch week' } ],
		} );
		expect( defs.find( ( def ) => def.id === 'campaign' ).options ).toEqual(
			[ { value: '3', label: 'Launch week', hint: undefined } ]
		);
	} );

	it( 'offers "No campaign" (EO-PLAN-030)', () => {
		expect( planFilterDefs( meta ).map( ( def ) => def.id ) ).not.toContain(
			'no_campaign'
		);
		const def = planFilterDefs( {
			...meta,
			campaigns: [ { id: 3, title: 'Launch week' } ],
		} ).find( ( item ) => item.id === 'no_campaign' );
		expect( def ).toMatchObject( {
			label: 'No campaign',
			type: 'boolean',
		} );
		expect( filtersToParams( { no_campaign: true } ) ).toEqual( {
			no_campaign: true,
		} );
	} );

	it( 'offers "Sub-campaigns" once campaigns are nested, on by default', () => {
		const flat = planFilterDefs( {
			...meta,
			campaigns: [ { id: 3, title: 'Launch week', parent_id: null } ],
		} );
		expect( flat.map( ( def ) => def.id ) ).not.toContain(
			'include_sub_campaigns'
		);

		const nested = planFilterDefs( {
			...meta,
			campaigns: [
				{ id: 3, title: 'Q4 Launch', parent_id: null },
				{ id: 4, title: 'Launch week', parent_id: 3, depth: 1 },
			],
		} );
		const def = nested.find(
			( item ) => item.id === 'include_sub_campaigns'
		);
		expect( def.type ).toBe( 'single' );
		expect( def.options.map( ( option ) => option.value ) ).toEqual( [
			'1',
			'0',
		] );

		// Not set, or set to "include": nothing is sent and the server includes them.
		expect( filtersToParams( { campaign: [ '3' ] } ) ).toEqual( {
			campaign: [ '3' ],
		} );
		expect(
			filtersToParams( { campaign: [ '3' ], include_sub_campaigns: '1' } )
		).toEqual( { campaign: [ '3' ] } );
		// Off: only the chosen campaigns.
		expect(
			filtersToParams( { campaign: [ '3' ], include_sub_campaigns: '0' } )
		).toEqual( { campaign: [ '3' ], include_sub_campaigns: '0' } );

		// Kept in the URL and read back.
		const href = writePlanUrl(
			'http://localhost/wp-admin/admin.php?page=eorb-plan',
			{
				view: 'list',
				filters: { campaign: [ '3' ], include_sub_campaigns: '0' },
			}
		);
		expect(
			new URL( href ).searchParams.get( 'f[include_sub_campaigns]' )
		).toBe( '0' );
		expect( readPlanUrl( new URL( href ).search ).filters ).toEqual( {
			campaign: [ '3' ],
			include_sub_campaigns: '0',
		} );
	} );

	it( 'drops filters the site no longer offers', () => {
		const defs = planFilterDefs( meta );
		expect(
			knownFilters( { status: [ 'draft' ], 'label:gone': [ 'x' ] }, defs )
		).toEqual( {
			status: [ 'draft' ],
		} );
	} );
} );
