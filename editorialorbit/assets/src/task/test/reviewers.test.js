/*
 * Several reviewers in the Steps panel and header (EO-WF-036, SCR-WF-02, M1-T115).
 *
 * @covers TC-WF-036b (unit part) each reviewer listed with Waiting, Approved (name, time),
 *         Asked for changes or Not needed; the header waits for the reviewers still open.
 * @covers TC-WF-036c (unit part) after the first approval the step is open: no Undo, and the
 *         toast names who it still waits for.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );

import {
	reviewBadge,
	reviewDetail,
	reviewSummary,
	stepReviews,
} from '../reviewers/model';
import {
	approvedMessage,
	currentReviews,
	stepsFromRun,
	waitingText,
} from '../model';

const reviews = {
	step_id: 12,
	review_mode: 'all',
	min_distinct_approvers: 1,
	needs_second_person: false,
	reviewers: [
		{
			reviewer_key: 'editor',
			name: 'Editor',
			assignee: { type: 'user', value: 3, name: 'Approver One' },
			status: 'approved',
			rule_result: 'applies',
			decided_by: { id: 3, name: 'Approver One' },
			decided_at: '2026-12-05T10:12:00Z',
		},
		{
			reviewer_key: 'brand',
			name: 'Brand',
			assignee: {
				type: 'role',
				value: 'eorb_approver',
				name: 'Approver',
			},
			status: 'pending',
			rule_result: 'applies',
			decided_by: null,
			decided_at: null,
		},
	],
};

const format = ( iso ) => `at ${ iso.slice( 11, 16 ) }`;

describe( 'reviewers in the Steps panel', () => {
	it( 'words each state', () => {
		expect( reviewBadge( 'pending' ) ).toEqual( {
			label: 'Waiting',
			tone: 'warn',
		} );
		expect( reviewBadge( 'approved' ).label ).toBe( 'Approved' );
		expect( reviewBadge( 'changes_requested' ).label ).toBe(
			'Asked for changes'
		);
		expect( reviewBadge( 'not_needed' ).label ).toBe( 'Not needed' );
	} );

	it( 'shows who decided and when, or why a row isn’t needed', () => {
		expect( reviewDetail( reviews.reviewers[ 0 ], format ) ).toBe(
			'Approver One · at 10:12'
		);
		expect( reviewDetail( reviews.reviewers[ 1 ], format ) ).toBe( '' );
		expect(
			reviewDetail(
				{ status: 'not_needed', rule_result: 'applies' },
				format
			)
		).toBe( 'Another reviewer approved' );
		expect(
			reviewDetail(
				{ status: 'not_needed', rule_result: 'skipped' },
				format
			)
		).toBe( 'Rule didn’t match' );
	} );

	it( 'sums up the rule and where it stands', () => {
		expect( reviewSummary( reviews ) ).toBe(
			'Everyone listed · 1 of 2 approved'
		);
		expect(
			reviewSummary( {
				...reviews,
				review_mode: 'any',
				min_distinct_approvers: 2,
				needs_second_person: true,
			} )
		).toBe( 'Any one of them · Needs a second person' );
		expect( stepReviews( { reviews } ) ).toBe( reviews );
		expect( stepReviews( { reviews: null } ) ).toBeNull();
	} );
} );

describe( 'reviewers in the header', () => {
	const run = {
		current_step_id: 12,
		current_step: {
			id: 12,
			is_approval: true,
			assignees: [ { name: 'Approver' } ],
		},
		steps: [ { id: 12, run: { status: 'in_progress' } } ],
		available_actions: [],
		gate: { passed: false },
		reviews,
	};

	it( 'matches the run’s reviews to the current step', () => {
		expect( currentReviews( run ) ).toBe( reviews );
		expect( currentReviews( { ...run, current_step_id: 9 } ) ).toBeNull();
	} );

	it( 'lists the step as with all its reviewers', () => {
		expect(
			stepsFromRun( {
				...run,
				steps: [ { id: 12, name: 'Editor review', reviews } ],
			} )[ 0 ].assignee.name
		).toBe( 'Editor, Brand' );
	} );

	it( 'waits for the reviewers still open', () => {
		expect( waitingText( { status: 'in_review', run } ) ).toBe(
			'Waiting for Brand'
		);
	} );

	it( 'says who it still waits for after an approval that leaves the step open', () => {
		expect(
			approvedMessage( { undo_token: null, run }, ( iso ) => iso )
		).toBe( 'Approved. Still waiting for Brand' );
		expect(
			approvedMessage( { undo_token: 'abc', run }, ( iso ) => iso )
		).toBe( 'Approved' );
	} );
} );
