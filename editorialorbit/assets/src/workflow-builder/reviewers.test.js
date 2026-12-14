/*
 * Several reviewers on one approval step in the builder (EO-WF-036, SCR-WF-20, M1-T115).
 *
 * @covers TC-WF-036 (unit part) up to 6 rows, each with a name and who reviews; "Everyone
 *         listed" is the default; the rows, `review_mode` and `min_distinct_approvers` are
 *         what `PUT /workflows/{id}` gets.
 */
import {
	MAX_REVIEWERS,
	addReviewer,
	approvesText,
	changeReviewer,
	moveReviewer,
	removeReviewer,
	reviewerProblem,
	reviewersFromServer,
} from './reviewers';
import {
	blankStep,
	checkDraft,
	copyStep,
	fromServer,
	setApproval,
	toServer,
} from './utils';

const LABELS = {
	work: 'New step',
	approval: 'Approval',
	author: 'The task’s author',
	approver: 'Approver',
};
const MESSAGES = {
	name: 'name',
	stepName: 'stepName',
	stepNameLong: 'stepNameLong',
	who: 'who',
	approves: 'approves',
	needsApproval: 'needsApproval',
	tooMany: 'tooMany',
};

const apply = ( step, patch ) => ( { ...step, ...patch } );

describe( 'several reviewers in the builder', () => {
	it( 'turns who approves into rows on the first Add reviewer, then adds empty rows up to 6', () => {
		let step = blankStep( 'approval', LABELS );
		step = apply( step, addReviewer( step ) );
		expect( step.reviewers ).toHaveLength( 2 );
		expect( step.reviewers[ 0 ] ).toMatchObject( {
			name: 'Approver',
			assignee: { type: 'role', value: 'eorb_approver' },
		} );
		expect( step.reviewers[ 1 ] ).toMatchObject( {
			name: '',
			assignee: null,
		} );
		expect( step.review_mode ).toBe( 'all' );

		while ( step.reviewers.length < MAX_REVIEWERS ) {
			step = apply( step, addReviewer( step ) );
		}
		expect( step.reviewers ).toHaveLength( 6 );
		expect( addReviewer( step ) ).toEqual( {} );
	} );

	it( 'sends rows, who must approve and two different people to the server', () => {
		let step = blankStep( 'approval', LABELS );
		step = apply( step, addReviewer( step ) );
		const [ first, second ] = step.reviewers;
		step = apply(
			step,
			changeReviewer( step, first.uid, { name: 'Editor' } )
		);
		step = apply(
			step,
			changeReviewer( step, second.uid, {
				name: 'Brand',
				assignee: { type: 'team', value: 3, name: 'Brand team' },
			} )
		);
		step = apply( step, { review_mode: 'any', min_distinct_approvers: 2 } );

		expect( reviewerProblem( step ) ).toBe( '' );
		expect( toServer( step ) ).toMatchObject( {
			assignees: [
				{ type: 'role', value: 'eorb_approver' },
				{ type: 'team', value: 3 },
			],
			reviewers: [
				{
					name: 'Editor',
					assignee: { type: 'role', value: 'eorb_approver' },
					condition: null,
				},
				{
					name: 'Brand',
					assignee: { type: 'team', value: 3 },
					condition: null,
				},
			],
			review_mode: 'any',
			min_distinct_approvers: 2,
		} );
		expect( approvesText( step ) ).toBe(
			'Any one of them · 2 reviewers · two different people'
		);
	} );

	it( 'keeps each row’s key from the server and reads null as no rows', () => {
		const step = fromServer( {
			name: 'Review',
			is_approval: true,
			assignees: [],
			actions: [ 'approve' ],
			reviewers: [
				{
					key: 'legal',
					name: 'Legal',
					assignee: { type: 'team', value: 2, name: 'Legal team' },
					condition: null,
				},
			],
			review_mode: 'all',
			min_distinct_approvers: 1,
		} );
		expect( toServer( step ).reviewers[ 0 ].key ).toBe( 'legal' );
		expect(
			toServer( fromServer( { name: 'Review', is_approval: true } ) )
				.reviewers
		).toBeNull();
		expect( reviewersFromServer( null ) ).toEqual( [] );
	} );

	it( 'needs a name and who reviews in every row', () => {
		let step = blankStep( 'approval', LABELS );
		step = apply( step, addReviewer( step ) );
		expect( reviewerProblem( step ) ).toMatch( /name/ );
		const errors = checkDraft( 'Blog review', [ step ], MESSAGES );
		expect( errors.steps[ step.uid ].reviewers ).toBeTruthy();
		step = apply(
			step,
			changeReviewer( step, step.reviewers[ 1 ].uid, { name: 'Brand' } )
		);
		expect( reviewerProblem( step ) ).toBe(
			'Choose who reviews in each row.'
		);
	} );

	it( 'drops two different people below two rows and keeps someone when the last row goes', () => {
		let step = blankStep( 'approval', LABELS );
		step = apply( step, addReviewer( step ) );
		step = apply( step, { min_distinct_approvers: 2 } );
		step = apply( step, removeReviewer( step, step.reviewers[ 1 ].uid ) );
		expect( step.min_distinct_approvers ).toBe( 1 );
		step = apply( step, removeReviewer( step, step.reviewers[ 0 ].uid ) );
		expect( step.reviewers ).toEqual( [] );
		expect( step.assignees ).toEqual( [
			{ type: 'role', value: 'eorb_approver', name: 'Approver' },
		] );
	} );

	it( 'moves rows by keyboard and copies them with the step', () => {
		let step = blankStep( 'approval', LABELS );
		step = apply( step, addReviewer( step ) );
		const [ first, second ] = step.reviewers;
		step = apply( step, moveReviewer( step, second.uid, -1 ) );
		expect( step.reviewers.map( ( row ) => row.uid ) ).toEqual( [
			second.uid,
			first.uid,
		] );
		expect( moveReviewer( step, second.uid, -1 ) ).toEqual( {} );
		const copy = copyStep( step, 'Review (copy)' );
		expect( copy.reviewers ).toHaveLength( 2 );
		expect( copy.reviewers[ 0 ].uid ).not.toBe( step.reviewers[ 0 ].uid );
	} );

	it( 'clears the rows when the step becomes a work step', () => {
		let step = blankStep( 'approval', LABELS );
		step = apply( step, addReviewer( step ) );
		step = apply(
			step,
			changeReviewer( step, step.reviewers[ 1 ].uid, {
				name: 'Maya',
				assignee: { type: 'user', value: 4, name: 'Maya Chen' },
			} )
		);
		const work = setApproval( step, false, LABELS );
		expect( work.reviewers ).toEqual( [] );
		expect( work.assignees ).toEqual( [
			{ type: 'user', value: 4, name: 'Maya Chen' },
		] );
		expect( toServer( work ).reviewers ).toBeNull();
	} );
} );
