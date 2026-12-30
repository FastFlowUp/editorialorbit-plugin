/*
 * The Write tab (M1-T79, EO-WF-024) against a fake REST server, with stand-ins for Orbit UI
 * and the lazy editor chunk.
 *
 * @covers TC-WF-024 (unit part) the tab loads `GET /tasks/{id}/content` and opens the editor
 *         with the task's doc.
 * @covers TC-WF-024b (unit part) Ctrl/Cmd+S saves with `PUT /tasks/{id}/content` and
 *         `expected_version`.
 * @covers TC-WF-024c (unit part) a draft kept on this device on the current version is
 *         reopened and saved.
 * @covers TC-WF-024e (unit part) `409 eorb_conflict` shows the choice and keeps the text;
 *         "Keep my version" saves on the newer version.
 * @covers TC-WF-024f (unit part) without edit rights the editor is read-only and "View only"
 *         shows.
 * @covers TC-WF-029 (unit part) the SEO panel's values save with the text (`seo`).
 * @covers TC-WF-029e (unit part) `removed_canonical_params` in the answer is named in a
 *         notice ("Removed tracking parameters: ref").
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
// The featured image (M1-T133) has its own tests in task/featured.
jest.mock( '../../featured/FeaturedThumb', () => ( {
	FeaturedThumb: () => null,
} ) );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		return {
			__toast: toast,
			useToast: () => toast,
			useDateAdapter: () => ( { format: ( value ) => String( value ) } ),
			Banner: ( { children, actions, title } ) => (
				<div role="alert">
					{ title && <strong>{ title }</strong> }
					<span>{ children }</span>
					{ actions }
				</div>
			),
			Badge: ( { children } ) => <span>{ children }</span>,
			Button: ( { children, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ children }
				</button>
			),
			Dialog: () => null,
			EmptyState: ( { message } ) => <p>{ message }</p>,
			Skeleton: () => <span>Loading</span>,
			SkeletonText: () => <span>Loading</span>,
			Fold: ( { children } ) => <div>{ children }</div>,
			FormField: ( { label, help, children } ) => (
				<div>
					{ require( '@wordpress/element' ).cloneElement( children, {
						'aria-label': label,
					} ) }
					{ help && <span>{ help }</span> }
				</div>
			),
			Input: ( { value, onChange, ...rest } ) => (
				<input
					aria-label={ rest[ 'aria-label' ] }
					value={ value }
					onChange={ ( event ) => onChange( event.target.value ) }
				/>
			),
			Textarea: ( { value, onChange, ...rest } ) => (
				<textarea
					aria-label={ rest[ 'aria-label' ] }
					value={ value }
					onChange={ ( event ) => onChange( event.target.value ) }
				/>
			),
		};
	},
	{ virtual: true }
);

const mockEditor = { props: null };

jest.mock( '../../../editor/Editor', () => {
	const Stub = ( props ) => {
		mockEditor.props = props;
		return (
			<div
				data-testid="editor"
				data-editable={ String( props.editable ) }
			>
				<span>{ props.saveState }</span>
				<button
					type="button"
					onClick={ () =>
						props.onChange( {
							type: 'doc',
							content: [
								{
									type: 'paragraph',
									content: [
										{ type: 'text', text: 'Typed words' },
									],
								},
							],
						} )
					}
				>
					type
				</button>
			</div>
		);
	};
	return { __esModule: true, default: Stub, Editor: Stub };
} );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { WriteTab } from '../WriteTab';

const serverDoc = {
	type: 'doc',
	content: [
		{
			type: 'paragraph',
			content: [ { type: 'text', text: 'From the server' } ],
		},
	],
};

function fakeApi( routes ) {
	const calls = [];
	const api = jest.fn( async ( path, options = {} ) => {
		const method = options.method || 'GET';
		calls.push( { path, method, data: options.data } );
		const handler = routes[ `${ method } ${ path }` ];
		if ( ! handler ) {
			throw { code: 'not_found', data: { status: 404 } };
		}
		return handler( options.data, calls );
	} );
	api.calls = calls;
	return api;
}

const content = ( extra = {} ) => ( {
	version: 7,
	doc: serverDoc,
	can_edit: true,
	sync_state: 'ok',
	detached: null,
	editing: null,
	...extra,
} );

async function renderTab( api ) {
	await act( async () => {
		render(
			<WriteTab
				taskId={ 9 }
				task={ { id: 9, title: 'Launch post', brief_summary: null } }
				boot={ { user: { id: 1 } } }
				api={ api }
			/>
		);
	} );
	// The lazy chunk and the content load.
	await act( async () => {} );
	await act( async () => {} );
}

const pressSave = async () => {
	await act( async () => {
		fireEvent.keyDown( document, { key: 's', ctrlKey: true } );
	} );
	await act( async () => {} );
};

beforeEach( () => {
	window.localStorage.clear();
	mockEditor.props = null;
} );

describe( 'WriteTab', () => {
	it( 'opens the editor with the task’s content', async () => {
		const api = fakeApi( { 'GET /tasks/9/content': () => content() } );
		await renderTab( api );
		expect(
			( await screen.findByTestId( 'editor' ) ).getAttribute(
				'data-editable'
			)
		).toBe( 'true' );
		expect( mockEditor.props.initialDoc ).toEqual( serverDoc );
		expect( screen.getByText( '3 words · 1 min read' ) ).toBeTruthy();
		expect( screen.getByText( 'Brief' ) ).toBeTruthy();
		expect( screen.getByText( 'SEO' ) ).toBeTruthy();
	} );

	it( 'saves on Ctrl+S with expected_version', async () => {
		const api = fakeApi( {
			'GET /tasks/9/content': () => content(),
			'PUT /tasks/9/content': () => ( { version: 8, sync_state: 'ok' } ),
		} );
		await renderTab( api );
		await act( async () => {
			fireEvent.click( await screen.findByText( 'type' ) );
		} );
		await pressSave();
		const put = api.calls.find( ( call ) => call.method === 'PUT' );
		expect( put.data.expected_version ).toBe( 7 );
		expect( put.data.doc.content[ 0 ].content[ 0 ].text ).toBe(
			'Typed words'
		);
		expect( mockEditor.props.saveState ).toBe( 'saved' );
	} );

	it( 'keeps the text on 409 and saves over on "Keep my version"', async () => {
		let puts = 0;
		const api = fakeApi( {
			'GET /tasks/9/content': () => content(),
			'PUT /tasks/9/content': () => {
				puts++;
				if ( puts === 1 ) {
					throw {
						code: 'eorb_conflict',
						message: 'Someone else saved.',
						data: { status: 409, version: 10 },
					};
				}
				return { version: 11, sync_state: 'ok' };
			},
		} );
		await renderTab( api );
		await act( async () => {
			fireEvent.click( await screen.findByText( 'type' ) );
		} );
		await pressSave();
		expect(
			screen.getByText(
				'Someone else saved this task while you were writing'
			)
		).toBeTruthy();
		expect( mockEditor.props.saveState ).toBe( 'error' );
		expect(
			JSON.parse( window.localStorage.getItem( 'eorb_draft_1_9' ) ).doc
				.content[ 0 ].content[ 0 ].text
		).toBe( 'Typed words' );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Keep my version' ) );
		} );
		await act( async () => {} );
		const last = api.calls
			.filter( ( call ) => call.method === 'PUT' )
			.pop();
		expect( last.data.expected_version ).toBe( 10 );
		expect( window.localStorage.getItem( 'eorb_draft_1_9' ) ).toBeNull();
	} );

	it( 'saves the SEO panel with the text and names removed parameters', async () => {
		const ui = require( '@editorialorbit/ui' );
		ui.__toast.show.mockClear();
		const api = fakeApi( {
			'GET /tasks/9/content': () =>
				content( { seo: { title: 'Search me' }, excerpt: '' } ),
			'PUT /tasks/9/content': () => ( {
				version: 8,
				sync_state: 'ok',
				removed_canonical_params: [ 'ref' ],
			} ),
		} );
		await renderTab( api );
		await act( async () => {
			fireEvent.click( screen.getByText( 'SEO' ) );
		} );
		await act( async () => {} );
		await act( async () => {
			fireEvent.change( await screen.findByLabelText( 'Original page' ), {
				target: { value: 'https://lumen.com/p?ref=x' },
			} );
		} );
		await pressSave();

		const put = api.calls.find( ( call ) => call.method === 'PUT' );
		expect( put.data.expected_version ).toBe( 7 );
		expect( put.data.doc ).toEqual( serverDoc );
		expect( put.data.seo ).toMatchObject( {
			title: 'Search me',
			canonical: 'https://lumen.com/p?ref=x',
		} );
		expect( ui.__toast.show ).toHaveBeenCalledWith( {
			message: 'Removed tracking parameters: ref',
		} );
		expect( screen.getByLabelText( 'Original page' ).value ).toBe(
			'https://lumen.com/p'
		);
	} );

	it( 'says so when the server took scripts out', async () => {
		const ui = require( '@editorialorbit/ui' );
		ui.__toast.show.mockClear();
		const api = fakeApi( {
			'GET /tasks/9/content': () => content( { excerpt: '' } ),
			'PUT /tasks/9/content': () => ( {
				version: 8,
				sync_state: 'ok',
				removed_code: true,
			} ),
		} );
		await renderTab( api );
		await act( async () => {
			fireEvent.click( screen.getByText( 'SEO' ) );
		} );
		await act( async () => {} );
		await act( async () => {
			fireEvent.change( await screen.findByLabelText( 'Original page' ), {
				target: { value: 'https://lumen.com/p' },
			} );
		} );
		await pressSave();

		expect( ui.__toast.show ).toHaveBeenCalledWith( {
			message:
				'Saved without its scripts. EditorialOrbit keeps only the HTML that WordPress allows in posts.',
		} );
	} );

	it( 'is read-only without edit rights', async () => {
		const api = fakeApi( {
			'GET /tasks/9/content': () => content( { can_edit: false } ),
		} );
		await renderTab( api );
		expect(
			( await screen.findByTestId( 'editor' ) ).getAttribute(
				'data-editable'
			)
		).toBe( 'false' );
		expect( screen.getByText( 'View only' ) ).toBeTruthy();
	} );

	it( 'reopens a draft kept on this device and saves it', async () => {
		window.localStorage.setItem(
			'eorb_draft_1_9',
			JSON.stringify( {
				doc: {
					type: 'doc',
					content: [
						{
							type: 'paragraph',
							content: [ { type: 'text', text: 'Kept offline' } ],
						},
					],
				},
				base_version: 7,
				at: '2026-12-04T10:00:00Z',
			} )
		);
		const api = fakeApi( {
			'GET /tasks/9/content': () => content(),
			'PUT /tasks/9/content': () => ( { version: 8, sync_state: 'ok' } ),
		} );
		await renderTab( api );
		expect(
			mockEditor.props.initialDoc.content[ 0 ].content[ 0 ].text
		).toBe( 'Kept offline' );
		await pressSave();
		expect(
			api.calls.find( ( call ) => call.method === 'PUT' ).data.doc
				.content[ 0 ].content[ 0 ].text
		).toBe( 'Kept offline' );
	} );

	it( 'offers Try again when the post couldn’t be updated', async () => {
		const api = fakeApi( {
			'GET /tasks/9/content': () => content( { sync_state: 'error' } ),
			'POST /tasks/9/content/sync': () => ( { sync_state: 'ok' } ),
		} );
		await renderTab( api );
		expect(
			screen.getByText(
				'Couldn’t update the post. Your text is saved here.'
			)
		).toBeTruthy();
		await act( async () => {
			fireEvent.click( screen.getByText( 'Try again' ) );
		} );
		expect(
			api.calls.some(
				( call ) =>
					call.method === 'POST' &&
					call.path === '/tasks/9/content/sync'
			)
		).toBe( true );
		expect(
			screen.queryByText(
				'Couldn’t update the post. Your text is saved here.'
			)
		).toBeNull();
	} );
} );
