/*
 * Focal point and crop previews on the featured image (EO-WF-040).
 *
 * @covers TC-WF-040 (unit part) previews Social ("Used when the post is shared"), Hero and
 *         Square update while the marker moves, with no request until saving.
 * @covers TC-WF-040c (unit part) the "(3 posts)" note shows before saving; saving sends
 *         `PUT /images/{id}/focal-point` and is announced.
 * @covers TC-WF-040d (unit part) a 1600 × 1000 image: Hero says "Smaller than 1920 × 800.
 *         Sites get it at 1600 × 800." and shows emea's icon.
 * @covers TC-WF-040f (unit part) → ×3 and Shift+↓ give "Focal point, 53% across, 60% down";
 *         previews are `aria-hidden`.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import FeaturedPreviews, { smallerNote } from '../FeaturedPreviews';

jest.mock( '@editorialorbit/ui', () => require( './support/ui' ), {
	virtual: true,
} );

const PREVIEWS = {
	attachment_id: 41,
	original: { width: 1600, height: 1000, url: 'https://s.test/large.png' },
	focal_point: { x: 0.5, y: 0.5 },
	focal_saved: false,
	can_edit: true,
	usage_count: 3,
	sizes: [
		{
			slug: 'social',
			name: 'Social',
			width: 1200,
			height: 630,
			use_for: [ 'social' ],
			sites: [],
		},
		{
			slug: 'hero',
			name: 'Hero',
			width: 1920,
			height: 800,
			use_for: [ 'featured_sites' ],
			sites: [
				{
					id: 3,
					name: 'emea.lumen.com',
					icon_url: 'https://emea.test/icon.png',
				},
			],
		},
		{
			slug: 'square',
			name: 'Square',
			width: 1080,
			height: 1080,
			use_for: [],
			sites: [],
		},
	],
};

const flush = () => act( () => new Promise( ( r ) => setTimeout( r, 0 ) ) );

function setup( data = PREVIEWS ) {
	const api = jest.fn( async ( path, options = {} ) => {
		if ( path === '/tasks/7/featured-image/previews' ) {
			return data;
		}
		if ( path === '/images/41/focal-point' && options.method === 'PUT' ) {
			return { focal_point: options.data, regenerating: true };
		}
		throw new Error( `unexpected ${ path }` );
	} );
	const view = render(
		<FeaturedPreviews
			task={ { id: 7 } }
			image={ { attachment_id: 41, full_url: 'https://s.test/full.png' } }
			api={ api }
		/>
	);
	return { api, ...view };
}

const previewImage = ( container, slug ) =>
	container.querySelector( `[data-size="${ slug }"] .eo-fip__crop img` );

beforeEach( () => toast.show.mockClear() );

describe( 'FeaturedPreviews', () => {
	it( 'lists every cropping size with its label and notes', async () => {
		const { container } = setup();
		await flush();
		expect(
			screen.getAllByText( 'Social · 1200 × 630' ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getAllByText( 'Hero · 1920 × 800' ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getAllByText( 'Square · 1080 × 1080' ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getByText( 'Used when the post is shared' )
		).toBeTruthy();
		expect(
			screen.getByText(
				'Smaller than 1920 × 800. Sites get it at 1600 × 800.'
			)
		).toBeTruthy();
		expect(
			container.querySelector(
				'[data-size="hero"] [data-site="emea.lumen.com"]'
			)
		).not.toBeNull();
		expect(
			container
				.querySelector( '.eo-fip__previews' )
				.getAttribute( 'aria-hidden' )
		).toBe( 'true' );
	} );

	it( 'moves by keyboard, updates every preview and asks nothing until saving', async () => {
		const { api, container } = setup();
		await flush();
		const before = previewImage( container, 'square' ).style.left;
		const marker = screen.getByRole( 'slider', { hidden: true } );
		// The image loads before the marker is live.
		fireEvent.load( container.querySelector( '.eo-fip__frame img' ) );
		fireEvent.keyDown( marker, { key: 'ArrowRight' } );
		fireEvent.keyDown( marker, { key: 'ArrowRight' } );
		fireEvent.keyDown( marker, { key: 'ArrowRight' } );
		fireEvent.keyDown( marker, { key: 'ArrowDown', shiftKey: true } );
		expect( marker.getAttribute( 'aria-valuetext' ) ).toBe(
			'Focal point, 53% across, 60% down'
		);
		expect( previewImage( container, 'square' ).style.left ).not.toBe(
			before
		);
		expect( api ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.getByText(
				'Changes the focal point everywhere this image is used (3 posts)'
			)
		).toBeTruthy();

		fireEvent.click( screen.getByText( 'Save focal point' ) );
		await flush();
		expect( api ).toHaveBeenLastCalledWith( '/images/41/focal-point', {
			method: 'PUT',
			data: { x: 0.53, y: 0.6 },
		} );
		expect(
			container.querySelector( '[aria-live="polite"]' ).textContent
		).toBe( 'Focal point saved. Sizes are being made again.' );
	} );

	it( 'is read-only without the right to edit the image', async () => {
		setup( { ...PREVIEWS, can_edit: false } );
		await flush();
		expect( screen.queryByText( 'Save focal point' ) ).toBeNull();
		expect( screen.getByRole( 'slider', { hidden: true } ).disabled ).toBe(
			true
		);
	} );

	it( 'says nothing when the size fits', () => {
		expect(
			smallerNote(
				{ width: 1200, height: 630 },
				{ width: 1600, height: 1000 },
				null
			)
		).toBe( '' );
	} );
} );
