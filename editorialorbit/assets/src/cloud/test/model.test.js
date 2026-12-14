/*
 * Settings › EditorialOrbit Cloud helpers (SCR-CLD-06).
 *
 * @covers TC-CLD-007b
 * @covers TC-CLD-007d
 * @covers TC-CLD-025
 * @covers TC-CLD-010
 * @covers TC-CLD-033j
 */
import {
	SERVICES,
	cleanCode,
	creditsLine,
	intakeLine,
	intakeUrl,
	isServing,
	looksLikeCode,
	noticeMessage,
	planLine,
	sentRows,
	serviceName,
	sitesUsedLine,
	updateSummary,
	updatesLine,
	relayMode,
	usageLine,
} from '../model';

const CODE = 'eoc1.' + 'A'.repeat( 30 ) + '_-';

describe( 'cloud code', () => {
	it( 'accepts eoc1. and 32 base64url characters, ignoring spaces a copy adds', () => {
		expect( looksLikeCode( CODE ) ).toBe( true );
		expect(
			looksLikeCode( ` ${ CODE.slice( 0, 10 ) }\n${ CODE.slice( 10 ) } ` )
		).toBe( true );
		expect( cleanCode( ' a b\n' ) ).toBe( 'ab' );
	} );

	it( 'refuses other codes, such as a connection code from a main site', () => {
		expect( looksLikeCode( 'eoc1.short' ) ).toBe( false );
		expect( looksLikeCode( 'EO-PAIR-1234' ) ).toBe( false );
		expect( looksLikeCode( '' ) ).toBe( false );
	} );
} );

describe( 'plan and sites', () => {
	const state = {
		plan: {
			id: 'sites-5',
			name: '5 sites',
			renews_at: '2028-03-03T00:00:00Z',
			active: true,
		},
		sites_used: 3,
		site_allowance: 5,
	};

	it( 'says the plan, its renewal and "3 of 5"', () => {
		expect( planLine( state.plan ) ).toMatch( /^5 sites · renews / );
		expect(
			planLine( { ...state.plan, cancel_at_period_end: true } )
		).toMatch( /ends/ );
		expect( sitesUsedLine( state ) ).toBe( '3 of 5' );
		expect( isServing( state ) ).toBe( true );
	} );

	it( 'treats no plan, or a plan this site no longer keeps, as not serving', () => {
		expect( isServing( { plan: null } ) ).toBe( false );
		expect( isServing( { plan: { ...state.plan, active: false } } ) ).toBe(
			false
		);
		expect( planLine( null ) ).toBe( '' );
		expect( sitesUsedLine( {} ) ).toBe( '' );
	} );
} );

describe( 'services', () => {
	it( 'lists the switchable services by their plain names', () => {
		expect( SERVICES ).toEqual( [
			'relay',
			'notifications',
			'monitoring',
			'managed_ai',
			'reports',
			'backups',
			'sso',
			'intake',
		] );
		expect( SERVICES.map( serviceName ) ).toEqual( [
			'Publishing relay',
			'Notifications',
			'Monitoring',
			'Managed AI',
			'Reports',
			'Backups',
			'Sign in with Google and Microsoft',
			'Tasks from other systems',
		] );
	} );

	it( 'shows the intake API’s state and links to its keys in the account', () => {
		expect( intakeLine( null ) ).toBe( '' );
		expect( intakeLine( { enabled: false } ) ).toMatch(
			/Off in your account/
		);
		expect(
			intakeLine( { enabled: true, used: 12, allowance: 5000 } )
		).toBe( '12 of 5,000 requests this month' );
		expect(
			usageLine( 'intake', {
				intake: { enabled: true, used: 1, allowance: 5000 },
			} )
		).toBe( '1 of 5,000 requests this month' );
		expect( intakeUrl( { site: { id: 'ab-12' } } ) ).toBe(
			'https://editorialorbit.com/account/sites/ab-12/intake'
		);
		expect( intakeUrl( {} ) ).toBe(
			'https://editorialorbit.com/account/sites'
		);
	} );

	it( 'shows this period’s usage', () => {
		const state = {
			usage: { relayed: 214, notifications_sent: 1302 },
			site: { environment: 'production' },
			credits: { left: 1199, pack_left: 0 },
		};
		expect( usageLine( 'relay', state ) ).toBe(
			'214 publications this month'
		);
		expect( relayMode( state ) ).toBe( 'push' );
		expect( relayMode( { site: { relay_mode: 'collect' } } ) ).toBe(
			'collect'
		);
		expect( usageLine( 'notifications', state ) ).toMatch( /^1,302 sent/ );
		expect( usageLine( 'monitoring', state ) ).toBe( 'Every 5 minutes' );
		expect( usageLine( 'managed_ai', state ) ).toBe(
			'AI credits: 1,199 left this month'
		);
		expect(
			usageLine( 'monitoring', { site: { environment: 'staging' } } )
		).toBe( 'Production sites only' );
	} );

	it( 'shows fractional credits and pack credits', () => {
		expect( creditsLine( { left: 0.8, pack_left: 200 } ) ).toBe(
			'AI credits: 0.8 left this month (200 from extra packs)'
		);
		expect( creditsLine( null ) ).toBe( '' );
	} );
} );

describe( 'updates and notices', () => {
	it( 'names the update policy', () => {
		expect( updatesLine( { policy: 'hold' } ) ).toBe( 'On hold' );
		expect( updatesLine( { policy: 'hold', held_at: '1.4.2' } ) ).toBe(
			'Held at 1.4.2'
		);
		expect( updatesLine( 'auto' ) ).toBe( 'Automatic' );
		expect( updatesLine( null ) ).toMatch( /WordPress decides/ );
	} );

	it( 'reports a failed health check after an update', () => {
		const out = updateSummary( {
			from: '1.4.2',
			to: '1.5.0',
			updated_at: '2026-12-06T10:00:00Z',
			health: { ok: false },
		} );
		expect( out.failed ).toBe( true );
		expect( out.text ).toMatch( /from 1\.4\.2 to 1\.5\.0/ );
		expect( out.text ).toMatch( /failed/ );
		expect( updateSummary( null ) ).toBeNull();
	} );

	it( 'explains a connection the cloud ended', () => {
		expect( noticeMessage( 'unpaired' ) ).toMatch(
			/disconnected in your EditorialOrbit account/
		);
		expect( noticeMessage( 'url_changed' ) ).toMatch( /address changed/ );
		expect( noticeMessage( null ) ).toBe( '' );
	} );

	it( 'lists what is sent, and when', () => {
		const rows = sentRows();
		expect( rows.length ).toBeGreaterThanOrEqual( 6 );
		rows.forEach( ( row ) => {
			expect( row.what ).toBeTruthy();
			expect( row.when ).toBeTruthy();
		} );
	} );
} );
