/*
 * The task Comments panel (M1-T38, EO-WF-007) against a fake REST server, with stand-ins for
 * Orbit UI and the lazy CommentThread chunk.
 *
 * @covers TC-WF-007 (unit part) comments load oldest first with author and time; a posted
 *         comment shows last.
 * @covers TC-WF-007d (unit part) the mention picker searches people who can view the task and
 *         a picked person is sent as `@[user:ID]`.
 * @covers TC-WF-007e (unit part) the picker asks `GET /users` with `can=view_task&task_id`.
 * @covers TC-WF-007f (unit part) Edit goes away after 15 minutes; a late edit shows the
 *         server's reason.
 * @covers TC-WF-007g (unit part) Delete follows `can.delete`; a refusal shows the reason.
 * @covers TC-WF-007h (unit part) a deleted comment leaves the view (a stub when it has replies).
 * @covers TC-WF-007i (unit part) a reply is sent with `parent_id` and shows under its parent.
 * @covers TC-BRF-007e (unit part) "About the brief" tags a comment `brief`; with `tag="brief"`
 *         the panel lists and posts brief comments only.
 * @covers TC-PLAN-028 (unit part) on a campaign the panel reads and posts
 *         `/campaigns/{id}/comments`, mentions people who can view the campaign and links to
 *         the campaign page.
 */
// Bundled as the `wp-api-fetch` script handle; not installed for Jest.
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		return {
			__toast: toast,
			useToast: () => toast,
			Banner: ( { children, actions } ) => (
				<div role="alert">
					{ children }
					{ actions }
				</div>
			),
			Button: ( { children, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ children }
				</button>
			),
			Checkbox: ( { label, checked, onChange } ) => (
				// eslint-disable-next-line jsx-a11y/label-has-associated-control -- wraps its input.
				<label>
					<input
						type="checkbox"
						checked={ checked }
						onChange={ ( event ) =>
							onChange( event.target.checked )
						}
					/>
					{ label }
				</label>
			),
		};
	},
	{ virtual: true }
);

const mockThread = { props: null };

jest.mock(
	'@editorialorbit/ui/comments',
	() => {
		const Item = ( { comment, props } ) => (
			<article data-comment-id={ comment.id }>
				<span>
					{ comment.deleted
						? 'Comment deleted'
						: comment.author?.name }
				</span>
				<p>{ comment.body }</p>
				{ comment.edited_at && <span>(edited)</span> }
				{ comment.can?.edit && (
					<button
						type="button"
						onClick={ () =>
							props
								.onEdit( comment, 'Changed', [] )
								.catch( () => {} )
						}
					>
						{ `Edit ${ comment.id }` }
					</button>
				) }
				{ comment.can?.delete && (
					<button
						type="button"
						onClick={ () => props.onDelete( comment ) }
					>
						{ `Delete ${ comment.id }` }
					</button>
				) }
			</article>
		);
		return {
			CommentThread: ( props ) => {
				mockThread.props = props;
				if ( props.busy ) {
					return <p>Loading thread</p>;
				}
				if ( props.comments.length === 0 ) {
					return <p>No comments yet.</p>;
				}
				return (
					<div role="feed">
						{ props.comments.map( ( comment ) => (
							<div key={ comment.id }>
								<Item comment={ comment } props={ props } />
								{ ( comment.replies || [] ).map( ( reply ) => (
									<div
										key={ reply.id }
										data-reply-of={ comment.id }
									>
										<Item
											comment={ reply }
											props={ props }
										/>
									</div>
								) ) }
							</div>
						) ) }
					</div>
				);
			},
		};
	},
	{ virtual: true }
);

// A dev dependency of the workspace root, shared by every package's tests.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { CommentsPanel } from '../CommentsPanel';
import {
	addComment,
	commentLink,
	countComments,
	editWindowOpen,
	mentionOptions,
	removeComment,
	withEditWindow,
} from '../comments-state';

