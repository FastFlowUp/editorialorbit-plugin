/*
 * Plan › Board rules (M1-T28, SCR-PLAN-02, EO-PLAN-004).
 *
 * @covers TC-PLAN-004 (unit part) columns follow the statuses in Settings order, with counts.
 * @covers TC-PLAN-004b (unit part) Draft → In review says "Submitted for review".
 * @covers TC-PLAN-004c (unit part) Approved refuses a card the person can't approve and names why.
 * @covers TC-PLAN-004d (unit part) Scheduled/Published refuse without `eorb_publish`.
 * @covers TC-PLAN-004e (unit part) a gate refusal shows the server's "Needs approval before publishing".
 * @covers TC-PLAN-004f (unit part) a task without a post can't leave the before-review columns.
 * @covers TC-PLAN-004h (unit part) every swimlane is offered; Campaign and Site only with their
 *   modules on (R816).
 * @covers TC-PLAN-004i (unit part) tasks the person can't edit aren't movable.
 * @covers TC-PLAN-004l (unit part) In review → Approved approves through the run with the
 *         8-second Undo (R135); a refused approval puts the card back.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );

import {
	boardColumns,
	canUndoMove,
	groupByLane,
	groupByStatus,
	isBeforeReview,
	isMovable,
	moveRequest,
	movedMessage,
	refusalHint,
	refusalMessage,
} from '../columns';
import { approveByDrop, isApproveMove, undoApproveByDrop } from '../approve';
import { readLanes } from '../useBoardPrefs';
import { availableLanes, cardFieldOptions, laneOptions } from '../BoardToolbar';

const META = {
	statuses: [
		{ slug: 'idea', label: 'Idea', color: '#123456' },
		{ slug: 'draft', label: 'Draft' },
		{ slug: 'needs-changes', label: 'Needs changes' },
		{ slug: 'in-review', label: 'In review' },
		{ slug: 'legal', label: 'Legal', color: '#654321' },
		{ slug: 'approved', label: 'Approved' },
		{ slug: 'scheduled', label: 'Scheduled' },
		{ slug: 'published', label: 'Published' },
	],
};

const editable = ( extra = {} ) => ( {
	id: 7,
	status: 'draft',
	post_id: 12,
	can: { edit: true, approve: true, publish: true },
	...extra,
} );

describe( 'boardColumns', () => {
	it( 'follows the Settings order and marks custom statuses', () => {
		const columns = boardColumns( META );
		expect( columns.map( ( column ) => column.slug ) ).toEqual(
			META.statuses.map( ( status ) => status.slug )
		);
		expect( columns[ 0 ] ).toMatchObject( {
			label: 'Idea',
			builtin: false,
		} );
		expect( columns[ 1 ].builtin ).toBe( true );
	} );

	it( 'falls back to the six status words while filters load', () => {
		const columns = boardColumns( null );
		expect( columns ).toHaveLength( 6 );
		expect( columns[ 2 ] ).toMatchObject( {
			slug: 'in-review',
			label: 'In review',
		} );
	} );
} );

describe( 'groupByStatus', () => {
	it( 'puts sent-back drafts in Needs changes and keeps unknown statuses', () => {
		const groups = groupByStatus(
			[
				{ id: 1, status: 'draft' },
				{ id: 2, status: 'draft', is_sent_back: true },
				{ id: 3, status: 'gone' },
			],
			boardColumns( META )
		);
		expect( groups.draft.map( ( task ) => task.id ) ).toEqual( [ 1 ] );
		expect( groups[ 'needs-changes' ].map( ( task ) => task.id ) ).toEqual(
			[ 2 ]
		);
		expect( groups.gone.map( ( task ) => task.id ) ).toEqual( [ 3 ] );
		expect( groups.approved ).toEqual( [] );
	} );
} );

describe( 'isBeforeReview', () => {
	it( 'is Draft and custom statuses before In review only', () => {
		const columns = boardColumns( META );
		expect( isBeforeReview( 'draft', columns ) ).toBe( true );
		expect( isBeforeReview( 'idea', columns ) ).toBe( true );
		expect( isBeforeReview( 'legal', columns ) ).toBe( false );
		expect( isBeforeReview( 'needs-changes', columns ) ).toBe( false );
		expect( isBeforeReview( 'approved', columns ) ).toBe( false );
	} );
} );

describe( 'refusalHint', () => {
	const columns = boardColumns( META );

	it( 'allows ordinary moves and the column the card is in', () => {
		expect( refusalHint( editable(), 'in-review', columns ) ).toBe( '' );
		expect( refusalHint( editable(), 'draft', columns ) ).toBe( '' );
		expect(
			refusalHint(
				editable( { status: 'draft', is_sent_back: true } ),
				'needs-changes',
				columns
			)
		).toBe( '' );
	} );

	it( 'never offers Needs changes', () => {
		expect( refusalHint( editable(), 'needs-changes', columns ) ).toBe(
			'Set only by Ask for changes'
		);
	} );

	it( 'names the missing approve permission', () => {
		const task = editable( {
			status: 'in-review',
			can: { edit: true, approve: false, publish: true },
		} );
		expect( refusalHint( task, 'approved', columns ) ).toBe(
			'Only approvers can approve'
		);
		task.run = {
			current_step: { assignees: [ { id: 4, name: 'Priya Shah' } ] },
		};
		expect( refusalHint( task, 'approved', columns ) ).toBe(
			'Only Priya Shah can approve this step'
		);
		expect(
			refusalHint(
				editable( { can: { edit: true, approve: false } } ),
				'approved',
				columns
			)
		).toBe( 'Submit for review first' );
	} );

	it( 'names the missing publish permission', () => {
		const task = editable( {
			status: 'approved',
			can: { edit: true, approve: true, publish: false },
		} );
		expect( refusalHint( task, 'scheduled', columns ) ).toBe(
			'You don’t have permission to publish'
		);
		expect( refusalHint( task, 'published', columns ) ).toBe(
			'You don’t have permission to publish'
		);
	} );

	it( 'keeps a task without a post before review (Plan rule 5)', () => {
		const task = editable( { post_id: null } );
		expect( refusalHint( task, 'idea', columns ) ).toBe( '' );
		expect( refusalHint( task, 'in-review', columns ) ).toBe(
			'Needs a linked post first'
		);
	} );

	it( 'leaves the publish gate to the server', () => {
		const task = editable( { status: 'in-review' } );
		expect( refusalHint( task, 'published', columns ) ).toBe( '' );
	} );

	it( 'refuses every column for tasks that can’t move', () => {
		const readOnly = editable( { can: { edit: false } } );
		expect( isMovable( readOnly ) ).toBe( false );
		expect( refusalHint( readOnly, 'in-review', columns ) ).not.toBe( '' );
		expect( isMovable( editable( { status: 'published' } ) ) ).toBe(
			false
		);
		expect( isMovable( editable() ) ).toBe( true );
	} );
} );

describe( 'moves', () => {
	it( 'sends the status and clears the sent-back flag on screen', () => {
		expect( moveRequest( 'in-review' ) ).toEqual( {
			changes: { status: 'in-review' },
			optimistic: { status: 'in-review', is_sent_back: false },
		} );
	} );

	it( 'says "Submitted for review" for a submission', () => {
		expect( movedMessage( 'draft', 'in-review', 'In review' ) ).toBe(
			'Submitted for review'
		);
		expect( movedMessage( 'approved', 'in-review', 'In review' ) ).toBe(
			'Moved to In review'
		);
		expect( movedMessage( 'approved', 'scheduled', 'Scheduled' ) ).toBe(
			'Moved to Scheduled'
		);
	} );

	it( 'offers Undo except back into Needs changes or out of Published', () => {
		expect( canUndoMove( 'draft', 'in-review' ) ).toBe( true );
		expect( canUndoMove( 'needs-changes', 'in-review' ) ).toBe( false );
		expect( canUndoMove( 'approved', 'published' ) ).toBe( false );
	} );
} );

describe( 'approving by drag (R135)', () => {
	const fakeStore = ( task ) => {
		const tasks = { [ task.id ]: task };
		return {
			getState: () => ( { tasks } ),
			upsertTask: jest.fn( ( next ) => {
				tasks[ next.id ] = next;
			} ),
			refresh: jest.fn(),
		};
	};
	const inReview = editable( { status: 'in-review', title: 'Launch FAQ' } );

	it( 'is In review → Approved only', () => {
		expect( isApproveMove( 'in-review', 'approved' ) ).toBe( true );
		expect( isApproveMove( 'scheduled', 'approved' ) ).toBe( false );
		expect( isApproveMove( 'draft', 'in-review' ) ).toBe( false );
	} );

	it( 'approves through the run and keeps the undo token', async () => {
		const store = fakeStore( inReview );
		const api = jest.fn( async () => ( {
			task: { id: 7, status: 'approved' },
			undo_token: 'tok',
		} ) );

		const result = await approveByDrop( store, inReview, api );

		expect( api ).toHaveBeenCalledWith( '/tasks/7/run/approve', {
			method: 'POST',
			data: {},
		} );
		expect( result.undo_token ).toBe( 'tok' );
		expect( store.getState().tasks[ 7 ] ).toMatchObject( {
			status: 'approved',
			title: 'Launch FAQ',
		} );
		expect( store.refresh ).toHaveBeenCalled();
	} );

	it( 'puts the card back when the approval is refused', async () => {
		const store = fakeStore( inReview );
		const refusal = { code: 'eorb_not_approver', message: 'No' };
		const api = jest.fn( async () => {
			throw refusal;
		} );

		await expect( approveByDrop( store, inReview, api ) ).rejects.toBe(
			refusal
		);
		expect( store.getState().tasks[ 7 ].status ).toBe( 'in-review' );
	} );

	it( 'undoes with the token and shows the task In review again', async () => {
		const store = fakeStore( { ...inReview, status: 'approved' } );
		const api = jest.fn( async () => ( {
			task: { id: 7, status: 'in-review' },
		} ) );

		await undoApproveByDrop( store, inReview, 'tok', api );

		expect( api ).toHaveBeenCalledWith( '/tasks/7/run/undo-approve', {
			method: 'POST',
			data: { undo_token: 'tok' },
		} );
		expect( store.getState().tasks[ 7 ].status ).toBe( 'in-review' );
	} );
} );

describe( 'refusalMessage', () => {
	it( 'shows the gate refusal in the server’s words', () => {
		expect(
			refusalMessage( {
				code: 'eorb_publish_gate',
				message: 'Needs approval before publishing',
				data: { status: 403, reasons: [ 'approval_pending' ] },
			} )
		).toBe( 'Needs approval before publishing' );
		expect( refusalMessage( { code: 'eorb_publish_gate' } ) ).toBe(
			'Needs approval before publishing'
		);
	} );

	it( 'adds missing items the message doesn’t name', () => {
		expect(
			refusalMessage( {
				code: 'eorb_transition_invalid',
				message: 'Fill in the required fields first.',
				data: { missing: [ { type: 'field', label: 'Summary' } ] },
			} )
		).toBe( 'Fill in the required fields first. Missing: Summary.' );
		expect(
			refusalMessage( {
				code: 'eorb_transition_invalid',
				message: 'Link or create a post. Linked post',
				data: { missing: [ { type: 'post', label: 'Linked post' } ] },
			} )
		).toBe( 'Link or create a post. Linked post' );
	} );

	it( 'explains a lost connection', () => {
		expect( refusalMessage( { code: 'fetch_error' } ) ).toMatch(
			/Couldn’t reach the site/
		);
	} );
} );

describe( 'swimlanes', () => {
	const tasks = [
		{ id: 1, assignee: { id: 2, name: 'Zoe' } },
		{ id: 2, assignee: { id: 3, name: 'Ann' } },
		{ id: 3, assignee: null },
		{
			id: 4,
			assignee: { id: 3, name: 'Ann' },
			campaign: { id: 9, title: 'Launch', color: '#f00' },
			targets: [
				{ site_id: 1, site_name: 'Blog' },
				{ site_id: 2, site_name: 'Docs' },
			],
		},
	];

	it( 'groups by assignee by name, unassigned last', () => {
		const lanes = groupByLane( tasks, 'assignee' );
		expect( lanes.map( ( lane ) => lane.label ) ).toEqual( [
			'Ann',
			'Zoe',
			'Unassigned',
		] );
		expect( lanes[ 0 ].tasks.map( ( task ) => task.id ) ).toEqual( [
			2, 4,
		] );
	} );

	it( 'groups by campaign and by every site', () => {
		expect(
			groupByLane( tasks, 'campaign' ).map( ( lane ) => lane.key )
		).toEqual( [ 'c9', 'c0' ] );
		const sites = groupByLane( tasks, 'site' );
		expect( sites.map( ( lane ) => lane.label ) ).toEqual( [
			'Blog',
			'Docs',
			'No site',
		] );
	} );

	it( 'is one lane with no swimlanes', () => {
		expect( groupByLane( tasks, 'none' ) ).toHaveLength( 1 );
	} );

	it( 'reads the URL choice and offers every lane', () => {
		expect( readLanes( '?lanes=assignee' ) ).toBe( 'assignee' );
		expect( readLanes( '?lanes=campaign' ) ).toBe( 'campaign' );
		expect( readLanes( '?lanes=bogus' ) ).toBe( 'none' );
		expect( laneOptions().map( ( option ) => option.value ) ).toEqual( [
			'none',
			'assignee',
			'campaign',
			'site',
		] );
		expect( cardFieldOptions().map( ( option ) => option.key ) ).toContain(
			'campaign'
		);
	} );

	it( 'hides the Campaign and Site lanes when those modules are off (R816)', () => {
		const off = { campaigns: false, sites: false };
		expect( laneOptions( off ).map( ( option ) => option.value ) ).toEqual(
			[ 'none', 'assignee' ]
		);
		expect(
			laneOptions( { campaigns: true, sites: false } ).map(
				( option ) => option.value
			)
		).toEqual( [ 'none', 'assignee', 'campaign' ] );
		expect( availableLanes( 'campaign', off ) ).toBe( 'none' );
		expect( availableLanes( 'site', off ) ).toBe( 'none' );
		expect( availableLanes( 'assignee', off ) ).toBe( 'assignee' );
		expect( availableLanes( 'site', {} ) ).toBe( 'site' );
	} );
} );
