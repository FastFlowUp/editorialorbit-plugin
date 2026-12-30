/**
 * Campaign brief calls (rest-api.md Campaigns, EO-BRF-008): `GET|PUT /campaigns/{id}/brief`,
 * and uploads of the PDF or DOCX through `POST /wp/v2/media` (XMLHttpRequest, so the file row
 * shows progress). The brief's History is the campaign's (`campaign.brief_updated`).
 */
import { __ } from '@wordpress/i18n';

/**
 * The `wp/v2/media` URL next to the plugin's REST root.
 *
 * @param {string} root `…/wp-json/editorialorbit/v1` or `…?rest_route=/editorialorbit/v1`.
 * @return {string} URL.
 */
export function mediaUrl( root ) {
	const base = String( root || '/wp-json/editorialorbit/v1' ).replace(
		/\/+$/,
		''
	);
	return base.replace( /editorialorbit\/v1$/, 'wp/v2/media' );
}

/**
 * Upload one file to the Media Library. Resolves with the attachment (`{id, …}`); rejects
 * with `{code, message, data: {status}}` like the shared client.
 *
 * @param {Object}      options
 * @param {string}      options.url          `wp/v2/media` URL.
 * @param {string}      [options.nonce]      `wp_rest` nonce.
 * @param {File}        options.file         The file.
 * @param {Function}    [options.onProgress] `( percent ) => void`.
 * @param {AbortSignal} [options.signal]     Stops the upload.
 * @param {Function}    [options.Xhr]        XMLHttpRequest, replaceable in tests.
 * @return {Promise<Object>} The attachment.
 */
export function uploadMedia( {
	url,
	nonce,
	file,
	onProgress,
	signal,
	Xhr = window.XMLHttpRequest,
} ) {
	return new Promise( ( resolve, reject ) => {
		const xhr = new Xhr();
		xhr.open( 'POST', url );
		xhr.withCredentials = true;
		if ( nonce ) {
			xhr.setRequestHeader( 'X-WP-Nonce', nonce );
		}
		xhr.setRequestHeader( 'Accept', 'application/json' );
		if ( xhr.upload && onProgress ) {
			xhr.upload.onprogress = ( event ) => {
				if ( event.lengthComputable && event.total > 0 ) {
					onProgress(
						Math.min(
							99,
							Math.round( ( event.loaded / event.total ) * 100 )
						)
					);
				}
			};
		}
		xhr.onload = () => {
			let body = null;
			try {
				body = JSON.parse( xhr.responseText );
			} catch {
				body = null;
			}
			if ( xhr.status >= 200 && xhr.status < 300 && body?.id ) {
				resolve( body );
				return;
			}
			reject(
				body && typeof body === 'object' && body.code
					? body
					: {
							code: 'eorb_upload_failed',
							message: '',
							data: { status: xhr.status },
					  }
			);
		};
		xhr.onerror = () =>
			reject( {
				code: 'fetch_error',
				message: __(
					'Couldn’t reach the site. Check your connection and try again.',
					'editorialorbit'
				),
			} );
		xhr.onabort = () =>
			reject( { code: 'eorb_upload_aborted', message: '' } );
		signal?.addEventListener( 'abort', () => xhr.abort() );

		const form = new window.FormData();
		form.append( 'file', file, file.name );
		xhr.send( form );
	} );
}

/**
 * @param {Function} fetcher From common/api.js createApi().
 * @param {Object}   boot    Boot data (`restRoot`, `restNonce`).
 * @return {Object} Calls.
 */
export function campaignBriefCalls( fetcher, boot = {} ) {
	const root =
		boot.restRoot ||
		`${ String( window.wpApiSettings?.root || '/wp-json/' ).replace(
			/\/?$/,
			'/'
		) }editorialorbit/v1`;
	const nonce = boot.restNonce || window.wpApiSettings?.nonce || '';
	return {
		get: ( campaignId, signal ) =>
			fetcher( `/campaigns/${ campaignId }/brief`, { signal } ),
		save: ( campaignId, data ) =>
			fetcher( `/campaigns/${ campaignId }/brief`, {
				method: 'PUT',
				data,
			} ),
		upload: ( file, onProgress, signal ) =>
			uploadMedia( {
				url: mediaUrl( root ),
				nonce,
				file,
				onProgress,
				signal,
			} ),
	};
}