const BOOT = {
	restRoot: 'http://example.test/wp-json/editorialorbit/v1',
	restNonce: 'n',
	adminUrl: 'http://example.test/wp-admin/',
};

const iso = ( minutesAgo ) =>
	new Date( Date.now() - minutesAgo * 60 * 1000 ).toISOString();

const comment = ( id, extra = {} ) => ( {
	id,
	parent_id: null,
	author: { id: 2, name: 'Priya Raman', avatar: '' },
	body: `Comment ${ id }`,
	body_html: `<p>Comment ${ id }</p>`,
	kind: 'comment',
	tag: '',
	mentions: [],
	edited_at: null,
	created_at: iso( 60 ),
	deleted: false,
	can: { edit: false, delete: false },
	replies: [],
	...extra,
} );

/**
 * A fake apiFetch: `routes[ 'METHOD /path' ]` answers with a body or throws an error.
 *
 * @param {Object} routes Handlers.
 * @return {jest.Mock} Fetcher.
 */
function fakeServer( routes ) {
	return jest.fn( async ( { url, method, data, parse } ) => {
		const { pathname, search } = new URL( url );
		const path = pathname.replace( '/wp-json/editorialorbit/v1', '' );
		const handler = routes[ `${ method } ${ path }` ];
		if ( ! handler ) {
			throw { code: 'rest_no_route', message: 'No route' };
		}
		const body = await handler( {
			data,
			query: new URLSearchParams( search ),
		} );
		if ( parse === false ) {
			return {
				json: async () => body,
				headers: { get: () => null },
			};
		}
		return body;
	} );
}

async function renderPanel( routes, props = {} ) {
	const fetcher = fakeServer( routes );
	const onCountChange = jest.fn();
	await act( async () => {
		render(
			<CommentsPanel
				taskId={ 42 }
				boot={ BOOT }
				fetcher={ fetcher }
				onCountChange={ onCountChange }
				{ ...props }
			/>
		);
	} );
	// Let the lazy chunk resolve and the list load.
	await act( async () => {} );
	return { fetcher, onCountChange };
}

beforeEach( () => {
	toast.show.mockClear();
	mockThread.props = null;
} );

