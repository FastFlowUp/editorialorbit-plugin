/*
 * Commenting on selected text from the Write tab (M1-T81, EO-WF-025) with a fake REST server
 * and stand-ins for Orbit UI and the editor.
 *
 * @covers TC-WF-025 (unit part) Comment opens "Comment on this text" with the quote; sending
 *         posts `anchor {mark_id, quote, version}`, then marks the passage, saves at once and
 *         hands the comment to the Comments panel; the mention picker asks for people who can
 *         view the task.
 * @covers TC-WF-025c (unit part) the editor highlights the open anchors it reads with
 *         `anchored=1&resolved=0`.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		return {
			__toast: toast,
			useToast: () => toast,
			Dialog: ( { open, title, children } ) =>
				open ? (
					<div role="dialog" aria-label={ title }>
						{ children }
					</div>
				) : null,
			Skeleton: () => <span>Loading</span>,
		};
	},
	{ virtual: true }
);

const mockComposer = { props: null };

jest.mock(
	'@editorialorbit/ui/comments',
	() => ( {
		CommentThread: () => null,
		CommentComposer: ( props ) => {
			mockComposer.props = props;
			return (
				<button
					type="button"
					onClick={ () =>
						props
							.onSubmit( 'Source? @[user:3]', [ '3' ] )
							.catch( () => {} )
					}
				>
					{ props.submitLabel }
				</button>
			);
		},
	} ),
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { useInlineComments } from '../InlineComments';
import {
	anchorStore,
	resetAnchorStores,
} from '../../../common/comments/anchors';

function fakeApi( routes ) {
	const calls = [];
	const api = jest.fn( async ( path, options = {} ) => {
		const method = options.method || 'GET';
		calls.push( {
			path,
			method,
			data: options.data,
			query: options.query,
		} );
		const handler = routes[ `${ method } ${ path }` ];
		if ( ! handler ) {
			throw { code: 'not_found', message: 'Not found' };
		}
		return handler( options );
	} );
	api.list = async ( path, options ) => ( {
		data: await api( path, options ),
		totalPages: 1,
	} );
	api.calls = calls;
	return api;
}

const hook = { current: null };

function Harness( props ) {
	hook.current = useInlineComments( props );
	return hook.current.dialog;
}

async function mount( api, extra = {} ) {
	const editorApi = {
		current: {
			addCommentMark: jest.fn( () => true ),
			revealAnchor: jest.fn( () => true ),
		},
	};
	const saver = {
		current: {
			status: () => ( { version: 7 } ),
			saveNow: jest.fn(),
		},
	};
	const onShowComments = jest.fn();
	await act( async () => {
		render(
			<Harness
				taskId={ 9 }
				api={ api }
				editorApi={ editorApi }
				saver={ saver }
				editable
				ready
				onShowComments={ onShowComments }
				{ ...extra }
			/>
		);
	} );
	await act( async () => {} );
	return { editorApi, saver, onShowComments };
}

beforeEach( () => {
	toast.show.mockClear();
	mockComposer.props = null;
} );
afterEach( resetAnchorStores );

describe( 'useInlineComments', () => {
	it( 'reads the open anchors for the highlights', async () => {
		const api = fakeApi( {
			'GET /tasks/9/comments': () => [
				{ id: 4, anchor: { mark_id: 'c_4' }, resolved_at: null },
			],
		} );
		await mount( api );
		expect( api.calls[ 0 ].query ).toMatchObject( {
			anchored: 1,
			resolved: 0,
		} );
		expect( hook.current.comments.open ).toEqual( [ 'c_4' ] );
	} );

	it( 'anchors a comment: post, mark, save, tell the panel', async () => {
		const api = fakeApi( {
			'GET /tasks/9/comments': () => [],
			'POST /tasks/9/comments': ( { data } ) => ( {
				id: 12,
				body: data.body,
				anchor: data.anchor,
			} ),
			'GET /users': () => [ { id: 3, name: 'Daniel' } ],
		} );
		const { editorApi, saver, onShowComments } = await mount( api );
		const added = [];
		anchorStore( 9 ).subscribe(
			( state, event ) => event.type === 'added' && added.push( event )
		);

		await act( async () =>
			hook.current.comments.onComment( {
				from: 3,
				to: 14,
				quote: 'fell by 40%',
			} )
		);
		expect(
			screen.getByRole( 'dialog', { name: 'Comment on this text' } )
		).toBeTruthy();
		expect( screen.getByText( 'fell by 40%' ) ).toBeTruthy();
		await act( async () => {} );
		expect( mockComposer.props.maxLength ).toBe( 5000 );

		// Mentions: people who can view the task.
		await act( () => mockComposer.props.mentionSource( 'Da' ) );
		expect(
			api.calls.find( ( call ) => call.path === '/users' ).query
		).toMatchObject( { can: 'view_task', task_id: 9 } );

		await act( async () => {
			fireEvent.click( screen.getByText( 'Comment' ) );
		} );
		const post = api.calls.find( ( call ) => call.method === 'POST' );
		expect( post.data.body ).toBe( 'Source? @[user:3]' );
		expect( post.data.anchor ).toEqual( {
			mark_id: expect.stringMatching( /^c_[a-z0-9]{10}$/ ),
			quote: 'fell by 40%',
			version: 7,
		} );
		expect( editorApi.current.addCommentMark ).toHaveBeenCalledWith(
			{ from: 3, to: 14, quote: 'fell by 40%' },
			post.data.anchor.mark_id
		);
		expect( saver.current.saveNow ).toHaveBeenCalled();
		expect( added ).toHaveLength( 1 );
		expect( hook.current.comments.open ).toEqual( [
			post.data.anchor.mark_id,
		] );
		expect( onShowComments ).toHaveBeenCalled();
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'keeps the text unmarked when the comment can’t be sent', async () => {
		const api = fakeApi( {
			'GET /tasks/9/comments': () => [],
			'POST /tasks/9/comments': () => {
				throw {
					code: 'rest_invalid_param',
					message: 'Write a comment first.',
				};
			},
		} );
		const { editorApi, saver } = await mount( api );
		await act( async () =>
			hook.current.comments.onComment( { from: 1, to: 4, quote: 'One' } )
		);
		await act( async () => {} );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Comment' ) );
		} );
		expect( toast.show ).toHaveBeenCalledWith(
			expect.objectContaining( {
				variant: 'error',
				message: 'Write a comment first.',
			} )
		);
		expect( editorApi.current.addCommentMark ).not.toHaveBeenCalled();
		expect( saver.current.saveNow ).not.toHaveBeenCalled();
		expect( screen.getByRole( 'dialog' ) ).toBeTruthy();
	} );

	it( 'offers Comment only while the text can be edited; clicks open the thread', async () => {
		const api = fakeApi( { 'GET /tasks/9/comments': () => [] } );
		const { onShowComments, editorApi } = await mount( api, {
			editable: false,
		} );
		expect( hook.current.comments.onComment ).toBeUndefined();

		const events = [];
		anchorStore( 9 ).subscribe( ( state, event ) => events.push( event ) );
		act( () => hook.current.comments.onAnchorClick( 'c_1' ) );
		expect( events ).toContainEqual( {
			type: 'focus',
			markId: 'c_1',
			from: 'editor',
		} );
		expect( onShowComments ).toHaveBeenCalled();

		// "Show in text" in the panel selects the passage.
		act( () => anchorStore( 9 ).focus( 'c_1', 'panel' ) );
		expect( editorApi.current.revealAnchor ).toHaveBeenCalledWith( 'c_1' );
	} );

	it( 'shares the mark IDs in the text', async () => {
		const api = fakeApi( { 'GET /tasks/9/comments': () => [] } );
		await mount( api );
		act( () =>
			hook.current.track( {
				type: 'doc',
				content: [
					{
						type: 'paragraph',
						content: [
							{
								type: 'text',
								text: 'x',
								marks: [
									{
										type: 'eoComment',
										attrs: { mark_id: 'c_2' },
									},
								],
							},
						],
					},
				],
			} )
		);
		expect( [ ...anchorStore( 9 ).getState().present ] ).toEqual( [
			'c_2',
		] );
	} );
} );
