/**
 * Service worker for browser notifications (M8-T10, EO-CLD-011, R611): shows each push that
 * EditorialOrbit Cloud sends for the signed-in user, and opens its task on click. Registered
 * from Profile › Browser notifications only; it handles nothing else (no fetch handler).
 */
/* eslint-env serviceworker */

self.addEventListener( 'push', ( event ) => {
	let data = {};
	try {
		data = event.data ? event.data.json() : {};
	} catch ( e ) {
		data = { body: event.data ? event.data.text() : '' };
	}
	const title =
		typeof data.title === 'string' && data.title
			? data.title
			: 'EditorialOrbit';
	event.waitUntil(
		self.registration.showNotification( title, {
			body: typeof data.body === 'string' ? data.body : '',
			data: { url: typeof data.url === 'string' ? data.url : '' },
			tag: typeof data.url === 'string' ? data.url : undefined,
		} )
	);
} );

self.addEventListener( 'notificationclick', ( event ) => {
	event.notification.close();
	const raw = event.notification.data?.url || '';
	let url = self.location.origin + '/wp-admin/';
	try {
		const parsed = new URL( raw, self.location.origin );
		// Only this site's own pages open from a notification.
		if ( parsed.origin === self.location.origin ) {
			url = parsed.href;
		}
	} catch ( e ) {}
	event.waitUntil( self.clients.openWindow( url ) );
} );
