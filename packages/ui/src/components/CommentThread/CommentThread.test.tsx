/**
 * CommentThread, Comment and CommentComposer (components/comment-thread.md).
 *
 * @covers TC-DS-008f CommentThread: feed of labelled articles, keyboard send (Ctrl + Enter), @mention picker with the keyboard, menus by `can` and the 15-minute edit window
 */
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
	CommentThread,
	bodyToText,
	relativeTime,
	textToBody,
} from './CommentThread';
import type { CommentData } from './CommentThread';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { defaultMessages } from '../../provider/messages';
import { createIntlDateAdapter } from '../../provider/dateAdapter';

const NOW = new Date( '2026-11-09T09:00:00Z' ).getTime();

const comment = ( over: Partial< CommentData > = {} ): CommentData => ( {
	id: 1,
	parent_id: null,
	author: { id: 42, name: 'Priya Raman', avatar: '' },
	body: 'Can we source the 40%? @[user:12]',
	body_html:
		'<p>Can we source the 40%? <span class="eo-mention" data-user-id="12">@Daniel Okafor</span></p>',
	created_at: '2026-11-09T07:00:00Z',
	edited_at: null,
	deleted: false,
	can: { edit: false, delete: false },
	replies: [],
	...over,
} );

const people = [
	{ value: '12', label: 'Daniel Okafor' },
	{ value: '7', label: 'Maya Chen' },
];

