/*
 * Settings › Sites & feeds helpers (SCR-HUB-01, SCR-HUB-02, M2-T35).
 *
 * @covers TC-HUB-008  (unit part) the list shows status in words; Add site names the plan's limit.
 * @covers TC-HUB-008g (unit part) "Your plan includes 2 connected sites" from 403 eorb_site_limit_reached.
 * @covers TC-HUB-001f (unit part) expired and used codes read "This code has expired" / "…already used".
 */
import {
	ago,
	clock,
	exactTime,
	healthLabel,
	healthReason,
	healthTone,
	imagesOn,
	limitText,
	needsRepair,
	pairingError,
	parseLimit,
	readView,
	reconnected,
	secondsLeft,
	seoPluginName,
	siteName,
	viewUrl,
} from '../model';

describe( 'site status words', () => {
	it( 'says every health state in words', () => {
		expect( healthLabel( 'working' ) ).toBe( 'Working' );
		expect( healthLabel( 'attention' ) ).toBe( 'Needs attention' );
		expect( healthLabel( 'offline' ) ).toBe( 'Can’t be reached' );
		expect( healthLabel( 'waiting' ) ).toBe(
			'Waiting for the connection code'
		);
		expect( healthLabel( 'expired' ) ).toBe( 'Connection expired' );
		expect( healthTone( 'offline' ) ).toBe( 'error' );
		expect( healthTone( 'working' ) ).toBe( 'ok' );
	} );

	it( 'gives one reason line, outdated first', () => {
		expect(
			healthReason( { flags: [ 'outdated' ], name: 'Lumen blog' } )
		).toBe( 'Update EditorialOrbit on Lumen blog' );
		expect( healthReason( { flags: [], open_errors: 2 } ) ).toBe(
			'2 connection problems'
		);
		expect( healthReason( { flags: [] } ) ).toBe( '' );
	} );

	it( 'offers Connect again for offline, expired and waiting sites only', () => {
		expect( needsRepair( { health_state: 'offline' } ) ).toBe( true );
		expect( needsRepair( { health_state: 'expired' } ) ).toBe( true );
		expect( needsRepair( { health_state: 'working' } ) ).toBe( false );
		expect(
			needsRepair( { health_state: 'offline', is_local: true } )
		).toBe( false );
	} );

	it( 'names the SEO plugin', () => {
		expect( seoPluginName( 'yoast' ) ).toBe( 'Yoast SEO' );
		expect( seoPluginName( 'rank_math' ) ).toBe( 'Rank Math' );
		expect( seoPluginName( null ) ).toBe( 'None' );
	} );
} );

describe( 'plan limit', () => {
	it( 'reads X-EO-Site-Limit', () => {
		expect( parseLimit( '2/2' ) ).toEqual( { used: 2, limit: 2 } );
		expect( parseLimit( '5/unlimited' ) ).toEqual( {
			used: 5,
			limit: null,
		} );
		expect( parseLimit( '' ) ).toBeNull();
	} );

	it( 'says "N of M connected sites used" only with a limit', () => {
		expect( limitText( { used: 1, limit: 2 } ) ).toBe(
			'1 of 2 connected sites used'
		);
		expect( limitText( { used: 1, limit: null } ) ).toBe( '' );
	} );
} );

describe( 'pairing errors', () => {
	it( 'turns codes into sentences', () => {
		expect( pairingError( { code: 'eorb_pairing_expired' } ) ).toBe(
			'This code has expired'
		);
		expect( pairingError( { code: 'eorb_pairing_used' } ) ).toBe(
			'This code was already used'
		);
		expect(
			pairingError( { code: 'eorb_master_unreachable' }, 'lumen.com' )
		).toBe( 'Couldn’t reach lumen.com. Nothing changed.' );
		expect(
			pairingError( {
				code: 'eorb_site_limit_reached',
				data: { limit: 2 },
			} )
		).toBe( 'Your plan includes 2 connected sites.' );
		expect( pairingError( { code: 'x', message: 'Nope' } ) ).toBe( 'Nope' );
	} );
} );

