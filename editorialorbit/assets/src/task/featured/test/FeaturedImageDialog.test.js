/*
 * Choose featured image (M1-T133, SCR-WF-22) with stand-ins for Orbit UI.
 *
 * @covers TC-WF-039 (unit part) the Library tab lists only allowed images; alt text comes
 *         from the image; Use this image sends `PUT /tasks/{id}/featured-image` with
 *         `source: library` and says "Featured image set".
 * @covers TC-WF-039b (unit part) an allowed file is uploaded to `wp/v2/media` with a progress
 *         row, selected and set with `source: upload`; a TIFF is refused and never sent.
 * @covers TC-WF-039c (unit part) an image without alt text: the field is empty and focused,
 *         Use this image is disabled with "Add alt text first", and one character enables it.
 * @covers TC-WF-039j (unit part) without `upload_files` there is no Upload tab.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => require( './support/ui-stand-ins' ), {
	virtual: true,
} );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { FeaturedImageDialog } from '../FeaturedImageDialog';
import { featuredEntry, resetFeatured } from '../store';

const item = ( id, alt, mime = 'image/png' ) => ( {
	id,
	title: { rendered: `Image ${ id }` },
	alt_text: alt,
	caption: { rendered: '' },
	mime_type: mime,
	source_url: `https://site/${ id }.png`,
	media_details: { width: 1200, height: 800, file: `${ id }.png` },
} );

function setup( { canUpload = true, items } = {} ) {
	const api = jest.fn( async ( path, options ) => ( {
		attachment_id: options?.data?.attachment_id,
		alt: options?.data?.alt,
		caption: '',
		source: options?.data?.source,
		file: 'x.png',
	} ) );
	const media = {
		list: jest.fn( async () => ( {
			data: items || [
				item( 1, 'Lumen onboarding dashboard' ),
				item( 2, '' ),
				item( 3, '', 'image/tiff' ),
			],
			total: 3,
			totalPages: 1,
		} ) ),
		get: jest.fn(),
		upload: jest.fn( async ( file, onProgress ) => {
			onProgress( 40 );
			return item( 9, '' );
		} ),
	};
	const onOpenChange = jest.fn();
	const view = render(
		<FeaturedImageDialog
			open
			onOpenChange={ onOpenChange }
			task={ { id: 7 } }
			boot={ {
				user: { id: 1 },
				task: { uploads: { can_upload: canUpload, max_size: 1e7 } },
			} }
			api={ api }
			media={ media }
			initialTab="library"
		/>
	);
	return { api, media, onOpenChange, view };
}

const flush = () => act( () => new Promise( ( r ) => setTimeout( r, 0 ) ) );

beforeEach( () => {
	resetFeatured();
	toast.show.mockClear();
	window.localStorage.clear();
	window.eorbFeaturedImage = {
		types: [ 'image/jpeg', 'image/png', 'image/webp' ],
	};
	window.requestAnimationFrame = ( callback ) => callback();
} );

describe( 'FeaturedImageDialog', () => {
	it( 'lists allowed images and sets the one picked from the Library', async () => {
		const { api } = setup();
		await flush();
		const options = screen.getAllByRole( 'option' );
		// The TIFF isn't listed.
		expect( options ).toHaveLength( 2 );
		expect( options[ 0 ].getAttribute( 'aria-label' ) ).toBe(
			'Image 1, Lumen onboarding dashboard'
		);
		expect( options[ 1 ].getAttribute( 'aria-label' ) ).toBe(
			'Image 2, no alt text'
		);
		fireEvent.click( options[ 0 ] );
		expect( screen.getByLabelText( 'Alt text' ).value ).toBe(
			'Lumen onboarding dashboard'
		);
		// Its own text in the Library: "Also save" starts unticked.
		expect(
			screen.getByLabelText( 'Also save to the image in the Library' )
				.checked
		).toBe( false );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Use this image' ) );
		} );
		expect( api ).toHaveBeenCalledWith( '/tasks/7/featured-image', {
			method: 'PUT',
			data: {
				attachment_id: 1,
				alt: 'Lumen onboarding dashboard',
				caption: '',
				source: 'library',
				save_to_attachment: false,
			},
		} );
		expect( toast.show ).toHaveBeenCalledWith(
			expect.objectContaining( { message: 'Featured image set' } )
		);
		expect( featuredEntry( 7 ).image.attachment_id ).toBe( 1 );
	} );

	it( 'blocks Use this image until an image without alt text gets some', async () => {
		const { api } = setup();
		await flush();
		expect( screen.getByTestId( 'disabled-reason' ).textContent ).toContain(
			'Choose an image first'
		);
		fireEvent.click( screen.getAllByRole( 'option' )[ 1 ] );
		const alt = screen.getByLabelText( 'Alt text' );
		expect( alt.value ).toBe( '' );
		expect( document.activeElement ).toBe( alt );
		expect( screen.getByTestId( 'disabled-reason' ).textContent ).toContain(
			'Add alt text first'
		);
		fireEvent.click( screen.getByText( 'Use this image' ) );
		expect( api ).not.toHaveBeenCalled();
		// No text of its own: "Also save" starts ticked.
		expect(
			screen.getByLabelText( 'Also save to the image in the Library' )
				.checked
		).toBe( true );
		fireEvent.change( alt, { target: { value: 'A' } } );
		expect( screen.queryByTestId( 'disabled-reason' ) ).toBeNull();
		// Leaving it empty shows why.
		fireEvent.change( alt, { target: { value: '' } } );
		fireEvent.blur( alt );
		expect( screen.getByRole( 'alert' ).textContent ).toContain(
			'Alt text is required.'
		);
	} );

	it( 'uploads an allowed file with progress and sets it as an upload', async () => {
		const { api, media } = setup();
		await flush();
		fireEvent.click(
			screen.getByRole( 'tab', { name: 'Upload from computer' } )
		);
		const drop = screen.getByTestId( 'file-drop' );
		fireEvent.change( drop, {
			target: {
				files: [
					new File( [ 'x' ], 'photo.tiff', { type: 'image/tiff' } ),
				],
			},
		} );
		expect( screen.getByRole( 'alert' ).textContent ).toContain(
			'photo.tiff isn’t an image type you can upload here. Use JPEG, PNG or WebP.'
		);
		expect( media.upload ).not.toHaveBeenCalled();

		await act( async () => {
			fireEvent.change( drop, {
				target: {
					files: [
						new File( [ 'x' ], 'checklist-step-4.png', {
							type: 'image/png',
						} ),
					],
				},
			} );
		} );
		expect( media.upload ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByText( /checklist-step-4.png/ ) ).toBeTruthy();
		const alt = screen.getByLabelText( 'Alt text' );
		expect( document.activeElement ).toBe( alt );
		fireEvent.change( alt, {
			target: { value: 'Step 4 of the checklist' },
		} );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Use this image' ) );
		} );
		expect( api ).toHaveBeenCalledWith(
			'/tasks/7/featured-image',
			expect.objectContaining( {
				data: expect.objectContaining( {
					attachment_id: 9,
					source: 'upload',
				} ),
			} )
		);
	} );

	it( 'has no Upload tab without upload rights', async () => {
		setup( { canUpload: false } );
		await flush();
		expect(
			screen.queryByRole( 'tab', { name: 'Upload from computer' } )
		).toBeNull();
		expect( screen.getByRole( 'tab', { name: 'Library' } ) ).toBeTruthy();
	} );

	it( 'shows the server’s refusal in plain words and stays open', async () => {
		const { api } = setup();
		api.mockRejectedValueOnce( { code: 'eorb_detached' } );
		await flush();
		fireEvent.click( screen.getAllByRole( 'option' )[ 0 ] );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Use this image' ) );
		} );
		expect( screen.getByTestId( 'dialog-error' ).textContent ).toContain(
			'This post is edited in WordPress now.'
		);
	} );

	it( 'says when the Library is empty', async () => {
		setup( { items: [] } );
		await flush();
		expect(
			screen.getByText( 'No images in the Library yet.' )
		).toBeTruthy();
		fireEvent.click( screen.getByText( 'Upload an image' ) );
		expect( screen.getByTestId( 'file-drop' ) ).toBeTruthy();
	} );
} );
