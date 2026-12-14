/*
 * The featured image's words and rules (M1-T133, EO-WF-039).
 *
 * @covers TC-WF-039b (unit part) a TIFF is refused with "photo.tiff isn't an image type you
 *         can upload here. Use JPEG, PNG or WebP."
 * @covers TC-WF-039e (unit part) empty alt text gives "Alt text is required. Describe what
 *         the image shows for people who can't see it."; the counter turns amber at 126.
 */
import {
	ALT_MAX,
	allowedTypes,
	altState,
	featuredError,
	fromMedia,
	isAllowedFile,
	moveIndex,
	pageItems,
	rulesText,
	saveToLibraryDefault,
	sourceText,
	summaryOf,
	tileName,
	typeNames,
	wrongTypeMessage,
} from '../model';

describe( 'featured image model', () => {
	it( 'requires alt text and turns the counter amber above 125', () => {
		expect( altState( '' ).error ).toBe(
			'Alt text is required. Describe what the image shows for people who can’t see it.'
		);
		expect( altState( '   ' ).error ).not.toBe( '' );
		expect( altState( 'x'.repeat( 125 ) ) ).toEqual( {
			count: 125,
			amber: false,
			error: '',
		} );
		expect( altState( 'x'.repeat( 126 ) ).amber ).toBe( true );
		expect( altState( 'x'.repeat( ALT_MAX + 1 ) ).error ).toContain(
			'250'
		);
	} );

	it( 'names the allowed types and refuses others in plain words', () => {
		const types = [ 'image/jpeg', 'image/png', 'image/webp' ];
		expect( typeNames( types ) ).toBe( 'JPEG, PNG or WebP' );
		expect( wrongTypeMessage( 'photo.tiff', types ) ).toBe(
			'photo.tiff isn’t an image type you can upload here. Use JPEG, PNG or WebP.'
		);
		// A format Settings › Images can refuse gets the server's sentence (TC-IMG-002).
		expect(
			wrongTypeMessage( 'IMG_2041.HEIC', [
				'image/jpeg',
				'image/gif',
				'image/png',
				'image/bmp',
				'image/tiff',
				'image/webp',
			] )
		).toBe(
			"This site doesn't accept HEIC files. Allowed: JPEG, PNG, WebP, GIF."
		);
		expect(
			isAllowedFile( { name: 'photo.tiff', type: 'image/tiff' }, types )
		).toBe( false );
		expect(
			isAllowedFile( { name: 'a.PNG', type: 'image/png' }, types )
		).toBe( true );
		expect( isAllowedFile( { name: 'a.webp', type: '' }, types ) ).toBe(
			true
		);
		expect( rulesText( types, 10 * 1024 * 1024 ) ).toBe(
			'JPEG, PNG or WebP · up to 10 MB · added to the Library'
		);
	} );

	it( 'takes the server’s types when it sends them', () => {
		expect(
			allowedTypes( { eorbFeaturedImage: { types: [ 'image/png' ] } } )
		).toEqual( [ 'image/png' ] );
		expect( allowedTypes( {} ) ).toContain( 'image/jpeg' );
	} );

	it( 'says where the image came from', () => {
		expect( sourceText( { source: 'library' } ) ).toBe(
			'From the Library'
		);
		expect(
			sourceText( {
				source: 'upload',
				uploaded_by: { name: 'Daniel Okafor' },
			} )
		).toBe( 'Uploaded by Daniel Okafor' );
		expect(
			sourceText( {
				source: 'link',
				source_url: 'https://press.example.com/a.png',
			} )
		).toBe( 'From a link · press.example.com' );
		expect(
			sourceText( { source: 'edit', edited_from: { file: 'a.png' } } )
		).toBe( 'Edited from a.png' );
	} );

	it( 'summarises the fold', () => {
		expect( summaryOf( null ) ).toEqual( {
			text: 'None yet',
			alert: false,
		} );
		expect(
			summaryOf( { alt: '', needs_alt: true, file: 'a.png' } )
		).toEqual( {
			text: 'Needs alt text',
			alert: true,
		} );
		expect(
			summaryOf( { alt: 'A', file: 'a.png', width: 2400, height: 1500 } )
				.text
		).toBe( 'a.png · 2400 × 1500' );
	} );

	it( 'reads a wp/v2/media item and names its tile', () => {
		const image = fromMedia( {
			id: 5,
			title: { rendered: 'Dashboard' },
			alt_text: '',
			caption: { rendered: '<p>The new &amp; improved</p>' },
			mime_type: 'image/png',
			source_url: 'https://site/uploads/dash.png',
			media_details: {
				width: 2400,
				height: 1500,
				filesize: 290000,
				file: '2026/12/dash.png',
				sizes: { medium: { source_url: 'https://site/m.png' } },
			},
		} );
		expect( image ).toMatchObject( {
			id: 5,
			title: 'Dashboard',
			file: 'dash.png',
			caption: 'The new & improved',
			thumb: 'https://site/m.png',
			width: 2400,
		} );
		expect( tileName( image ) ).toBe( 'Dashboard, no alt text' );
		expect( saveToLibraryDefault( { alt: '', caption: '' } ) ).toBe( true );
		expect( saveToLibraryDefault( { alt: 'Old', caption: '' } ) ).toBe(
			false
		);
	} );

	it( 'pages and moves through the grid', () => {
		expect( pageItems( 1, 3 ) ).toEqual( [ 1, 2, 3 ] );
		expect( pageItems( 1, 13 ) ).toEqual( [ 1, 2, '…', 13 ] );
		expect( pageItems( 7, 13 ) ).toEqual( [ 1, '…', 6, 7, 8, '…', 13 ] );
		expect( moveIndex( 'ArrowRight', 0, 24, 6 ) ).toBe( 1 );
		expect( moveIndex( 'ArrowDown', 2, 24, 6 ) ).toBe( 8 );
		expect( moveIndex( 'ArrowUp', 2, 24, 6 ) ).toBe( 0 );
		expect( moveIndex( 'End', 2, 24, 6 ) ).toBe( 23 );
		expect( moveIndex( 'a', 2, 24, 6 ) ).toBe( 2 );
	} );

	it( 'turns route errors into plain words', () => {
		expect( featuredError( { code: 'eorb_detached' } ) ).toContain(
			'WordPress'
		);
		expect(
			featuredError( { code: 'eorb_featured_alt_required' } )
		).toContain( 'Alt text is required' );
		expect( featuredError( { code: 'eorb_not_an_image' } ) ).toContain(
			'isn’t an image type'
		);
	} );
} );
