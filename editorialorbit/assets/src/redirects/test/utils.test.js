/*
 * Settings › Redirects helpers (SCR-SET-19).
 *
 * @covers TC-CORE-022q  filters in the URL, the form's request body and checks, plain words,
 *                       the import summary and the error report.
 */
import {
	bodyFromForm,
	errorReportCsv,
	formFromRedirect,
	hostsFromText,
	isFiltered,
	listQuery,
	originLabel,
	reportSummary,
	serverErrors,
	stateFromSearch,
	targetText,
	typeLabel,
	urlWithState,
	validateForm,
} from '../utils';

describe( 'redirects utils', () => {
	it( 'reads only known filters from the URL', () => {
		expect(
			stateFromSearch(
				'?page=eorb-settings&tab=redirects&r_status=attention&r_type=999&r_q=old'
			)
		).toEqual( { filters: { status: 'attention' }, search: 'old' } );
	} );

	it( 'writes filters to the URL and keeps the rest', () => {
		const url = urlWithState(
			'https://site.test/wp-admin/admin.php?page=eorb-settings&tab=redirects&r_type=302',
			{ status: 'disabled' },
			'promo'
		);
		const params = new URL( url ).searchParams;
		expect( params.get( 'tab' ) ).toBe( 'redirects' );
		expect( params.get( 'r_status' ) ).toBe( 'disabled' );
		expect( params.get( 'r_type' ) ).toBeNull();
		expect( params.get( 'r_q' ) ).toBe( 'promo' );
	} );

	it( 'builds the list query', () => {
		expect(
			listQuery( { type: '410' }, '  shop ', 2, {
				id: 'hits',
				desc: true,
			} )
		).toEqual( {
			search: 'shop',
			status: undefined,
			type: '410',
			origin: undefined,
			orderby: 'hits',
			order: 'desc',
			page: 2,
			per_page: 50,
		} );
		expect( listQuery( {}, '', 1, undefined ) ).toMatchObject( {
			orderby: 'created_at',
			order: 'desc',
		} );
		expect(
			listQuery( {}, '', 1, { id: 'source', desc: false } ).order
		).toBe( 'asc' );
		expect( isFiltered( {}, '  ' ) ).toBe( false );
		expect( isFiltered( { status: 'enabled' }, '' ) ).toBe( true );
	} );

	it( 'checks the form and turns it into the request body', () => {
		const empty = formFromRedirect( null );
		expect( Object.keys( validateForm( empty ) ) ).toEqual( [
			'source',
			'target_post_id',
		] );
		expect(
			Object.keys(
				validateForm( { ...empty, source: '/a/', targetKind: 'url' } )
			)
		).toEqual( [ 'target_url' ] );
		expect(
			validateForm( { ...empty, source: '/gone/', type: '410' } )
		).toEqual( {} );

		expect(
			bodyFromForm( {
				...empty,
				source: ' /old/ ',
				post: { id: 7, title: 'New' },
			} )
		).toEqual( {
			source: '/old/',
			status_code: 301,
			ignore_query: false,
			ignore_slash: true,
			enabled: true,
			note: '',
			target_type: 'post',
			target_post_id: 7,
		} );
		const gone = bodyFromForm( { ...empty, source: '/x/', type: '410' } );
		expect( gone.target_type ).toBeUndefined();
		expect( gone.status_code ).toBe( 410 );
	} );

	it( 'fills the form from a saved redirect', () => {
		const form = formFromRedirect( {
			id: 3,
			source: '/a/',
			status_code: 302,
			ignore_query: true,
			ignore_slash: false,
			enabled: false,
			note: 'Spring',
			target: { type: 'url', path: '/b/', url: 'https://site.test/b/' },
		} );
		expect( form ).toMatchObject( {
			targetKind: 'url',
			url: '/b/',
			type: '302',
			ignoreQuery: true,
			ignoreSlash: false,
			enabled: false,
		} );
	} );

	it( 'maps field errors from a refused save', () => {
		expect(
			serverErrors( {
				code: 'rest_invalid_param',
				data: { params: { source: 'No' } },
			} )
		).toEqual( { source: 'No' } );
		expect( serverErrors( { code: 'eorb_redirect_loop' } ) ).toBeNull();
	} );

	it( 'uses plain words', () => {
		expect( typeLabel( 410 ) ).toBe( 'Gone (410)' );
		expect( typeLabel( '301' ) ).toBe( 'Permanent (301)' );
		expect( originLabel( 'auto' ) ).toBe(
			'Added when the address changed'
		);
		expect(
			targetText( {
				status_code: 301,
				target: { type: 'post', title: 'Hello' },
			} )
		).toBe( 'Hello' );
		expect( targetText( { status_code: 410, target: {} } ) ).toContain(
			'410'
		);
	} );

	it( 'summarises an import and writes the error report', () => {
		expect(
			reportSummary( { dry_run: true, added: 2, updated: 1, skipped: 3 } )
		).toBe(
			'2 to add, 1 to update, 3 with problems. Nothing has changed yet.'
		);
		expect(
			reportSummary( {
				dry_run: false,
				added: 2,
				updated: 0,
				skipped: 0,
			} )
		).toBe( '2 added, 0 updated, 0 skipped.' );

		expect(
			errorReportCsv( [
				{ row: 4, source: '/wp-admin/', message: 'Can’t, sorry' },
				{ row: 5, source: '=cmd', message: 'Has "quotes", commas' },
			] )
		).toBe(
			'row,source,problem\n4,/wp-admin/,"Can’t, sorry"\n5,\'=cmd,"Has ""quotes"", commas"\n'
		);
	} );

	it( 'reads hosts typed one per line', () => {
		expect(
			hostsFromText( 'a.example.com\n b.example.com, ,c.test' )
		).toEqual( [ 'a.example.com', 'b.example.com', 'c.test' ] );
	} );
} );
