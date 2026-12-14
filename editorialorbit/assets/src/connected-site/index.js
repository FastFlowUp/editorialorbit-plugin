/**
 * EditorialOrbit › Main site on a connected site: sends the screen's forms to the /pairing
 * routes. wp.apiFetch adds the REST nonce; each successful change reloads the page, which PHP
 * renders. Built with the other entries (its readable source ships in assets/src).
 *
 * @author Rhythm Shahriar · me@rhy.io · rhy.io
 */
import './connected-site.css';

( function ( wp ) {
	'use strict';

	const { __ } = wp.i18n;
	const root = document.querySelector( '.eorb-connector' );
	if ( ! root ) {
		return;
	}
	const status = root.querySelector( '.eorb-connector__status' );
	// A success message survives the reload that follows it (R702).
	const DONE_KEY = 'eorbConnectorDone';

	/**
	 * Show a message in the live region.
	 *
	 * @param {string}  message Text.
	 * @param {boolean} isError Whether it is an error.
	 */
	function say( message, isError ) {
		status.innerHTML = '';
		const notice = document.createElement( 'div' );
		notice.className =
			'notice inline ' + ( isError ? 'notice-error' : 'notice-success' );
		const p = document.createElement( 'p' );
		p.textContent = message;
		notice.appendChild( p );
		status.appendChild( notice );
	}

	/**
	 * Show a success message now and again after the page reloads.
	 *
	 * @param {string} message Text.
	 */
	function sayAcrossReload( message ) {
		say( message, false );
		try {
			window.sessionStorage.setItem( DONE_KEY, message );
		} catch ( e ) {
			// Storage off: the message shows until the reload only.
		}
	}

	try {
		const carried = window.sessionStorage.getItem( DONE_KEY );
		if ( carried ) {
			window.sessionStorage.removeItem( DONE_KEY );
			say( carried, false );
		}
	} catch ( e ) {
		// Storage off: nothing carried over.
	}

	/**
	 * Call a route, then reload or show the error.
	 *
	 * @param {Object}      options apiFetch options.
	 * @param {HTMLElement} button  Button to disable while waiting.
	 * @param {string}      done    Message on success.
	 * @param {string}      [url]   Address to load afterwards.
	 */
	function call( options, button, done, url ) {
		if ( button ) {
			button.disabled = true;
		}
		wp.apiFetch( options )
			.then( function () {
				sayAcrossReload( done );
				window.location.assign( url || window.location.href );
			} )
			.catch( function ( error ) {
				say(
					( error && error.message ) ||
						__(
							'Something went wrong. Try again.',
							'editorialorbit'
						),
					true
				);
				if ( button ) {
					button.disabled = false;
				}
			} );
	}

	/** The screen without the connect-link code. */
	function cleanUrl() {
		const url = new URL( window.location.href );
		url.searchParams.delete( 'eorb_pair' );
		return url.toString();
	}

	const pairForm = root.querySelector( '[data-eorb-action="pair"]' );
	if ( pairForm ) {
		pairForm.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			const data = new FormData( pairForm );
			const button = pairForm.querySelector( 'button[type="submit"]' );
			button.disabled = true;
			wp.apiFetch( {
				path: '/editorialorbit/v1/pairing',
				method: 'POST',
				data: {
					code: String( data.get( 'code' ) || '' ).trim(),
					acts_as_user_id: Number( data.get( 'acts_as_user_id' ) ),
				},
			} )
				.then( function ( result ) {
					// A code from another main site opens "Switch main site?" (EO-HUB-020).
					const url = new URL( cleanUrl() );
					if ( result && result.switch_pending ) {
						url.searchParams.set( 'view', 'switch' );
					} else {
						say( __( 'Connected.', 'editorialorbit' ), false );
					}
					window.location.assign( url.toString() );
				} )
				.catch( function ( error ) {
					say(
						( error && error.message ) ||
							__(
								'Something went wrong. Try again.',
								'editorialorbit'
							),
						true
					);
					button.disabled = false;
				} );
		} );
	}

	root.querySelectorAll( '[data-eorb-decision]' ).forEach(
		function ( button ) {
			button.addEventListener( 'click', function () {
				if (
					button.dataset.eorbConfirm &&
					// eslint-disable-next-line no-alert -- this screen uses WordPress's own UI (R312).
					! window.confirm( button.dataset.eorbConfirm )
				) {
					return;
				}
				button.disabled = true;
				wp.apiFetch( {
					path: '/editorialorbit/v1/pairing/switch',
					method: 'POST',
					data: { decision: button.dataset.eorbDecision },
				} )
					.then( function ( result ) {
						if ( 'not_now' === button.dataset.eorbDecision ) {
							window.location.assign( cleanUrl() );
							return;
						}
						sayAcrossReload(
							button.dataset.eorbDone ||
								__( 'Saved.', 'editorialorbit' )
						);
						const url = new URL( cleanUrl() );
						url.searchParams.delete( 'view' );
						if ( result && false === result.old_master_notified ) {
							url.searchParams.set(
								'eorb_notice',
								'old_not_told'
							);
						}
						window.location.assign( url.toString() );
					} )
					.catch( function ( error ) {
						say(
							( error && error.message ) ||
								__(
									'Something went wrong. Try again.',
									'editorialorbit'
								),
							true
						);
						button.disabled = false;
					} );
			} );
		}
	);

	const actsAs = root.querySelector( '[data-eorb-action="acts-as"]' );
	if ( actsAs ) {
		actsAs.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			call(
				{
					path: '/editorialorbit/v1/pairing',
					method: 'PATCH',
					data: {
						acts_as_user_id: Number(
							new FormData( actsAs ).get( 'acts_as_user_id' )
						),
					},
				},
				actsAs.querySelector( 'button' ),
				__( 'Saved.', 'editorialorbit' )
			);
		} );
	}

	const share = root.querySelector( '[data-eorb-action="share-emails"]' );
	if ( share ) {
		share.addEventListener( 'change', function () {
			call(
				{
					path: '/editorialorbit/v1/pairing',
					method: 'PATCH',
					data: { share_author_emails: share.checked },
				},
				share,
				__( 'Saved.', 'editorialorbit' )
			);
		} );
	}

	const staging = root.querySelector( '[data-eorb-action="accept-staging"]' );
	if ( staging ) {
		staging.addEventListener( 'change', function () {
			call(
				{
					path: '/editorialorbit/v1/pairing',
					method: 'PATCH',
					data: { accept_staging_master: staging.checked },
				},
				staging,
				__( 'Saved.', 'editorialorbit' )
			);
		} );
	}

	root.querySelectorAll( '[data-eorb-action="retry"]' ).forEach(
		function ( button ) {
			button.addEventListener( 'click', function () {
				call(
					{
						path:
							'/editorialorbit/v1/pairing/webhooks/' +
							encodeURIComponent( button.dataset.eventId ) +
							'/retry',
						method: 'POST',
					},
					button,
					__( 'Sending again.', 'editorialorbit' )
				);
			} );
		}
	);

	const disconnect = root.querySelector( '[data-eorb-action="disconnect"]' );
	if ( disconnect ) {
		disconnect.addEventListener( 'click', function () {
			// eslint-disable-next-line no-alert -- a native confirm keeps the Connector free of UI libraries.
			if ( ! window.confirm( disconnect.dataset.confirm ) ) {
				return;
			}
			call(
				{ path: '/editorialorbit/v1/pairing', method: 'DELETE' },
				disconnect,
				__( 'Disconnected.', 'editorialorbit' )
			);
		} );
	}
} )( window.wp );