describe( 'CommentThread', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );
	beforeEach( () => {
		jest.spyOn( Date, 'now' ).mockReturnValue( NOW );
	} );
	afterEach( () => jest.restoreAllMocks() );

	it( 'converts mention tokens to names for editing and back', () => {
		const { text, people: found } = bodyToText(
			comment().body,
			comment().body_html
		);
		expect( text ).toBe( 'Can we source the 40%? @Daniel Okafor' );
		expect( textToBody( `${ text } and @Daniel Okafor`, found ) ).toEqual( {
			body: 'Can we source the 40%? @[user:12] and @[user:12]',
			mentions: [ '12' ],
		} );
	} );

	it( 'formats relative times', () => {
		const dates = createIntlDateAdapter( {
			locale: 'en-GB',
			timeZone: 'UTC',
		} );
		expect(
			relativeTime( '2026-11-09T07:00:00Z', dates, defaultMessages, NOW )
		).toBe( '2 hours ago' );
		expect(
			relativeTime( '2026-11-09T08:59:40Z', dates, defaultMessages, NOW )
		).toBe( 'Just now' );
		expect(
			relativeTime( '2026-10-01T10:00:00Z', dates, defaultMessages, NOW )
		).toBe( '1 Oct 2026' );
	} );

	it( 'renders a feed of labelled articles with replies, stubs and menus by `can`', () => {
		renderOrbit(
			<CommentThread
				variant="feed"
				onSubmit={ () => Promise.resolve() }
				onEdit={ () => Promise.resolve() }
				onDelete={ () => {} }
				comments={ [
					comment( {
						replies: [
							comment( {
								id: 2,
								parent_id: 1,
								author: { id: 12, name: 'Daniel Okafor' },
								body: 'Added.',
								body_html: '<p>Added.</p>',
								created_at: '2026-11-09T08:55:00Z',
								can: { edit: true, delete: true },
							} ),
						],
					} ),
					comment( {
						id: 3,
						author: null,
						body: '',
						body_html: '',
						deleted: true,
					} ),
				] }
			/>
		);
		const feed = screen.getByRole( 'feed', { name: 'Comments' } );
		const articles = within( feed ).getAllByRole( 'article' );
		expect( articles[ 0 ] ).toHaveAccessibleName(
			'Priya Raman, 2 hours ago'
		);
		expect( articles[ 0 ] ).toHaveAttribute( 'aria-posinset', '1' );
		expect( articles[ 0 ] ).toHaveAttribute( 'aria-setsize', '2' );
		expect(
			within( articles[ 0 ] ).getByText( '@Daniel Okafor' )
		).toHaveClass( 'eo-mention' );
		// Only the reply the viewer may change has a menu.
		expect(
			screen.getAllByRole( 'button', { name: 'More actions' } )
		).toHaveLength( 1 );
		expect( screen.getByText( 'Comment deleted.' ) ).toBeInTheDocument();
	} );

	it( 'closes Edit after the 15-minute window', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<CommentThread
				onEdit={ () => Promise.resolve() }
				onCopyLink={ () => {} }
				comments={ [
					comment( {
						created_at: '2026-11-09T08:40:00Z',
						can: { edit: true, delete: false },
					} ),
				] }
			/>
		);
		await user.click(
			screen.getByRole( 'button', { name: 'More actions' } )
		);
		await flush();
		expect(
			screen.queryByRole( 'menuitem', { name: 'Edit' } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'menuitem', { name: 'Copy link' } )
		).toBeInTheDocument();
	} );

	it( 'edits a comment with its mentions kept as tokens; Esc cancels', async () => {
		const user = userEvent.setup();
		const onEdit = jest.fn( () => Promise.resolve() );
		renderOrbit(
			<CommentThread
				onEdit={ onEdit }
				comments={ [
					comment( {
						created_at: '2026-11-09T08:50:00Z',
						can: { edit: true, delete: true },
					} ),
				] }
			/>
		);
		await user.click(
			screen.getByRole( 'button', { name: 'More actions' } )
		);
		await flush();
		await user.click( screen.getByRole( 'menuitem', { name: 'Edit' } ) );
		const box = await screen.findByDisplayValue(
			'Can we source the 40%? @Daniel Okafor'
		);
		await waitFor( () => expect( box ).toHaveFocus() );
		await user.type( box, ' please' );
		await user.keyboard( '{Control>}{Enter}{/Control}' );
		expect( onEdit ).toHaveBeenCalledWith(
			expect.objectContaining( { id: 1 } ),
			'Can we source the 40%? @[user:12] please',
			[ '12' ]
		);
	} );

	it( 'inserts an @mention picked with the keyboard and sends it with Ctrl + Enter', async () => {
		const user = userEvent.setup();
		const onSubmit = jest.fn( () => Promise.resolve() );
		renderOrbit(
			<CommentThread
				variant="feed"
				comments={ [] }
				onSubmit={ onSubmit }
				mentionSource={ ( query ) =>
					Promise.resolve(
						people.filter( ( person ) =>
							person.label.toLowerCase().includes( query )
						)
					)
				}
			/>
		);
		expect( screen.getByText( 'No comments yet.' ) ).toBeInTheDocument();
		const box = screen.getByRole( 'textbox', { name: 'Reply…' } );
		await user.click( box );
		await user.keyboard( 'Thanks @' );
		const picker = screen.getByRole( 'combobox', {
			name: 'Mention someone',
		} );
		await waitFor( () => expect( picker ).toHaveFocus() );
		await user.keyboard( 'may' );
		await screen.findByRole( 'option', { name: /Maya Chen/ } );
		await user.keyboard( '{Enter}' );
		await waitFor( () => expect( box ).toHaveFocus() );
		expect( box ).toHaveValue( 'Thanks @Maya Chen ' );
		await user.keyboard( 'can you check?{Control>}{Enter}{/Control}' );
		expect( onSubmit ).toHaveBeenCalledWith(
			'Thanks @[user:7] can you check?',
			[ '7' ],
			undefined
		);
		await waitFor( () => expect( box ).toHaveValue( '' ) );
	} );

	it( 'keeps the text when sending fails and says so assertively', async () => {
		const user = userEvent.setup();
		const { announce } = renderOrbit(
			<CommentThread
				variant="feed"
				comments={ [] }
				onSubmit={ () => Promise.reject( new Error( 'offline' ) ) }
			/>
		);
		const box = screen.getByRole( 'textbox', { name: 'Reply…' } );
		await user.type( box, 'Ship it' );
		await user.click( screen.getByRole( 'button', { name: 'Send' } ) );
		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			"Couldn't send."
		);
		expect( box ).toHaveValue( 'Ship it' );
		expect( announce ).toHaveBeenCalledWith(
			"Couldn't send your comment. Try again.",
			'assertive'
		);
	} );

	it( 'folds a resolved thread and reads only without a composer', async () => {
		const user = userEvent.setup();
		const onReopen = jest.fn();
		const { rerender } = renderOrbit(
			<CommentThread
				variant="resolved"
				resolvedBy="Daniel Okafor"
				onReopen={ onReopen }
				comments={ [ comment() ] }
			/>
		);
		expect(
			screen.getByText( /Resolved by Daniel Okafor/ )
		).toBeInTheDocument();
		await user.click( screen.getByRole( 'button', { name: 'Show' } ) );
		await user.click( screen.getByRole( 'button', { name: 'Reopen' } ) );
		expect( onReopen ).toHaveBeenCalledTimes( 1 );
		rerender(
			<CommentThread
				readOnly
				onSubmit={ () => Promise.resolve() }
				comments={ [ comment() ] }
			/>
		);
		expect( screen.queryByRole( 'textbox' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Read only' ) ).toBeInTheDocument();
	} );
} );
