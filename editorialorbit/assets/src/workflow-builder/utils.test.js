/*
 * Builder helpers (SCR-WF-01, M1-T41).
 *
 * @covers TC-WF-008
 * @covers TC-WF-008b
 * @covers TC-WF-008c
 * @covers TC-WF-021
 * @covers TC-WF-014
 */
import {
	APPROVER_ROLE,
	blankStep,
	checkDraft,
	copyStep,
	fromServer,
	hasErrors,
	insertAt,
	moveItem,
	sameDraft,
	serverErrors,
	setApproval,
	toServer,
	typeOptions,
	typesChange,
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

const serverStep = {
	id: 7,
	step_key: 'draft',
	name: 'Draft',
	description: '',
	assignees: [ { type: 'author', name: 'The task’s author' } ],
	assignee_locked: false,
	actions: [ 'writeEditContent' ],
	required_fields: {},
	is_approval: false,
	due_offset_days: 2,
	due_mode: 'after_start',
	require_skip_comment: true,
};

describe( 'workflow builder utils', () => {
	it( 'round-trips a server step without browser keys or display names', () => {
		const body = toServer( fromServer( serverStep ) );
		expect( body ).toEqual( {
			step_key: 'draft',
			name: 'Draft',
			description: '',
			assignees: [ { type: 'author' } ],
			assignee_locked: false,
			actions: [ 'writeEditContent' ],
			required_fields: {},
			is_approval: false,
			due_offset_days: 2,
			due_mode: 'after_start',
			escalate_to: [],
			escalation_delay_days: 1,
			require_skip_comment: true,
			reviewers: null,
			review_mode: 'all',
			min_distinct_approvers: 1,
			condition: null,
		} );
	} );

	it( 'keeps who to tell when a step is late, without display names (M1-T44)', () => {
		const step = fromServer( {
			...serverStep,
			escalate_to: [
				{ type: 'user', value: 4, name: 'Maya Chen' },
				{ type: 'team', value: 2, name: 'Legal' },
			],
			escalation_delay_days: 3,
		} );
		expect( step.escalate_to[ 0 ].name ).toBe( 'Maya Chen' );
		expect( toServer( step ) ).toMatchObject( {
			escalate_to: [
				{ type: 'user', value: 4 },
				{ type: 'team', value: 2 },
			],
			escalation_delay_days: 3,
		} );
		expect( blankStep( 'work', LABELS ) ).toMatchObject( {
			escalate_to: [],
			escalation_delay_days: 1,
		} );
		const copy = copyStep( step, 'Draft (copy)' );
		expect( copy.escalate_to ).toEqual( step.escalate_to );
		expect( copy.escalate_to ).not.toBe( step.escalate_to );
	} );

	it( 'counts a business-days change as unsaved', () => {
		const base = {
			name: 'Set',
			steps: [],
			resetOnEdit: true,
			businessDays: false,
		};
		expect( sameDraft( base, { ...base } ) ).toBe( true );
		expect( sameDraft( base, { ...base, businessDays: true } ) ).toBe(
			false
		);
	} );

	it( 'reads PHP’s empty required_fields list as an object', () => {
		expect(
			fromServer( { ...serverStep, required_fields: [] } ).required_fields
		).toEqual( {} );
	} );

	it( 'makes work and approval steps with sensible defaults', () => {
		const work = blankStep( 'work', LABELS );
		const approval = blankStep( 'approval', LABELS );
		expect( work.is_approval ).toBe( false );
		expect( work.assignees ).toEqual( [
			{ type: 'author', name: LABELS.author },
		] );
		expect( approval.is_approval ).toBe( true );
		expect( approval.assignees[ 0 ].value ).toBe( APPROVER_ROLE );
		expect( approval.actions ).toContain( 'approve' );
		expect( work.uid ).not.toBe( approval.uid );
	} );

	it( 'copies a step without its key', () => {
		const step = fromServer( serverStep );
		const copy = copyStep( step, 'Draft (copy)' );
		expect( copy.step_key ).toBe( '' );
		expect( copy.uid ).not.toBe( step.uid );
		expect( copy.name ).toBe( 'Draft (copy)' );
		expect( toServer( copy ) ).not.toHaveProperty( 'step_key' );
	} );

	it( 'moves and inserts', () => {
		expect( moveItem( [ 'a', 'b', 'c' ], 2, 0 ) ).toEqual( [
			'c',
			'a',
			'b',
		] );
		expect( moveItem( [ 'a', 'b', 'c' ], 0, 1 ) ).toEqual( [
			'b',
			'a',
			'c',
		] );
		const list = [ 'a', 'b' ];
		expect( moveItem( list, 0, -1 ) ).toBe( list );
		expect( insertAt( [ 'a', 'c' ], 1, 'b' ) ).toEqual( [ 'a', 'b', 'c' ] );
	} );

	it( 'switches a step to approval without the task’s author', () => {
		const step = setApproval( fromServer( serverStep ), true, LABELS );
		expect( step.is_approval ).toBe( true );
		expect( step.assignees ).toEqual( [
			{ type: 'role', value: APPROVER_ROLE, name: 'Approver' },
		] );
		expect( step.actions ).toEqual( [ 'writeEditContent', 'approve' ] );
		const back = setApproval( step, false, LABELS );
		expect( back.actions ).toEqual( [ 'writeEditContent' ] );
	} );

	it( 'refuses a set with no approval step and marks bad steps', () => {
		const work = fromServer( serverStep );
		const errors = checkDraft( 'Blog', [ work ], MESSAGES );
		expect( errors.banner ).toBe( 'needsApproval' );
		expect( hasErrors( errors ) ).toBe( true );

		const nameless = { ...blankStep( 'approval', LABELS ), name: ' ' };
		const long = { ...work, name: 'x'.repeat( 101 ), assignees: [] };
		const marked = checkDraft( '', [ nameless, long ], MESSAGES );
		expect( marked.name ).toBe( 'name' );
		expect( marked.steps[ nameless.uid ] ).toEqual( { name: 'stepName' } );
		expect( marked.steps[ long.uid ] ).toEqual( {
			name: 'stepNameLong',
			assignees: 'who',
		} );
		expect( marked.banner ).toBeUndefined();

		const fine = checkDraft(
			'Blog',
			[ work, blankStep( 'approval', LABELS ) ],
			MESSAGES
		);
		expect( hasErrors( fine ) ).toBe( false );
	} );

	it( 'maps server errors by index to steps', () => {
		const a = fromServer( serverStep );
		const b = blankStep( 'approval', LABELS );
		const result = serverErrors(
			{
				data: {
					params: { name: 'Use 1 to 100 characters.' },
					steps: { 1: { assignees: 'This team was deleted.' } },
				},
			},
			[ a, b ]
		);
		expect( result.name ).toBe( 'Use 1 to 100 characters.' );
		expect( result.steps ).toEqual( {
			[ b.uid ]: { assignees: 'This team was deleted.' },
		} );
	} );

	it( 'compares drafts by what is saved', () => {
		const a = { name: 'Blog', steps: [ fromServer( serverStep ) ] };
		const b = { name: 'Blog', steps: [ fromServer( serverStep ) ] };
		expect( sameDraft( a, b ) ).toBe( true );
		expect(
			sameDraft( a, { ...b, steps: [ { ...b.steps[ 0 ], name: 'X' } ] } )
		).toBe( false );
	} );
} );

describe( 'task types and re-approve (M1-T42)', () => {
	it( 'counts the re-approve setting and the types as changes', () => {
		const base = {
			name: 'Blog',
			steps: [],
			resetOnEdit: true,
			postTypes: [ 'post' ],
		};
		expect( sameDraft( base, { ...base, postTypes: [ 'post' ] } ) ).toBe(
			true
		);
		expect( sameDraft( base, { ...base, resetOnEdit: false } ) ).toBe(
			false
		);
		expect(
			sameDraft( base, { ...base, postTypes: [ 'post', 'page' ] } )
		).toBe( false );
	} );

	it( 'lists types people can put through steps, Posts and Pages first', () => {
		const rows = typeOptions(
			{
				attachment: { name: 'Media' },
				wp_block: { name: 'Patterns' },
				case_study: { name: 'Case studies' },
				page: { name: 'Pages' },
				post: { name: 'Posts' },
			},
			[ 'gone' ]
		);
		expect( rows.map( ( row ) => row.slug ) ).toEqual( [
			'post',
			'page',
			'case_study',
			'gone',
		] );
	} );

	it( 'gives a set new types and sends cleared ones back to the default', () => {
		const values = {
			gated_post_types: [ 'post', 'page' ],
			post_type_workflows: { page: 7 },
		};
		expect(
			typesChange( 7, 1, [ 'page' ], [ 'post', 'case_study' ], values )
		).toEqual( {
			gated_post_types: [ 'post', 'page', 'case_study' ],
			post_type_workflows: { post: 7, case_study: 7 },
		} );
	} );

	it( 'the default set never stores per-type choices for its types', () => {
		const values = {
			gated_post_types: [ 'post' ],
			post_type_workflows: [],
		};
		expect(
			typesChange( 1, 1, [ 'post' ], [ 'post', 'page' ], values )
		).toEqual( {
			gated_post_types: [ 'post', 'page' ],
			post_type_workflows: {},
		} );
	} );
} );
