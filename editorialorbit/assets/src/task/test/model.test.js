/*
 * Steps panel rows, the one primary action and the task dates (M1-T99, M1-T70).
 *
 * @covers TC-WF-021b (unit part) steps listed with number, name, assignee and status.
 * @covers TC-WF-005 (unit part) actions per role come from the run.
 * @covers TC-PLAN-033f (unit part) at most one primary button.
 * @covers TC-WF-010 (unit part) Complete step is the primary on a work step before another.
 * @covers TC-WF-011 (unit part) Ask for changes offers the steps above the current one.
 * @covers TC-WF-012 (unit part) skipped steps say who skipped them and why.
 * @covers TC-WF-010d (unit part) no "Waiting for" line once the run is complete or approved.
 * @covers TC-WF-006 (unit part) R170: the Approve toast says when the task gets scheduled.
 * @covers TC-WF-012 (unit part) R563: Skip step and Reassign explain themselves in a tooltip.
 */
import {
	approvedMessage,
	currentRunStep,
	headerActions,
	progressText,
	sendBackTargets,
	stepActionHint,
	stepNote,
	stepsFromRun,
	taskDates,
	waitingText,
} from '../model';

const run = {
	id: 13,
	status: 'active',
	current_step_id: 10,
	progress: { done: 1, total: 2 },
	available_actions: [ 'withdraw', 'approve', 'request_changes' ],
	current_step: {
		id: 10,
		is_approval: true,
		assignees: [
			{ type: 'role', value: 'eorb_approver', name: 'Approver' },
		],
	},
	steps: [
		{
			id: 9,
			name: 'Draft',
			is_approval: false,
			assignees: [ { type: 'author', name: 'Leo Martins' } ],
			run: {
				status: 'completed',
				assignee: { id: 2, name: 'Leo Martins' },
				started_at: '2026-12-04T11:37:02+00:00',
				completed_at: '2026-12-04T11:37:03+00:00',
				completed_by: { id: 2, name: 'Leo Martins' },
			},
		},
		{
			id: 10,
			name: 'Approval',
			is_approval: true,
			assignees: [
				{ type: 'role', value: 'eorb_approver', name: 'Approver' },
			],
			run: {
				status: 'in_progress',
				assignee: null,
				started_at: '2026-12-04T11:37:03+00:00',
			},
		},
		{
			id: 11,
			name: 'Legal',
			is_approval: true,
			assignees: [ { type: 'team', value: 4, name: 'Lumen Legal' } ],
			run: null,
		},
	],
};

describe( 'stepsFromRun', () => {
	it( 'maps every step to a row with state and assignee', () => {
		const steps = stepsFromRun( run );
		expect( steps.map( ( step ) => [ step.name, step.state ] ) ).toEqual( [
			[ 'Draft', 'done' ],
			[ 'Approval', 'current' ],
			[ 'Legal', 'upcoming' ],
		] );
		expect( steps[ 0 ].assignee ).toEqual( {
			name: 'Leo Martins',
			id: 2,
			kind: 'person',
		} );
		expect( steps[ 0 ].completedAt ).toBe( '2026-12-04T11:37:03+00:00' );
		expect( steps[ 1 ].assignee.name ).toBe( 'Approver' );
		expect( steps[ 2 ].assignee.kind ).toBe( 'team' );
	} );

	it( 'shows approved, needs changes and skipped steps', () => {
		const steps = stepsFromRun( {
			...run,
			steps: [
				{
					...run.steps[ 1 ],
					run: {
						status: 'approved',
						completed_by: { id: 5, name: 'Priya Raman' },
					},
				},
				{
					...run.steps[ 1 ],
					id: 12,
					run: {
						status: 'changes_requested',
						completed_by: { id: 5, name: 'Priya Raman' },
					},
				},
				{ ...run.steps[ 2 ], run: { status: 'skipped' } },
			],
		} );
		expect( steps.map( ( step ) => step.state ) ).toEqual( [
			'done',
			'sent-back',
			'skipped',
		] );
		expect( steps[ 0 ].note ).toBe( 'Approved by Priya Raman' );
	} );

	it( 'is empty without a run', () => {
		expect( stepsFromRun( null ) ).toEqual( [] );
	} );
} );