describe( 'times and views', () => {
	it( 'counts down a code', () => {
		const now = Date.parse( '2026-12-05T10:00:00Z' );
		expect( secondsLeft( '2026-12-05T10:09:52Z', now ) ).toBe( 592 );
		expect( clock( 592 ) ).toBe( '9:52' );
		expect( secondsLeft( '2026-12-05T09:00:00Z', now ) ).toBe( 0 );
	} );

	it( 'says how long ago', () => {
		const now = Date.parse( '2026-12-05T10:00:00Z' );
		expect( ago( '2026-12-05T09:56:00Z', now ) ).toBe( '4 min ago' );
		expect( ago( '2026-12-05T08:00:00Z', now ) ).toBe( '2 hours ago' );
		expect( ago( null, now ) ).toBe( '—' );
	} );

	it( 'gives the exact date for the tooltip in locale format, not lower case', () => {
		const exact = exactTime( '2026-12-05T09:56:00Z' );
		expect( exact ).toMatch( /2026/ );
		expect( exact ).toMatch( /\bDec\b/ );
		expect( exactTime( null ) ).toBe( '' );
	} );

	it( 'keeps the view in the URL', () => {
		expect(
			readView( '?page=eorb-settings&tab=sites&view=problems' )
		).toEqual( {
			view: 'problems',
			site: 0,
		} );
		expect( readView( '?view=site&site=3' ) ).toEqual( {
			view: 'site',
			site: 3,
		} );
		expect( readView( '?view=bogus' ).view ).toBe( 'sites' );
		// wpt_e2ea_: Switch main site? has its own address (SCR-HUB-08, TC-HUB-020p).
		expect(
			readView( '?page=eorb-settings&tab=sites&view=switch' ).view
		).toBe( 'switch' );
		const url = viewUrl(
			'https://x.test/wp-admin/admin.php?page=eorb-settings&tab=sites&eorb_pair=abc',
			'site',
			4
		);
		expect( url ).toContain( 'view=site' );
		expect( url ).toContain( 'site=4' );
		expect( url ).not.toContain( 'eorb_pair' );
		expect( viewUrl( 'https://x.test/?tab=sites&view=add', 'sites' ) ).toBe(
			'https://x.test/?tab=sites'
		);
	} );
} );

describe( 'Connect again notices the site connecting (R743)', () => {
	const before = {
		status: 'expired',
		paired_at: '2026-12-06T08:00:00+00:00',
	};

	it( 'is connected again once the pairing is newer and the site is paired', () => {
		expect(
			reconnected( before, {
				status: 'paired',
				paired_at: '2026-12-06T09:30:00+00:00',
			} )
		).toBe( true );
		expect(
			reconnected( before, {
				status: 'outdated',
				paired_at: '2026-12-06T09:30:00+00:00',
			} )
		).toBe( true );
	} );

	it( 'keeps waiting while the old pairing is still the one, or the site isn’t paired', () => {
		expect(
			reconnected( before, {
				status: 'paired',
				paired_at: before.paired_at,
			} )
		).toBe( false );
		expect(
			reconnected( before, {
				status: 'expired',
				paired_at: '2026-12-06T09:30:00+00:00',
			} )
		).toBe( false );
		expect( reconnected( before, null ) ).toBe( false );
	} );

	it( 'counts a first pairing when there was none', () => {
		expect(
			reconnected(
				{ status: 'pending', paired_at: null },
				{ status: 'paired', paired_at: '2026-12-06T09:30:00+00:00' }
			)
		).toBe( true );
	} );
} );

// R953: sentences name a site by its name; the image sizes are asked for only while Image
// optimisation is on (no 404 from `/images/presets`).
describe( 'site names and the image sizes request', () => {
	it( 'names a site by its name, else its address', () => {
		expect(
			siteName( { name: 'Northwind News', host: 'localhost:8980' } )
		).toBe( 'Northwind News' );
		expect( siteName( { name: '', host: 'localhost:8980' } ) ).toBe(
			'localhost:8980'
		);
		expect( siteName( null ) ).toBe( '' );
	} );

	it( 'asks for the image sizes only while Image optimisation is on', () => {
		expect( imagesOn( { settings: { images_on: false } } ) ).toBe( false );
		expect( imagesOn( { settings: { images_on: true } } ) ).toBe( true );
		expect( imagesOn( {} ) ).toBe( true );
	} );
} );
