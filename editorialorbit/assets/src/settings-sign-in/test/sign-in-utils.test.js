/*
 * Settings › Sign-in helpers (SCR-AUTH-07).
 *
 * @covers TC-AUTH-006
 */
import {
	canTurnOffPassword,
	lockScope,
	lockTime,
	methodRows,
	readContext,
	toInt,
} from '../sign-in-utils';

describe( 'readContext', () => {
	it( 'defaults to module on, nothing deferred', () => {
		expect( readContext( undefined ) ).toMatchObject( {
			moduleOn: true,
			disabledByConstant: false,
			isEnterprise: false,
			notices: {},
			lockoutHandledBy: null,
			siteName: '',
			trustedProxies: false,
		} );
	} );

	it( 'reads what the server printed', () => {
		const context = readContext( {
			moduleOn: false,
			disabledByConstant: true,
			lockoutHandledBy: 'Wordfence',
			notices: { lockout: 'Wordfence limits sign-in attempts.' },
		} );
		expect( context.moduleOn ).toBe( false );
		expect( context.disabledByConstant ).toBe( true );
		expect( context.lockoutHandledBy ).toBe( 'Wordfence' );
		expect( context.notices.lockout ).toContain( 'Wordfence' );
	} );
} );

describe( 'methodRows', () => {
	it( 'shows Email and password, three more ways and one Enterprise row', () => {
		const rows = methodRows( { isEnterprise: false } );
		expect( rows.map( ( row ) => row.key ) ).toEqual( [
			'password',
			'google',
			'microsoft',
			'sign_in_link',
			'sso',
		] );
		expect(
			rows.filter( ( row ) => row.tier === 'free' && row.available )
		).toHaveLength( 4 );
		const sso = rows.find( ( row ) => row.key === 'sso' );
		expect( sso.tier ).toBe( 'enterprise' );
		expect( sso.available ).toBe( false );
	} );
} );

describe( 'canTurnOffPassword', () => {
	it( 'stays on without another way and an emergency admin', () => {
		expect( canTurnOffPassword( {} ) ).toBe( false );
		expect( canTurnOffPassword( { 'methods.google': true } ) ).toBe(
			false
		);
		expect( canTurnOffPassword( { emergency_admin_id: 3 } ) ).toBe( false );
	} );

	it( 'can move with both', () => {
		expect(
			canTurnOffPassword( {
				'methods.sign_in_link': true,
				emergency_admin_id: 3,
			} )
		).toBe( true );
	} );
} );

describe( 'locks', () => {
	it( 'says what a lock covers', () => {
		expect( lockScope( { scope: 'ip' } ) ).toBe(
			'All accounts from this address'
		);
		expect( lockScope( { scope: 'account_ip' } ) ).toBe(
			'One account from this address'
		);
	} );

	it( 'shows the time today and the date on other days', () => {
		const now = new Date( '2026-12-04T10:30:00' );
		expect( lockTime( '2026-12-04T10:27:00', now ) ).toMatch( /10.27/ );
		expect( lockTime( '2026-12-03T10:27:00', now ) ).toMatch( /,/ );
		expect( lockTime( 'not a date', now ) ).toBe( '' );
	} );
} );

describe( 'toInt', () => {
	it( 'turns digits into a number and keeps other text', () => {
		expect( toInt( '14' ) ).toBe( 14 );
		expect( toInt( ' 30 ' ) ).toBe( 30 );
		expect( toInt( '1.5' ) ).toBe( '1.5' );
	} );
} );
