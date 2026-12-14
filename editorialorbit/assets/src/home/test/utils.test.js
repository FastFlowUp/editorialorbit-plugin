/*
 * Home helpers (M1-T77, SCR-CORE-05).
 *
 * @covers TC-PLAN-010 (unit part) My work groups as Due today (overdue included) · This week ·
 *         Later, with tasks without a due date at the end of Later.
 * @covers TC-PLAN-038e (unit part) the Show choice lives in the URL (`&show=`).
 * @covers TC-PLAN-038 (unit part) a failed load doesn't claim nothing is due or show an empty checklist.
 * @covers TC-PLAN-038c (unit part) the setup checklist's items from `GET /home` and their done state.
 */
// Bundled as the `wp-api-fetch` script handle; not installed for Jest.
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );

import { setupItems, setupOpen } from '../SetupCard';
import {
	firstName,
	greeting,
	groupByDue,
	homeParts,
	leadLine,
	nextWeekStart,
	previewUrl,
	rowHint,
	rowStatus,
	shortAgo,
	showFromSearch,
	urlForShow,
} from '../utils';

const dates = {
	today: '2026-12-04', // Friday.
	weekStartsOn: 1,
	toLocalDate: ( iso ) => iso.slice( 0, 10 ),
};

describe( 'Show in the URL', () => {
	it( 'reads known values and falls back to mine', () => {
		expect( showFromSearch( '?page=eorb-home&show=team' ) ).toBe( 'team' );
		expect( showFromSearch( '?show=following' ) ).toBe( 'following' );
		expect( showFromSearch( '?show=nope' ) ).toBe( 'mine' );
		expect( showFromSearch( '' ) ).toBe( 'mine' );
	} );

	it( 'writes the value and drops the default', () => {
		const base = 'http://x.test/wp-admin/admin.php?page=eorb-home';
		expect( urlForShow( base, 'following' ) ).toBe(
			`${ base }&show=following`
		);
		expect( urlForShow( `${ base }&show=team`, 'mine' ) ).toBe( base );
	} );
} );

describe( 'groupByDue', () => {
	it( 'finds the start of next week', () => {
		expect( nextWeekStart( '2026-12-04', 1 ) ).toBe( '2026-12-07' );
		expect( nextWeekStart( '2026-12-07', 1 ) ).toBe( '2026-12-14' );
		expect( nextWeekStart( '2026-12-04', 0 ) ).toBe( '2026-12-06' );
	} );

	it( 'groups Due today, This week, Later; no due date last', () => {
		const tasks = [
			{ id: 1, due_at: '2026-12-01T10:00:00Z', is_overdue: true },
			{ id: 2, due_at: null },
			{ id: 3, due_at: '2026-12-04T17:00:00Z' },
			{ id: 4, due_at: '2026-12-06T09:00:00Z' },
			{ id: 5, due_at: '2026-12-18T09:00:00Z' },
		];
		const groups = groupByDue( tasks, dates );
		expect(
			groups.map( ( g ) => [ g.key, g.tasks.map( ( t ) => t.id ) ] )
		).toEqual( [
			[ 'today', [ 1, 3 ] ],
			[ 'week', [ 4 ] ],
			[ 'later', [ 5, 2 ] ],
		] );
	} );

	it( 'leaves out empty groups', () => {
		expect( groupByDue( [], dates ) ).toEqual( [] );
	} );
} );

describe( 'row hint and status', () => {
	const context = {
		userId: 1,
		show: 'mine',
		formatDateTime: () => '12 Dec, 09:00',
	};
	const step = ( extra ) => ( {
		run: {
			current_step: {
				name: 'Draft',
				is_approval: false,
				assignees: [ { type: 'author' } ],
				...extra,
			},
		},
	} );

	it( 'says whose step it is', () => {
		expect( rowHint( { ...step(), author: { id: 1 } }, context ) ).toBe(
			'Your step: Draft'
		);
		expect(
			rowHint(
				{ ...step(), author: { id: 3, name: 'Maya Chen' } },
				{ ...context, show: 'team' }
			)
		).toBe( 'Waiting for Maya Chen' );
	} );

	it( 'marks approvals, sent back and scheduled tasks', () => {
		const approval = step( { name: 'Approval', is_approval: true } );
		expect(
			rowHint(
				{ ...approval, author: { id: 2 }, can: { approve: true } },
				context
			)
		).toBe( 'You’re the approver' );
		expect( rowHint( { ...approval, author: { id: 1 } }, context ) ).toBe(
			'Waiting for approval'
		);
		expect( rowHint( { is_sent_back: true }, context ) ).toBe(
			'Changes were asked for'
		);
		expect(
			rowHint(
				{
					is_sent_back: true,
					changes_requested_by: { id: 4, name: 'Priya Shah' },
				},
				context
			)
		).toBe( 'Priya Shah asked for changes' );
		expect(
			rowHint(
				{ status: 'scheduled', planned_at: '2026-12-12T09:00:00Z' },
				context
			)
		).toBe( 'Publishes 12 Dec, 09:00' );
	} );

	it( 'prefers the post’s scheduled date to the plan date', () => {
		const formatDateTime = jest.fn( ( iso ) => iso );
		expect(
			rowHint(
				{
					status: 'scheduled',
					planned_at: '2026-12-12T09:00:00Z',
					scheduled_at: '2026-12-13T10:30:00Z',
				},
				{ ...context, formatDateTime }
			)
		).toBe( 'Publishes 2026-12-13T10:30:00Z' );
	} );

	it( 'shows Needs changes for a sent-back task', () => {
		expect(
			rowStatus( {
				status: 'draft',
				status_label: 'Draft',
				is_sent_back: true,
			} )
		).toEqual( { slug: 'needs-changes', label: 'Needs changes' } );
		expect(
			rowStatus( { status: 'in-review', status_label: 'In review' } )
		).toEqual( { slug: 'in-review', label: 'In review' } );
	} );
} );

