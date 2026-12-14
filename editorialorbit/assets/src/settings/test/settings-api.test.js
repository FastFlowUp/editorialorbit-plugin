/**
 * The settings REST client builds working addresses with plain and pretty permalinks.
 *
 * @author Rhythm Shahriar · me@rhy.io · rhy.io
 */
import apiFetch from '@wordpress/api-fetch';

import { createApi } from '../api';

jest.mock(
	'@wordpress/api-fetch',
	() => jest.fn( () => Promise.resolve( [] ) ),
	{ virtual: true }
);

describe( 'settings createApi', () => {
	beforeEach( () => apiFetch.mockClear() );

	it( 'joins a path with its own query to a plain-permalink root', async () => {
		const api = createApi( {
			restRoot:
				'http://example.test/index.php?rest_route=/editorialorbit/v1',
		} );
		await api( '/teams?per_page=100&include_members=1' );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].url ).toBe(
			'http://example.test/index.php?rest_route=/editorialorbit/v1/teams&per_page=100&include_members=1'
		);
	} );

	it( 'keeps pretty-permalink addresses as they were', async () => {
		const api = createApi( {
			restRoot: 'http://example.test/wp-json/editorialorbit/v1/',
		} );
		await api( '/auth/lockouts?per_page=100' );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].url ).toBe(
			'http://example.test/wp-json/editorialorbit/v1/auth/lockouts?per_page=100'
		);
	} );
} );
