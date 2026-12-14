/*
 * Plan · List (M1-T29, M1-T68): sort and page in the URL, columns, bulk edit helpers.
 *
 * @covers TC-PLAN-005  (unit part) 50 rows per page; every column on offer.
 * @covers TC-PLAN-005b (unit part) the Campaign column is offered.
 * @covers TC-PLAN-005c (unit part) the sort is written to the URL as `orderby` and `order`.
 * @covers TC-PLAN-005e (unit part) the saved column choice wins over the defaults.
 * @covers TC-PLAN-005f (unit part) every label type is offered as a column.
 * @covers TC-PLAN-005 (unit part) a custom status shows its own word and colour.
 * @covers TC-PLAN-006g Approved, Scheduled and Published are not offered in bulk.
 * @covers TC-PLAN-006j (unit part) rows the person can't edit can't be selected.
 */
// Orbit UI is a script handle in WordPress; the cells' helpers don't render it here.
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import {
	DEFAULT_PER_PAGE,
	fromSorting,
	pageRange,
	readListUrl,
	toSorting,
	writeListUrl,
} from '../listUrl';
import {
	LIST_DEFAULT_COLUMNS,
	columnWraps,
	defaultColumns,
	listColumns,
	sortKeys,
	taskLabels,
	visibleColumns,
} from '../columns';
import {
	bulkMessage,
	bulkStatuses,
	canEditTask,
	failures,
	parseShift,
	selectedIds,
} from '../bulk';
import { statusPillProps } from '../cells';

const META = {
	statuses: [
		{ slug: 'draft', label: 'Draft' },
		{ slug: 'legal', label: 'Legal check' },
		{ slug: 'in-review', label: 'In review' },
		{ slug: 'needs-changes', label: 'Needs changes', derived: true },
		{ slug: 'approved', label: 'Approved' },
		{ slug: 'scheduled', label: 'Scheduled' },
		{ slug: 'published', label: 'Published' },
	],
	label_types: [
		{
			slug: 'content_pillar',
			name: 'Content pillar',
			terms: [ { slug: 'pricing', name: 'Pricing' } ],
		},
		{
			slug: 'audience',
			name: 'Audience',
			terms: [ { slug: 'smb', name: 'SMB' } ],
		},
	],
	campaigns: [ { id: 3, title: 'Q4 Launch' } ],
};

