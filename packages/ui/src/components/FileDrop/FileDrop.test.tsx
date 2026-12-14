/**
 * FileDrop (components/file-drop.md).
 *
 * @covers TC-DS-004j accept PDF/DOCX, maxSize 10 MB: a 12 MB PDF is refused inline and
 *                    onFiles isn't called; a valid DOCX chosen with the button (Enter)
 *                    reaches onFiles
 */
import { fireEvent, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit } from '../../../tests/utils/render';
import { FileDrop, fileMatches } from './FileDrop';

const MB = 1024 * 1024;

const file = ( name: string, type: string, size: number ) => {
	const result = new File( [ 'x' ], name, { type } );
	Object.defineProperty( result, 'size', { value: size } );
	return result;
};

const accept = [ 'application/pdf', '.docx' ];

describe( 'FileDrop', () => {
	it( 'refuses a large drop and takes a chosen DOCX (TC-DS-004j)', async () => {
		const user = userEvent.setup();
		const onFiles = jest.fn();
		const { container } = renderOrbit(
			<FileDrop
				accept={ accept }
				maxSize={ 10 * MB }
				onFiles={ onFiles }
			/>
		);
		expect(
			screen.getByText( 'PDF or DOCX, up to 10 MB' )
		).toBeInTheDocument();
		const zone = container.querySelector(
			'.eo-file-drop__zone'
		) as HTMLElement;
		fireEvent.drop( zone, {
			dataTransfer: {
				files: [ file( 'brief.pdf', 'application/pdf', 12 * MB ) ],
				types: [ 'Files' ],
			},
		} );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			'This file is larger than 10 MB.'
		);
		expect( onFiles ).not.toHaveBeenCalled();

		const button = screen.getByRole( 'button', { name: 'Choose files' } );
		expect( button ).toHaveAccessibleDescription(
			'PDF or DOCX, up to 10 MB'
		);
		const input = container.querySelector(
			'input[type="file"]'
		) as HTMLInputElement;
		const click = jest.spyOn( input, 'click' );
		await user.tab();
		expect( button ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		expect( click ).toHaveBeenCalled();
		const docx = file(
			'brief.docx',
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			2 * MB
		);
		await user.upload( input, docx );
		expect( onFiles ).toHaveBeenCalledWith( [ docx ] );
		expect( screen.queryByRole( 'alert' ) ).not.toBeInTheDocument();
	} );

	it( 'speaks of one file when it takes one', () => {
		renderOrbit( <FileDrop multiple={ false } onFiles={ jest.fn() } /> );
		expect( screen.getByText( 'Drop a file here or' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Choose a file' } )
		).toBeInTheDocument();
	} );

	it( 'names the wrong type and lets valid files continue', () => {
		const onFiles = jest.fn();
		const { container } = renderOrbit(
			<FileDrop accept={ accept } onFiles={ onFiles } />
		);
		const pdf = file( 'brief.pdf', 'application/pdf', MB );
		fireEvent.drop(
			container.querySelector( '.eo-file-drop__zone' ) as HTMLElement,
			{
				dataTransfer: {
					files: [
						file( 'brief.pages', 'application/x-iwork', MB ),
						pdf,
					],
					types: [ 'Files' ],
				},
			}
		);
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			"brief.pages isn't a PDF or DOCX."
		);
		expect( onFiles ).toHaveBeenCalledWith( [ pdf ] );
	} );

	it( 'shows rows with progress, errors, retry and remove, and announces', () => {
		const onRemove = jest.fn();
		const onRetry = jest.fn();
		const { announce, rerender } = renderOrbit(
			<FileDrop
				onRemove={ onRemove }
				onRetry={ onRetry }
				items={ [
					{
						id: '1',
						name: 'brief-q4.pdf',
						size: 2.1 * MB,
						progress: 64,
					},
				] }
			/>
		);
		expect( screen.getByRole( 'progressbar' ) ).toBeInTheDocument();
		expect( screen.getByText( '2.1 MB' ) ).toBeInTheDocument();
		expect( announce ).toHaveBeenCalledWith(
			'Uploading brief-q4.pdf…',
			'polite'
		);
		rerender(
			<FileDrop
				onRemove={ onRemove }
				onRetry={ onRetry }
				items={ [
					{
						id: '1',
						name: 'brief-q4.pdf',
						size: 2.1 * MB,
						error: "Couldn't upload. Try again.",
					},
				] }
			/>
		);
		expect( announce ).toHaveBeenCalledWith(
			"Couldn't upload brief-q4.pdf.",
			'assertive'
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		expect( onRetry ).toHaveBeenCalledWith( '1' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Remove brief-q4.pdf' } )
		);
		expect( onRemove ).toHaveBeenCalledWith( '1' );
	} );

	it( 'matches MIME types, wildcards and extensions', () => {
		expect(
			fileMatches( file( 'a.png', 'image/png', 1 ), [ 'image/*' ] )
		).toBe( true );
		expect( fileMatches( file( 'a.DOCX', '', 1 ), [ '.docx' ] ) ).toBe(
			true
		);
		expect(
			fileMatches( file( 'a.txt', 'text/plain', 1 ), [
				'application/pdf',
			] )
		).toBe( false );
	} );
} );