describe( 'CommentsPanel', () => {
	it( 'loads the threads and reports the count, replies included', async () => {
		const { onCountChange } = await renderPanel( {
			'GET /tasks/42/comments': () => [
				comment( 1, { replies: [ comment( 3, { parent_id: 1 } ) ] } ),
				comment( 2 ),
			],
		} );

		expect( screen.getByText( 'Comment 1' ) ).toBeTruthy();
		expect( screen.getByText( 'Comment 3' ) ).toBeTruthy();
		expect( mockThread.props.variant ).toBe( 'feed' );
		expect( mockThread.props.maxLength ).toBe( 5000 );
		expect( onCountChange ).toHaveBeenLastCalledWith( 3 );
	} );

	it( 'posts a comment and shows it last', async () => {
		const posted = [];
		const { onCountChange } = await renderPanel( {
			'GET /tasks/42/comments': () => [ comment( 1 ) ],
			'POST /tasks/42/comments': ( { data } ) => {
				posted.push( data );
				return comment( 5, { body: data.body } );
			},
		} );

		await act( () =>
			mockThread.props.onSubmit( 'Hello @[user:7]', [ '7' ] )
		);

		expect( posted ).toEqual( [ { body: 'Hello @[user:7]' } ] );
		const articles = document.querySelectorAll( 'article' );
		expect( articles[ articles.length - 1 ].dataset.commentId ).toBe( '5' );
		expect( onCountChange ).toHaveBeenLastCalledWith( 2 );
		// TC-WF-007: "Comment added", announced like every toast.
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'Comment added',
		} );
	} );

	it( 'sends a reply with parent_id and shows it under the parent', async () => {
		const posted = [];
		await renderPanel( {
			'GET /tasks/42/comments': () => [ comment( 1 ), comment( 2 ) ],
			'POST /tasks/42/comments': ( { data } ) => {
				posted.push( data );
				return comment( 9, { parent_id: 1, body: data.body } );
			},
		} );

		await act( () => mockThread.props.onSubmit( 'Agreed', [], 1 ) );

		expect( posted ).toEqual( [ { body: 'Agreed', parent_id: 1 } ] );
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'Reply added',
		} );
		expect(
			document.querySelector(
				'[data-reply-of="1"] [data-comment-id="9"]'
			)
		).toBeTruthy();
	} );

	it( 'keeps the text when sending fails and says why', async () => {
		await renderPanel( {
			'GET /tasks/42/comments': () => [],
			'POST /tasks/42/comments': () => {
				throw {
					code: 'rest_invalid_param',
					message: 'Comments can be up to 5,000 characters.',
				};
			},
		} );

		await expect(
			act( () => mockThread.props.onSubmit( 'x', [] ) )
		).rejects.toMatchObject( { code: 'rest_invalid_param' } );
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'error',
			message: 'Comments can be up to 5,000 characters.',
		} );
	} );

	it( 'searches mentions among people who can view the task', async () => {
		const queries = [];
		const { fetcher } = await renderPanel( {
			'GET /tasks/42/comments': () => [],
			'GET /users': ( { query } ) => {
				queries.push( Object.fromEntries( query ) );
				return [
					{ id: 7, name: 'Priya Raman', avatar: '', roles: [] },
				];
			},
		} );

		const signal = new AbortController().signal;
		expect( await mockThread.props.mentionSource( 'P', signal ) ).toEqual(
			[]
		);
		const options = await mockThread.props.mentionSource( 'Pri', signal );

		expect( queries ).toEqual( [
			{ search: 'Pri', can: 'view_task', task_id: '42', per_page: '20' },
		] );
		expect( options ).toEqual( [
			{ value: '7', label: 'Priya Raman', kind: 'person', avatarId: 7 },
		] );
		expect( fetcher ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'edits within the window and marks it edited', async () => {
		await renderPanel( {
			'GET /tasks/42/comments': () => [
				comment( 1, {
					created_at: iso( 2 ),
					can: { edit: true, delete: true },
				} ),
			],
			'PATCH /comments/1': ( { data } ) =>
				comment( 1, {
					body: data.body,
					edited_at: iso( 0 ),
					created_at: iso( 2 ),
					can: { edit: true, delete: true },
				} ),
		} );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Edit 1' ) );
		} );
		expect( screen.getByText( 'Changed' ) ).toBeTruthy();
		expect( screen.getByText( '(edited)' ) ).toBeTruthy();
	} );

	it( 'shows the reason when the edit window has closed on the server', async () => {
		await renderPanel( {
			'GET /tasks/42/comments': () => [
				comment( 1, {
					created_at: iso( 14 ),
					can: { edit: true, delete: true },
				} ),
			],
			'PATCH /comments/1': () => {
				throw {
					code: 'eorb_edit_window_closed',
					message:
						'Comments can be edited for 15 minutes after posting.',
				};
			},
		} );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Edit 1' ) );
		} );
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'error',
			message: 'Comments can be edited for 15 minutes after posting.',
		} );
	} );

	it( 'deletes a comment; a parent with replies stays as a stub', async () => {
		const { onCountChange } = await renderPanel( {
			'GET /tasks/42/comments': () => [
				comment( 1, {
					can: { edit: false, delete: true },
					replies: [ comment( 3, { parent_id: 1 } ) ],
				} ),
				comment( 2, { can: { edit: false, delete: true } } ),
			],
			'DELETE /comments/1': () => ( { deleted: true } ),
			'DELETE /comments/2': () => ( { deleted: true } ),
		} );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Delete 2' ) );
		} );
		expect( screen.queryByText( 'Comment 2' ) ).toBeNull();

		await act( async () => {
			fireEvent.click( screen.getByText( 'Delete 1' ) );
		} );
		expect( screen.queryByText( 'Comment 1' ) ).toBeNull();
		expect( screen.getByText( 'Comment deleted' ) ).toBeTruthy();
		expect( screen.getByText( 'Comment 3' ) ).toBeTruthy();
		expect( onCountChange ).toHaveBeenLastCalledWith( 1 );
	} );

	it( 'says why when a delete is refused', async () => {
		await renderPanel( {
			'GET /tasks/42/comments': () => [
				comment( 1, { can: { edit: false, delete: true } } ),
			],
			'DELETE /comments/1': () => {
				throw {
					code: 'rest_forbidden',
					message: 'You can delete only your own comments.',
				};
			},
		} );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Delete 1' ) );
		} );
		expect( screen.getByText( 'Comment 1' ) ).toBeTruthy();
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'error',
			message: 'You can delete only your own comments.',
		} );
	} );

	it( 'shows an error with Try again when loading fails', async () => {
		let calls = 0;
		await renderPanel( {
			'GET /tasks/42/comments': () => {
				calls++;
				if ( calls === 1 ) {
					throw { code: 'eorb_db_error', message: 'Database busy.' };
				}
				return [ comment( 1 ) ];
			},
		} );

		expect( screen.getByRole( 'alert' ).textContent ).toContain(
			'Database busy.'
		);
		await act( async () => {
			fireEvent.click( screen.getByText( 'Try again' ) );
		} );
		await act( async () => {} );
		expect( screen.getByText( 'Comment 1' ) ).toBeTruthy();
	} );

	it( 'tags a comment about the brief, then goes back to untagged', async () => {
		const posted = [];
		await renderPanel(
			{
				'GET /tasks/42/comments': () => [],
				'POST /tasks/42/comments': ( { data } ) => {
					posted.push( data );
					return comment( 6, { body: data.body, tag: data.tag } );
				},
			},
			{ briefOption: true }
		);

		await act( async () => {
			fireEvent.click( screen.getByLabelText( 'About the brief' ) );
		} );
		await act( () => mockThread.props.onSubmit( 'Objective?', [] ) );
		await act( () => mockThread.props.onSubmit( 'Draft note', [] ) );

		expect( posted ).toEqual( [
			{ body: 'Objective?', tag: 'brief' },
			{ body: 'Draft note' },
		] );
		expect( screen.getByLabelText( 'About the brief' ).checked ).toBe(
			false
		);
	} );

	it( 'lists and posts brief comments only with tag="brief"', async () => {
		const queries = [];
		const posted = [];
		await renderPanel(
			{
				'GET /tasks/42/comments': ( { query } ) => {
					queries.push( query.get( 'tag' ) );
					return [ comment( 1, { tag: 'brief' } ) ];
				},
				'POST /tasks/42/comments': ( { data } ) => {
					posted.push( data );
					return comment( 7, { body: data.body, tag: 'brief' } );
				},
			},
			{ tag: 'brief', briefOption: true }
		);

		expect( queries ).toEqual( [ 'brief' ] );
		expect( screen.queryByLabelText( 'About the brief' ) ).toBeNull();
		await act( () => mockThread.props.onSubmit( 'Fine by me', [] ) );
		expect( posted ).toEqual( [ { body: 'Fine by me', tag: 'brief' } ] );
	} );
} );