describe( 'greeting and lead', () => {
	it( 'greets by time of day and first name', () => {
		expect( greeting( 9, 'Daniel' ) ).toBe( 'Good morning, Daniel' );
		expect( greeting( 14, 'Daniel' ) ).toBe( 'Good afternoon, Daniel' );
		expect( greeting( 20, 'Daniel' ) ).toBe( 'Good evening, Daniel' );
		expect( firstName( ' Daniel Okafor ' ) ).toBe( 'Daniel' );
	} );

	it( 'sums up the first block', () => {
		const base = { approvals: 0, dueToday: 0, myWork: 0, setupOpen: false };
		expect( leadLine( { ...base, approvals: 3 } ) ).toBe(
			'3 tasks are waiting for your approval.'
		);
		expect( leadLine( { ...base, dueToday: 1 } ) ).toBe(
			'You have 1 task due today.'
		);
		expect( leadLine( { ...base, setupOpen: true } ) ).toBe(
			'Finish setting up when you have a minute.'
		);
		expect( leadLine( { ...base, myWork: 2 } ) ).toBe(
			'Nothing is due today.'
		);
		expect( leadLine( base ) ).toBe( 'Nothing is due yet.' );
	} );
} );

describe( 'short times and links', () => {
	const now = Date.parse( '2026-12-04T12:00:00Z' );
	const day = () => 'Mon';
	const date = () => '20 Nov';

	it( 'shortens how long ago', () => {
		expect( shortAgo( '2026-12-04T11:59:40Z', now, day, date ) ).toBe(
			'Just now'
		);
		expect( shortAgo( '2026-12-04T11:50:00Z', now, day, date ) ).toBe(
			'10 min'
		);
		expect( shortAgo( '2026-12-04T09:00:00Z', now, day, date ) ).toBe(
			'3 h'
		);
		expect( shortAgo( '2026-12-03T09:00:00Z', now, day, date ) ).toBe(
			'Yesterday'
		);
		expect( shortAgo( '2026-11-30T09:00:00Z', now, day, date ) ).toBe(
			'Mon'
		);
		expect( shortAgo( '2026-11-20T09:00:00Z', now, day, date ) ).toBe(
			'20 Nov'
		);
	} );

	it( 'builds the preview link from wp-admin', () => {
		expect( previewUrl( 'http://x.test/wp-admin/', { post_id: 17 } ) ).toBe(
			'http://x.test/?p=17&preview=true'
		);
		expect( previewUrl( 'http://x.test/wp-admin/', {} ) ).toBeNull();
	} );
} );

describe( 'setup checklist', () => {
	const setup = {
		dismissed: false,
		completed: true,
		done: 2,
		total: 5,
		items: [
			{ key: 'modules', done: true, skipped: false },
			{ key: 'statuses_roles', done: false, skipped: true },
			{ key: 'workflow', done: true, skipped: false },
			{ key: 'first_task', done: false, skipped: false },
			{ key: 'team', done: false, skipped: false },
		],
	};

	it( 'lists the server’s items with the right links, skipped ones marked', () => {
		const items = setupItems( setup, 'http://x.test/wp-admin/' );
		expect( items.map( ( item ) => [ item.id, item.status ] ) ).toEqual( [
			[ 'modules', 'done' ],
			[ 'statuses_roles', 'open' ],
			[ 'workflow', 'done' ],
			[ 'first_task', 'open' ],
			[ 'team', 'open' ],
		] );
		expect( items[ 1 ].description ).toMatch( /^Skipped during setup\./ );
		expect( items[ 2 ].actionHref ).toBe(
			'http://x.test/wp-admin/admin.php?page=eorb-settings&tab=steps'
		);
		// "Invite your team" opens the wizard's Your team step (R258).
		expect( items[ 4 ].actionHref ).toBe(
			'http://x.test/wp-admin/admin.php?page=eorb-welcome&step=team'
		);
	} );

	it( 'leaves out keys it doesn’t know and handles a missing checklist', () => {
		expect(
			setupItems( { items: [ { key: 'nope', done: false } ] }, '' )
		).toEqual( [] );
		expect( setupItems( null, '' ) ).toEqual( [] );
	} );

	it( 'shows only while sent, not dismissed and something is open', () => {
		expect( setupOpen( setup ) ).toBe( true );
		expect( setupOpen( { ...setup, dismissed: true } ) ).toBe( false );
		expect(
			setupOpen( {
				...setup,
				items: setup.items.map( ( item ) => ( {
					...item,
					done: true,
				} ) ),
			} )
		).toBe( false );
		expect( setupOpen( null ) ).toBe( false );
		expect( setupOpen( undefined ) ).toBe( false );
	} );
} );

describe( 'homeParts', () => {
	it( 'hides the lead, checklist and Recently viewed when nothing loaded', () => {
		expect( homeParts( 'error', null ) ).toEqual( {
			lead: false,
			setup: false,
			recent: false,
		} );
	} );

	it( 'keeps everything from an earlier answer when a reload fails', () => {
		expect( homeParts( 'error', { tasks: [] } ) ).toEqual( {
			lead: true,
			setup: true,
			recent: true,
		} );
	} );

	it( 'waits with the lead while the first answer loads', () => {
		expect( homeParts( 'loading', null ).lead ).toBe( false );
		expect( homeParts( 'ready', { tasks: [] } ).lead ).toBe( true );
	} );
} );
