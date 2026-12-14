/*
 * "Only when…" rules in the builder (EO-WF-037, SCR-WF-20, M1-T117).
 *
 * @covers TC-WF-037 (unit part) up to 5 conditions joined by "all of" or "any of"; every field
 *         type offered (label, category, campaign with sub-campaigns, content type, custom
 *         field, where to publish); the rule is saved in the step's or row's `condition`; the
 *         plain sentence "Only when Topic is Pricing".
 * @covers TC-WF-037f (unit part) the builder refuses a set whose every approval step has a rule.
 */
import {
	MAX_CONDITIONS,
	approvesEveryTask,
	blankCondition,
	changeField,
	changeOp,
	conditionProblems,
	fieldChoices,
	mismatchText,
	previewRows,
	problemMessage,
	problemsFor,
	ruleFromServer,
	ruleProblem,
	ruleSentence,
	ruleToServer,
} from './rules';
import { blankStep, checkDraft, fromServer, toServer } from './utils';

const SCHEMA = {
	fields: [
		{
			field: 'label',
			label: 'Label',
			available: true,
			keyed: true,
			operators: [ 'is', 'is_not', 'in', 'set' ],
			keys: [
				{
					key: 'topic',
					label: 'Topic',
					values: [
						{ value: 'pricing', label: 'Pricing' },
						{ value: 'security', label: 'Security' },
					],
				},
			],
		},
		{
			field: 'category',
			label: 'Category',
			available: true,
			keyed: false,
			operators: [ 'is', 'is_not', 'in', 'set' ],
			values: [ { value: 4, label: 'News' } ],
		},
		{
			field: 'campaign',
			label: 'Campaign',
			available: true,
			keyed: false,
			operators: [ 'is', 'is_not', 'in', 'set' ],
			values: [
				{ value: 3, label: 'Q4 Product Launch', depth: 0 },
				{ value: 10, label: 'Launch webinars', depth: 1 },
			],
		},
		{
			field: 'post_type',
			label: 'Content type',
			available: true,
			keyed: false,
			operators: [ 'is', 'is_not', 'in' ],
			values: [ { value: 'post', label: 'Post' } ],
		},
		{
			field: 'field',
			label: 'Custom field',
			available: true,
			keyed: true,
			operators: [ 'is', 'is_not', 'in', 'set' ],
			keys: [ { key: 'region', label: 'Region', values: [] } ],
		},
		{
			field: 'site',
			label: 'Where to publish',
			available: false,
			keyed: false,
			operators: [ 'is', 'is_not', 'in' ],
			values: [],
		},
	],
	problems: [
		{
			workflow_id: 7,
			step_key: 'review',
			reviewer_key: 'legal',
			message:
				'A rule uses a label that was deleted. The reviewer is always asked until you fix it.',
		},
		{
			workflow_id: 8,
			step_key: 'review',
			reviewer_key: null,
			message: 'Other set',
		},
	],
};

const PRICING = {
	match: 'all',
	rules: [ { field: 'label', key: 'topic', op: 'is', value: 'pricing' } ],
};

const MESSAGES = {
	name: 'name',
	stepName: 'stepName',
	stepNameLong: 'stepNameLong',
	who: 'who',
	approves: 'approves',
	needsApproval: 'needsApproval',
	needsUnruledApproval: 'needsUnruledApproval',
	firstStepRule: 'firstStepRule',
	tooMany: 'tooMany',
};

const LABELS = {
	work: 'New step',
	approval: 'Approval',
	author: 'The task’s author',
	approver: 'Approver',
};

describe( 'fieldChoices', () => {
	it( 'offers every available field, one choice per label type and custom field', () => {
		const choices = fieldChoices( SCHEMA );
		expect( choices.map( ( choice ) => choice.label ) ).toEqual( [
			'Label: Topic',
			'Category',
			'Campaign',
			'Content type',
			'Custom field: Region',
		] );
		// Sub-campaigns are indented under their parent.
		expect( choices[ 2 ].values[ 1 ].label ).toBe( '— Launch webinars' );
		// Where to publish waits until there are sites.
		expect( choices.some( ( choice ) => choice.field === 'site' ) ).toBe(
			false
		);
	} );
} );