describe( 'CommentsPanel on a campaign', () => {
	it( 'reads and posts campaign comments and mentions people who can view it', async () => {
		const posted = [];
		const queries = [];
		await renderPanel(
			{
				'GET /campaigns/3/comments': () => [ comment( 1 ) ],
				'POST /campaigns/3/comments': ( { data } ) => {
					posted.push( data );
					return comment( 4, { parent_id: 1, body: data.body } );
				},
				'GET /users': ( { query } ) => {
					queries.push( Object.fromEntries( query ) );
					return [ { id: 8, name: 'Ann Approver' } ];
				},
			},
			{ taskId: undefined, objectType: 'campaign', objectId: 3 }
		);

		expect( screen.getByText( 'Comment 1' ) ).toBeTruthy();
		await act( () =>
			mockThread.props.onSubmit( 'Thanks @[user:8]', [ '8' ], 1 )
		);
		await mockThread.props.mentionSource(
			'Ann',
			new AbortController().signal
		);

		expect( posted ).toEqual( [
			{ body: 'Thanks @[user:8]', parent_id: 1 },
		] );
		expect(
			document.querySelector(
				'[data-reply-of="1"] [data-comment-id="4"]'
			)
		).toBeTruthy();
		expect( queries ).toEqual( [
			{
				search: 'Ann',
				can: 'view_campaign',
				campaign_id: '3',
				per_page: '20',
			},
		] );
	} );

	it( 'links a campaign comment to the campaign page', () => {
		expect(
			commentLink( 3, 9, 'http://example.test/wp-admin/', 'campaign' )
		).toBe(
			'http://example.test/wp-admin/admin.php?page=eorb-campaigns&campaign=3&rail=comments&comment=9'
		);
	} );
} );

