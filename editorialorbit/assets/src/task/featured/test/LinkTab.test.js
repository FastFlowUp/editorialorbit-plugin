/*
 * From a link in Choose featured image (M1-T136, SCR-WF-22) with stand-ins for Orbit UI.
 *
 * @covers TC-WF-044 (unit part) Get image sends `POST /media/from-url/preview` (the browser
 *         only shows the data-URL preview); the preview shows PNG · 1920 × 1080 · 1.2 MB and
 *         "From press.northwind.example"; Add to Library (the tab's primary) sends the token and
 *         the alt text, keeps the dialog open and selects the image; Use this image sets it
 *         with `source: link`.
 * @covers TC-WF-044b (unit part) a private address answers `403 eorb_url_blocked`: the field
 *         says "This address points to a private network, so it can’t be used."
 * @covers TC-WF-044g (unit part) an address that isn't http(s) is refused in the browser,
 *         with no request.
 * @covers TC-WF-044h (unit part) with `EORB_DISABLE_EXTERNAL_REQUESTS` the tab says "Adding
 *         images from a link is turned off on this site." as soon as it opens, with no field
 *         and no request; without `upload_files` there is no From a link tab.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => require( './support/ui-stand-ins' ), {
	virtual: true,
} );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { FeaturedImageDialog } from '../FeaturedImageDialog';
import { registerImageExtras } from '../register';
import { resetSlots } from '../slots';
import { featuredEntry, resetFeatured } from '../store';

const PREVIEW = {
	token: 'tok-1',
	preview_data_url: 'data:image/jpeg;base64,AAAA',
	mime: 'image/png',
	width: 1920,
	height: 1080,
	bytes: 1.2 * 1024 * 1024,
	filename: 'lumen-rollout.png',
	host: 'press.northwind.example',
	final_url: 'https://press.northwind.example/media/lumen-rollout.png',
};

function setup( { fromLink = true, canUpload = true, preview } = {} ) {
	const api = jest.fn( async ( path, options ) => {
		if ( path === '/media/from-url/preview' ) {
			if ( preview ) {
				throw preview;
			}
			return PREVIEW;
		}
		if ( path === '/media/from-url/import' ) {
			return {
				attachment_id: 55,
				url: 'https://site/uploads/lumen-rollout.png',
				mime: 'image/png',
				width: 1920,
				height: 1080,
				alt: options.data.alt,
			};
		}
		return {
			attachment_id: options?.data?.attachment_id,
			alt: options?.data?.alt,
			source: options?.data?.source,
			file: 'lumen-rollout.png',
		};
	} );
	const media = {
		list: jest.fn( async () => ( { data: [], total: 0, totalPages: 1 } ) ),
		get: jest.fn( async () => ( {} ) ),
		upload: jest.fn(),
	};
	const onOpenChange = jest.fn();
	render(
		<FeaturedImageDialog
			open
			onOpenChange={ onOpenChange }
			task={ { id: 9 } }
			boot={ {
				user: { id: 1 },
				task: {
					uploads: {
						can_upload: canUpload,
						max_size: 10 * 1024 * 1024,
						from_link: fromLink,
					},
				},
			} }
			api={ api }
			media={ media }
			initialTab="link"
		/>
	);
	return { api, onOpenChange };
}

const flush = () => act( () => new Promise( ( r ) => setTimeout( r, 0 ) ) );

// The tab's code loads on first show.
async function ready( options ) {
	const result = setup( options );
	await flush();
	await flush();
	return result;
}
const calls = ( api, path ) =>
	api.mock.calls.filter( ( [ called ] ) => called === path );

beforeEach( () => {
	resetSlots();
	registerImageExtras();
	resetFeatured();
	toast.show.mockClear();
	window.localStorage.clear();
	window.eorbFeaturedImage = {
		types: [ 'image/jpeg', 'image/png', 'image/webp', 'image/avif' ],
	};
	window.requestAnimationFrame = ( callback ) => callback();
} );

describe( 'From a link', () => {
	it( 'previews, adds to the Library and sets the image with source link', async () => {
		const { api, onOpenChange } = await ready();
		expect(
			screen
				.getByRole( 'tab', { name: 'From a link' } )
				.getAttribute( 'aria-selected' )
		).toBe( 'true' );

		fireEvent.change( screen.getByLabelText( 'Image address' ), {
			target: { value: PREVIEW.final_url },
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Get image' } ) );
		await flush();

		expect( calls( api, '/media/from-url/preview' )[ 0 ][ 1 ] ).toEqual(
			expect.objectContaining( {
				method: 'POST',
				data: { url: PREVIEW.final_url, task_id: 9 },
			} )
		);
		expect(
			screen.getByText( 'lumen-rollout.png · PNG · 1920 × 1080 · 1.2 MB' )
		).toBeTruthy();
		expect(
			screen.getByText( 'From press.northwind.example' )
		).toBeTruthy();
		expect( document.querySelector( 'img' ).getAttribute( 'src' ) ).toBe(
			PREVIEW.preview_data_url
		);

		// Add to Library is the primary and needs alt text first.
		expect( screen.getByTestId( 'disabled-reason' ).textContent ).toMatch(
			'Add alt text first'
		);
		fireEvent.change( screen.getByLabelText( 'Alt text' ), {
			target: { value: 'Lumen rollout plan' },
		} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add to Library' } )
		);
		await flush();

		expect( calls( api, '/media/from-url/import' )[ 0 ][ 1 ].data ).toEqual(
			expect.objectContaining( {
				token: 'tok-1',
				alt: 'Lumen rollout plan',
			} )
		);
		expect( onOpenChange ).not.toHaveBeenCalled();
		expect( toast.show ).toHaveBeenCalledWith(
			expect.objectContaining( { message: 'Added to the Library' } )
		);
		expect(
			screen.getByRole( 'region', { name: 'Selected image' } )
		).toBeTruthy();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Use this image' } )
		);
		await flush();
		const put = calls( api, '/tasks/9/featured-image' )[ 0 ][ 1 ];
		expect( put.data ).toEqual(
			expect.objectContaining( {
				attachment_id: 55,
				alt: 'Lumen rollout plan',
				source: 'link',
			} )
		);
		expect( featuredEntry( 9 ).image.attachment_id ).toBe( 55 );
	} );

	it( 'says a private address can’t be used', async () => {
		await ready( {
			preview: {
				code: 'eorb_url_blocked',
				message: 'raw',
				data: { status: 403 },
			},
		} );
		fireEvent.change( screen.getByLabelText( 'Image address' ), {
			target: { value: 'http://169.254.169.254/latest/meta-data/' },
		} );
		fireEvent.keyDown( screen.getByLabelText( 'Image address' ), {
			key: 'Enter',
		} );
		await flush();
		expect( screen.getByRole( 'alert' ).textContent ).toMatch(
			'This address points to a private network, so it can’t be used.'
		);
	} );

	it( 'refuses an address that isn’t http or https without a request', async () => {
		const { api } = await ready();
		fireEvent.change( screen.getByLabelText( 'Image address' ), {
			target: { value: 'file:///etc/passwd' },
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Get image' } ) );
		expect( screen.getByRole( 'alert' ).textContent ).toMatch(
			'Use a web address that starts with https:// or http://.'
		);
		expect( calls( api, '/media/from-url/preview' ) ).toHaveLength( 0 );
	} );

	it( 'says links are off when the site turned them off', async () => {
		const { api } = await ready( { fromLink: false } );
		expect(
			screen.getByText(
				'Adding images from a link is turned off on this site.'
			)
		).toBeTruthy();
		expect( screen.queryByLabelText( 'Image address' ) ).toBeNull();
		expect( calls( api, '/media/from-url/preview' ) ).toHaveLength( 0 );
	} );

	it( 'has no From a link tab without upload_files', async () => {
		await ready( { canUpload: false } );
		expect(
			screen.queryByRole( 'tab', { name: 'From a link' } )
		).toBeNull();
	} );
} );
