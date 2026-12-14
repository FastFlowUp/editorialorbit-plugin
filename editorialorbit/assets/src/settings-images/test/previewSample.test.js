/*
 * The image size drawer's preview picks the most recent Library image with a focal point
 * (SCR-IMG-02, EO-IMG-012).
 *
 * @covers TC-IMG-012h (unit part) the preview's sample image
 */
import apiFetch from '@wordpress/api-fetch';
import { previewSample } from '../SizeDrawer';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '../../common/api', () => ( { errorMessage: () => '' } ) );

const image = ( id, mime = 'image/jpeg' ) => ( {
	id,
	source_url: `https://lumen.test/${ id }.jpg`,
	mime_type: mime,
	media_details: { width: 2400, height: 1500 },
} );

describe( 'previewSample', () => {
	it( 'takes the newest image that has a focal point', async () => {
		apiFetch.mockResolvedValueOnce( [
			image( 9, 'image/svg+xml' ),
			image( 8 ),
			image( 7 ),
		] );
		const api = jest.fn( async ( path ) =>
			path === '/images/7'
				? { focal_point: { x: 0.6, y: 0.4 } }
				: { focal_point: null }
		);
		expect( await previewSample( api ) ).toEqual( {
			url: 'https://lumen.test/7.jpg',
			width: 2400,
			height: 1500,
			focal: { x: 0.6, y: 0.4 },
		} );
	} );

	it( 'falls back to the newest image, then to none', async () => {
		apiFetch.mockResolvedValueOnce( [ image( 5 ) ] );
		const api = jest.fn().mockRejectedValue( new Error( 'no' ) );
		expect( ( await previewSample( api ) ).focal ).toBeNull();

		apiFetch.mockResolvedValueOnce( [] );
		expect( await previewSample( api ) ).toBeNull();
	} );
} );