describe( 'comments state', () => {
	it( 'counts visible comments, not stubs', () => {
		expect(
			countComments( [
				comment( 1, {
					deleted: true,
					replies: [ comment( 2 ), comment( 3, { deleted: true } ) ],
				} ),
				comment( 4 ),
			] )
		).toBe( 2 );
	} );

	it( 'adds a top-level comment last and a reply under its parent', () => {
		const start = [ comment( 1 ), comment( 2 ) ];
		expect(
			addComment( start, comment( 5 ) ).map( ( t ) => t.id )
		).toEqual( [ 1, 2, 5 ] );
		const replied = addComment( start, comment( 6, { parent_id: 2 } ) );
		expect( replied[ 1 ].replies.map( ( r ) => r.id ) ).toEqual( [ 6 ] );
	} );

	it( 'drops a stub whose last reply is deleted', () => {
		const start = [
			comment( 1, {
				deleted: true,
				replies: [ comment( 2, { parent_id: 1 } ) ],
			} ),
		];
		expect( removeComment( start, 2 ) ).toEqual( [] );
	} );

	it( 'closes the edit window after 15 minutes', () => {
		const now = Date.now();
		expect( editWindowOpen( { created_at: iso( 14 ) }, now ) ).toBe( true );
		expect( editWindowOpen( { created_at: iso( 16 ) }, now ) ).toBe(
			false
		);

		const threads = [
			comment( 1, {
				created_at: iso( 16 ),
				can: { edit: true, delete: true },
				replies: [
					comment( 2, {
						created_at: iso( 1 ),
						can: { edit: true, delete: true },
					} ),
				],
			} ),
		];
		const shown = withEditWindow( threads, now );
		expect( shown[ 0 ].can ).toEqual( { edit: false, delete: true } );
		expect( shown[ 0 ].replies[ 0 ].can.edit ).toBe( true );

		const fresh = [ comment( 3, { created_at: iso( 1 ) } ) ];
		expect( withEditWindow( fresh, now )[ 0 ] ).toBe( fresh[ 0 ] );
	} );

	it( 'turns people into mention options and builds comment links', () => {
		expect( mentionOptions( [ { id: 4, name: 'Leo' } ] ) ).toEqual( [
			{ value: '4', label: 'Leo', kind: 'person', avatarId: 4 },
		] );
		expect( mentionOptions( null ) ).toEqual( [] );
		expect( commentLink( 42, 9, 'http://example.test/wp-admin' ) ).toBe(
			'http://example.test/wp-admin/admin.php?page=eorb-task&id=42&rail=comments&comment=9'
		);
	} );
} );
