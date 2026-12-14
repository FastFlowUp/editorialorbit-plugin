import {
	expiryTime,
	openPreview,
	requestPreview,
	sharePreviewLink,
} from '../previews';

const LINK = {
	preview_url: 'http://site.test/?eorb_preview=9&eorb_exp=1&eorb_sig=ab',
	expires_at: '2026-12-04T14:32:00+00:00',
};
const dates = {
	format: ( value, style ) => ( style === 'time' ? '14:32' : value ),
};

describe( 'previews (TC-WF-034, TC-WF-035)', () => {
	it( 'posts to the previews route with share', async () => {
		const api = jest.fn().mockResolvedValue( LINK );
		await requestPreview( api, 7, true );
		expect( api ).toHaveBeenCalledWith( '/tasks/7/previews', {
			method: 'POST',
			data: { share: true },
		} );
	} );

	it( 'opens the tab inside the click and then points it at the link', async () => {
		const tab = { location: { href: '' }, close: jest.fn() };
		const win = { open: jest.fn().mockReturnValue( tab ) };
		const api = jest.fn().mockResolvedValue( LINK );

		await openPreview( api, 7, win );

		expect( win.open ).toHaveBeenCalledWith( '', '_blank' );
		expect( tab.location.href ).toBe( LINK.preview_url );
		expect( tab.opener ).toBeNull();
		expect( api.mock.calls[ 0 ][ 1 ].data.share ).toBe( false );
	} );

	it( 'closes the tab when the preview fails', async () => {
		const tab = { location: { href: '' }, close: jest.fn() };
		const win = { open: jest.fn().mockReturnValue( tab ) };
		const api = jest.fn().mockRejectedValue( {
			code: 'eorb_no_content',
			message: 'Write something first',
		} );

		await expect( openPreview( api, 7, win ) ).rejects.toMatchObject( {
			code: 'eorb_no_content',
		} );
		expect( tab.close ).toHaveBeenCalled();
	} );

	it( 'copies the link and says until when it works', async () => {
		const clipboard = { writeText: jest.fn().mockResolvedValue() };
		const api = jest.fn().mockResolvedValue( LINK );

		const result = await sharePreviewLink( api, 7, dates, clipboard );

		expect( clipboard.writeText ).toHaveBeenCalledWith( LINK.preview_url );
		expect( result.copied ).toBe( true );
		expect( result.message ).toBe( 'Link copied · works until 14:32' );
		expect( api.mock.calls[ 0 ][ 1 ].data.share ).toBe( true );
	} );

	it( 'falls back when the clipboard is refused', async () => {
		const clipboard = {
			writeText: jest.fn().mockRejectedValue( new Error( 'no' ) ),
		};
		const result = await sharePreviewLink(
			jest.fn().mockResolvedValue( LINK ),
			7,
			dates,
			clipboard
		);
		expect( result.copied ).toBe( false );
		expect( result.url ).toBe( LINK.preview_url );
	} );

	it( 'formats the expiry without an adapter', () => {
		expect( expiryTime( 'nope' ) ).toBe( '' );
		expect( expiryTime( LINK.expires_at ) ).toMatch( /^\d{2}:\d{2}$/ );
	} );

	// R308: the toast's time is the site's, not the browser's.
	it( 'formats the expiry in the site time zone', () => {
		// Like Orbit UI's adapter (`format( value, style )`) for a site in Tokyo.
		const site = {
			format: ( value, style ) =>
				style === 'time'
					? new Intl.DateTimeFormat( 'en-GB', {
							timeZone: 'Asia/Tokyo',
							hour: '2-digit',
							minute: '2-digit',
					  } ).format( new Date( value ) )
					: '',
		};
		expect( expiryTime( LINK.expires_at, site ) ).toBe( '23:32' );
	} );
} );
