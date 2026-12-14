/*
 * Reassign step, Reopen task and Change steps on the task page (M1-T37, M1-T96, M1-T97), and
 * a published task offering nothing but Reopen until it is reopened.
 *
 * @covers TC-WF-016b (unit part) the picker asks for approvers on an approval step.
 * @covers TC-WF-022 (unit part) Reopen is offered on a finished task; published needs reopening.
 * @covers TC-WF-023 (unit part) Change steps lists the other sets that are turned on.
 * @covers TC-WF-023b (unit part) a scheduled task shows "Unschedule first".
 * @covers TC-WF-014c (unit part) the set for the task's new type is offered first.
 * @covers TC-WF-014c (unit part) the suggestion notice is the only Change steps action.
 * @covers TC-WF-019 (unit part) no Approve, Ask for changes, Withdraw or Skip once published.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );

import {
	changeStepsPlacement,
	headerActions,
	isSettledPublished,
	reassignCan,
	runActions,
	switchBlockedReason,
} from '../model';
import { switchOptions } from '../RunDialogs';

const steps = [
	{ id: 1, name: 'Draft', is_approval: false },
	{ id: 2, name: 'Approval', is_approval: true },
];

describe( 'published tasks', () => {
	const published = {
		status: 'published',
		published_at: '2026-12-04T10:00:00Z',
		run: {
			status: 'active',
			current_step_id: 2,
			steps,
			reopened_at: null,
			available_actions: [
				'approve',
				'request_changes',
				'withdraw',
				'skip',
				'reassign',
				'reopen',
				'switch_workflow',
			],
		},
	};

	it( 'offer only Reopen and Change steps until reopened', () => {
		expect( isSettledPublished( published ) ).toBe( true );
		expect( runActions( published ) ).toEqual( [
			'reopen',
			'switch_workflow',
		] );
		expect( headerActions( published ) ).toEqual( {
			primary: null,
			secondary: null,
		} );
	} );

	it( 'offer the step actions again once reopened', () => {
		const reopened = {
			...published,
			run: { ...published.run, reopened_at: '2026-12-04T11:00:00Z' },
		};
		expect( isSettledPublished( reopened ) ).toBe( false );
		expect( headerActions( reopened ).primary ).toBe( 'approve' );

		// Reopened before it was published again: settled.
		const earlier = {
			...published,
			run: { ...published.run, reopened_at: '2026-12-03T11:00:00Z' },
		};
		expect( isSettledPublished( earlier ) ).toBe( true );
	} );

	it( 'leave other tasks alone', () => {
		const review = { status: 'in-review', run: published.run };
		expect( isSettledPublished( review ) ).toBe( false );
		expect( runActions( review ) ).toBe( published.run.available_actions );
		expect( runActions( {} ) ).toEqual( [] );
	} );
} );

describe( 'run extras', () => {
	it( 'ask for approvers on an approval step, editors on a work step', () => {
		expect( reassignCan( { current_step_id: 2, steps } ) ).toBe(
			'approve'
		);
		expect( reassignCan( { current_step_id: 1, steps } ) ).toBe(
			'edit_task'
		);
	} );

	it( 'say "Unschedule first" for a scheduled task', () => {
		expect( switchBlockedReason( { status: 'scheduled' } ) ).toBe(
			'Unschedule first'
		);
		expect( switchBlockedReason( { status: 'draft' } ) ).toBe( '' );
	} );

	it( 'list the other sets, the suggested one first', () => {
		const sets = [
			{ id: 1, name: 'Review and approve', steps_count: 2 },
			{ id: 4, name: 'Blog review', steps_count: 3 },
			{ id: 7, name: 'Landing review', steps_count: 1 },
		];
		expect( switchOptions( sets, 1 ) ).toEqual( [
			{ value: '4', label: 'Blog review', description: '3 steps' },
			{ value: '7', label: 'Landing review', description: '1 step' },
		] );
		expect(
			switchOptions( sets, 1, { id: 7, name: 'Landing review' } ).map(
				( option ) => option.value
			)
		).toEqual( [ '7', '4' ] );
		expect( switchOptions( undefined, 1 ) ).toEqual( [] );
	} );
} );

describe( 'Change steps placement', () => {
	const suggested = {
		status: 'in_progress',
		run: { suggested_workflow: { id: 4, name: 'Video' } },
	};

	it( 'puts the action only in the notice when a set is suggested', () => {
		expect( changeStepsPlacement( suggested, true ) ).toBe( 'notice' );
	} );

	it( 'falls back to the link with no suggestion or when scheduled', () => {
		expect(
			changeStepsPlacement( { status: 'in_progress', run: {} }, true )
		).toBe( 'link' );
		expect(
			changeStepsPlacement( { ...suggested, status: 'scheduled' }, true )
		).toBe( 'link' );
	} );

	it( 'offers nothing when Change steps is not available', () => {
		expect( changeStepsPlacement( suggested, false ) ).toBe( '' );
	} );
} );
