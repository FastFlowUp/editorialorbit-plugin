/*
 * The Brief panel (M1-T47) against a fake REST server, with stand-ins for Orbit UI and the
 * Comments panel.
 *
 * @covers TC-BRF-001 (unit part) Add brief opens the form with the template's sections and
 *         the reference links.
 * @covers TC-BRF-001b (unit part) saving sends `PUT /tasks/{id}/brief`, says "Brief saved" and
 *         shows the brief.
 * @covers TC-BRF-001e (unit part) a link that isn't a URL is refused inline; nothing is sent.
 * @covers TC-BRF-001h (unit part) with a brief there is no Add brief, only Edit brief.
 * @covers TC-BRF-002 (unit part) links open in a new tab and say so.
 * @covers TC-BRF-002b (unit part) without edit rights: View only, no Edit brief, no Delete.
 * @covers TC-BRF-002d (unit part) the length meter is `role="meter"` with the word counts.
 * @covers TC-BRF-002e (unit part) no brief and edit rights: "This task has no brief yet." and Add brief.
 * @covers TC-BRF-002f (unit part) no brief, view only: "No brief yet." without Add brief.
 * @covers TC-BRF-002g (unit part) a failed load says "Couldn’t load the brief." with Retry.
 * @covers TC-BRF-002h (unit part) with the Briefs module off the Brief button isn't offered.
 * @covers TC-BRF-007c (unit part) "Updated since you started" shows and opening the panel
 *         sends `POST …/brief/seen` once.
 * @covers TC-BRF-007e (unit part) Brief comments are the task comments tagged `brief`, counted.
 * @covers TC-BRF-007f (unit part) Delete brief asks first and needs `can_delete`.
 * @covers TC-BRF-008e (unit part) a "Campaign brief" link sits above the task brief
 *         (and above "No brief yet.") when the task's campaign or a parent has one.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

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
		FormField.ErrorSummary = ( { errors } ) => (
			<ul data-testid="summary">
				{ errors.map( ( item ) => (
					<li key={ item.fieldId }>
						<a href={ `#${ item.fieldId }` }>{ item.message }</a>
					</li>
				) ) }
			</ul>
		);
		const field = ( { id, value, onChange } ) => (
			<input
				id={ id }
				value={ value }
				onChange={ ( event ) => onChange( event.target.value ) }
			/>
		);
		return {
			IconAI: () => null,
			IconBack: () => null,
			IconExternal: () => null,
			__toast: toast,
			useToast: () => toast,
			useDateAdapter: () => ( {
				format: ( value ) => String( value ),
				today: () => '2026-12-04',
				toLocalDate: ( value ) => String( value ).slice( 0, 10 ),
			} ),
			Banner: ( { children, actions, title } ) => (
				<div role="status">
					{ title && <strong>{ title }</strong> }
					<span>{ children }</span>
					{ actions }
				</div>
			),
			Button: ( { children, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ children }
				</button>
			),
			IconButton: ( { label, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ label }
				</button>
			),
			IconClose: () => null,
			Dialog,
			FormField,
			Input: field,
			Textarea: field,
			Fold: ( { title, children, lazy, open } ) => (
				<section>
					<h3>{ title }</h3>
					{ ! lazy || open ? children : null }
				</section>
			),
			SkeletonText: ( { label } ) => <p>{ label }</p>,
		};
	},
	{ virtual: true }
);

const mockComments = { props: null };

jest.mock( '../../../common/comments/CommentsPanel', () => {
	const { useEffect } = jest.requireActual( 'react' );
	return {
		CommentsPanel: ( props ) => {
			mockComments.props = props;
			useEffect( () => {
				props.onCountChange?.( 1 );
			}, [ props ] );
			return <p>Brief thread</p>;
		},
	};
} );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { BriefPanel } from '../BriefPanel';
import { resetBriefs } from '../store';
import { writePanels } from '../../write/panels';

const TEMPLATE = {
	key: 'standard',
	name: 'Standard brief',
	sections: [
		{ key: 'objective', label: 'Objective', required: true },
		{ key: 'audience', label: 'Audience' },
		{ key: 'target_word_count', label: 'Target word count' },
		{ key: 'links', label: 'Reference links' }, // M1-T48: a template section.
	],
};

const BRIEF = {
	id: 3,
	task_id: 9,
	template: TEMPLATE,
	sections: {
		objective: 'Explain the new tiers',
		target_word_count: 1200,
	},
	links: [ { url: 'https://example.com/notes', label: 'Interview notes' } ],
	other_sections: {},
	version: 2,
	seen_version: 1,
	updated_since_start: true,
	author: { id: 2, name: 'Maya Chen' },
	updated_by: { id: 2, name: 'Maya Chen' },
	created_at: '2026-11-02T10:00:00Z',
	updated_at: '2026-12-03T10:00:00Z',
	can_edit: true,
	can_delete: true,
};

function fakeApi( routes ) {
	const calls = [];
	const api = jest.fn( async ( path, options = {} ) => {
		const method = options.method || 'GET';
		calls.push( { path, method, data: options.data } );
		const handler = routes[ `${ method } ${ path }` ];
		if ( ! handler ) {
			throw { code: 'rest_no_route', data: { status: 404 } };
		}
		return handler( options.data );
	} );
	api.list = jest.fn( async () => ( { data: [], totalPages: 1 } ) );
	api.calls = calls;
	return api;
}

const noBrief =
	( canEdit = true ) =>
	() => {
		throw {
			code: 'eorb_no_brief',
			message: 'This task has no brief yet.',
			data: { status: 404, template: TEMPLATE, can_edit: canEdit },
		};
	};

async function renderPanel( api, words = null, task = {} ) {
	await act( async () => {
		render(
			<BriefPanel
				task={ { id: 9, brief_summary: null, ...task } }
				api={ api }
				boot={ { can: { view_activity: true } } }
				words={ words }
			/>
		);
	} );
	await act( async () => {} );
}

beforeEach( () => {
	resetBriefs();
	toast.show.mockClear();
} );

describe( 'BriefPanel', () => {
	it( 'adds a brief from the empty state', async () => {
		const api = fakeApi( {
			'GET /tasks/9/brief': noBrief(),
			'PUT /tasks/9/brief': ( data ) => ( {
				...BRIEF,
				sections: data.sections,
				links: data.links,
				version: 1,
				seen_version: 0,
				updated_since_start: false,
			} ),
		} );
		await renderPanel( api );

		expect(
			screen.getByText( 'This task has no brief yet.' )
		).toBeTruthy();
		fireEvent.click( screen.getByText( 'Add brief' ) );
		expect( screen.getByLabelText( 'Objective' ) ).toBeTruthy();
		expect( screen.getByLabelText( 'Audience' ) ).toBeTruthy();
		expect( screen.getByLabelText( 'Link 1 URL' ) ).toBeTruthy();

		fireEvent.change( screen.getByLabelText( 'Objective' ), {
			target: { value: 'Explain the new tiers' },
		} );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Save brief' ) );
		} );

		const put = api.calls.find( ( call ) => call.method === 'PUT' );
		expect( put.data.sections.objective ).toBe( 'Explain the new tiers' );
		expect( put.data.links ).toEqual( [] );
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'Brief saved',
		} );
		expect( screen.getByText( 'Explain the new tiers' ) ).toBeTruthy();
		expect( screen.queryByText( 'Add brief' ) ).toBeNull();
		expect( screen.getByText( 'Edit brief' ) ).toBeTruthy();
	} );

	it( 'refuses a link that is not a URL without sending', async () => {
		const api = fakeApi( { 'GET /tasks/9/brief': noBrief() } );
		await renderPanel( api );
		fireEvent.click( screen.getByText( 'Add brief' ) );
		fireEvent.change( screen.getByLabelText( 'Objective' ), {
			target: { value: 'Explain' },
		} );
		fireEvent.change( screen.getByLabelText( 'Link 1 URL' ), {
			target: { value: 'benchmarks page' },
		} );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Save brief' ) );
		} );

		expect(
			screen.getAllByText( 'Enter a valid URL.' ).length
		).toBeGreaterThan( 0 );
		expect(
			screen
				.getByTestId( 'summary' )
				.querySelector( 'a' )
				.getAttribute( 'href' )
		).toBe( '#eo-brief-links-0-url' );
		expect( api.calls.some( ( call ) => call.method === 'PUT' ) ).toBe(
			false
		);
	} );

	it( 'says "No brief yet." to people who can’t edit the task', async () => {
		await renderPanel(
			fakeApi( { 'GET /tasks/9/brief': noBrief( false ) } )
		);
		expect( screen.getByText( 'No brief yet.' ) ).toBeTruthy();
		expect( screen.queryByText( 'Add brief' ) ).toBeNull();
	} );

	it( 'offers Retry when the brief can’t load', async () => {
		let calls = 0;
		const api = fakeApi( {
			'GET /tasks/9/brief': () => {
				calls++;
				if ( calls === 1 ) {
					throw { code: 'internal', data: { status: 500 } };
				}
				return {
					...BRIEF,
					seen_version: 2,
					updated_since_start: false,
				};
			},
		} );
		await renderPanel( api );
		expect( screen.getByText( 'Couldn’t load the brief.' ) ).toBeTruthy();
		await act( async () => {
			fireEvent.click( screen.getByText( 'Retry' ) );
		} );
		expect( screen.getByText( 'Explain the new tiers' ) ).toBeTruthy();
	} );

	it( 'shows the brief, the notice and records it as seen once', async () => {
		const api = fakeApi( {
			'GET /tasks/9/brief': () => BRIEF,
			'POST /tasks/9/brief/seen': () => ( { seen_version: 2 } ),
		} );
		await renderPanel( api, 860 );

		expect( screen.getByText( 'Updated since you started.' ) ).toBeTruthy();
		expect( screen.getByText( 'Show changes' ) ).toBeTruthy();
		expect(
			api.calls.filter( ( call ) => call.path.endsWith( '/seen' ) )
		).toHaveLength( 1 );

		const meter = screen.getByRole( 'meter' );
		expect( meter.getAttribute( 'aria-valuenow' ) ).toBe( '860' );
		expect( meter.getAttribute( 'aria-valuemax' ) ).toBe( '1200' );
		expect( screen.getByText( '860 / 1,200 words' ) ).toBeTruthy();

		const link = screen.getByText( 'Interview notes' ).closest( 'a' );
		expect( link.getAttribute( 'target' ) ).toBe( '_blank' );
		expect( link.textContent ).toContain( '(opens in a new tab)' );

		expect( screen.getByText( 'Brief comments (1)' ) ).toBeTruthy();
		expect( mockComments.props.tag ).toBe( 'brief' );
		expect( screen.getByText( 'Delete brief' ) ).toBeTruthy();
	} );

	it( 'is view only without edit rights', async () => {
		await renderPanel(
			fakeApi( {
				'GET /tasks/9/brief': () => ( {
					...BRIEF,
					seen_version: 2,
					updated_since_start: false,
					can_edit: false,
					can_delete: false,
				} ),
			} )
		);
		expect( screen.getByText( 'View only' ) ).toBeTruthy();
		expect( screen.queryByText( 'Edit brief' ) ).toBeNull();
		expect( screen.queryByText( 'Delete brief' ) ).toBeNull();
		expect( screen.queryByText( 'Updated since you started.' ) ).toBeNull();
	} );

	it( 'deletes after confirming', async () => {
		const api = fakeApi( {
			'GET /tasks/9/brief': () => ( {
				...BRIEF,
				seen_version: 2,
				updated_since_start: false,
			} ),
			'DELETE /tasks/9/brief': () => ( { deleted: true } ),
		} );
		await renderPanel( api );
		fireEvent.click( screen.getByText( 'Delete brief' ) );
		expect( screen.getByRole( 'dialog' ) ).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'dialog' ).querySelector( 'button' )
			);
		} );
		expect( api.calls.some( ( call ) => call.method === 'DELETE' ) ).toBe(
			true
		);
		expect(
			screen.getByText( 'This task has no brief yet.' )
		).toBeTruthy();
	} );

	it( 'is offered on the Write strip only with the Briefs module on', () => {
		const keys = ( task ) => writePanels( task ).map( ( p ) => p.key );
		expect( keys( { id: 9, brief_summary: null } ) ).toContain( 'brief' );
		expect( keys( { id: 9 } ) ).not.toContain( 'brief' );
	} );

	it( 'links to the campaign brief above the task brief', async () => {
		const link = {
			campaign_id: 3,
			ref: 'CPN-3',
			title: 'Q4 Launch',
			url: '/wp-admin/admin.php?page=eorb-campaigns&campaign=3&tab=brief',
		};
		const api = fakeApi( { 'GET /tasks/9/brief': noBrief( false ) } );
		await renderPanel( api, null, { campaign_brief: link } );

		const anchor = screen.getByRole( 'link', { name: 'Campaign brief' } );
		expect( anchor.getAttribute( 'href' ) ).toBe( link.url );
		expect( screen.getByText( /Q4 Launch/ ) ).toBeTruthy();
		// Above the task brief's own text.
		const order = Array.from( document.querySelectorAll( 'a, p' ) ).map(
			( node ) => node.textContent
		);
		expect( order.indexOf( 'Campaign brief' ) ).toBeLessThan(
			order.indexOf( 'No brief yet.' )
		);
	} );

	it( 'has no campaign brief link without one', async () => {
		const api = fakeApi( { 'GET /tasks/9/brief': noBrief( false ) } );
		await renderPanel( api );
		expect(
			screen.queryByRole( 'link', { name: 'Campaign brief' } )
		).toBeNull();
	} );
} );
