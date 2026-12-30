/**
 * Profile › Browser notifications (M8-T10, EO-CLD-011, R611). Turn on: register the service
 * worker, ask the browser's permission, subscribe with the cloud's VAPID key from
 * `GET /cloud/push`, then `POST /cloud/push`. Turn off: `DELETE /cloud/push` and unsubscribe.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { keyBytes, needsRenewal, pushSupported } from './push';

const PATH = '/editorialorbit/v1/cloud/push';

function setup( root ) {
	const sw = root.dataset.sw;
	const status = root.querySelector( '.eo-browser-push__status' );
	const on = root.querySelector( '.eo-browser-push__on' );
	const off = root.querySelector( '.eo-browser-push__off' );
	const say = ( text ) => {
		status.textContent = text;
	};
	const show = ( subscribed ) => {
		on.hidden = subscribed;
		off.hidden = ! subscribed;
	};

	if ( ! pushSupported( window ) ) {
		say(
			__(
				'This browser can’t show notifications from websites.',
				'editorialorbit'
			)
		);
		return;
	}

	const current = async () => {
		const reg = await window.navigator.serviceWorker.getRegistration( sw );
		return reg ? reg.pushManager.getSubscription() : null;
	};

	const refresh = async () => {
		const [ state, sub ] = await Promise.all( [
			apiFetch( { path: PATH } ),
			current(),
		] );
		let subscribed =
			!! sub && ( state.endpoints || [] ).includes( sub.endpoint );
		if ( needsRenewal( state, sub ) ) {
			// Signed up under an older reference: sign the same browser up again, silently.
			await apiFetch( {
				path: PATH,
				method: 'POST',
				data: { subscription: sub.toJSON() },
			} );
			subscribed = true;
		}
		show( subscribed );
		if ( subscribed ) {
			say( __( 'On in this browser.', 'editorialorbit' ) );
		}
		return state;
	};

	on.addEventListener( 'click', async () => {
		on.disabled = true;
		try {
			const state = await apiFetch( { path: PATH } );
			if ( ! state.available || ! state.public_key ) {
				say(
					__(
						'Browser notifications aren’t available right now. Try again later.',
						'editorialorbit'
					)
				);
				return;
			}
			const permission = await window.Notification.requestPermission();
			if ( permission !== 'granted' ) {
				say(
					__(
						'Notifications are blocked for this site in your browser’s settings.',
						'editorialorbit'
					)
				);
				return;
			}
			const reg = await window.navigator.serviceWorker.register( sw );
			await window.navigator.serviceWorker.ready;
			const sub =
				( await reg.pushManager.getSubscription() ) ||
				( await reg.pushManager.subscribe( {
					userVisibleOnly: true,
					applicationServerKey: keyBytes( state.public_key ),
				} ) );
			await apiFetch( {
				path: PATH,
				method: 'POST',
				data: { subscription: sub.toJSON() },
			} );
			show( true );
			say( __( 'On in this browser.', 'editorialorbit' ) );
		} catch ( error ) {
			say(
				error?.message ||
					__(
						'Couldn’t turn on browser notifications. Try again later.',
						'editorialorbit'
					)
			);
		} finally {
			on.disabled = false;
		}
	} );

	off.addEventListener( 'click', async () => {
		off.disabled = true;
		try {
			const sub = await current();
			if ( sub ) {
				await apiFetch( {
					path: PATH,
					method: 'DELETE',
					data: { endpoint: sub.endpoint },
				} );
				await sub.unsubscribe();
			}
			show( false );
			say( __( 'Off in this browser.', 'editorialorbit' ) );
		} catch ( error ) {
			say(
				error?.message ||
					__( 'Couldn’t turn it off. Try again.', 'editorialorbit' )
			);
		} finally {
			off.disabled = false;
		}
	} );

	refresh().catch( () => show( false ) );
}

document.querySelectorAll( '.eo-browser-push' ).forEach( setup );
