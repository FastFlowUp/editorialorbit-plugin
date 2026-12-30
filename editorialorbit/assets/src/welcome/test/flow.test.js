/*
 * The setup wizard's order and progress (SCR-CORE-01, M1-T55).
 *
 * @covers TC-CORE-012 (unit part) steps Welcome, Features, Statuses and roles, Review steps, First task; Your keys left out when the server says it isn't available.
 * @covers TC-CORE-012b (unit part) the Your keys step shows when available; steps of modules that are off show as unavailable.
 * @covers TC-CORE-012c (unit part) Skip opens the next step; the open steps are what Skip setup marks skipped.
 * @covers TC-SET-008h (unit part) the wizard opens on step 1 (Welcome) on a fresh run.
 * R258: Your team sits after Review steps and is left out for people who can't add accounts.
 */
import {
	DONE,
	WELCOME,
	moduleChanges,
	nextKey,
	openKeys,
	previousKey,
	sameSet,
	screenSteps,
	startKey,
	stepperSteps,
	toggleGated,
	offeredTypes,
	urlForStep,
} from '../flow';

const state = ( overrides = {}, extra = {} ) => ( {
	completed: false,
	dismissed_checklist: false,
	current: 'modules',
	steps: [
		{ key: 'modules', done: false, skipped: false, available: true },
		{ key: 'statuses_roles', done: false, skipped: false, available: true },
		{ key: 'workflow', done: false, skipped: false, available: true },
		{ key: 'team', done: false, skipped: false, available: true },
		{ key: 'service_keys', done: false, skipped: false, available: false },
		{ key: 'first_task', done: false, skipped: false, available: true },
	].map( ( step ) => ( { ...step, ...( overrides[ step.key ] || {} ) } ) ),
	...extra,
} );

describe( 'screenSteps', () => {
	it( 'starts with Welcome and leaves out Your keys when it is not available', () => {
		expect( screenSteps( state() ).map( ( step ) => step.key ) ).toEqual( [
			WELCOME,
			'modules',
			'statuses_roles',
			'workflow',
			'team',
			'first_task',
		] );
	} );

	it( 'puts Your team after Review steps and hides it for people who can’t invite (R258)', () => {
		const steps = screenSteps( state() );
		expect( nextKey( steps, 'workflow' ) ).toBe( 'team' );
		expect( previousKey( steps, 'team' ) ).toBe( 'workflow' );
		const without = screenSteps( state( { team: { available: false } } ) );
		expect( without.map( ( step ) => step.key ) ).not.toContain( 'team' );
		expect( nextKey( without, 'workflow' ) ).toBe( 'first_task' );
	} );

	it( 'shows Your keys when it is available', () => {
		const steps = screenSteps(
			state( { service_keys: { available: true } } )
		);
		expect( steps.map( ( step ) => step.key ) ).toContain( 'service_keys' );
	} );

	it( 'keeps an unavailable module step in the list', () => {
		const steps = screenSteps(
			state( { workflow: { available: false } } )
		);
		const stepper = stepperSteps( steps, 'statuses_roles' );
		expect(
			stepper.find( ( step ) => step.id === 'workflow' )
		).toMatchObject( {
			status: 'unavailable',
			// A module that is off.
			unavailableNote: 'Turned off',
		} );
		expect( nextKey( steps, 'statuses_roles' ) ).toBe( 'team' );
		expect( previousKey( steps, 'team' ) ).toBe( 'statuses_roles' );
	} );

	it( 'handles a missing state', () => {
		expect( screenSteps( null ) ).toEqual( [
			{ key: WELCOME, done: false, skipped: false, available: true },
		] );
	} );
} );

