/**
 * Helpers for browser notifications (R611).
 */

/**
 * Whether the browser can subscribe to push messages.
 *
 * @param {Object} win Window.
 * @return {boolean} Supported.
 */
export function pushSupported( win ) {
	return (
		!! win &&
		!! win.navigator &&
		'serviceWorker' in win.navigator &&
		'PushManager' in win &&
		'Notification' in win
	);
}

/**
 * A base64url VAPID public key as bytes for `applicationServerKey`.
 *
 * @param {string} key Base64url.
 * @return {Uint8Array} Bytes.
 */
export function keyBytes( key ) {
	const padded = ( key + '==='.slice( ( key.length + 3 ) % 4 ) )
		.replace( /-/g, '+' )
		.replace( /_/g, '/' );
	const raw = atob( padded );
	return Uint8Array.from( raw, ( c ) => c.charCodeAt( 0 ) );
}

/**
 * Whether this browser's subscription is one the site asks to sign up again.
 *
 * @param {Object}      state `GET /cloud/push` answer.
 * @param {Object|null} sub   This browser's PushSubscription.
 * @return {boolean} Renew it.
 */
export function needsRenewal( state, sub ) {
	return (
		!! sub &&
		!! state?.available &&
		( state.renew || [] ).includes( sub.endpoint ) &&
		! ( state.endpoints || [] ).includes( sub.endpoint )
	);
}