describe( 'list URL', () => {
	const base =
		'https://lumen.test/wp-admin/admin.php?page=eorb-plan&view=list&f[status]=draft';

	it( 'reads defaults: 50 rows, server order, page 1', () => {
		expect( readListUrl( '?page=eorb-plan&view=list' ) ).toEqual( {
			orderby: '',
			order: 'asc',
			paged: 1,
			perPage: DEFAULT_PER_PAGE,
			hierarchy: null,
		} );
		expect( DEFAULT_PER_PAGE ).toBe( 50 );
	} );

	it( 'drops unknown values', () => {
		expect(
			readListUrl( '?orderby=bogus&order=up&paged=-3&per_page=7' )
		).toEqual( {
			orderby: '',
			order: 'asc',
			paged: 1,
			perPage: 50,
			hierarchy: null,
		} );
	} );

	it( 'writes the sort and page next to the filters', () => {
		const url = new URL(
			writeListUrl( base, {
				orderby: 'planned_at',
				order: 'desc',
				paged: 2,
				perPage: 100,
			} )
		);
		expect( url.searchParams.get( 'page' ) ).toBe( 'eorb-plan' );
		expect( url.searchParams.get( 'f[status]' ) ).toBe( 'draft' );
		expect( url.searchParams.get( 'orderby' ) ).toBe( 'planned_at' );
		expect( url.searchParams.get( 'order' ) ).toBe( 'desc' );
		expect( url.searchParams.get( 'paged' ) ).toBe( '2' );
		expect( url.searchParams.get( 'per_page' ) ).toBe( '100' );
		expect( readListUrl( url.search ) ).toEqual( {
			orderby: 'planned_at',
			order: 'desc',
			paged: 2,
			perPage: 100,
			hierarchy: null,
		} );
	} );

	it( 'keeps "Show campaign hierarchy" in the URL only when on (EO-PLAN-026)', () => {
		const on = writeListUrl( base, {
			orderby: '',
			order: 'asc',
			paged: 1,
			perPage: 50,
			hierarchy: true,
		} );
		expect( new URL( on ).searchParams.get( 'hierarchy' ) ).toBe( '1' );
		expect( readListUrl( new URL( on ).search ).hierarchy ).toBe( true );
		const off = writeListUrl( on, {
			orderby: '',
			order: 'asc',
			paged: 1,
			perPage: 50,
			hierarchy: false,
		} );
		expect( new URL( off ).searchParams.has( 'hierarchy' ) ).toBe( false );
		expect( readListUrl( '?hierarchy=0' ).hierarchy ).toBe( false );
		expect( readListUrl( '?hierarchy=yes' ).hierarchy ).toBe( null );
	} );

	it( 'leaves defaults out of the URL', () => {
		const url = writeListUrl( `${ base }&orderby=title&paged=3`, {
			orderby: '',
			order: 'asc',
			paged: 1,
			perPage: 50,
		} );
		expect( url ).not.toMatch( /orderby|paged|per_page/ );
	} );

	it( 'maps header clicks to orderby and back', () => {
		const keys = sortKeys( listColumns() );
		expect( keys.planned ).toBe( 'planned_at' );
		expect( keys.step ).toBeUndefined();
		expect(
			fromSorting( [ { id: 'planned', desc: false } ], keys )
		).toEqual( { orderby: 'planned_at', order: 'asc' } );
		expect(
			fromSorting( [ { id: 'planned', desc: true } ], keys )
		).toEqual( { orderby: 'planned_at', order: 'desc' } );
		expect( toSorting( 'due_at', 'desc', keys ) ).toEqual( [
			{ id: 'due', desc: true },
		] );
		expect( toSorting( '', 'asc', keys ) ).toEqual( [] );
	} );

	it( 'counts the rows shown', () => {
		expect( pageRange( 1, 50, 120 ) ).toEqual( {
			from: 1,
			to: 50,
			pages: 3,
		} );
		expect( pageRange( 3, 50, 120 ) ).toEqual( {
			from: 101,
			to: 120,
			pages: 3,
		} );
		expect( pageRange( 1, 50, 0 ) ).toEqual( { from: 0, to: 0, pages: 1 } );
	} );
} );

describe( 'list columns', () => {
	it( 'offers every column, Campaign included', () => {
		const ids = listColumns( { meta: META } ).map(
			( column ) => column.id
		);
		expect( ids ).toEqual( [
			'title',
			'ref',
			'status',
			'step',
			'post_type',
			'assignee',
			'planned',
			'due',
			'depends_on',
			'labels',
			'label:content_pillar',
			'label:audience',
			'campaign',
			'updated',
			'post_updated',
		] );
	} );

	it( 'offers no Campaign column without campaigns (TC-PLAN-005b)', () => {
		const { campaigns, ...free } = META;
		expect( campaigns ).toHaveLength( 1 );
		const ids = listColumns( { meta: free } ).map(
			( column ) => column.id
		);
		expect( ids ).not.toContain( 'campaign' );
		expect(
			visibleColumns(
				[ 'title', 'campaign' ],
				listColumns( { meta: free } )
			)
		).toEqual( [ 'title' ] );
	} );

	it( 'shows Status, Step and Due by default, Sites once the site has several', () => {
		expect( LIST_DEFAULT_COLUMNS ).toEqual( [
			'title',
			'status',
			'step',
			'due',
		] );
		const withSites = listColumns( {
			meta: { sites: [ { id: 1 }, { id: 2 } ] },
		} );
		expect( defaultColumns( withSites ) ).toContain( 'sites' );
	} );

	it( 'keeps the saved order, Title first, and drops columns no longer offered', () => {
		const columns = listColumns( { meta: META } );
		expect(
			visibleColumns(
				[ 'ref', 'label:audience', 'title', 'campaign', 'gone' ],
				columns
			)
		).toEqual( [ 'title', 'ref', 'label:audience', 'campaign' ] );
		expect( visibleColumns( [], columns ) ).toEqual( LIST_DEFAULT_COLUMNS );
	} );

	it( 'names a task’s labels from the label types', () => {
		const task = {
			labels: { content_pillar: [ 'pricing' ], audience: [ 'smb' ] },
		};
		expect( taskLabels( task, META ).map( ( l ) => l.name ) ).toEqual( [
			'Pricing',
			'SMB',
		] );
		expect(
			taskLabels( task, META, 'audience' ).map( ( l ) => l.name )
		).toEqual( [ 'SMB' ] );
	} );
} );

