/*
 * Plan › List CSV with the AI share column and the AI-assisted filter (M3-T46, EO-AI-015).
 *
 * @covers TC-AI-015d (unit part) the filter sends `ai_assisted=yes|no`; the CSV has AI share.
 */
// Orbit UI is a script handle in WordPress; the helpers don't render it here.
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import {
	aiShareText,
	csvColumns,
	csvField,
	fetchAllTasks,
	listCsv,
} from '../csv';
import { listColumns } from '../columns';
import {
	filtersToParams,
	planFilterDefs,
	readPlanUrl,
} from '../../../../common/plan-filters';

const tasks = [
	{
		id: 1,
		ref: 'TSK-1',
		title: 'Written with help',
		status: 'draft',
		ai: { assisted: true, share: 18 },
	},
	{
		id: 2,
		ref: 'TSK-2',
		title: '=HYPERLINK("x")',
		status: 'draft',
		ai: { assisted: false, share: 0 },
	},
];

describe( 'List CSV', () => {
	it( 'adds AI share when the site offers it and defuses formulas', () => {
		const meta = { ai_assisted: true };
		const columns = csvColumns(
			[ 'title', 'ref' ],
			listColumns( { meta } ),
			meta
		);
		expect( columns.map( ( c ) => c.id ) ).toEqual( [
			'title',
			'ref',
			'ai_share',
		] );
		const text = listCsv( tasks, columns, meta );
		const lines = text.replace( /^\uFEFF/, '' ).split( '\r\n' );
		expect( lines[ 0 ] ).toBe( 'Title,Ref ID,AI share' );
		expect( lines[ 1 ] ).toBe( 'Written with help,TSK-1,18%' );
		expect( lines[ 2 ] ).toBe( `"'=HYPERLINK(""x"")",TSK-2,0%` );
	} );

	it( 'leaves AI share out when there is no AI help to report', () => {
		expect(
			csvColumns( [ 'title' ], listColumns( {} ), {} ).map(
				( c ) => c.id
			)
		).toEqual( [ 'title' ] );
		expect( listColumns( {} ).map( ( c ) => c.id ) ).not.toContain(
			'ai_share'
		);
		expect( aiShareText( { ai: { assisted: true, share: 140 } } ) ).toBe(
			'100%'
		);
		expect( csvField( 'a,b' ) ).toBe( '"a,b"' );
		expect( csvField( '@sum' ) ).toBe( "'@sum" );
	} );

	it( 'reads every page of the filtered list', async () => {
		const pages = [
			Array.from( { length: 100 }, ( _, i ) => ( { id: i } ) ),
			[ { id: 100 } ],
		];
		const api = {
			list: jest.fn( async ( path, { query } ) => ( {
				data: pages[ query.page - 1 ],
				total: 101,
			} ) ),
		};
		const found = await fetchAllTasks( api, { ai_assisted: 'yes' } );
		expect( found.tasks ).toHaveLength( 101 );
		expect( api.list ).toHaveBeenCalledTimes( 2 );
		expect( api.list.mock.calls[ 0 ][ 1 ].query ).toEqual( {
			ai_assisted: 'yes',
			page: 1,
			per_page: 100,
		} );
	} );
} );

describe( 'AI-assisted filter', () => {
	it( 'is offered only when the server says so and sends yes or no', () => {
		expect(
			planFilterDefs( {} ).find( ( def ) => def.id === 'ai_assisted' )
		).toBeUndefined();
		const def = planFilterDefs( { ai_assisted: true } ).find(
			( item ) => item.id === 'ai_assisted'
		);
		expect( def.type ).toBe( 'single' );
		expect( def.options.map( ( o ) => o.value ) ).toEqual( [
			'yes',
			'no',
		] );
		expect( filtersToParams( { ai_assisted: 'yes' } ) ).toEqual( {
			ai_assisted: 'yes',
		} );
		expect( filtersToParams( { ai_assisted: 'maybe' } ) ).toEqual( {} );
		expect( readPlanUrl( '?f[ai_assisted]=no' ).filters ).toEqual( {
			ai_assisted: 'no',
		} );
	} );
} );
