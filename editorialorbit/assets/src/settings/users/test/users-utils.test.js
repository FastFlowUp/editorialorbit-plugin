/*
 * Settings › Users & roles logic (M1-T112, M1-T18, M1-T61).
 *
 * @covers TC-SET-003 (unit part) every role is a column in the spec's order; cells come
 *         from the current grants; only changed cells are sent with `PUT /roles`.
 * @covers TC-SET-017b (unit part) rows say in plain words what people can do; no `eorb_*`
 *         code is used as a row label for the built-in capabilities.
 * @covers TC-SET-016 (unit part) team validation, member IDs and the usage summary.
 * @covers TC-SET-016f (unit part) a team in use needs a replacement before it's deleted.
 */
import {
	capabilityRows,
	rolesTableMinWidth,
	changedGrants,
	countChanges,
	grantsOf,
	setGrant,
	sortRoles,
} from '../roles-utils';
import {
	inUse,
	memberIds,
	peopleCount,
	sameIds,
	teamSummary,
	usageLines,
	validateTeam,
	workflowCount,
} from '../teams-utils';

describe( 'roles table', () => {
	it( 'orders the columns Administrator, Editor, Approver, Author, Contributor', () => {
		const roles = [
			{ role: 'subscriber', name: 'Subscriber' },
			{ role: 'shop_manager', name: 'Shop manager' },
			{ role: 'author', name: 'Author' },
			{ role: 'eorb_approver', name: 'Approver' },
			{ role: 'contributor', name: 'Contributor' },
			{ role: 'editor', name: 'Editor' },
			{ role: 'administrator', name: 'Administrator' },
		];
		expect( sortRoles( roles ).map( ( role ) => role.name ) ).toEqual( [
			'Administrator',
			'Editor',
			'Approver',
			'Author',
			'Contributor',
			'Subscriber',
			'Shop manager',
		] );
	} );

	it( 'fits six roles in the Settings card at a 1000px window (R564)', () => {
		expect( rolesTableMinWidth( 6 ) ).toBeLessThanOrEqual( 560 );
		expect( rolesTableMinWidth( 7 ) ).toBeGreaterThan(
			rolesTableMinWidth( 6 )
		);
	} );

	it( 'uses the server label for every capability (R561)', () => {
		expect(
			capabilityRows( [
				{
					cap: 'eorb_approve',
					label: 'Approve tasks or ask for changes',
				},
				{ cap: 'eorb_custom', label: 'Custom thing' },
				{ cap: 'eorb_bare' },
			] )
		).toEqual( [
			{ cap: 'eorb_approve', label: 'Approve tasks or ask for changes' },
			{ cap: 'eorb_custom', label: 'Custom thing' },
			{ cap: 'eorb_bare', label: 'eorb_bare' },
		] );
	} );

	it( 'sends only the cells that changed', () => {
		const saved = grantsOf( [
			{
				role: 'author',
				caps: { eorb_approve: false, eorb_use_ai: true },
			},
			{
				role: 'editor',
				caps: { eorb_approve: false, eorb_use_ai: true },
			},
		] );
		let grants = setGrant( saved, 'author', 'eorb_approve', true );
		grants = setGrant( grants, 'editor', 'eorb_use_ai', false );
		grants = setGrant( grants, 'editor', 'eorb_hidden', true );

		const changed = changedGrants( grants, saved, [
			'eorb_approve',
			'eorb_use_ai',
		] );
		expect( changed ).toEqual( {
			author: { eorb_approve: true },
			editor: { eorb_use_ai: false },
		} );
		expect( countChanges( changed ) ).toBe( 2 );

		// Toggling back means nothing to save.
		const back = setGrant( grants, 'author', 'eorb_approve', false );
		expect(
			countChanges(
				changedGrants(
					setGrant( back, 'editor', 'eorb_use_ai', true ),
					saved,
					[ 'eorb_approve', 'eorb_use_ai' ]
				)
			)
		).toBe( 0 );
	} );
} );

describe( 'teams', () => {
	const usedBy = {
		workflows: [
			{ id: 1, name: 'Blog', step: 'Legal review' },
			{ id: 1, name: 'Blog', step: 'Final check' },
			{ id: 2, name: 'News', step: 'Legal review' },
		],
		open_steps: 3,
	};

	it( 'summarises people and sets of steps', () => {
		expect( peopleCount( 1 ) ).toBe( '1 person' );
		expect( workflowCount( usedBy ) ).toBe( 2 );
		expect( teamSummary( { member_count: 4 }, usedBy ) ).toBe(
			'4 people · used by 2 sets of steps'
		);
		expect( teamSummary( { member_count: 2 }, undefined ) ).toBe(
			'2 people'
		);
	} );

	it( 'needs a replacement only when steps use the team', () => {
		expect( inUse( usedBy ) ).toBe( true );
		expect( inUse( { workflows: [], open_steps: 1 } ) ).toBe( true );
		expect( inUse( { workflows: [], open_steps: 0 } ) ).toBe( false );
		expect( inUse( undefined ) ).toBe( false );
		expect( usageLines( usedBy ) ).toEqual( [
			'Blog › Legal review',
			'Blog › Final check',
			'News › Legal review',
			'3 task steps in progress',
		] );
	} );

	it( 'checks the name and collects member IDs', () => {
		expect( validateTeam( { name: '  ' } ) ).toHaveProperty( 'name' );
		expect( validateTeam( { name: 'x'.repeat( 101 ) } ) ).toHaveProperty(
			'name'
		);
		expect( validateTeam( { name: 'Legal' } ) ).toEqual( {} );
		expect(
			memberIds( [
				{ type: 'user', value: 9 },
				{ type: 'team', value: 3 },
				{ type: 'user', value: 2 },
				{ type: 'user', value: 9 },
			] )
		).toEqual( [ 2, 9 ] );
		expect( sameIds( [ 2, 9 ], [ 9, 2 ] ) ).toBe( true );
		expect( sameIds( [ 2 ], [ 2, 9 ] ) ).toBe( false );
	} );
} );
