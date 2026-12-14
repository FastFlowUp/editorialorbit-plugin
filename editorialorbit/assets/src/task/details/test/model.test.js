/*
 * The Details tab's rules (M1-T71).
 *
 * @covers TC-PLAN-034 (unit part) required label types and what the current step requires.
 * @covers TC-PLAN-034b (unit part) text stops at its limit.
 * @covers TC-PLAN-034c (unit part) empty optional fields wait under "Add field".
 * @covers TC-PLAN-034d (unit part) own order first, else the shared one; moving keeps the
 *         other rows in place.
 * @covers TC-SET-007c (unit part) input stops at 50 characters.
 * @covers TC-WF-020b (unit part) the step's required labels and fields are found.
 */
import {
	basicsSummary,
	buildRows,
	campaignOptions,
	charCount,
	clampText,
	effectiveOrder,
	isFilled,
	moveKey,
	orderRows,
	reorderWithin,
	rowError,
	rowId,
	rowPayload,
	rowValue,
	splitRows,
	stepRequired,
} from '../model';

const labelTypes = [
	{
		slug: 'audience',
		name: 'Audience',
		required: true,
		single_value: false,
		object_types: [ 'post' ],
		helper_text: 'Who it is for.',
	},
	{
		slug: 'pillar',
		name: 'Content pillar',
		required: false,
		single_value: true,
		object_types: [ 'task' ],
	},
	{
		slug: 'library',
		name: 'Library only',
		object_types: [ 'attachment' ],
	},
];
const terms = [
	{
		slug: 'audience',
		terms: [
			{ slug: 'smb', name: 'SMB' },
			{ slug: 'enterprise', name: 'Enterprise' },
		],
	},
	{ slug: 'pillar', terms: [ { slug: 'pricing', name: 'Pricing' } ] },
];
const fields = [
	{
		key: 'tagline',
		label: 'Tagline',
		type: 'text',
		char_limit: 60,
		choices: [],
		targets: { post_types: [ 'post' ] },
		is_active: true,
		position: 3,
	},
	{
		key: 'target_market',
		label: 'Target market',
		type: 'dropdown',
		char_limit: null,
		choices: [ 'EMEA', 'APAC' ],
		targets: { post_types: [ 'post' ] },
		is_active: true,
		position: 1,
	},
	{
		key: 'page_only',
		label: 'Page only',
		type: 'text',
		targets: { post_types: [ 'page' ] },
		position: 2,
	},
	{
		key: 'off',
		label: 'Off',
		type: 'text',
		targets: { post_types: [ 'post' ] },
		is_active: false,
		position: 4,
	},
];

describe( 'buildRows', () => {
	it( 'lists label types for the task, then active custom fields by position', () => {
		const rows = buildRows( {
			labelTypes,
			terms,
			fields,
			postType: 'post',
		} );
		expect( rows.map( ( row ) => row.key ) ).toEqual( [
			'label:audience',
			'label:pillar',
			'field:target_market',
			'field:tagline',
		] );
		expect( rows[ 0 ] ).toMatchObject( {
			required: true,
			single: false,
			helper: 'Who it is for.',
			choices: [
				{ value: 'smb', label: 'SMB' },
				{ value: 'enterprise', label: 'Enterprise' },
			],
		} );
		expect( rows[ 1 ].single ).toBe( true );
		expect( rows[ 3 ].limit ).toBe( 60 );
		expect( rows[ 2 ].limit ).toBeNull();
	} );

	it( 'has no custom field rows without fields', () => {
		const rows = buildRows( { labelTypes, terms, postType: 'post' } );
		expect( rows.every( ( row ) => row.kind === 'label' ) ).toBe( true );
	} );
} );

describe( 'stepRequired', () => {
	it( 'reads the current step’s required labels and fields', () => {
		const task = {
			run: {
				current_step_id: 2,
				steps: [
					{
						id: 1,
						name: 'Draft',
						required_fields: { fields: [ 'x' ] },
					},
					{
						id: 2,
						name: 'Legal review',
						is_approval: true,
						required_fields: {
							labels: [ 'audience' ],
							fields: [ 'target_market' ],
						},
					},
				],
			},
		};
		const step = stepRequired( task );
		expect( step.name ).toBe( 'Legal review' );
		expect( step.isApproval ).toBe( true );
		expect( [ ...step.keys ] ).toEqual( [
			'label:audience',
			'field:target_market',
		] );
	} );

	it( 'is empty without a run', () => {
		expect( stepRequired( {} ).keys.size ).toBe( 0 );
	} );
} );

