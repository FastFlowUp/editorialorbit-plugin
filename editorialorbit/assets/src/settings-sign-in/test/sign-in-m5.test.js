/*
 * Settings › Sign-in M5 helpers (SCR-AUTH-07).
 *
 * @covers TC-AUTH-010
 * @covers TC-AUTH-012c
 * @covers TC-AUTH-019d
 */
import {
	canTurnOffPassword,
	cleanDomains,
	clientIdLooksRight,
	newWebmail,
	providerReady,
	readContext,
	twoStepCountText,
} from '../sign-in-utils';

describe( 'readContext (M5)', () => {
	it( 'fills safe defaults', () => {
		const context = readContext( {} );
		expect( context.m5 ).toBe( false );
		expect( context.roles ).toEqual( [] );
		expect( context.cloudBroker.status ).toBe( 'not_connected' );
		expect( context.twoStepHandledBy ).toBeNull();
	} );

	it( 'reads the server context', () => {
		const context = readContext( {
			m5: true,
			redirectUri:
				'https://lumen.test/wp-login.php?action=eorb_auth_return',
			roles: [ { key: 'editor', name: 'Editor' } ],
			twoStepHandledBy: 'Wordfence',
			socialHandledBy: 'Nextend Social Login',
		} );
		expect( context.m5 ).toBe( true );
		expect( context.roles ).toHaveLength( 1 );
		expect( context.twoStepHandledBy ).toBe( 'Wordfence' );
		expect( context.socialHandledBy ).toBe( 'Nextend Social Login' );
	} );
} );

describe( 'providerReady', () => {
	it( 'needs a client ID and a secret', () => {
		expect( providerReady( 'google', {}, {}, false ) ).toBe( false );
		expect(
			providerReady(
				'google',
				{ 'google.client_id': 'x.apps.googleusercontent.com' },
				{},
				false
			)
		).toBe( false );
		expect(
			providerReady(
				'google',
				{ 'google.client_id': 'x.apps.googleusercontent.com' },
				{ 'google.client_secret': { set: true } },
				false
			)
		).toBe( true );
		expect(
			providerReady(
				'google',
				{ 'google.client_id': 'x.apps.googleusercontent.com' },
				{},
				true
			)
		).toBe( true );
	} );

	it( 'needs the tenant for Only our organisation', () => {
		const values = {
			'microsoft.client_id': '11111111-2222-3333-4444-555555555555',
			'microsoft.client_secret': 's',
			'microsoft.audience': 'tenant',
		};
		expect( providerReady( 'microsoft', values, {}, false ) ).toBe( false );
		expect(
			providerReady(
				'microsoft',
				{ ...values, 'microsoft.tenant_id': 'abc' },
				{},
				false
			)
		).toBe( true );
	} );
} );

describe( 'clientIdLooksRight', () => {
	it( 'checks each provider’s format', () => {
		expect(
			clientIdLooksRight( 'google', '123-abc.apps.googleusercontent.com' )
		).toBe( true );
		expect( clientIdLooksRight( 'google', 'nope' ) ).toBe( false );
		expect(
			clientIdLooksRight(
				'microsoft',
				'11111111-2222-3333-4444-555555555555'
			)
		).toBe( true );
		expect( clientIdLooksRight( 'microsoft', 'nope' ) ).toBe( false );
		expect( clientIdLooksRight( 'microsoft', '' ) ).toBe( true );
	} );
} );

describe( 'domains', () => {
	it( 'cleans what people type', () => {
		expect( cleanDomains( ' LUMEN.com, lumen.com @lumen.co.uk ' ) ).toEqual(
			[ 'lumen.com', 'lumen.co.uk' ]
		);
		expect( cleanDomains( [ '*.Lumen.com', '' ] ) ).toEqual( [
			'*.lumen.com',
		] );
	} );

	it( 'flags only newly added webmail domains', () => {
		const webmail = [ 'gmail.com', 'outlook.com' ];
		expect(
			newWebmail( [ 'lumen.com', 'gmail.com' ], [ 'lumen.com' ], webmail )
		).toEqual( [ 'gmail.com' ] );
		expect(
			newWebmail( [ 'gmail.com' ], [ 'gmail.com' ], webmail )
		).toEqual( [] );
	} );
} );

describe( 'two-step counts and the password rule', () => {
	it( 'says how many have it on', () => {
		expect( twoStepCountText( { total: 15, on: 12 }, 'Editors' ) ).toBe(
			'12 of 15 Editors have it on'
		);
		expect( twoStepCountText( { total: 0, on: 0 }, 'Editors' ) ).toBe( '' );
	} );

	it( 'lets Email and password go off only with another way and an emergency admin', () => {
		expect( canTurnOffPassword( { 'methods.google': true } ) ).toBe(
			false
		);
		expect(
			canTurnOffPassword( {
				'methods.sign_in_link': true,
				emergency_admin_id: 3,
			} )
		).toBe( true );
	} );
} );
