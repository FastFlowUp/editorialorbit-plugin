/*
 * The Write strip thumbnail (M1-T133, SCR-WF-05) with stand-ins for Orbit UI.
 *
 * @covers TC-WF-039i (unit part) the thumbnail's tooltip is the alt text and clicking it
 *         opens Details at Featured image; without an image "Featured image" (plus icon) opens
 *         Choose featured image on Library.
 * @covers TC-WF-039f (unit part) without alt text the thumbnail has the red dot and
 *         "Needs alt text".
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => require( './support/ui-stand-ins' ), {
	virtual: true,
} );
jest.mock( '../FeaturedImageDialog', () => ( {
	FeaturedImageDialog: ( { open, initialTab } ) =>
		open ? <div role="dialog">{ `dialog:${ initialTab }` }</div> : null,
} ) );

// eslint-disable-next-line import/no-extraneous-dependencies
import { fireEvent, render, screen } from '@testing-library/react';
import { FIELD_JUMP } from '../../required';
import { FeaturedThumb } from '../FeaturedThumb';
import { resetFeatured } from '../store';

const IMAGE = {
	attachment_id: 5,
	alt: 'Lumen onboarding dashboard',
	thumb_url: 'https://site/m.png',
	needs_alt: false,
};

beforeEach( () => {
	resetFeatured();
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=eorb-task&id=7&tab=write'
	);
} );

describe( 'FeaturedThumb', () => {
	it( 'shows the image with its alt text and opens Details at Featured image', () => {
		const jumps = [];
		const onJump = ( event ) => jumps.push( event.detail.id );
		window.addEventListener( FIELD_JUMP, onJump );
		render(
			<FeaturedThumb
				task={ { id: 7, can: { edit: true } } }
				api={ jest.fn() }
				content={ { featured_image: IMAGE } }
			/>
		);
		const button = screen.getByRole( 'button', {
			name: 'Featured image: Lumen onboarding dashboard',
		} );
		expect( button.parentElement.getAttribute( 'data-tooltip' ) ).toBe(
			'Lumen onboarding dashboard'
		);
		fireEvent.click( button );
		expect( window.location.search ).toContain( 'tab=details' );
		expect( window.location.hash ).toBe( '#eo-detail-featured' );
		expect( jumps ).toEqual( [ 'eo-detail-featured' ] );
		window.removeEventListener( FIELD_JUMP, onJump );
	} );

	it( 'marks an image without alt text', () => {
		const { container } = render(
			<FeaturedThumb
				task={ { id: 7, can: { edit: true } } }
				api={ jest.fn() }
				content={ {
					featured_image: { ...IMAGE, alt: '', needs_alt: true },
				} }
			/>
		);
		expect(
			screen
				.getByRole( 'button', {
					name: 'Featured image, needs alt text',
				} )
				.parentElement.getAttribute( 'data-tooltip' )
		).toBe( 'Needs alt text' );
		expect(
			container.querySelector( '.eo-featured-thumb__dot' )
		).toBeTruthy();
	} );

	it( 'offers "Featured image" with a plus icon that opens the Library', async () => {
		render(
			<FeaturedThumb
				task={ { id: 7, can: { edit: true } } }
				api={ jest.fn() }
				content={ { featured_image: null } }
			/>
		);
		fireEvent.click( screen.getByText( 'Featured image' ) );
		// The dialog loads with its own chunk the first time it opens.
		expect( ( await screen.findByRole( 'dialog' ) ).textContent ).toContain(
			'dialog:library'
		);
	} );

	it( 'shows nothing to people who can’t edit a task without an image', () => {
		const { container } = render(
			<FeaturedThumb
				task={ { id: 7, can: { edit: false } } }
				api={ jest.fn() }
				content={ { featured_image: null } }
			/>
		);
		expect( container.innerHTML ).toBe( '' );
	} );
} );
