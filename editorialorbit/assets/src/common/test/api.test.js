/*
 * The shared REST client (M1-T11).
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import {
	buildUrl,
	createApi,
	errorMessage,
	fieldErrors,
	toQueryString,
} from '../api';

describe( 'toQueryString', () => {
	it( 'writes arrays as key[] and leaves empty values out', () => {
		expect(
			toQueryString( {
				status: [ 'draft', 'in-review' ],
				overdue: true,
				no_post: false,
				search: '',
				page: 2,
				missing: undefined,
			} )
		).toBe( 'status%5B%5D=draft&status%5B%5D=in-review&overdue=1&page=2' );
	} );
} );

describe( 'buildUrl', () => {
	it( 'joins pretty permalinks', () => {
		expect(
			buildUrl( 'https://site/wp-json/editorialorbit/v1/', '/tasks', {
				per_page: 5,
			} )
		).toBe( 'https://site/wp-json/editorialorbit/v1/tasks?per_page=5' );
	} );

	it( 'joins plain permalinks, whose root already has a query string', () => {
		expect(
			buildUrl(
				'https://site/?rest_route=/editorialorbit/v1',
				'/tasks?page=2',
				{ per_page: 5 }
			)
		).toBe(
			'https://site/?rest_route=/editorialorbit/v1/tasks&page=2&per_page=5'
		);
	} );
} );

describe( 'createApi', () => {
	it( 'uses the boot root and nonce', async () => {
		const fetcher = jest.fn().mockResolvedValue( { id: 1 } );
		const api = createApi(
			{
				restRoot: 'https://site/wp-json/editorialorbit/v1',
				restNonce: 'n1',
			},
			fetcher
		);
		await expect( api( '/tasks/1' ) ).resolves.toEqual( { id: 1 } );
		expect( fetcher ).toHaveBeenCalledWith(
			expect.objectContaining( {
				url: 'https://site/wp-json/editorialorbit/v1/tasks/1',
				method: 'GET',
				headers: { 'X-WP-Nonce': 'n1' },
				parse: true,
			} )
		);
	} );

	it( 'falls back to apiFetch paths without boot data', async () => {
		const fetcher = jest.fn().mockResolvedValue( [] );
		await createApi( {}, fetcher )( '/notifications', {
			query: { status: 'unread' },
		} );
		expect( fetcher.mock.calls[ 0 ][ 0 ].path ).toBe(
			'/editorialorbit/v1/notifications?status=unread'
		);
	} );

	it( 'reads the list headers', async () => {
		const headers = new Map( [
			[ 'X-WP-Total', '42' ],
			[ 'X-WP-TotalPages', '3' ],
			[ 'X-EO-Truncated', '1' ],
		] );
		const fetcher = jest.fn().mockResolvedValue( {
			json: async () => [ { id: 1 } ],
			headers: { get: ( name ) => headers.get( name ) ?? null },
		} );
		const result = await createApi( {}, fetcher ).list( '/tasks' );
		expect( result ).toMatchObject( {
			data: [ { id: 1 } ],
			total: 42,
			totalPages: 3,
			truncated: true,
		} );
	} );

	it( 'rejects list errors with the JSON body', async () => {
		const fetcher = jest.fn().mockRejectedValue( {
			json: async () => ( { code: 'rest_forbidden', message: 'No.' } ),
		} );
		await expect(
			createApi( {}, fetcher ).list( '/tasks' )
		).rejects.toEqual( {
			code: 'rest_forbidden',
			message: 'No.',
		} );
	} );
} );

describe( 'errors', () => {
	it( 'turns failures into sentences and field errors', () => {
		expect(
			errorMessage( { code: 'x', message: 'Choose a campaign' } )
		).toBe( 'Choose a campaign' );
		expect( errorMessage( {}, 'Couldn’t load tasks.' ) ).toBe(
			'Couldn’t load tasks.'
		);
		expect( errorMessage( { code: 'fetch_error', message: 'x' } ) ).toMatch(
			/connection/
		);
		expect(
			fieldErrors( { data: { params: { title: 'Too long' } } } )
		).toEqual( { title: 'Too long' } );
		expect( fieldErrors( {} ) ).toBeNull();
	} );
} );
