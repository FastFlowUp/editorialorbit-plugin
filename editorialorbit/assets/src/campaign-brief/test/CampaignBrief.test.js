/*
 * Campaign page › Brief tab (M1-T107, EO-BRF-008).
 *
 * @covers TC-BRF-008 (unit part) no brief: Upload a document, From a template, Write a brief;
 *         the template choice opens the form with the template's sections and saves
 *         `{kind: structured, template_key}`.
 * @covers TC-BRF-008b (unit part) an uploaded PDF shows the inline viewer and a download link;
 *         uploading sends the file to the Media Library, then `PUT …/brief`.
 * @covers TC-BRF-008c (unit part) an uploaded DOCX shows its read-only HTML with the original
 *         to download.
 * @covers TC-BRF-008 (unit part, R565) a campaign whose payload says `has_brief: false`
 *         shows "No brief yet" without asking for the brief (no 404 in the console).
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { CampaignBrief } from '../CampaignBrief';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '../campaign-brief.scss', () => ( {} ), { virtual: true } );
jest.mock( '../../task/brief/brief.scss', () => ( {} ), { virtual: true } );
jest.mock( '../PdfViewer', () => ( {
	PdfViewer: ( { url } ) => <div data-testid="pdf" data-url={ url } />,
} ) );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const { cloneElement, useState } = jest.requireActual( 'react' );
		const toast = { show: jest.fn() };
		const Dialog = ( {
			open,
			title,
			children,
			primaryAction,
			onOpenChange,
		} ) => {
			const [ error, setError ] = useState( '' );
			if ( ! open ) {
				return null;
			}
			const run = async () => {
				setError( '' );
				try {
					await primaryAction.onAction();
					onOpenChange( false );
				} catch ( reason ) {
					setError( reason?.message || '' );
				}
			};
			return (
				<div role="dialog" aria-label={ title }>
					{ error && <p>{ error }</p> }
					{ children }
					{ primaryAction && (
						<button type="button" onClick={ run }>
							{ primaryAction.label }
						</button>
					) }
				</div>
			);
		};
		const FormField = ( { id, label, error, children } ) => (
			<div>
				<label htmlFor={ id }>{ label }</label>
				{ cloneElement( children, { id } ) }
				{ error && <p>{ error }</p> }
			</div>
		);
		FormField.ErrorSummary = () => null;
		const field = ( { id, value, onChange } ) => (
			<input
				id={ id }
				value={ value }
				onChange={ ( event ) => onChange( event.target.value ) }
			/>
		);
		const Button = ( { children, onClick } ) => (
			<button type="button" onClick={ onClick }>
				{ children }
			</button>
		);
		return {
			__toast: toast,
			useToast: () => toast,
			useDateAdapter: () => ( {
				today: () => '2026-12-04',
				toLocalDate: ( value ) => String( value ).slice( 0, 10 ),
			} ),
			Banner: ( { children } ) => <div role="status">{ children }</div>,
			Button,
			IconButton: ( { label, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ label }
				</button>
			),
			IconClose: () => null,
			IconUpload: 'upload',
			Dialog,
			EmptyState: ( { message, action } ) => (
				<div>
					<p>{ message }</p>
					{ action }
				</div>
			),
			FileDrop: ( { onFiles, items } ) => (
				<div>
					<input
						type="file"
						aria-label="Choose files"
						onChange={ ( event ) =>
							onFiles( Array.from( event.target.files ) )
						}
					/>
					{ ( items || [] ).map( ( item ) => (
						<p key={ item.id }>{ item.error || item.name }</p>
					) ) }
				</div>
			),
			FormField,
			Input: field,
			Textarea: field,
			Menu: ( { trigger, items } ) => (
				<div>
					{ trigger }
					{ items.map( ( item ) => (
						<button
							key={ item.id }
							type="button"
							onClick={ item.onSelect }
						>
							{ item.label }
						</button>
					) ) }
				</div>
			),
			RadioGroup: ( { options, value, onChange } ) => (
				<div role="radiogroup">
					{ options.map( ( option ) => (
						<button
							key={ option.value }
							type="button"
							role="radio"
							aria-checked={ value === option.value }
							onClick={ () => onChange( option.value ) }
						>
							{ option.label }
						</button>
					) ) }
				</div>
			),
			Skeleton: ( { label } ) => <p>{ label }</p>,
		};
	},
	{ virtual: true }
);

const STANDARD = {
	key: 'standard',
	name: 'Standard brief',
	sections: [
		{ key: 'objective', label: 'Objective', required: true },
		{ key: 'audience', label: 'Audience' },
	],
};
const LAUNCH = {
	key: 'launch',
	name: 'Launch brief',
	sections: [
		{ key: 'objective', label: 'Objective', required: true },
		{ key: 'key_messages', label: 'Key messages' },
	],
};

function noBriefError( templates ) {
	return {
		code: 'eorb_no_brief',
		data: { status: 404, templates, can_edit: true },
	};
}

function brief( extra ) {
	return {
		id: 5,
		campaign_id: 3,
		version: 1,
		can_edit: true,
		updated_at: '2026-10-12T10:00:00Z',
		updated_by: { id: 1, name: 'Maya Chen' },
		sections: {},
		links: [],
		other_sections: {},
		document: null,
		document_html: null,
		...extra,
	};
}

const UPLOADS = { max_size: 20 * 1024 * 1024, can_upload: true };

describe( 'CampaignBrief', () => {
	it( 'shows the empty state from the campaign payload without a request (R565)', async () => {
		const calls = { get: jest.fn(), save: jest.fn(), upload: jest.fn() };
		render(
			<CampaignBrief
				campaignId={ 3 }
				api={ jest.fn() }
				boot={ {} }
				uploads={ UPLOADS }
				calls={ calls }
				start={ {
					hasBrief: false,
					templates: [ LAUNCH, STANDARD ],
					canEdit: true,
				} }
			/>
		);
		await act( async () => {} );

		expect( calls.get ).not.toHaveBeenCalled();
		expect(
			screen.getByText( /A brief says what this campaign is for/ )
		).toBeTruthy();
		expect(
			screen.getByRole( 'button', { name: 'Use a template' } )
		).toBeTruthy();
	} );

	it( 'asks for the brief when the campaign has one', async () => {
		const calls = {
			get: jest
				.fn()
				.mockResolvedValue(
					brief( { kind: 'document', document_html: '<p>Hi</p>' } )
				),
			save: jest.fn(),
			upload: jest.fn(),
		};
		render(
			<CampaignBrief
				campaignId={ 3 }
				api={ jest.fn() }
				boot={ {} }
				uploads={ UPLOADS }
				calls={ calls }
				start={ { hasBrief: true } }
			/>
		);
		await act( async () => {} );
		expect( calls.get ).toHaveBeenCalledWith( 3, expect.anything() );
	} );

	it( 'offers the three ways to add a brief and starts from a template', async () => {
		const calls = {
			get: jest
				.fn()
				.mockRejectedValue( noBriefError( [ LAUNCH, STANDARD ] ) ),
			save: jest.fn( ( id, data ) =>
				Promise.resolve(
					brief( {
						kind: 'structured',
						source: 'template',
						template: LAUNCH,
						sections: data.sections,
					} )
				)
			),
			upload: jest.fn(),
		};
		render(
			<CampaignBrief
				campaignId={ 3 }
				api={ jest.fn() }
				boot={ {} }
				uploads={ UPLOADS }
				calls={ calls }
			/>
		);
		await act( async () => {} );

		expect(
			screen.getByText( /A brief says what this campaign is for/ )
		).toBeTruthy();
		expect(
			screen.getByRole( 'button', { name: 'Upload a brief' } )
		).toBeTruthy();
		expect(
			screen.getByRole( 'button', { name: 'Use a template' } )
		).toBeTruthy();
		expect(
			screen.getByRole( 'button', { name: 'Write a brief' } )
		).toBeTruthy();

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Use a template' } )
			);
		} );
		const picker = screen.getByRole( 'dialog', {
			name: 'Choose a brief template',
		} );
		expect( picker.textContent ).toContain( 'Launch brief' );
		expect( picker.textContent ).toContain( 'Standard brief' );

		jest.useFakeTimers();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Continue' } )
			);
		} );
		await act( async () => {
			jest.runAllTimers();
		} );
		jest.useRealTimers();

		// The form has the template's sections.
		const form = screen.getByRole( 'dialog', { name: 'Add brief' } );
		expect( form.textContent ).toContain( 'Key messages' );
		fireEvent.change( screen.getByLabelText( /Objective/ ), {
			target: { value: 'Make 3.0 the default upgrade' },
		} );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save brief' } )
			);
		} );

		expect( calls.save ).toHaveBeenCalledWith(
			3,
			expect.objectContaining( {
				kind: 'structured',
				template_key: 'launch',
				sections: expect.objectContaining( {
					objective: 'Make 3.0 the default upgrade',
				} ),
			} )
		);
		expect(
			screen.getByText( 'Make 3.0 the default upgrade' )
		).toBeTruthy();
	} );

	it( 'uploads a PDF to the Media Library, then shows it inline with a download link', async () => {
		const pdf = brief( {
			kind: 'document',
			source: 'upload',
			document: {
				attachment_id: 90,
				mime: 'application/pdf',
				url: '/uploads/brief.pdf',
				filename: 'brief.pdf',
				size: 412 * 1024,
			},
			document_html: '',
		} );
		const calls = {
			get: jest.fn().mockRejectedValue( noBriefError( [ STANDARD ] ) ),
			save: jest.fn().mockResolvedValue( pdf ),
			upload: jest.fn().mockResolvedValue( { id: 90 } ),
		};
		render(
			<CampaignBrief
				campaignId={ 3 }
				api={ jest.fn() }
				boot={ {} }
				uploads={ UPLOADS }
				calls={ calls }
			/>
		);
		await act( async () => {} );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Upload a brief' } )
		);
		const file = new window.File( [ 'x' ], 'brief.pdf', {
			type: 'application/pdf',
		} );
		await act( async () => {
			fireEvent.change( screen.getByLabelText( 'Choose files' ), {
				target: { files: [ file ] },
			} );
		} );

		expect( calls.upload ).toHaveBeenCalledWith(
			file,
			expect.any( Function )
		);
		expect( calls.save ).toHaveBeenCalledWith( 3, {
			kind: 'document',
			document_attachment_id: 90,
		} );
		expect( screen.getByTestId( 'pdf' ).dataset.url ).toBe(
			'/uploads/brief.pdf'
		);
		const download = screen.getByRole( 'link', { name: 'brief.pdf' } );
		expect( download.getAttribute( 'href' ) ).toBe( '/uploads/brief.pdf' );
		expect( download.hasAttribute( 'download' ) ).toBe( true );
		expect(
			screen.getByRole( 'button', { name: 'Replace' } )
		).toBeTruthy();
	} );

	it( 'refuses a text file before uploading', async () => {
		const calls = {
			get: jest.fn().mockRejectedValue( noBriefError( [ STANDARD ] ) ),
			save: jest.fn(),
			upload: jest.fn(),
		};
		render(
			<CampaignBrief
				campaignId={ 3 }
				api={ jest.fn() }
				boot={ {} }
				uploads={ UPLOADS }
				calls={ calls }
			/>
		);
		await act( async () => {} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Upload a brief' } )
		);
		await act( async () => {
			fireEvent.change( screen.getByLabelText( 'Choose files' ), {
				target: {
					files: [
						new window.File( [ 'x' ], 'notes.txt', {
							type: 'text/plain',
						} ),
					],
				},
			} );
		} );
		expect( calls.upload ).not.toHaveBeenCalled();
		expect(
			screen.getByText(
				'This file can’t be used as a brief. Upload a PDF or DOCX under 20 MB.'
			)
		).toBeTruthy();
	} );

	it( 'says why a DOCX can’t be shown when the server misses an extension', async () => {
		const calls = {
			get: jest.fn().mockResolvedValue(
				brief( {
					kind: 'document',
					source: 'upload',
					document: {
						attachment_id: 91,
						mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
						url: '/uploads/brief.docx',
						filename: 'brief.docx',
						size: 2048,
					},
					document_html: '',
					document_note: 'No zip extension here.',
				} )
			),
			save: jest.fn(),
			upload: jest.fn(),
		};
		render(
			<CampaignBrief
				campaignId={ 3 }
				api={ jest.fn() }
				boot={ {} }
				uploads={ UPLOADS }
				calls={ calls }
			/>
		);
		await act( async () => {} );

		expect( screen.getByText( 'No zip extension here.' ) ).toBeTruthy();
	} );

	it( 'shows a DOCX as read-only HTML with the original to download', async () => {
		const calls = {
			get: jest.fn().mockResolvedValue(
				brief( {
					kind: 'document',
					source: 'upload',
					document: {
						attachment_id: 91,
						mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
						url: '/uploads/brief.docx',
						filename: 'brief.docx',
						size: 2048,
					},
					document_html: '<h2>Goal</h2><p>Make 3.0 the default.</p>',
				} )
			),
			save: jest.fn(),
			upload: jest.fn(),
		};
		render(
			<CampaignBrief
				campaignId={ 3 }
				api={ jest.fn() }
				boot={ {} }
				uploads={ UPLOADS }
				calls={ calls }
			/>
		);
		await act( async () => {} );

		expect( screen.getByRole( 'heading', { name: 'Goal' } ) ).toBeTruthy();
		expect( screen.getByText( 'Make 3.0 the default.' ) ).toBeTruthy();
		expect(
			screen
				.getByRole( 'link', { name: 'brief.docx' } )
				.getAttribute( 'href' )
		).toBe( '/uploads/brief.docx' );
		expect( screen.queryByTestId( 'pdf' ) ).toBeNull();
	} );

	it( 'shows a written brief to someone who can’t edit, with History', async () => {
		const onOpenHistory = jest.fn();
		const calls = {
			get: jest.fn().mockResolvedValue(
				brief( {
					kind: 'document',
					source: 'written',
					can_edit: false,
					document_html: '<p>Win <strong>upgrades</strong>.</p>',
				} )
			),
			save: jest.fn(),
			upload: jest.fn(),
		};
		render(
			<CampaignBrief
				campaignId={ 3 }
				api={ jest.fn() }
				boot={ {} }
				uploads={ { max_size: 1, can_upload: false } }
				calls={ calls }
				onOpenHistory={ onOpenHistory }
			/>
		);
		await act( async () => {} );

		expect( screen.getByText( 'upgrades' ).tagName ).toBe( 'STRONG' );
		expect(
			screen.queryByRole( 'button', { name: 'Edit brief' } )
		).toBeNull();
		expect(
			screen.queryByRole( 'button', { name: 'Replace' } )
		).toBeNull();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Brief history' } )
		);
		expect( onOpenHistory ).toHaveBeenCalled();
	} );
} );
