/*
 * Settings › Steps helpers (M1-T40).
 *
 * @covers TC-SET-005 (unit part) the post type rows read Posts as the built-in set by default,
 *         "No review steps" ungates a type, a type maps to another set; the step chain and
 *         its text alternative; approval people keep only `{type, value}` when saved.
 * @covers TC-WF-001b (unit part) a save sends the loaded steps with the new approvers.
 * @covers TC-WF-008 (unit part) a set made by "New set of steps" and left before its first
 *         save is deleted again; a saved or used one is kept (R309).
 */
import {
	NO_STEPS,
	addAssignee,
	asObject,
	assigneeFromKey,
	assigneeKey,
	chainLabel,
	choiceChange,
	choiceFor,
	discardUnsavedSet,
	eligibleTypes,
	initials,
	stepChain,
	stepsForSave,
} from './steps-utils';

describe( 'eligibleTypes', () => {
	it( 'keeps content types, Posts and Pages first, and stored gated types', () => {
		const rows = eligibleTypes(
			{
				wp_block: { name: 'Patterns' },
				attachment: { name: 'Media' },
				nav_menu_item: { name: 'Navigation Menu Items' },
				case_study: { name: 'Case studies' },
				page: { name: 'Pages' },
				post: { name: 'Posts' },
			},
			[ 'post', 'legacy_type' ]
		);
		expect( rows.map( ( row ) => row.slug ) ).toEqual( [
			'post',
			'page',
			'case_study',
			'legacy_type',
		] );
		expect( rows[ 2 ].label ).toBe( 'Case studies' );
	} );

	it( 'copes with no types', () => {
		expect( eligibleTypes( null, [] ) ).toEqual( [] );
		expect( asObject( [] ) ).toEqual( {} );
	} );
} );

describe( 'post type rows', () => {
	const values = {
		gated_post_types: [ 'post', 'page' ],
		post_type_workflows: { page: 7 },
	};

	it( 'reads the chosen set', () => {
		expect( choiceFor( 'post', values, 1 ) ).toBe( '1' );
		expect( choiceFor( 'page', values, 1 ) ).toBe( '7' );
		expect( choiceFor( 'case_study', values, 1 ) ).toBe( NO_STEPS );
	} );

	it( 'gates or ungates a type', () => {
		expect( choiceChange( 'page', NO_STEPS, values, 1 ) ).toEqual( {
			gated_post_types: [ 'post' ],
			post_type_workflows: {},
		} );
		expect( choiceChange( 'case_study', '1', values, 1 ) ).toEqual( {
			gated_post_types: [ 'post', 'page', 'case_study' ],
			post_type_workflows: { page: 7 },
		} );
	} );

	it( 'maps a type to a set, the default needs no entry', () => {
		expect( choiceChange( 'post', '7', values, 1 ) ).toEqual( {
			gated_post_types: [ 'page', 'post' ],
			post_type_workflows: { page: 7, post: 7 },
		} );
		expect( choiceChange( 'page', '1', values, 1 ) ).toEqual( {
			gated_post_types: [ 'post', 'page' ],
			post_type_workflows: {},
		} );
	} );
} );

describe( 'steps', () => {
	const steps = [
		{
			step_key: 'draft',
			name: 'Draft',
			is_approval: false,
			assignees: [ { type: 'author', name: 'The task’s author' } ],
		},
		{
			step_key: 'approval',
			name: 'Approval',
			is_approval: true,
			assignees: [
				{ type: 'role', value: 'eorb_approver', name: 'Approver' },
			],
		},
	];

	it( 'shows the chain and a text alternative', () => {
		expect( stepChain( steps ) ).toBe( 'Draft → Approval' );
		expect( chainLabel( steps ) ).toBe(
			'2 steps: Draft (The task’s author), Approval (Approver)'
		);
		expect( initials( 'Lumen Legal' ) ).toBe( 'LL' );
	} );

	it( 'turns picker keys into assignees once', () => {
		expect( assigneeFromKey( 'user:12', 'Priya' ) ).toEqual( {
			type: 'user',
			value: 12,
			name: 'Priya',
		} );
		expect( assigneeFromKey( 'role:eorb_approver' ).value ).toBe(
			'eorb_approver'
		);
		expect( assigneeFromKey( 'nonsense' ) ).toBeNull();
		const list = addAssignee( [], { type: 'team', value: 3 } );
		expect( addAssignee( list, { type: 'team', value: 3 } ) ).toBe( list );
		expect( assigneeKey( { type: 'author' } ) ).toBe( 'author' );
	} );

	it( 'saves the new approvers without display names', () => {
		const saved = stepsForSave( steps, {
			approval: [ { type: 'user', value: 12, name: 'Priya' } ],
		} );
		expect( saved[ 0 ].assignees ).toEqual( [ { type: 'author' } ] );
		expect( saved[ 1 ].assignees ).toEqual( [
			{ type: 'user', value: 12 },
		] );
		expect( saved[ 1 ].step_key ).toBe( 'approval' );
	} );
} );

describe( 'discardUnsavedSet', () => {
	const fetcher = ( set ) =>
		jest.fn( ( path, options ) =>
			Promise.resolve( options?.method === 'DELETE' ? {} : set )
		);

	it( 'deletes a set still on its first version', async () => {
		const api = fetcher( { id: 9, version: 1, in_flight: 0 } );
		await expect( discardUnsavedSet( api, 9 ) ).resolves.toBe( true );
		expect( api ).toHaveBeenLastCalledWith( '/workflows/9', {
			method: 'DELETE',
		} );
	} );

	it( 'keeps a saved set and one tasks use', async () => {
		for ( const set of [
			{ id: 9, version: 2, in_flight: 0 },
			{ id: 9, version: 1, in_flight: 3 },
		] ) {
			const api = fetcher( set );
			await expect( discardUnsavedSet( api, 9 ) ).resolves.toBe( false );
			expect( api ).toHaveBeenCalledTimes( 1 );
		}
	} );

	it( 'gives up quietly when the set is already gone', async () => {
		const api = jest.fn( () => Promise.reject( { code: 'not_found' } ) );
		await expect( discardUnsavedSet( api, 9 ) ).resolves.toBe( false );
	} );
} );
