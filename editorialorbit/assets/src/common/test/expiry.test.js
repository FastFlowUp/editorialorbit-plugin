/*
 * Expiry badges (EO-LIB-010).
 *
 * @covers TC-LIB-010d
 */
import {
	attachmentExpiry,
	expiredWarning,
	expiryBadge,
	longDate,
	siteToday,
} from '../expiry';

describe( 'expiryBadge', () => {
	const today = '2026-12-06';

	it( 'is amber from 14 days ahead to today, red after, nothing at 15 days', () => {
		expect( expiryBadge( '2026-12-20', today ) ).toMatchObject( {
			state: 'expiring',
			tone: 'warn',
			text: 'Expires in 14 days',
		} );
		expect( expiryBadge( '2026-12-21', today ) ).toMatchObject( {
			state: null,
		} );
		expect( expiryBadge( '2026-12-06', today ) ).toMatchObject( {
			state: 'expiring',
			text: 'Expires today',
		} );
		expect( expiryBadge( '2026-12-05', today ) ).toMatchObject( {
			state: 'expired',
			tone: 'error',
			text: 'Expired',
		} );
		expect( expiryBadge( null, today ) ).toBeNull();
	} );

	it( 'uses the site timezone for today', () => {
		const now = new Date( '2026-12-06T23:30:00Z' );
		expect( siteToday( now, 0 ) ).toBe( '2026-12-06' );
		expect( siteToday( now, 10 ) ).toBe( '2026-12-07' );
		expect( siteToday( now, -5 ) ).toBe( '2026-12-06' );
	} );
} );

describe( 'attachmentExpiry', () => {
	it( 'reads the Library’s eorb_expiry and checks it against today', () => {
		expect(
			attachmentExpiry(
				{ eorb_expiry: { expires_on: '2026-11-30', expired: false } },
				'2026-12-06'
			)
		).toEqual( { expiresOn: '2026-11-30', expired: true } );
		expect(
			attachmentExpiry(
				{ eorb_expiry: { expires_on: '2026-12-31', expired: false } },
				'2026-12-06'
			)
		).toEqual( { expiresOn: '2026-12-31', expired: false } );
		expect( attachmentExpiry( { eorb_expiry: null } ) ).toBeNull();
		expect( attachmentExpiry( {} ) ).toBeNull();
	} );

	it( 'words the warning with a long date', () => {
		expect( longDate( '2026-11-30' ) ).toBe( '30 Nov 2026' );
		expect( expiredWarning( '2026-11-30' ) ).toBe(
			'This asset’s license expired on 30 Nov 2026'
		);
	} );
} );
