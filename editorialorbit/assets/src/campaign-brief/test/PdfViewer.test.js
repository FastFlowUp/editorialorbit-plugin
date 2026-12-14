/*
 * The campaign brief's PDF viewer (M1-T107, EO-BRF-008 AC2).
 *
 * @covers TC-BRF-008b (unit part) the PDF shows inline with page navigation, zoom and a
 *         download link; its text is in the page for screen readers.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { PdfViewer, nextZoom } from '../PdfViewer';

jest.mock( '../pdfjs', () => ( { loadPdfJs: jest.fn() } ) );

jest.mock(
	'@editorialorbit/ui',
	() => ( {
		Button: ( { children, onClick } ) => (
			<button type="button" onClick={ onClick }>
				{ children }
			</button>
		),
		IconButton: ( { label, onClick, disabled } ) => (
			<button type="button" onClick={ onClick } disabled={ disabled }>
				{ label }
			</button>
		),
		IconChevronLeft: 'l',
		IconChevronRight: 'r',
		IconMinus: '-',
		IconPlus: '+',
		Skeleton: ( { label } ) => <p>{ label }</p>,
	} ),
	{ virtual: true }
);

/**
 * A pdf.js stand-in with some pages.
 *
 * @param {number} pages Pages.
 * @return {Object} Module and the page requests.
 */
function fakePdfJs( pages ) {
	const asked = [];
	const doc = {
		numPages: pages,
		getPage: ( number ) => {
			asked.push( number );
			return Promise.resolve( {
				getViewport: ( { scale } ) => ( {
					width: 600 * scale,
					height: 800 * scale,
				} ),
				render: () => ( { promise: Promise.resolve(), cancel() {} } ),
				getTextContent: () =>
					Promise.resolve( {
						items: [ { str: `Text of page ${ number }` } ],
					} ),
			} );
		},
	};
	return {
		asked,
		module: {
			getDocument: jest.fn( () => ( {
				promise: Promise.resolve( doc ),
				destroy() {},
			} ) ),
		},
	};
}

describe( 'PdfViewer', () => {
	beforeAll( () => {
		window.HTMLCanvasElement.prototype.getContext = () => ( {} );
	} );

	it( 'steps through zoom levels', () => {
		expect( nextZoom( 100, 1 ) ).toBe( 125 );
		expect( nextZoom( 50, -1 ) ).toBe( 50 );
		expect( nextZoom( 200, 1 ) ).toBe( 200 );
		expect( nextZoom( 33, 1 ) ).toBe( 125 );
	} );

	it( 'shows pages with navigation, zoom and a download link', async () => {
		const pdf = fakePdfJs( 12 );
		const onPages = jest.fn();
		render(
			<PdfViewer
				url="/uploads/brief.pdf"
				filename="brief.pdf"
				load={ () => Promise.resolve( pdf.module ) }
				onPages={ onPages }
			/>
		);
		await act( async () => {} );

		expect( pdf.module.getDocument ).toHaveBeenCalledWith( {
			url: '/uploads/brief.pdf',
			withCredentials: true,
		} );
		expect( onPages ).toHaveBeenCalledWith( 12 );
		expect( screen.getByText( '1 / 12' ) ).toBeTruthy();
		expect( screen.getByText( 'Text of page 1' ) ).toBeTruthy();
		expect(
			screen.getByRole( 'button', { name: 'Previous page' } ).disabled
		).toBe( true );

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Next page' } )
			);
		} );
		expect( screen.getByText( '2 / 12' ) ).toBeTruthy();
		expect( pdf.asked ).toContain( 2 );

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Zoom in' } )
			);
		} );
		expect( screen.getByText( '125%' ) ).toBeTruthy();

		const download = screen.getByRole( 'link', { name: 'Download' } );
		expect( download.getAttribute( 'href' ) ).toBe( '/uploads/brief.pdf' );
		expect( download.getAttribute( 'download' ) ).toBe( 'brief.pdf' );
	} );

	it( 'keeps the download link when the PDF can’t be shown', async () => {
		render(
			<PdfViewer
				url="/uploads/broken.pdf"
				filename="broken.pdf"
				load={ () => Promise.reject( new Error( 'no' ) ) }
			/>
		);
		await act( async () => {} );
		expect( screen.getByText( /can’t be shown here/ ) ).toBeTruthy();
		expect( screen.getByRole( 'link', { name: 'Download' } ) ).toBeTruthy();
	} );
} );