describe( 'order', () => {
	const rows = [ 'label:a', 'field:b', 'field:c' ].map( ( key ) => ( {
		key,
	} ) );

	it( 'puts named rows first and keeps the rest in default order', () => {
		expect(
			orderRows( rows, [ 'field:c', 'label:a' ] ).map(
				( row ) => row.key
			)
		).toEqual( [ 'field:c', 'label:a', 'field:b' ] );
		expect( orderRows( rows, null ) ).toEqual( rows );
	} );

	it( 'uses my order, else the shared one', () => {
		const prefs = { field_order: { post: [ 'field:b' ] } };
		expect( effectiveOrder( prefs, [ 'field:c' ], 'post' ) ).toEqual( [
			'field:b',
		] );
		expect( effectiveOrder( prefs, [ 'field:c' ], 'page' ) ).toEqual( [
			'field:c',
		] );
		expect( effectiveOrder( { field_order: [] }, null, 'post' ) ).toEqual(
			[]
		);
	} );

	it( 'moves a key and keeps rows outside the moved part in place', () => {
		expect( moveKey( [ 'a', 'b', 'c' ], 0, 2 ) ).toEqual( [
			'b',
			'c',
			'a',
		] );
		const same = [ 'a', 'b' ];
		expect( moveKey( same, 0, -1 ) ).toBe( same );
		expect(
			reorderWithin( [ 's', 'a', 'h', 'b' ], [ 'a', 'b' ], [ 'b', 'a' ] )
		).toEqual( [ 's', 'b', 'h', 'a' ] );
	} );
} );

describe( 'values', () => {
	const label = { key: 'label:audience', kind: 'label', name: 'audience' };
	const text = {
		key: 'field:tagline',
		kind: 'field',
		name: 'tagline',
		type: 'text',
	};
	const number = { ...text, name: 'reads', type: 'number' };

	it( 'reads labels and fields from the task', () => {
		const task = {
			labels: { audience: [ 'smb' ] },
			fields: { tagline: 'Ship it' },
		};
		expect( rowValue( label, task ) ).toEqual( [ 'smb' ] );
		expect( rowValue( text, task ) ).toBe( 'Ship it' );
		expect( rowValue( number, task ) ).toBeNull();
		expect( rowValue( label, {} ) ).toEqual( [] );
	} );

	it( 'knows what is filled', () => {
		expect( isFilled( [] ) ).toBe( false );
		expect( isFilled( '  ' ) ).toBe( false );
		expect( isFilled( false ) ).toBe( false );
		expect( isFilled( 0 ) ).toBe( true );
		expect( isFilled( [ 'a' ] ) ).toBe( true );
	} );

	it( 'builds the PATCH body; empty clears', () => {
		expect( rowPayload( label, [ 'smb' ] ) ).toEqual( {
			labels: { audience: [ 'smb' ] },
		} );
		expect( rowPayload( label, 'smb' ) ).toEqual( {
			labels: { audience: [ 'smb' ] },
		} );
		expect( rowPayload( text, '' ) ).toEqual( {
			fields: { tagline: null },
		} );
		expect( rowPayload( number, '12' ) ).toEqual( {
			fields: { reads: 12 },
		} );
	} );

	it( 'finds the error for a row', () => {
		expect( rowError( text, { 'fields.tagline': 'Too long.' } ) ).toBe(
			'Too long.'
		);
		expect( rowError( label, { 'labels.audience': 'No.' } ) ).toBe( 'No.' );
		expect( rowError( text, null ) ).toBe( '' );
		expect( rowId( 'field:tagline' ) ).toBe( 'eo-detail-field-tagline' );
	} );
} );