describe( 'ruleSentence', () => {
	const choices = fieldChoices( SCHEMA );

	it( 'says the rule in plain words', () => {
		expect( ruleSentence( PRICING, choices ) ).toBe(
			'Only when Topic is Pricing'
		);
		expect(
			ruleSentence(
				{
					match: 'any',
					rules: [
						PRICING.rules[ 0 ],
						{
							field: 'category',
							key: null,
							op: 'in',
							value: [ 4 ],
						},
						{
							field: 'field',
							key: 'region',
							op: 'set',
							value: null,
						},
					],
				},
				choices
			)
		).toBe(
			'Only when Topic is Pricing or Category is any of News or Region is set'
		);
		expect( ruleSentence( null, choices ) ).toBe( '' );
		expect( ruleSentence( { match: 'all', rules: [] }, choices ) ).toBe(
			''
		);
	} );

	it( 'names something deleted', () => {
		expect(
			ruleSentence(
				{
					match: 'all',
					rules: [
						{ field: 'label', key: 'gone', op: 'is', value: 'x' },
					],
				},
				choices
			)
		).toBe( 'Only when gone is x' );
	} );

	it( 'gives the reason a task that doesn’t match sees', () => {
		expect( mismatchText( PRICING, choices ) ).toBe(
			'Topic isn’t Pricing'
		);
	} );
} );

describe( 'editing conditions', () => {
	const choices = fieldChoices( SCHEMA );

	it( 'starts on the first field and keeps what fits when the field changes', () => {
		const blank = blankCondition( choices );
		expect( blank ).toEqual( {
			field: 'label',
			key: 'topic',
			op: 'is',
			value: null,
		} );
		const typed = changeField(
			{ ...blank, op: 'set' },
			choices.find( ( choice ) => choice.field === 'post_type' )
		);
		expect( typed ).toEqual( {
			field: 'post_type',
			key: null,
			op: 'is',
			value: null,
		} );
	} );

	it( 'turns a value into a list for "is any of" and back', () => {
		const one = {
			field: 'label',
			key: 'topic',
			op: 'is',
			value: 'pricing',
		};
		const many = changeOp( one, 'in' );
		expect( many.value ).toEqual( [ 'pricing' ] );
		expect( changeOp( many, 'is_not' ).value ).toBe( 'pricing' );
		expect( changeOp( many, 'set' ).value ).toBeNull();
	} );

	it( 'marks conditions without a value', () => {
		expect(
			conditionProblems( {
				match: 'all',
				rules: [
					{ field: 'label', key: 'topic', op: 'is', value: null },
					{ field: 'category', key: null, op: 'in', value: [] },
					{ field: 'field', key: 'region', op: 'set', value: null },
				],
			} )
		).toEqual( {
			0: 'Choose a value.',
			1: 'Choose at least one value.',
		} );
	} );

	it( 'refuses more than five conditions', () => {
		const rules = Array( MAX_CONDITIONS + 1 ).fill( PRICING.rules[ 0 ] );
		expect( ruleProblem( { match: 'all', rules } ) ).toBe(
			'A rule can have up to 5 conditions.'
		);
		expect( ruleProblem( { match: 'all', rules: rules.slice( 1 ) } ) ).toBe(
			''
		);
	} );

	it( 'sends IDs as numbers and no value for "is set"', () => {
		expect(
			ruleToServer( {
				match: 'any',
				rules: [
					{ field: 'category', key: 'x', op: 'is', value: '4' },
					{
						field: 'campaign',
						key: null,
						op: 'in',
						value: [ '3', '10' ],
					},
					{
						field: 'label',
						key: 'topic',
						op: 'set',
						value: 'pricing',
					},
				],
			} )
		).toEqual( {
			match: 'any',
			rules: [
				{ field: 'category', key: null, op: 'is', value: 4 },
				{ field: 'campaign', key: null, op: 'in', value: [ 3, 10 ] },
				{ field: 'label', key: 'topic', op: 'set', value: null },
			],
		} );
		expect( ruleFromServer( { match: 'all', rules: [] } ) ).toBeNull();
	} );
} );

describe( 'rules in the body', () => {
	it( 'keeps the step’s and each row’s rule through load and save', () => {
		const step = fromServer( {
			name: 'Final approval',
			is_approval: true,
			assignees: [
				{ type: 'role', value: 'eorb_approver', name: 'Approver' },
			],
			condition: PRICING,
			reviewers: [
				{
					key: 'legal',
					name: 'Legal',
					assignee: { type: 'team', value: 2, name: 'Legal' },
					condition: PRICING,
				},
			],
		} );
		const body = toServer( step );
		expect( body.condition ).toEqual( {
			match: 'all',
			rules: [
				{ field: 'label', key: 'topic', op: 'is', value: 'pricing' },
			],
		} );
		expect( body.reviewers[ 0 ].condition ).toEqual( PRICING );
		expect( toServer( blankStep( 'work', LABELS ) ).condition ).toBeNull();
	} );
} );