describe( 'headerActions', () => {
	it( 'gives approvers Approve with Ask for changes beside it', () => {
		expect( headerActions( { run } ) ).toEqual( {
			primary: 'approve',
			secondary: 'request_changes',
		} );
	} );

	it( 'gives writers Submit for review', () => {
		expect(
			headerActions( { run: { available_actions: [ 'submit' ] } } )
		).toEqual( { primary: 'submit', secondary: null } );
	} );

	it( 'gives no primary when there is nothing to do', () => {
		expect(
			headerActions( { run: { available_actions: [ 'withdraw' ] } } )
		).toEqual( { primary: null, secondary: null } );
		expect( headerActions( { run: null } ).primary ).toBeNull();
	} );
} );

describe( 'waitingText', () => {
	it( 'names who the writer waits for', () => {
		expect(
			waitingText( {
				run: { ...run, available_actions: [ 'withdraw' ] },
			} )
		).toBe( 'Waiting for Approver' );
		expect( waitingText( { run } ) ).toBe( '' );
	} );
} );

describe( 'taskDates and progress', () => {
	it( 'reads Started, Due and Completed', () => {
		expect( taskDates( { run, due_at: '2026-12-08T12:00:00Z' } ) ).toEqual(
			{
				started: '2026-12-04T11:37:02+00:00',
				due: '2026-12-08T12:00:00Z',
				completed: null,
			}
		);
		expect(
			taskDates( {
				run: { ...run, status: 'completed' },
				due_at: null,
			} ).completed
		).toBe( '2026-12-04T11:37:03+00:00' );
	} );

	it( 'says which step is current', () => {
		expect( progressText( run ) ).toBe( 'Step 2 of 2' );
		expect( progressText( { ...run, status: 'completed' } ) ).toBe(
			'All steps done'
		);
	} );
} );

