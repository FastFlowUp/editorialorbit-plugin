/*
 * Browser notification helpers (R611).
 *
 * @covers TC-CLD-011b
 */
import { keyBytes, pushSupported } from '../push';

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
} );