describe( 'checkDraft with rules', () => {
	const draft = () => blankStep( 'work', LABELS );
	const approval = () => blankStep( 'approval', LABELS );

	it( 'refuses a set whose only approval step has a rule (TC-WF-037f)', () => {
		const ruled = { ...approval(), condition: PRICING };
		expect(
			checkDraft( 'Blog', [ draft(), ruled ], MESSAGES ).banner
		).toBe( 'needsUnruledApproval' );
		expect(
			checkDraft( 'Blog', [ draft(), ruled, approval() ], MESSAGES )
				.banner
		).toBeUndefined();
	} );

	it( 'counts a step whose every reviewer has a rule as ruled', () => {
		const rows = {
			...approval(),
			reviewers: [
				{
					uid: 'a',
					key: 'legal',
					name: 'Legal',
					assignee: { type: 'team', value: 2, name: 'Legal' },
					condition: PRICING,
				},
			],
		};
		expect( approvesEveryTask( rows ) ).toBe( false );
		expect(
			approvesEveryTask( {
				...rows,
				reviewers: [
					...rows.reviewers,
					{ ...rows.reviewers[ 0 ], uid: 'b', condition: null },
				],
			} )
		).toBe( true );
		expect( approvesEveryTask( draft() ) ).toBe( false );
	} );

	it( 'marks a rule on the first step', () => {
		const first = { ...draft(), condition: PRICING };
		const errors = checkDraft( 'Blog', [ first, approval() ], MESSAGES );
		expect( errors.steps[ first.uid ] ).toEqual( {
			condition: 'firstStepRule',
		} );
	} );

	it( 'marks an unfinished rule on its step', () => {
		const later = {
			...draft(),
			condition: {
				match: 'all',
				rules: [
					{ field: 'label', key: 'topic', op: 'is', value: null },
				],
			},
		};
		const errors = checkDraft(
			'Blog',
			[ draft(), later, approval() ],
			MESSAGES
		);
		expect( errors.steps[ later.uid ].condition ).toBe(
			'Each condition needs a field, an operator and a value.'
		);
	} );
} );

describe( 'warnings and the preview', () => {
	const choices = fieldChoices( SCHEMA );

	it( 'shows this set’s rule-schema problems only', () => {
		const mine = problemsFor( SCHEMA.problems, 7 );
		expect( mine ).toHaveLength( 1 );
		expect( problemMessage( mine, 'review', 'legal' ) ).toMatch(
			/deleted/
		);
		expect( problemMessage( mine, 'review', null ) ).toBe( '' );
		expect( problemMessage( mine, '', 'legal' ) ).toBe( '' );
	} );

	it( 'shows a reviewer with a rule as Not needed with the reason', () => {
		const step = {
			...blankStep( 'approval', LABELS ),
			name: 'Review',
			reviewers: [
				{
					uid: 'a',
					name: 'Editor',
					assignee: { type: 'user', value: 1, name: 'Maya Chen' },
					condition: null,
				},
				{
					uid: 'b',
					name: 'Brand',
					assignee: { type: 'team', value: 3, name: 'Brand team' },
					condition: null,
				},
				{
					uid: 'c',
					name: 'Legal',
					assignee: { type: 'team', value: 2, name: 'Legal team' },
					condition: PRICING,
				},
			],
		};
		const { rows, stepReason } = previewRows( step, choices );
		expect( rows.map( ( row ) => row.state ) ).toEqual( [
			'approved',
			'waiting',
			'not_needed',
		] );
		expect( rows[ 0 ].name ).toBe( 'Editor · Maya Chen' );
		expect( rows[ 2 ].reason ).toBe(
			'Legal: rule didn’t match, Topic isn’t Pricing.'
		);
		expect( stepReason ).toBe( '' );
		expect(
			previewRows( { ...step, condition: PRICING }, choices ).stepReason
		).toBe(
			'Skipped when the task doesn’t match. Rule didn’t match: Topic isn’t Pricing.'
		);
	} );
} );
