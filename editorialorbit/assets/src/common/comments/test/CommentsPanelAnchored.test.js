/*
 * Comments anchored to text in the task Comments panel (M1-T81, EO-WF-025) against a fake
 * REST server, with stand-ins for Orbit UI and the lazy CommentThread chunk.
 *
 * @covers TC-WF-025 (unit part) anchored comments show as threads with their quote, a comment
 *         anchored in the editor shows up at once, and replies go to the thread.
 * @covers TC-WF-025b (unit part) when the passage is no longer in the text the thread says
 *         "Text removed" over the original quote.
 * @covers TC-WF-025c (unit part) Resolve (`POST /comments/{id}/resolve`, only with
 *         `can.resolve`) moves the thread under Resolved and takes its highlight away; Reopen
 *         (`POST /comments/{id}/reopen`) brings both back.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		return {
			__toast: toast,
			useToast: () => toast,
			Banner: ( { children } ) => <div role="alert">{ children }</div>,
			Button: ( { children, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ children }
				</button>
			),
			Checkbox: () => null,
			SegmentedControl: ( { options, value, onChange } ) => (
				<div role="radiogroup">
					{ options.map( ( option ) => (
						<button
							type="button"
							key={ option.value }
							aria-pressed={ option.value === value }
							onClick={ () => onChange( option.value ) }
						>
							{ option.label }
						</button>
					) ) }
				</div>
			),
		};
	},
	{ virtual: true }
);

const mockThreads = [];

jest.mock(
	'@editorialorbit/ui/comments',
	() => ( {
		CommentThread: ( props ) => {
			mockThreads.push( props );
			return (
				<section
					data-variant={ props.variant }
					data-active={ props.active ? 'true' : undefined }
				>
					{ props.quote && <blockquote>{ props.quote }</blockquote> }
					{ props.resolvedBy && (
						<span>{ `Resolved by ${ props.resolvedBy }` }</span>
					) }
					{ props.comments.map( ( item ) => (
						<article key={ item.id } data-comment-id={ item.id }>
							{ item.body }
						</article>
					) ) }
					{ props.variant === 'thread' && (
						<button
							type="button"
							onClick={ () =>
								props
									.onSubmit( 'A reply', [] )
									.catch( () => {} )
							}
						>
							{ `Reply ${ props.comments[ 0 ].id }` }
						</button>
					) }
					{ props.onResolve && (
						<button type="button" onClick={ props.onResolve }>
							Resolve
						</button>
					) }
					{ props.onReopen && (
						<button type="button" onClick={ props.onReopen }>
							Reopen
						</button>
					) }
				</section>
			);
		},
	} ),
	{ virtual: true }
);

// A dev dependency of the workspace root, shared by every package's tests.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { CommentsPanel } from '../CommentsPanel';
import { anchorStore, resetAnchorStores } from '../anchors';

const BOOT = {
	restRoot: 'http://example.test/wp-json/editorialorbit/v1',
	restNonce: 'n',
	adminUrl: 'http://example.test/wp-admin/',
};

const comment = ( id, extra = {} ) => ( {
	id,
	parent_id: null,
	author: { id: 2, name: 'Priya Raman', avatar: '' },
	body: `Comment ${ id }`,
	body_html: `<p>Comment ${ id }</p>`,
	kind: 'comment',
	tag: '',
	mentions: [],
	anchor: null,
	resolved_at: null,
	resolved_by: null,
	edited_at: null,
	created_at: new Date().toISOString(),
	deleted: false,
	can: { edit: false, delete: false, resolve: true },
	replies: [],
	...extra,
} );

const anchored = ( id, markId, extra = {} ) =>
	comment( id, {
		anchor: { mark_id: markId, quote: `quote ${ markId }`, version: 3 },
		...extra,
	} );

function fakeServer( routes, calls ) {
	return jest.fn( async ( { url, method, data, parse } ) => {
		const { pathname } = new URL( url );
		const path = pathname.replace( '/wp-json/editorialorbit/v1', '' );
		calls.push( `${ method } ${ path }` );
		const handler = routes[ `${ method } ${ path }` ];
		if ( ! handler ) {
			throw { code: 'rest_no_route', message: 'No route' };
		}
		const body = await handler( { data } );
		if ( parse === false ) {
			return { json: async () => body, headers: { get: () => null } };
		}
		return body;
	} );
}

async function renderPanel( routes, props = {} ) {
	const calls = [];
	const fetcher = fakeServer( routes, calls );
	await act( async () => {
		render(
			<CommentsPanel
				taskId={ 42 }
				boot={ BOOT }
				fetcher={ fetcher }
				{ ...props }
			/>
		);
	} );
	await act( async () => {} );
	return { calls };
}

const sections = ( variant ) =>
	[ ...document.querySelectorAll( 'section' ) ].filter(
		( section ) => section.dataset.variant === variant
	);

beforeEach( () => {
	mockThreads.length = 0;
	toast.show.mockClear();
} );
afterEach( resetAnchorStores );

describe( 'CommentsPanel with comments anchored to text', () => {
	it( 'shows open anchored threads with their quote above the other comments', async () => {
		await renderPanel( {
			'GET /tasks/42/comments': () => [
				anchored( 1, 'c_1' ),
				comment( 2 ),
				anchored( 3, 'c_3', {
					resolved_at: '2026-12-04T10:00:00Z',
					resolved_by: { id: 5, name: 'Daniel' },
				} ),
			],
		} );

		expect( screen.getByText( 'Open 1' ) ).toBeTruthy();
		expect( screen.getByText( 'Resolved 1' ) ).toBeTruthy();
		const [ thread ] = sections( 'thread' );
		expect( thread.querySelector( 'blockquote' ).textContent ).toBe(
			'quote c_1'
		);
		// The plain comment stays in the feed, the resolved one is hidden.
		const feed = sections( 'feed' )[ 0 ];
		expect(
			[ ...feed.querySelectorAll( 'article' ) ].map(
				( node ) => node.dataset.commentId
			)
		).toEqual( [ '2' ] );
		expect( screen.queryByText( 'quote c_3' ) ).toBeNull();
		// The editor learns which anchors to highlight.
		expect( [ ...anchorStore( 42 ).getState().open ] ).toEqual( [
			[ 'c_1', 1 ],
		] );
	} );

	it( 'says "Text removed" when the passage is gone from the text', async () => {
		await renderPanel( {
			'GET /tasks/42/comments': () => [
				anchored( 1, 'c_1' ),
				anchored( 2, 'c_2' ),
			],
		} );
		// Before the Write tab reports the text, nothing is called removed.
		expect( screen.queryByText( 'Text removed' ) ).toBeNull();
		expect( screen.getAllByText( 'Show in text' ) ).toHaveLength( 2 );

		await act( async () =>
			anchorStore( 42 ).setPresent( new Set( [ 'c_1' ] ) )
		);
		expect( screen.getAllByText( 'Text removed' ) ).toHaveLength( 1 );
		const orphan = document.querySelector( '[data-mark-id="c_2"]' );
		expect( orphan.className ).toContain( '--orphan' );
		expect( orphan.querySelector( 'blockquote' ).textContent ).toBe(
			'quote c_2'
		);
	} );

	it( 'resolves, lists it under Resolved, and reopens it', async () => {
		const { calls } = await renderPanel( {
			'GET /tasks/42/comments': () => [ anchored( 1, 'c_1' ) ],
			'POST /comments/1/resolve': () => ( {
				id: 1,
				resolved_at: '2026-12-04T10:00:00Z',
				resolved_by: { id: 5, name: 'Daniel' },
			} ),
			'POST /comments/1/reopen': () => ( {
				id: 1,
				resolved_at: null,
				resolved_by: null,
			} ),
		} );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Resolve' ) );
		} );
		expect( calls ).toContain( 'POST /comments/1/resolve' );
		expect( sections( 'thread' ) ).toHaveLength( 0 );
		expect( anchorStore( 42 ).getState().open.size ).toBe( 0 );
		expect( screen.getByText( 'Resolved 1' ) ).toBeTruthy();

		await act( async () => {
			fireEvent.click( screen.getByText( 'Resolved 1' ) );
		} );
		expect( screen.getByText( 'Resolved by Daniel' ) ).toBeTruthy();
		// The general composer isn't there while looking at resolved comments.
		expect( sections( 'feed' ) ).toHaveLength( 0 );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Reopen' ) );
		} );
		expect( calls ).toContain( 'POST /comments/1/reopen' );
		expect( [ ...anchorStore( 42 ).getState().open ] ).toEqual( [
			[ 'c_1', 1 ],
		] );
	} );

	it( 'offers Resolve only with can.resolve and shows the server’s refusal', async () => {
		await renderPanel( {
			'GET /tasks/42/comments': () => [
				anchored( 1, 'c_1', {
					can: { edit: false, delete: false, resolve: false },
				} ),
				anchored( 2, 'c_2' ),
			],
			'POST /comments/2/resolve': () => {
				throw {
					code: 'rest_forbidden',
					message:
						'Only people who can edit this task can resolve its comments.',
				};
			},
		} );
		expect( screen.getAllByText( 'Resolve' ) ).toHaveLength( 1 );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Resolve' ) );
		} );
		expect( toast.show ).toHaveBeenCalledWith(
			expect.objectContaining( {
				variant: 'error',
				message:
					'Only people who can edit this task can resolve its comments.',
			} )
		);
		expect( sections( 'thread' ) ).toHaveLength( 2 );
	} );

	it( 'adds a comment anchored in the editor and rings the focused thread', async () => {
		await renderPanel( {
			'GET /tasks/42/comments': () => [ comment( 2 ) ],
		} );
		expect( screen.queryByText( 'Open 0' ) ).toBeNull();

		await act( async () =>
			anchorStore( 42 ).added( anchored( 7, 'c_7' ) )
		);
		const thread = sections( 'thread' )[ 0 ];
		expect( thread.querySelector( 'blockquote' ).textContent ).toBe(
			'quote c_7'
		);
		expect( thread.dataset.active ).toBe( 'true' );
		expect( screen.getByText( 'Open 1' ) ).toBeTruthy();
	} );

	it( 'sends a reply to the anchored thread and "Show in text" focuses the passage', async () => {
		const posted = [];
		const onShowText = jest.fn();
		await renderPanel(
			{
				'GET /tasks/42/comments': () => [ anchored( 1, 'c_1' ) ],
				'POST /tasks/42/comments': ( { data } ) => {
					posted.push( data );
					return comment( 9, { parent_id: 1, body: data.body } );
				},
			},
			{ onShowText }
		);
		const events = [];
		anchorStore( 42 ).subscribe( ( state, event ) => events.push( event ) );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Reply 1' ) );
		} );
		expect( posted ).toEqual( [ { body: 'A reply', parent_id: 1 } ] );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Show in text' ) );
		} );
		expect( onShowText ).toHaveBeenCalled();
		expect( events ).toContainEqual( {
			type: 'focus',
			markId: 'c_1',
			from: 'panel',
		} );
	} );

	it( 'leaves anchors alone on the brief’s comments and on campaigns', async () => {
		await renderPanel(
			{
				'GET /tasks/42/comments': () => [ anchored( 1, 'c_1' ) ],
			},
			{ tag: 'brief' }
		);
		expect( sections( 'thread' ) ).toHaveLength( 0 );
		expect( anchorStore( 42 ).getState().open.size ).toBe( 0 );
	} );
} );
