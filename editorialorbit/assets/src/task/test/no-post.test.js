/*
 * "No post yet" on the Write tab (EO-PLAN-008, M1-T25).
 *
 * @covers TC-PLAN-008e (unit part) a task without a post offers Link existing post: posts of
 *         its type are found by title, any status but trash, and listed with their status.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );

import {
	LINKABLE_STATUSES,
	postFinder,
	postOptions,
	withQuery,
	wpRoot,
} from '../write/NoPost';

describe( 'Link existing post', () => {
	it( 'finds wp/v2 next to the plugin root, pretty or plain', () => {
		expect( wpRoot( 'https://site/wp-json/editorialorbit/v1/' ) ).toBe(
			'https://site/wp-json/wp/v2'
		);
		expect(
			withQuery(
				wpRoot( 'https://site/?rest_route=/editorialorbit/v1' ),
				{
					a: '1',
				}
			)
		).toBe( 'https://site/?rest_route=/wp/v2&a=1' );
	} );

	it( 'lists posts as title and status, decoding entities', () => {
		expect(
			postOptions(
				[
					{
						id: 7,
						title: { rendered: 'Q&amp;A' },
						status: 'publish',
					},
					{ id: 8, title: { rendered: '' }, status: 'draft' },
				],
				{ publish: 'Published' }
			)
		).toEqual( [
			{ value: '7', label: 'Q&A', hint: 'Published' },
			{ value: '8', label: '(no title) #8', hint: 'draft' },
		] );
	} );

	it( 'searches the type’s own route once it knows its rest_base', async () => {
		const fetcher = jest.fn( async ( { url } ) =>
			url.includes( '/types/' )
				? { rest_base: 'articles' }
				: [ { id: 3, title: { rendered: 'Launch' }, status: 'draft' } ]
		);
		const find = postFinder(
			{
				restRoot: 'https://site/wp-json/editorialorbit/v1',
				restNonce: 'n',
			},
			'article',
			fetcher
		);
		const options = await find( ' laun ' );
		await find( 'la' );
		expect( options ).toEqual( [
			{ value: '3', label: 'Launch', hint: 'Draft' },
		] );
		expect( fetcher ).toHaveBeenCalledTimes( 3 );
		const search = new URL( fetcher.mock.calls[ 1 ][ 0 ].url );
		expect( search.pathname ).toBe( '/wp-json/wp/v2/articles' );
		expect( search.searchParams.get( 'search' ) ).toBe( 'laun' );
		expect( search.searchParams.get( 'status' ) ).toBe(
			LINKABLE_STATUSES.join( ',' )
		);
		// TC-PLAN-008l: posts that already belong to a task aren't offered.
		expect( search.searchParams.get( 'eorb_without_task' ) ).toBe( '1' );
		expect( fetcher.mock.calls[ 1 ][ 0 ].headers ).toEqual( {
			'X-WP-Nonce': 'n',
		} );
	} );
} );
