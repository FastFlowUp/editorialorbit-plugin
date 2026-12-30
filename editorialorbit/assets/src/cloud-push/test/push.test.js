/*
 * Browser notification helpers (R611).
 *
 * @covers TC-CLD-011b
 */
import { keyBytes, needsRenewal, pushSupported } from '../push';

describe( 'browser notifications', () => {
	it( 'turns a base64url VAPID key into its 65 bytes', () => {
		const bytes = new Uint8Array( 65 ).map( ( _, i ) => ( i * 7 ) % 256 );
		bytes[ 0 ] = 4;
		const key = Buffer.from( bytes ).toString( 'base64url' );
		expect( Array.from( keyBytes( key ) ) ).toEqual( Array.from( bytes ) );
	} );

	it( 'needs a service worker, PushManager and Notification', () => {
		expect( pushSupported( { navigator: {} } ) ).toBe( false );
		expect(
			pushSupported( {
				navigator: { serviceWorker: {} },
				PushManager() {},
				Notification() {},
			} )
		).toBe( true );
	} );

	it( 'signs a browser up again only when the site asks for it', () => {
		const sub = { endpoint: 'https://push.example/1' };
		const state = {
			available: true,
			endpoints: [],
			renew: [ sub.endpoint ],
		};
		expect( needsRenewal( state, sub ) ).toBe( true );
		expect( needsRenewal( state, null ) ).toBe( false );
		expect( needsRenewal( { ...state, available: false }, sub ) ).toBe(
			false
		);
		expect( needsRenewal( { ...state, renew: [] }, sub ) ).toBe( false );
		expect(
			needsRenewal( { ...state, endpoints: [ sub.endpoint ] }, sub )
		).toBe( false );
		expect( needsRenewal( {}, sub ) ).toBe( false );
	} );
} );
