/*
 * The bell drawer (M1-T14, SCR-CORE-02) against the shared notifications store, with
 * stand-ins for Orbit UI.
 *
 * @covers TC-CORE-009 (unit part) the bell opens a drawer with Unread and All tabs.
 * @covers TC-CORE-009c (unit part) opening an item marks it read (count drops by 1), then
 *         goes to its link.
 * @covers TC-CORE-009d (unit part) Mark all as read: count 0 and the toast "All marked as read".
 * @covers TC-CORE-009h (unit part) no notifications: one sentence "You're all caught up."
 * @covers TC-CORE-009p (unit part) rows grouped under Today with the bold actor, the task line,
 *         the time and the campaign tag; Mark as read and Open quick actions; arrow keys (R883).
 */
// Bundled as the `wp-api-fetch` script handle; not installed for Jest.
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		const pass = ( { children } ) => <>{ children }</>;
		return {
			__toast: toast,
			useToast: () => toast,
			IconCheck: () => null,
			IconButton: ( { label, onClick } ) => (
				<button
					type="button"
					aria-label={ label }
					onClick={ onClick }
				/>
			),
			Avatar: ( { name } ) => <span>{ name }</span>,
			Button: ( { children, onClick, disabled } ) => (
				<button type="button" onClick={ onClick } disabled={ disabled }>
					{ children }
				</button>
			),
			Drawer: ( {
				open,
				title,
				toolbar,
				footer,
				children,
				onKeyDown,
			} ) =>
				open ? (
					// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions
					<div
						role="dialog"
						aria-label={ title }
						onKeyDown={ onKeyDown }
					>
						{ toolbar }
						{ children }
						{ footer }
					</div>
				) : null,
			EmptyState: ( { message, action } ) => (
				<p>
					{ message }
					{ action }
				</p>
			),
			List: ( { children, busy } ) =>
				busy ? <p>Loading</p> : <ul>{ children }</ul>,
			ListGroup: ( { label, children } ) => (
				<section>
					<h3>{ label }</h3>
					{ children }
				</section>
			),
			ListItem: ( {
				title,
				href,
				onClick,
				secondary,
				actions,
				className,
			} ) => (
				// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-noninteractive-element-interactions
				<li onClick={ onClick } className={ className }>
					<a className="eo-list__target eo-list__link" href={ href }>
						{ title }
					</a>
					{ secondary }
					{ actions }
				</li>
			),
			Tabs: pass,
			TabList: ( { children } ) => <div role="tablist">{ children }</div>,
			Tab: ( { children } ) => <button role="tab">{ children }</button>,
			TabPanel: pass,
		};
	},
	{ virtual: true }
);

// A dev dependency of the workspace root, shared by every package's tests.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { createNotificationsStore } from '../../common/stores/notifications';
import { NotificationsDrawer } from '../NotificationsDrawer';

const ITEMS = [
	{
		id: 12,
		event_type: 'submitted_for_review',
		title: '"Launch FAQ" is ready for your approval',
		link: 'http://example.test/wp-admin/admin.php?page=eorb-task&id=41',
		actor: { id: 2, name: 'Daniel Okafor', avatar: '' },
		task_id: 41,
		task_title: 'Launch FAQ',
		ref: 'TSK-41',
		heading: 'TSK-41 · Launch FAQ',
		read_at: null,
		campaign: { id: 1, title: 'Launch week', color: '#2f62c8' },
		created_at: '2026-12-04T10:52:00+00:00',
	},
	{
		id: 11,
		event_type: 'mentioned',
		title: 'Priya Shah mentioned you on "Launch FAQ"',
		link: 'http://example.test/wp-admin/admin.php?page=eorb-task&id=41&rail=comments',
		actor: { id: 3, name: 'Priya Shah', avatar: '' },
		task_id: 41,
		task_title: 'Launch FAQ',
		ref: 'TSK-41',
		heading: 'TSK-41 · Launch FAQ',
		read_at: null,
		created_at: '2026-12-04T10:41:00+00:00',
	},
];

