/*
 * Details › Featured image (M1-T133, SCR-WF-09) with stand-ins for Orbit UI.
 *
 * @covers TC-WF-039 (unit part) Featured image is a fold with the drop zone, Choose from
 *         Library and Upload when the task has none.
 * @covers TC-WF-039e (unit part) clearing Alt text and leaving the field shows "Alt text is
 *         required…" and saves nothing; the last saved text stays in the store.
 * @covers TC-WF-039f (unit part) an image without alt text says "Needs alt text".
 * @covers TC-WF-040e (unit part) admins get one line and a link to Settings › Modules when
 *         Image optimisation is off; nobody else does.
 * @covers TC-WF-039j (unit part) Remove sends DELETE and shows "Featured image removed" with
 *         Undo, which sends the undo token and brings the image back; view-only people get
 *         read-only fields with no drop zone, Replace or Remove; without `upload_files`
 *         only Choose from Library.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => require( './support/ui-stand-ins' ), {
	virtual: true,
} );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { FeaturedImageSection } from '../FeaturedImageSection';
import { featuredEntry, resetFeatured } from '../store';

const IMAGE = {
	attachment_id: 5,
	alt: 'Lumen onboarding dashboard',
	caption: 'The new checklist',
	source: 'library',
	file: 'lumen-onboarding-dashboard.png',
	width: 2400,
	height: 1500,
	thumb_url: 'https://site/m.png',
	full_url: 'https://site/full.png',
	needs_alt: false,
};

function setup( {
	image = IMAGE,
	can = { edit: true },
	canUpload = true,
	admin = false,
} = {} ) {
	const api = jest.fn( async ( path, options = {} ) => {
		if ( path === '/tasks/7/content' ) {
			return { featured_image: image };
		}
		if ( options.method === 'DELETE' ) {
			return {
				featured_image: null,
				undo_token: 'tok',
				undo_expires_at: '',
			};
		}
		if ( options.data?.undo_token ) {
			return IMAGE;
		}
		return { ...image, ...options.data };
	} );
	const media = {
		list: jest.fn( async () => ( { data: [], total: 0, totalPages: 1 } ) ),
		get: jest.fn( async () => ( { id: 5, alt_text: 'Own', caption: {} } ) ),
		upload: jest.fn(),
	};
	render(
		<FeaturedImageSection
			task={ { id: 7, can } }
			boot={ {
				user: { id: 1 },
				adminUrl: 'https://s.test/wp-admin/',
				can: { manage_settings: admin },
				task: { uploads: { can_upload: canUpload, max_size: 1e7 } },
			} }
			api={ api }
			media={ media }
		/>
	);
	return { api, media };
}

const flush = () => act( () => new Promise( ( r ) => setTimeout( r, 0 ) ) );

beforeEach( () => {
	resetFeatured();
	toast.show.mockClear();
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=eorb-task&id=7'
	);
	window.requestAnimationFrame = ( callback ) => callback();
} );

describe( 'FeaturedImageSection', () => {
	it( 'is a drop zone with Choose from Library and Upload when empty', async () => {
		setup( { image: null } );
		await flush();
		expect(
			screen.getByRole( 'region', { name: 'Featured image' } )
		).toBeTruthy();
		expect( screen.getByTestId( 'fold-summary' ).textContent ).toContain(
			'None yet'
		);
		expect(
			screen.getByText(
				'Add the image people see on the blog, in search results and when the post is shared.'
			)
		).toBeTruthy();
		expect( screen.getByText( 'Choose from Library' ) ).toBeTruthy();
		expect( screen.getByText( 'Upload' ) ).toBeTruthy();
		fireEvent.click( screen.getByText( 'Choose from Library' ) );
		await flush();
		expect(
			screen.getByRole( 'dialog', { name: 'Choose featured image' } )
		).toBeTruthy();
		expect( window.location.search ).toContain( 'dialog=featured-image' );
	} );

	it( 'offers only Choose from Library without upload rights', async () => {
		setup( { image: null, canUpload: false } );
		await flush();
		expect( screen.getByText( 'Choose from Library' ) ).toBeTruthy();
		expect( screen.queryByText( 'Upload' ) ).toBeNull();
		expect( screen.queryByText( 'Drop an image here' ) ).toBeNull();
	} );

	it( 'shows the image and refuses empty alt text', async () => {
		const { api } = setup();
		await flush();
		expect( screen.getByTestId( 'fold-summary' ).textContent ).toContain(
			'lumen-onboarding-dashboard.png · 2400 × 1500'
		);
		expect( screen.getByText( 'From the Library' ) ).toBeTruthy();
		const alt = screen.getByLabelText( 'Alt text' );
		fireEvent.change( alt, { target: { value: '' } } );
		fireEvent.blur( alt );
		expect( screen.getByRole( 'alert' ).textContent ).toContain(
			'Alt text is required. Describe what the image shows for people who can’t see it.'
		);
		expect( api ).not.toHaveBeenCalledWith(
			'/tasks/7/featured-image',
			expect.anything()
		);
		expect( featuredEntry( 7 ).image.alt ).toBe(
			'Lumen onboarding dashboard'
		);
		// A real change saves with the image's source.
		fireEvent.change( alt, { target: { value: 'New dashboard' } } );
		await act( async () => {
			fireEvent.blur( alt );
		} );
		expect( api ).toHaveBeenCalledWith( '/tasks/7/featured-image', {
			method: 'PUT',
			data: expect.objectContaining( {
				attachment_id: 5,
				alt: 'New dashboard',
				source: 'library',
			} ),
		} );
	} );

	it( 'tells admins where focal points come from when Image optimisation is off', async () => {
		setup( { admin: true } );
		await flush();
		const line = screen.getByText(
			/Focal point and crop previews come with Image optimisation\./
		);
		expect( line.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'https://s.test/wp-admin/admin.php?page=eorb-settings&tab=modules'
		);
	} );

	it( 'says nothing about focal points to people who can’t turn modules on', async () => {
		setup();
		await flush();
		expect(
			screen.queryByText( /Focal point and crop previews/ )
		).toBeNull();
	} );

	it( 'says "Needs alt text" for an image without it', async () => {
		setup( { image: { ...IMAGE, alt: '', needs_alt: true } } );
		await flush();
		expect( screen.getByTestId( 'fold-summary' ).textContent ).toContain(
			'Needs alt text'
		);
		expect( screen.getByRole( 'alert' ).textContent ).toContain(
			'Alt text is required.'
		);
	} );

	it( 'removes with Undo', async () => {
		const { api } = setup();
		await flush();
		await act( async () => {
			fireEvent.click( screen.getByText( 'Remove' ) );
		} );
		expect( api ).toHaveBeenCalledWith( '/tasks/7/featured-image', {
			method: 'DELETE',
		} );
		expect( featuredEntry( 7 ).image ).toBeNull();
		const call = toast.show.mock.calls.find(
			( [ options ] ) => options.message === 'Featured image removed'
		);
		expect( call ).toBeTruthy();
		await act( async () => {
			await call[ 0 ].onUndo();
		} );
		expect( api ).toHaveBeenCalledWith( '/tasks/7/featured-image', {
			method: 'PUT',
			data: { undo_token: 'tok' },
		} );
		expect( featuredEntry( 7 ).image.attachment_id ).toBe( 5 );
		expect( screen.getByLabelText( 'Alt text' ).value ).toBe(
			'Lumen onboarding dashboard'
		);
	} );

	it( 'is read-only for people who can only view the task', async () => {
		setup( { can: { edit: false } } );
		await flush();
		expect(
			screen.getByLabelText( 'Alt text' ).hasAttribute( 'readonly' )
		).toBe( true );
		expect( screen.queryByText( 'Replace' ) ).toBeNull();
		expect( screen.queryByText( 'Remove' ) ).toBeNull();
		expect(
			screen.queryByText( 'Also save to the image in the Library' )
		).toBeNull();
	} );
} );