describe( 'step actions (M1-T43)', () => {
	const threeSteps = {
		status: 'active',
		current_step_id: 3,
		available_actions: [ 'approve', 'request_changes', 'send_back' ],
		steps: [
			{ id: 1, name: 'Draft', is_approval: false },
			{ id: 2, name: 'Editor review', is_approval: true },
			{ id: 3, name: 'Final approval', is_approval: true },
		],
	};

	it( 'makes Complete step the primary on a work step', () => {
		expect(
			headerActions( {
				run: { available_actions: [ 'complete', 'skip' ] },
			} )
		).toEqual( { primary: 'complete', secondary: null } );
	} );

	it( 'offers the steps above the current one, the writer’s first', () => {
		const targets = sendBackTargets( threeSteps );
		expect( targets.steps.map( ( { step } ) => step.id ) ).toEqual( [
			1, 2,
		] );
		expect( targets.preferred.id ).toBe( 1 );
		expect( currentRunStep( threeSteps ).name ).toBe( 'Final approval' );
	} );

	it( 'offers nothing on the first step', () => {
		expect(
			sendBackTargets( { ...threeSteps, current_step_id: 1 } ).steps
		).toEqual( [] );
	} );

	it( 'waits for nobody once every step is done', () => {
		expect(
			waitingText( {
				run: {
					status: 'completed',
					available_actions: [],
					current_step: {
						is_approval: true,
						assignees: [ { name: 'Approver' } ],
					},
				},
			} )
		).toBe( '' );
	} );

	describe( 'once approved (Waiting for Approver goes away)', () => {
		const waiting = {
			status: 'active',
			current_step_id: 2,
			available_actions: [],
			gate: { state: 'pending', passed: false },
			current_step: {
				id: 2,
				is_approval: true,
				assignees: [ { name: 'Approver' } ],
			},
			steps: [
				{ id: 1, is_approval: false, run: { status: 'completed' } },
				{ id: 2, is_approval: true, run: { status: 'in_progress' } },
			],
		};

		it( 'still waits while the approval step is open', () => {
			expect( waitingText( { status: 'in-review', run: waiting } ) ).toBe(
				'Waiting for Approver'
			);
		} );

		it( 'waits for nobody once the gate has passed', () => {
			expect(
				waitingText( {
					status: 'in-review',
					run: {
						...waiting,
						gate: { state: 'passed', passed: true },
					},
				} )
			).toBe( '' );
			const { gate, ...summary } = waiting;
			expect( gate.passed ).toBe( false );
			expect(
				waitingText( {
					status: 'in-review',
					run: { ...summary, gate_state: 'passed' },
				} )
			).toBe( '' );
		} );

		it( 'waits for nobody once the task is approved', () => {
			[ 'approved', 'scheduled', 'published' ].forEach( ( status ) =>
				expect( waitingText( { status, run: waiting } ) ).toBe( '' )
			);
		} );

		it( 'waits for nobody when the current approval is already given', () => {
			expect(
				waitingText( {
					status: 'in-review',
					run: {
						...waiting,
						steps: [
							waiting.steps[ 0 ],
							{
								id: 2,
								is_approval: true,
								run: { status: 'approved' },
							},
						],
					},
				} )
			).toBe( '' );
		} );
	} );

	it( 'says who skipped a step and why', () => {
		const step = {
			run: {
				status: 'skipped',
				completed_by: { id: 1, name: 'Maya Chen' },
				skipped_reason: 'No legal claims',
			},
		};
		expect( stepNote( step, 'skipped' ) ).toBe(
			'Skipped by Maya Chen: No legal claims'
		);
		expect(
			stepNote(
				{ run: { ...step.run, skipped_reason: null } },
				'skipped'
			)
		).toBe( 'Skipped by Maya Chen' );
	} );

	it( 'flags the current step when it is past its due date (EO-WF-013)', () => {
		const step = {
			run: {
				status: 'in_progress',
				due_at: '2026-12-01T23:59:59Z',
				is_overdue: true,
			},
		};
		expect( stepNote( step, 'current' ) ).toBe( 'Overdue' );
		expect(
			stepNote( { run: { ...step.run, is_overdue: false } }, 'current' )
		).toBe( '' );
		expect( stepNote( step, 'upcoming' ) ).toBe( '' );
	} );
} );

describe( 'approvedMessage (R170)', () => {
	const format = ( iso ) => `at ${ iso }`;

	it( 'says when approval schedules the task', () => {
		expect(
			approvedMessage( { scheduled_at: '2026-12-17T10:00:00Z' }, format )
		).toBe( 'Approved · scheduled for at 2026-12-17T10:00:00Z' );
		expect(
			approvedMessage(
				{
					task: {
						status: 'scheduled',
						scheduled_at: '2026-12-18T10:00:00Z',
					},
				},
				format
			)
		).toBe( 'Approved · scheduled for at 2026-12-18T10:00:00Z' );
	} );

	it( 'stays "Approved" without a publish time', () => {
		expect(
			approvedMessage(
				{ scheduled_at: null, task: { status: 'approved' } },
				format
			)
		).toBe( 'Approved' );
		expect( approvedMessage( undefined, format ) ).toBe( 'Approved' );
	} );
} );

describe( 'stepActionHint', () => {
	it( 'explains Skip step and Reassign, and nothing else (R563)', () => {
		expect( stepActionHint( 'skip', {} ) ).toMatch(
			/^Move on without doing this step\. It shows as skipped/
		);
		expect(
			stepActionHint( 'skip', { require_skip_comment: true } )
		).toMatch( /asked why/ );
		expect( stepActionHint( 'reassign' ) ).toMatch(
			/^Give this step to another person, team or role/
		);
		expect( stepActionHint( 'approve' ) ).toBe( '' );
		[ 'skip', 'reassign' ].forEach( ( key ) =>
			expect( stepActionHint( key ) ).not.toMatch( /workflow|gate|item/i )
		);
	} );
} );