describe( 'moving through the steps', () => {
	const steps = screenSteps( state() );

	it( 'goes to the next and previous step and ends with DONE', () => {
		expect( nextKey( steps, WELCOME ) ).toBe( 'modules' );
		expect( nextKey( steps, 'workflow' ) ).toBe( 'team' );
		expect( nextKey( steps, 'team' ) ).toBe( 'first_task' );
		expect( nextKey( steps, 'first_task' ) ).toBe( DONE );
		expect( previousKey( steps, 'modules' ) ).toBe( WELCOME );
		expect( previousKey( steps, WELCOME ) ).toBeNull();
	} );

	it( 'marks steps behind the current one as done in the Stepper', () => {
		expect(
			stepperSteps( steps, 'workflow' ).map( ( step ) => step.status )
		).toEqual( [
			'done',
			'done',
			'done',
			'current',
			'upcoming',
			'upcoming',
		] );
		expect(
			stepperSteps( steps, DONE ).every(
				( step ) => step.status === 'done'
			)
		).toBe( true );
	} );

	it( 'lists the open steps that Skip setup marks skipped', () => {
		const partly = screenSteps(
			state( {
				modules: { done: true },
				statuses_roles: { skipped: true },
			} )
		);
		expect( openKeys( partly ) ).toEqual( [
			'workflow',
			'team',
			'first_task',
		] );
		expect( openKeys( partly, 'first_task' ) ).toEqual( [ 'first_task' ] );
	} );
} );

describe( 'startKey', () => {
	it( 'opens on Welcome on a fresh run', () => {
		expect( startKey( screenSteps( state() ), state(), '' ) ).toBe(
			WELCOME
		);
	} );

	it( 'resumes where this admin left off', () => {
		const resumed = state(
			{ modules: { done: true } },
			{ current: 'statuses_roles' }
		);
		expect( startKey( screenSteps( resumed ), resumed, '' ) ).toBe(
			'statuses_roles'
		);
	} );

	it( 'follows a known step in the URL and ignores others', () => {
		const fresh = state();
		expect( startKey( screenSteps( fresh ), fresh, 'workflow' ) ).toBe(
			'workflow'
		);
		expect( startKey( screenSteps( fresh ), fresh, 'service_keys' ) ).toBe(
			WELCOME
		);
		expect( startKey( screenSteps( fresh ), fresh, 'nope' ) ).toBe(
			WELCOME
		);
	} );
} );

describe( 'helpers', () => {
	it( 'keeps the step in the URL', () => {
		const href = 'http://x.test/wp-admin/admin.php?page=eorb-welcome';
		expect( urlForStep( href, 'workflow' ) ).toBe(
			`${ href }&step=workflow`
		);
		expect( urlForStep( `${ href }&step=workflow`, WELCOME ) ).toBe( href );
	} );

	it( 'sends only the module switches that changed', () => {
		const modules = [
			{ key: 'plan', enabled: true },
			{ key: 'briefs', enabled: true },
			{ key: 'feeds', enabled: false },
		];
		expect(
			moduleChanges( modules, { plan: true, briefs: false, feeds: true } )
		).toEqual( { briefs: false, feeds: true } );
		expect( moduleChanges( modules, {} ) ).toEqual( {} );
	} );

	it( 'toggles a gated post type and compares lists', () => {
		expect( toggleGated( [ 'post' ], 'page', true ) ).toEqual( [
			'post',
			'page',
		] );
		expect( toggleGated( [ 'post', 'page' ], 'post', false ) ).toEqual( [
			'page',
		] );
		expect( sameSet( [ 'a', 'b' ], [ 'b', 'a' ] ) ).toBe( true );
		expect( sameSet( [ 'a' ], [ 'a', 'b' ] ) ).toBe( false );
	} );

	it( 'offers Posts until the step was saved, then keeps what was saved (R1002)', () => {
		expect( offeredTypes( [], false ) ).toEqual( [ 'post' ] );
		expect( offeredTypes( [], true ) ).toEqual( [] );
		expect( offeredTypes( [ 'page' ], false ) ).toEqual( [ 'page' ] );
	} );
} );