describe( 'splitRows', () => {
	it( 'hides empty optional rows until they are added', () => {
		const rows = [
			{ key: 'label:a', required: true },
			{ key: 'field:filled' },
			{ key: 'field:step' },
			{ key: 'field:empty' },
			{ key: 'field:added' },
		];
		const values = { 'field:filled': 'x' };
		const { shown, hidden } = splitRows(
			rows,
			values,
			new Set( [ 'field:step' ] ),
			new Set( [ 'field:added' ] )
		);
		expect( shown.map( ( row ) => row.key ) ).toEqual( [
			'label:a',
			'field:filled',
			'field:step',
			'field:added',
		] );
		expect( hidden.map( ( row ) => row.key ) ).toEqual( [ 'field:empty' ] );
	} );
} );

describe( 'show by default (R257)', () => {
	it( 'keeps rows set to show by default out of "Add field"', () => {
		const rows = [
			{ key: 'label:a', showByDefault: true },
			{ key: 'field:b', showByDefault: true },
			{ key: 'field:c' },
		];
		const { shown, hidden } = splitRows( rows, {}, new Set(), new Set() );
		expect( shown.map( ( row ) => row.key ) ).toEqual( [
			'label:a',
			'field:b',
		] );
		expect( hidden.map( ( row ) => row.key ) ).toEqual( [ 'field:c' ] );
	} );

	it( 'reads the flag from label types, the filters and fields', () => {
		const rows = buildRows( {
			labelTypes: [
				{
					slug: 'audience',
					name: 'Audience',
					object_types: [ 'task' ],
				},
				{
					slug: 'pillar',
					name: 'Pillar',
					object_types: [ 'task' ],
					show_by_default: true,
				},
			],
			terms: [ { slug: 'audience', show_by_default: true, terms: [] } ],
			fields: [
				{
					key: 'market',
					label: 'Market',
					type: 'text',
					targets: { post_types: [ 'post' ] },
					show_by_default: true,
				},
				{
					key: 'notes',
					label: 'Notes',
					type: 'textarea',
					targets: { post_types: [ 'post' ] },
				},
			],
			postType: 'post',
		} );
		expect(
			Object.fromEntries(
				rows.map( ( row ) => [ row.key, row.showByDefault ] )
			)
		).toEqual( {
			'label:audience': true,
			'label:pillar': true,
			'field:market': true,
			'field:notes': false,
		} );
	} );
} );

describe( 'character limit', () => {
	it( 'stops at the limit (TC-PLAN-034b: 70 typed, 60 kept)', () => {
		const typed = 'x'.repeat( 70 );
		expect( clampText( typed, 60 ) ).toHaveLength( 60 );
		expect( charCount( clampText( typed, 60 ) ) ).toBe( 60 );
	} );

	it( 'stops at 50 (TC-SET-007c: 60 typed)', () => {
		expect( charCount( clampText( 'y'.repeat( 60 ), 50 ) ) ).toBe( 50 );
	} );

	it( 'counts emoji as one character, like the server', () => {
		expect( charCount( '🚀🚀' ) ).toBe( 2 );
		expect( clampText( '🚀🚀🚀', 2 ) ).toBe( '🚀🚀' );
		expect( clampText( 'abc', null ) ).toBe( 'abc' );
	} );
} );

describe( 'Basics', () => {
	it( 'summarises owner and due date', () => {
		const copy = { unassigned: 'No owner', due: 'due %s' };
		expect(
			basicsSummary(
				{ assignee: { name: 'Daniel' }, due_at: 'X' },
				() => '12 Nov',
				copy
			)
		).toBe( 'Daniel · due 12 Nov' );
		expect( basicsSummary( {}, () => '', copy ) ).toBe( 'No owner' );
	} );

	it( 'lists sub-campaigns under their parents', () => {
		expect(
			campaignOptions( [
				{ id: 1, title: 'Launch', parent_id: null },
				{ id: 3, title: 'Other', parent_id: null },
				{ id: 2, title: 'Social', parent_id: 1 },
				{ id: 9, title: 'Orphan', parent_id: 99 },
			] )
		).toEqual( [
			{ value: '1', label: 'Launch' },
			{ value: '2', label: 'Launch / Social' },
			{ value: '3', label: 'Other' },
			{ value: '9', label: 'Orphan' },
		] );
	} );
} );
