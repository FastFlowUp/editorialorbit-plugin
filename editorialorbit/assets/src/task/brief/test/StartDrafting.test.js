/*
 * The Brief panel's T49 parts: Start drafting, the `brief=edit` link, links placed by the
 * template; and the Write tab's remembered Brief (pure helpers).
 *
 * @covers TC-BRF-004 (unit part) Start drafting sends `POST …/brief/start-drafting`, says
 *         "Drafting started", hides the button and tells the task page.
 * @covers TC-BRF-004c (unit part) a refusal lists the empty required sections.
 * @covers TC-BRF-004e (unit part) without `can_start_drafting` there is no button.
 * @covers TC-BRF-003b (unit part) the form and the brief follow the template's order, and
 *         hidden reference links aren't asked for.
 * @covers TC-BRF-002j (unit part) the Brief opens when the task has one unless it was closed;
 *         the choice is saved to `/me/preferences`.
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
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { BriefPanel } from '../BriefPanel';
import { BriefView } from '../BriefView';
import { briefOpenAtStart } from '../model';
import { rememberBriefPanel } from '../prefs';
import { resetBriefs } from '../store';

const TEMPLATE = {
	key: 'landing',
	name: 'Landing page brief',
	sections: [
		{ key: 'objective', label: 'Objective', required: true },
		{ key: 'links', label: 'Reference links' },
		{ key: 'audience', label: 'Audience' },
		{ key: 'custom_legal_notes', label: 'Legal notes', required: true },
	],
};

const BRIEF = {
	id: 3,
	task_id: 9,
	template: TEMPLATE,
	sections: { objective: 'Explain the new tiers', audience: 'Owners' },
	links: [ { url: 'https://example.com/notes', label: 'Interview notes' } ],
	other_sections: {},
	version: 2,
	seen_version: 2,
	updated_since_start: false,
	author: { id: 2, name: 'Maya Chen' },
	updated_by: { id: 2, name: 'Maya Chen' },
	created_at: '2026-11-02T10:00:00Z',
	updated_at: '2026-12-03T10:00:00Z',
	can_edit: true,
	can_delete: false,
	drafting_started: false,
	can_start_drafting: true,
	missing_required: [],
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

async function renderPanel( api ) {
	await act( async () => {
		render(
			<BriefPanel
				task={ { id: 9, brief_summary: 'x' } }
				api={ api }
				boot={ { can: { view_activity: false } } }
			/>
		);
	} );
	await act( async () => {} );
}

beforeEach( () => {
	resetBriefs();
	toast.show.mockClear();
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=eorb-task&id=9'
	);
} );

describe( 'Start drafting', () => {
	it( 'starts drafting and tells the task page', async () => {
		const heard = jest.fn();
		window.addEventListener( 'editorialorbit:task-updated', heard );
		const api = fakeApi( {
			'GET /tasks/9/brief': () => BRIEF,
			'POST /tasks/9/brief/start-drafting': () => ( {
				task: { id: 9, status: 'draft', post_id: 41 },
				edit_url: 'admin.php?page=eorb-task&id=9&tab=write',
			} ),
		} );
		await renderPanel( api );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Start drafting' ) );
		} );

		expect(
			api.calls.some(
				( call ) =>
					call.method === 'POST' &&
					call.path === '/tasks/9/brief/start-drafting'
			)
		).toBe( true );
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'Drafting started',
		} );
		expect( screen.queryByText( 'Start drafting' ) ).toBeNull();
		expect( heard ).toHaveBeenCalledTimes( 1 );
		expect( heard.mock.calls[ 0 ][ 0 ].detail.task.post_id ).toBe( 41 );
		window.removeEventListener( 'editorialorbit:task-updated', heard );
	} );

	it( 'lists what is missing when refused', async () => {
		const api = fakeApi( {
			'GET /tasks/9/brief': () => ( {
				...BRIEF,
				missing_required: [
					{
						type: 'section',
						key: 'custom_legal_notes',
						label: 'Legal notes',
					},
				],
			} ),
			'POST /tasks/9/brief/start-drafting': () => {
				throw {
					code: 'eorb_brief_incomplete',
					message: 'Fill in the brief’s required sections first.',
					data: {
						status: 409,
						missing: [
							{
								type: 'section',
								key: 'custom_legal_notes',
								label: 'Legal notes',
							},
						],
					},
				};
			},
		} );
		await renderPanel( api );

		expect(
			screen.getByText( 'Fill in before writing starts: Legal notes' )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click( screen.getByText( 'Start drafting' ) );
		} );
		expect(
			screen.getByText( 'Fill in the brief’s required sections first.' )
		).toBeTruthy();
		expect(
			screen.getByText( 'Still to fill in: Legal notes' )
		).toBeTruthy();
	} );

	it( 'offers no button without the right or once started', async () => {
		const api = fakeApi( {
			'GET /tasks/9/brief': () => ( {
				...BRIEF,
				drafting_started: true,
				can_start_drafting: false,
			} ),
		} );
		await renderPanel( api );

		expect( screen.queryByText( 'Start drafting' ) ).toBeNull();
	} );
} );

describe( 'Brief links and templates', () => {
	it( 'opens the form from a brief=edit link, once', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=eorb-task&id=9&tab=write&rail=brief&brief=edit'
		);
		const api = fakeApi( { 'GET /tasks/9/brief': () => BRIEF } );
		await renderPanel( api );

		expect(
			screen.getByRole( 'dialog', { name: 'Edit brief' } )
		).toBeTruthy();
		expect( window.location.search ).not.toContain( 'brief=edit' );
		expect( window.location.search ).toContain( 'rail=brief' );
	} );

	it( 'asks for the sections in the template order, links where it puts them', async () => {
		const api = fakeApi( { 'GET /tasks/9/brief': () => BRIEF } );
		await renderPanel( api );
		fireEvent.click( screen.getByText( 'Edit brief' ) );

		const labels = within( screen.getByRole( 'dialog' ) )
			.getAllByText( /^(Objective|Audience|Legal notes|Link 1 URL)$/ )
			.map( ( node ) => node.textContent );
		expect( labels ).toEqual( [
			'Objective',
			'Link 1 URL',
			'Audience',
			'Legal notes',
		] );
	} );

	it( 'leaves the links out of the form when the template hides them', async () => {
		const template = {
			...TEMPLATE,
			sections: TEMPLATE.sections.filter( ( s ) => s.key !== 'links' ),
		};
		const api = fakeApi( {
			'GET /tasks/9/brief': () => ( { ...BRIEF, template } ),
		} );
		await renderPanel( api );
		fireEvent.click( screen.getByText( 'Edit brief' ) );

		expect( screen.queryByLabelText( 'Link 1 URL' ) ).toBeNull();
	} );

	it( 'shows links in the template order, and at the end when hidden', () => {
		const { container, rerender } = render( <BriefView brief={ BRIEF } /> );
		const order = () =>
			[ ...container.querySelectorAll( '.eo-brief__label' ) ].map(
				( node ) => node.textContent
			);
		expect( order() ).toEqual( [
			'Objective',
			'Reference links',
			'Audience',
		] );

		rerender(
			<BriefView
				brief={ {
					...BRIEF,
					template: {
						...TEMPLATE,
						sections: TEMPLATE.sections.filter(
							( s ) => s.key !== 'links'
						),
					},
				} }
			/>
		);
		expect( order() ).toEqual( [
			'Objective',
			'Audience',
			'Reference links',
		] );
	} );
} );

describe( 'Remembered Brief panel', () => {
	const task = { id: 9, has_brief: true, brief_summary: 'x' };

	it( 'opens when the task has a brief, unless it was closed', () => {
		expect( briefOpenAtStart( { task, prefs: {} } ) ).toBe( true );
		expect(
			briefOpenAtStart( { task, prefs: { brief_panel_open: false } } )
		).toBe( false );
		expect(
			briefOpenAtStart( {
				task: { ...task, has_brief: false },
				prefs: { brief_panel_open: true },
			} )
		).toBe( false );
		expect(
			briefOpenAtStart( {
				task: { ...task, has_brief: false },
				prefs: { brief_panel_open: false },
				linked: true,
			} )
		).toBe( true );
		expect( briefOpenAtStart( { task: { id: 9 }, linked: true } ) ).toBe(
			false
		); // Briefs module off.
	} );

	it( 'saves the choice once, when it changes', async () => {
		const api = jest.fn( async () => ( {} ) );
		const boot = { task: { prefs: { brief_panel_open: true } } };

		await rememberBriefPanel( api, boot, true );
		expect( api ).not.toHaveBeenCalled();

		await rememberBriefPanel( api, boot, false );
		expect( api ).toHaveBeenCalledWith( '/me/preferences', {
			method: 'PATCH',
			data: { task_page: { brief_panel_open: false } },
		} );
		expect( boot.task.prefs.brief_panel_open ).toBe( false );
	} );
} );