function fakeApi( items ) {
	const api = jest.fn( async () => ( {} ) );
	api.list = jest.fn( async () => ( {
		data: items,
		totalPages: 1,
		headers: new Headers( {
			'X-EO-Unread': String(
				items.filter( ( i ) => ! i.read_at ).length
			),
		} ),
	} ) );
	return api;
}

async function renderDrawer( items ) {
	const api = fakeApi( items );
	const store = createNotificationsStore( { api, unread: items.length } );
	await act( async () => {
		render(
			<NotificationsDrawer initialOpen store={ store } api={ api } />
		);
	} );
	return { api, store };
}

describe( 'NotificationsDrawer', () => {
	const { location } = window;

	beforeEach( () => {
		// Only Date is fake: the rows read "5 min ago" under Today.
		jest.useFakeTimers( {
			now: new Date( '2026-12-04T10:57:00Z' ),
			doNotFake: [
				'setTimeout',
				'clearTimeout',
				'setInterval',
				'clearInterval',
				'setImmediate',
				'clearImmediate',
				'queueMicrotask',
				'nextTick',
				'requestAnimationFrame',
				'cancelAnimationFrame',
				'performance',
			],
		} );
		toast.show.mockClear();
		window.localStorage.clear();
		delete window.location;
		window.location = {
			...location,
			href: 'http://example.test/wp-admin/index.php',
			search: '',
			assign: jest.fn(),
		};
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	afterAll( () => {
		window.location = location;
	} );

	// @covers TC-CORE-009o (unit part) each row's task line carries the reference (R172, R883).
	it( 'shows Unread, Mentions and All tabs and groups items by day', async () => {
		const { api } = await renderDrawer( ITEMS );

		expect(
			screen.getByRole( 'dialog', { name: 'Notifications' } )
		).toBeTruthy();
		expect(
			screen.getAllByRole( 'tab' ).map( ( tab ) => tab.textContent )
		).toEqual( [ 'Unread', 'Mentions', 'All' ] );
		expect( api.list ).toHaveBeenCalledWith( '/notifications', {
			query: { status: 'unread', page: 1, per_page: 30 },
		} );
		expect(
			screen.getAllByRole( 'heading' ).map( ( h ) => h.textContent )
		).toEqual( [ 'Today' ] );
		expect( screen.getAllByText( 'TSK-41 · Launch FAQ' ) ).toHaveLength(
			2
		);
		expect(
			screen.getByRole( 'button', { name: 'Approve' } )
		).toBeTruthy();
	} );

	it( 'asks for mentions only on the remembered Mentions tab (R139)', async () => {
		window.localStorage.setItem( 'eorb-notifications-tab', 'mentions' );
		const { api } = await renderDrawer( [ ITEMS[ 1 ] ] );

		expect( api.list ).toHaveBeenCalledWith( '/notifications', {
			query: { status: 'all', type: 'mentions', page: 1, per_page: 30 },
		} );
		expect(
			screen.getByRole( 'link', {
				name: /Priya Shah mentioned you on "Launch FAQ"/,
			} )
		).toBeTruthy();
	} );

	it( 'says there are no mentions yet on an empty Mentions tab', async () => {
		window.localStorage.setItem( 'eorb-notifications-tab', 'mentions' );
		await renderDrawer( [] );

		expect( screen.getByText( /No mentions yet/ ) ).toBeTruthy();
	} );

	it( 'marks an item read, then opens its link', async () => {
		const { api, store } = await renderDrawer( ITEMS );

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'link', {
					name: /Priya Shah mentioned you on "Launch FAQ"/,
				} )
			);
		} );

		expect( api ).toHaveBeenCalledWith( '/notifications/11/read', {
			method: 'POST',
		} );
		expect( store.getState().unread ).toBe( 1 );
		expect( window.location.assign ).toHaveBeenCalledWith(
			ITEMS[ 1 ].link
		);
	} );

	it( 'marks all as read with a toast', async () => {
		const { api, store } = await renderDrawer( ITEMS );

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Mark all as read' } )
			);
		} );

		expect( api ).toHaveBeenCalledWith( '/notifications/read-all', {
			method: 'POST',
		} );
		expect( store.getState().unread ).toBe( 0 );
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'All marked as read',
		} );
		expect(
			screen.getByRole( 'button', { name: 'Mark all as read' } ).disabled
		).toBe( true );
	} );

	it( 'says "You’re all caught up." with no button when there is nothing', async () => {
		await renderDrawer( [] );

		expect( screen.getByText( 'You’re all caught up.' ) ).toBeTruthy();
		expect(
			screen.queryByRole( 'button', { name: 'Try again' } )
		).toBeNull();
	} );

	it( 'approves inline and offers Undo', async () => {
		const { api } = await renderDrawer( ITEMS );
		api.mockImplementation( async ( path ) =>
			path.endsWith( '/run/approve' ) ? { undo_token: 'tok' } : {}
		);

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Approve' } )
			);
		} );

		expect( api ).toHaveBeenCalledWith( '/tasks/41/run/approve', {
			method: 'POST',
			data: {},
		} );
		const shown = toast.show.mock.calls[ 0 ][ 0 ];
		expect( shown.message ).toBe( 'Approved' );
		await act( async () => {
			await shown.onUndo();
		} );
		expect( api ).toHaveBeenCalledWith( '/tasks/41/run/undo-approve', {
			method: 'POST',
			data: { undo_token: 'tok' },
		} );
	} );

	it( 'opens the task when the approval check fails', async () => {
		const { api } = await renderDrawer( ITEMS );
		api.mockImplementation( async ( path ) => {
			if ( path.endsWith( '/run/approve' ) ) {
				throw {
					code: 'eorb_checklist_blocking',
					data: { status: 409 },
				};
			}
			return {};
		} );

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Approve' } )
			);
		} );

		expect( window.location.assign ).toHaveBeenCalledWith(
			ITEMS[ 0 ].link
		);
		expect( toast.show ).not.toHaveBeenCalled();
	} );

	// @covers TC-CORE-009p (unit part) the row: bold actor, task line, time, campaign tag (R883).
	it( 'shows the actor in bold, the task line, a relative time and the campaign', async () => {
		await renderDrawer( ITEMS );

		expect(
			screen.getByText( 'Priya Shah', { selector: 'strong' } )
		).toBeTruthy();
		expect( screen.getByText( '5 min ago' ) ).toBeTruthy();
		expect( screen.getByText( '16 min ago' ) ).toBeTruthy();
		expect( screen.getByText( 'Launch week' ) ).toBeTruthy();
	} );

	// @covers TC-CORE-009p (unit part) quick actions: Mark as read and Open (R883).
	it( 'marks a row read from its quick action without leaving the page', async () => {
		const { api, store } = await renderDrawer( ITEMS );

		await act( async () => {
			fireEvent.click(
				screen.getAllByRole( 'button', { name: 'Mark as read' } )[ 1 ]
			);
		} );

		expect( api ).toHaveBeenCalledWith( '/notifications/11/read', {
			method: 'POST',
		} );
		expect( store.getState().unread ).toBe( 1 );
		expect( window.location.assign ).not.toHaveBeenCalled();

		await act( async () => {
			fireEvent.click(
				screen.getAllByRole( 'button', { name: 'Open' } )[ 0 ]
			);
		} );
		expect( window.location.assign ).toHaveBeenCalledWith(
			ITEMS[ 0 ].link
		);
	} );

	// @covers TC-CORE-009p (unit part) Up and Down move between rows (R883).
	it( 'moves between rows with the arrow keys', async () => {
		await renderDrawer( ITEMS );
		const links = document.querySelectorAll( '.eo-notif .eo-list__link' );
		links[ 0 ].focus();

		fireEvent.keyDown( links[ 0 ], { key: 'ArrowDown' } );
		expect( document.activeElement ).toBe( links[ 1 ] );
		fireEvent.keyDown( links[ 1 ], { key: 'ArrowDown' } );
		expect( document.activeElement ).toBe( links[ 1 ] );
		fireEvent.keyDown( links[ 1 ], { key: 'Home' } );
		expect( document.activeElement ).toBe( links[ 0 ] );
	} );
} );
