/*
 * The Write tab with the soft edit lock (M1-T80, EO-WF-024 AC4, SCR-WF-05 States), against a
 * fake REST server, with stand-ins for Orbit UI and the lazy editor chunk.
 *
 * @covers TC-WF-024d (unit part) someone else editing: "Ana Reyes is editing", read-only
 *         canvas, Take over (after a confirmation) makes it editable; the holder sees who
 *         reads along; a reader follows the holder's saves.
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
			Dialog: ( { open, title, primaryAction } ) =>
				open ? (
					<div role="dialog" aria-label={ title }>
						<button
							type="button"
							onClick={ primaryAction.onAction }
						>
							{ primaryAction.label }
						</button>
					</div>
				) : null,
			EmptyState: ( { message } ) => <p>{ message }</p>,
			Skeleton: () => <span>Loading</span>,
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
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { WriteTab } from '../WriteTab';

const ana = { id: 2, name: 'Ana Reyes', avatar: '' };
const me = { id: 1, name: 'Admin', avatar: '' };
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
				task={ { id: 9, title: 'Launch post' } }
				boot={ { user: { id: 1 } } }
				api={ api }
			/>
		);
	} );
	await act( async () => {} );
	await act( async () => {} );
}

const editable = async () =>
	( await screen.findByTestId( 'editor' ) ).getAttribute( 'data-editable' );

beforeEach( () => {
	window.localStorage.clear();
	mockEditor.props = null;
} );

describe( 'WriteTab edit lock', () => {
	it( 'shows who is editing, read-only, and takes over after confirming', async () => {
		let holder = ana;
		const api = fakeApi( {
			'GET /tasks/9/content': () =>
				content( {
					editing: { user: ana, at: '2026-12-04T10:00:00Z' },
				} ),
			'POST /tasks/9/content/lock': ( data ) => {
				if ( data?.take_over ) {
					holder = me;
				}
				return {
					editing: { user: holder },
					others: [ ana ],
					version: 7,
				};
			},
			'DELETE /tasks/9/content/lock': () => ( { released: true } ),
		} );
		await renderTab( api );

		expect( await editable() ).toBe( 'false' );
		expect(
			screen.getByText( 'Ana Reyes is editing. You can read along.' )
		).toBeTruthy();

		await act( async () => {
			fireEvent.click( screen.getByText( 'Take over' ) );
		} );
		const dialog = screen.getByRole( 'dialog', {
			name: 'Take over editing?',
		} );
		await act( async () => {
			fireEvent.click( within( dialog ).getByText( 'Take over' ) );
		} );
		await act( async () => {} );

		expect(
			api.calls.some(
				( call ) =>
					call.method === 'POST' &&
					call.path === '/tasks/9/content/lock' &&
					call.data?.take_over === true
			)
		).toBe( true );
		expect( await editable() ).toBe( 'true' );
		expect(
			screen.getByText( 'Ana Reyes is reading along.' )
		).toBeTruthy();
	} );

	it( 'follows the holder’s saves while reading along', async () => {
		const api = fakeApi( {
			'GET /tasks/9/content': ( data, calls ) =>
				content( {
					version:
						calls.filter( ( call ) => call.method === 'GET' )
							.length > 1
							? 8
							: 7,
				} ),
			'POST /tasks/9/content/lock': () => ( {
				editing: { user: ana },
				others: [ ana ],
				version: 8,
			} ),
		} );
		await renderTab( api );
		await act( async () => {} );

		expect( await editable() ).toBe( 'false' );
		expect(
			api.calls.filter(
				( call ) =>
					call.method === 'GET' && call.path === '/tasks/9/content'
			).length
		).toBe( 2 );
	} );

	it( 'is editable when I hold the lock', async () => {
		const api = fakeApi( {
			'GET /tasks/9/content': () => content(),
			'POST /tasks/9/content/lock': () => ( {
				editing: { user: me },
				others: [],
				version: 7,
			} ),
		} );
		await renderTab( api );
		expect( await editable() ).toBe( 'true' );
		expect( screen.queryByText( 'Take over' ) ).toBeNull();
	} );
} );
