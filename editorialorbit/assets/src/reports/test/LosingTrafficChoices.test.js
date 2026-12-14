/*
 * Reports › Losing traffic: the Label and Site filter choices (M4-T42).
 *
 * @covers TC-ANA-025 (unit part) the label filter lists every label by term ID, grouped by
 *         label type; the site filter lists the connected sites and hides without them.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@editorialorbit/ui/table', () => ( {} ), { virtual: true } );
jest.mock( '@editorialorbit/ui/chart', () => ( {} ), { virtual: true } );
jest.mock( '@editorialorbit/ui/date', () => ( {} ), { virtual: true } );

import apiFetch from '@wordpress/api-fetch';
// eslint-disable-next-line import/no-extraneous-dependencies
import { renderHook, waitFor } from '@testing-library/react';
import { useDecayChoices } from '../tabs/LosingTrafficTab';

describe( 'useDecayChoices', () => {
	it( 'lists labels by term ID and the connected sites', async () => {
		const api = jest.fn( ( path ) =>
			Promise.resolve(
				path === '/label-types'
					? [
							{
								slug: 'pillar',
								name: 'Content pillar',
								rest_base: 'eorb_label_pillar',
							},
					  ]
					: [ { id: 4, name: 'EMEA blog' } ]
			)
		);
		apiFetch.mockResolvedValue( [ { id: 12, name: 'Pricing' } ] );
		const { result } = renderHook( () => useDecayChoices( api ) );
		await waitFor( () => expect( result.current.sites.length ).toBe( 1 ) );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/eorb_label_pillar?per_page=100&_fields=id,name',
		} );
		expect( result.current.labels ).toEqual( [
			{ value: '12', label: 'Pricing', group: 'Content pillar' },
		] );
		expect( result.current.sites ).toEqual( [
			{ value: '4', label: 'EMEA blog' },
		] );
	} );

	it( 'offers no sites when the Sites module is off', async () => {
		const api = jest.fn( ( path ) =>
			path === '/sites'
				? Promise.reject( { code: 'rest_no_route' } )
				: Promise.resolve( [] )
		);
		const { result } = renderHook( () => useDecayChoices( api ) );
		await waitFor( () => expect( api ).toHaveBeenCalledTimes( 2 ) );
		expect( result.current ).toEqual( { labels: [], sites: [] } );
	} );
} );
