/*
 * Edit image (M1-T136, SCR-WF-23) with stand-ins for Orbit UI.
 *
 * @covers TC-WF-045 (unit part) 1.91:1 and Width 1200 with Lock ratio give 1200 × 628; Save as
 *         new version sends `POST /images/{id}/edit` with the crop in original pixels, the
 *         resize, `set_featured` and `task_id`; the new version becomes the featured image and
 *         the toast says "Saved as a new version. The original is kept."
 * @covers TC-WF-045d (unit part) after turn, flip and crop, Reset leaves nothing to save.
 * @covers TC-WF-045e (unit part) Undo puts the original back with `PUT /featured-image`.
 * @covers TC-WF-045f (unit part) a small crop shows the amber note and still saves; without
 *         `upload_files` there is no Edit image; an image the server can't edit has the button
 *         disabled with the reason.
 * @covers TC-WF-045g (unit part) the crop box is a focusable group named with its size; arrow
 *         keys move it and the new size is announced; the turn and flip buttons have names.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => require( './support/ui-stand-ins' ), {
	virtual: true,
} );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { ImageEditDialog } from '../ImageEditDialog';
import { FeaturedImageSection } from '../FeaturedImageSection';
import { registerImageExtras } from '../register';
import { resetSlots } from '../slots';
import { featuredEntry, resetFeatured, setFeatured } from '../store';

const ORIGINAL = {
	attachment_id: 812,
	alt: 'Lumen onboarding dashboard',
	caption: 'The checklist',
	source: 'library',
	file: 'lumen-onboarding-dashboard.png',
	width: 2400,
	height: 1500,
	mime: 'image/png',
	thumb_url: 'https://site/uploads/lumen-768.png',
	full_url: 'https://site/uploads/lumen.png',
	needs_alt: false,
	edit: { editable: true, reason: null, width: 2400, height: 1500 },
};

const VERSION = {
	...ORIGINAL,
	attachment_id: 900,
	source: 'edit',
	file: 'lumen-onboarding-dashboard-edited-1.png',
	width: 1200,
	height: 628,
	edited_from: { attachment_id: 812, file: ORIGINAL.file },
};

function api() {
	return jest.fn( async ( path, options ) => {
		if ( path === '/images/812/edit' ) {
			return {
				attachment_id: 900,
				edited_from: 812,
				url: 'https://site/uploads/v.png',
				width: 1200,
				height: 628,
				mime: 'image/png',
				file: VERSION.file,
				featured_image: VERSION,
			};
		}
		if ( path === '/tasks/9/featured-image' ) {
			return { ...ORIGINAL, ...options.data };
		}
		return {};
	} );
}

const flush = () => act( () => new Promise( ( r ) => setTimeout( r, 0 ) ) );
const save = () =>
	screen.getByRole( 'button', { name: 'Save as new version' } );

function open( image = ORIGINAL ) {
	const fetcher = api();
	const onSaved = jest.fn( ( next ) => setFeatured( 9, next ) );
	render(
		<ImageEditDialog
			open
			onOpenChange={ jest.fn() }
			image={ image }
			task={ { id: 9 } }
			api={ fetcher }
			onSaved={ onSaved }
		/>
	);
	fireEvent.load( document.querySelector( '.eo-image-edit__image' ) );
	return { fetcher, onSaved };
}

beforeEach( () => {
	resetSlots();
	resetFeatured();
	toast.show.mockClear();
	window.requestAnimationFrame = ( callback ) => callback();
} );

describe( 'ImageEditDialog', () => {
	it( 'crops to Social at 1200 × 628 and saves a new featured version', async () => {
		const { fetcher, onSaved } = open();
		expect(
			screen.getByRole( 'dialog', {
				name: 'Edit image · lumen-onboarding-dashboard.png',
			} )
		).toBeTruthy();
		expect( screen.getByTestId( 'disabled-reason' ).textContent ).toMatch(
			'Change something first'
		);

		fireEvent.click(
			screen.getByRole( 'radio', { name: '1.91:1 (Social)' } )
		);
		fireEvent.change( screen.getByLabelText( 'Width' ), {
			target: { value: '1200' },
		} );
		expect( screen.getByLabelText( 'Height' ).value ).toBe( '628' );
		expect( screen.getByText( 'Crop area 2400 × 1257 px' ) ).toBeTruthy();

		fireEvent.click( save() );
		await flush();

		const [ path, options ] = fetcher.mock.calls[ 0 ];
		expect( path ).toBe( '/images/812/edit' );
		expect( options.data ).toEqual( {
			crop: { x: 0, y: 122, w: 2400, h: 1257 },
			rotate: 0,
			flip: { h: false, v: false },
			resize: { width: 1200, height: 628 },
			task_id: 9,
			set_featured: true,
		} );
		expect( onSaved ).toHaveBeenCalledWith( VERSION );
		expect( featuredEntry( 9 ).image.attachment_id ).toBe( 900 );
		const shown = toast.show.mock.calls[ 0 ][ 0 ];
		expect( shown.message ).toBe(
			'Saved as a new version. The original is kept.'
		);

		// Undo puts the original back; the version stays in the Library.
		await act( () => shown.onUndo() );
		const put = fetcher.mock.calls.find(
			( [ called ] ) => called === '/tasks/9/featured-image'
		);
		expect( put[ 1 ] ).toEqual(
			expect.objectContaining( {
				method: 'PUT',
				data: {
					attachment_id: 812,
					alt: ORIGINAL.alt,
					caption: ORIGINAL.caption,
					source: 'library',
				},
			} )
		);
		expect( featuredEntry( 9 ).image.attachment_id ).toBe( 812 );
	} );

	it( 'resets turn, flip and crop to the original', () => {
		open();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Rotate right' } )
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Flip vertically' } )
		);
		fireEvent.click( screen.getByRole( 'radio', { name: '1:1' } ) );
		expect( screen.queryByTestId( 'disabled-reason' ) ).toBeNull();

		fireEvent.click( screen.getByRole( 'button', { name: 'Reset' } ) );
		expect( screen.getByTestId( 'disabled-reason' ).textContent ).toMatch(
			'Change something first'
		);
		expect( screen.getByLabelText( 'Width' ).value ).toBe( '2400' );
	} );

	it( 'notes a small result and still saves it', async () => {
		const { fetcher } = open();
		fireEvent.click( screen.getByRole( 'switch', { name: 'Lock ratio' } ) );
		fireEvent.change( screen.getByLabelText( 'Width' ), {
			target: { value: '300' },
		} );
		fireEvent.change( screen.getByLabelText( 'Height' ), {
			target: { value: '150' },
		} );
		expect(
			screen.getByText(
				'This image is small and may look blurry when shared.'
			)
		).toBeTruthy();
		fireEvent.click( save() );
		await flush();
		expect( fetcher.mock.calls[ 0 ][ 1 ].data.resize ).toEqual( {
			width: 300,
			height: 150,
		} );
	} );

	it( 'moves the crop with the keyboard and announces its size', () => {
		open();
		fireEvent.click( screen.getByRole( 'radio', { name: '1:1' } ) );
		const box = screen.getByRole( 'group', {
			name: 'Crop area, 1500 by 1500 pixels',
		} );
		expect( box.getAttribute( 'tabindex' ) ).toBe( '0' );
		const before = box.style.left;
		fireEvent.keyDown( box, { key: 'ArrowLeft', shiftKey: true } );
		expect( box.style.left ).not.toBe( before );
		fireEvent.keyDown( box, { key: 'ArrowRight', altKey: true } );
		expect(
			document.querySelector( '[aria-live="polite"]' ).textContent
		).toMatch( /Crop area, \d+ by \d+ pixels/ );
		[ 'Rotate left', 'Rotate right', 'Flip horizontally' ].forEach(
			( name ) =>
				expect( screen.getByRole( 'button', { name } ) ).toBeTruthy()
		);
	} );

	it( 'shows the server’s save error in plain words', async () => {
		const fetcher = jest.fn( async () => {
			throw { code: 'eorb_image_edit_failed', message: 'raw' };
		} );
		render(
			<ImageEditDialog
				open
				onOpenChange={ jest.fn() }
				image={ ORIGINAL }
				task={ { id: 9 } }
				api={ fetcher }
			/>
		);
		fireEvent.load( document.querySelector( '.eo-image-edit__image' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Rotate left' } )
		);
		fireEvent.click( save() );
		await flush();
		expect( screen.getByTestId( 'dialog-error' ).textContent ).toMatch(
			'Couldn’t save the new version. Try again.'
		);
	} );
} );

describe( 'Edit image in Details', () => {
	const section = async ( image, canUpload = true ) => {
		setFeatured( 9, image, { announce: false } );
		render(
			<FeaturedImageSection
				task={ { id: 9, can: { edit: true } } }
				boot={ {
					user: { id: 1 },
					task: { uploads: { can_upload: canUpload } },
				} }
				api={ api() }
				media={ { get: jest.fn( async () => ( {} ) ) } }
			/>
		);
		await flush();
	};

	beforeEach( () => registerImageExtras() );

	it( 'is disabled with the reason when the server can’t edit the image', async () => {
		await section( {
			...ORIGINAL,
			mime: 'image/avif',
			edit: {
				editable: false,
				reason: 'This server can’t edit AVIF images.',
				width: 0,
				height: 0,
			},
		} );
		const button = screen.getByRole( 'button', { name: 'Edit image' } );
		expect( button.disabled ).toBe( true );
		expect( button.getAttribute( 'title' ) ).toBe(
			'This server can’t edit AVIF images.'
		);
	} );

	it( 'isn’t there without upload_files', async () => {
		await section( ORIGINAL, false );
		expect(
			screen.queryByRole( 'button', { name: 'Edit image' } )
		).toBeNull();
	} );
} );