describe( 'bulk edit', () => {
	it( 'never offers Approved, Scheduled, Published or Needs changes', () => {
		expect( bulkStatuses( META ).map( ( s ) => s.slug ) ).toEqual( [
			'draft',
			'legal',
			'in-review',
		] );
	} );

	it( 'locks rows the person can’t edit', () => {
		expect( canEditTask( { can: { edit: false } } ) ).toBe( false );
		expect( canEditTask( { can: { edit: true } } ) ).toBe( true );
	} );

	it( 'reads the selection and the shift', () => {
		expect( selectedIds( { 3: true, 4: false, 9: true } ) ).toEqual( [
			3, 9,
		] );
		expect( parseShift( '+3' ) ).toBe( 3 );
		expect( parseShift( '-2' ) ).toBe( -2 );
		expect( parseShift( '0' ) ).toBeNull();
		expect( parseShift( '400' ) ).toBeNull();
		expect( parseShift( '1.5' ) ).toBeNull();
	} );

	it( 'reports partial results', () => {
		const result = {
			updated: [ 1, 2, 3 ],
			failed: [
				{ id: 4, code: 'rest_forbidden', message: 'No' },
				{ id: 5, code: 'eorb_transition_invalid', message: 'No' },
				{ id: 5, code: 'other', message: 'Again' },
			],
		};
		expect( bulkMessage( result, 5 ) ).toBe( '3 of 5 tasks updated' );
		expect( bulkMessage( { updated: [ 1, 2 ] }, 2 ) ).toBe(
			'2 tasks updated'
		);
		expect( failures( result ).map( ( f ) => f.id ) ).toEqual( [ 4, 5 ] );
	} );
} );

describe( 'column wrapping', () => {
	it( 'wraps lists, badges and custom fields so the table fits', () => {
		[
			'status',
			'labels',
			'campaign',
			'label:pillar',
			'field:market',
		].forEach( ( id ) => expect( columnWraps( id ) ).toBe( true ) );
	} );

	it( 'keeps dates, people and IDs on one line', () => {
		[ 'title', 'due', 'assignee', 'ref', 'updated' ].forEach( ( id ) =>
			expect( columnWraps( id ) ).toBe( false )
		);
	} );
} );

describe( 'status cell', () => {
	it( 'names a built-in status by its slug only', () => {
		expect( statusPillProps( { status: 'draft' }, null ) ).toEqual( {
			status: 'draft',
		} );
	} );

	it( 'gives a custom status its word and colour from the filter list', () => {
		const meta = {
			statuses: [
				{ slug: 'legal-check', label: 'Legal check', color: '#7c3aed' },
			],
		};
		expect(
			statusPillProps(
				{ status: 'legal-check', status_label: 'Legal' },
				meta
			)
		).toEqual( {
			status: 'legal-check',
			label: 'Legal check',
			color: '#7c3aed',
		} );
	} );

	it( 'still names a custom status before the filter list loads', () => {
		expect(
			statusPillProps(
				{ status: 'legal-check', status_label: 'Legal check' },
				null
			)
		).toEqual( {
			status: 'legal-check',
			label: 'Legal check',
			color: undefined,
		} );
	} );
} );
