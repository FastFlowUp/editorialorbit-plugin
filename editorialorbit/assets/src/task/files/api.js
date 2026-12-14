/**
 * Files panel calls (rest-api.md §3: `GET|POST /tasks/{id}/attachments`,
 * `DELETE /tasks/{id}/attachments/{attachment_row_id}`, and the same under `/campaigns/{id}`
 * for a campaign, M1-T105). Uploads go as `multipart/form-data`
 * with the `wp_rest` nonce through XMLHttpRequest, so the row can show progress; the route
 * checks size and type again (`413 eorb_file_too_large`, `415 eorb_file_type`).
 */
import { __ } from '@wordpress/i18n';
import { buildUrl } from '../../common/api';

/**
 * Send one file. Resolves with the `201 [Attachment]` body; rejects with `{code, message,
 * data: {status}}` like the shared client.
 *
 * @param {Object}      options
 * @param {string}      options.url          Route URL.
 * @param {string}      [options.nonce]      `wp_rest` nonce.
 * @param {File}        options.file         The file.
 * @param {Function}    [options.onProgress] `( percent ) => void`.
 * @param {AbortSignal} [options.signal]     Stops the upload.
 * @param {Function}    [options.Xhr]        XMLHttpRequest, replaceable in tests.
 * @return {Promise<Object[]>} New attachments.
 */
export function sendFile( {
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
			if ( xhr.status >= 200 && xhr.status < 300 ) {
				resolve( Array.isArray( body ) ? body : [] );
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
 * @param {Function} fetcher      From common/api.js createApi().
 * @param {Object}   boot         Boot data (`restRoot`, `restNonce`).
 * @param {string}   [objectType] `task` (default) or `campaign`.
 * @return {Object} Calls.
 */
export function filesCalls( fetcher, boot = {}, objectType = 'task' ) {
	const base = objectType === 'campaign' ? '/campaigns' : '/tasks';
	const root =
		boot.restRoot ||
		`${ String( window.wpApiSettings?.root || '/wp-json/' ).replace(
			/\/?$/,
			'/'
		) }editorialorbit/v1`;
	const nonce = boot.restNonce || window.wpApiSettings?.nonce || '';
	return {
		list: ( id ) => fetcher( `${ base }/${ id }/attachments` ),
		attach: ( id, attachmentIds ) =>
			fetcher( `${ base }/${ id }/attachments`, {
				method: 'POST',
				data: { attachment_ids: attachmentIds },
			} ),
		remove: ( id, rowId ) =>
			fetcher( `${ base }/${ id }/attachments/${ rowId }`, {
				method: 'DELETE',
			} ),
		upload: ( id, file, onProgress, signal ) =>
			sendFile( {
				url: buildUrl( root, `${ base }/${ id }/attachments` ),
				nonce,
				file,
				onProgress,
				signal,
			} ),
	};
}

/**
 * Whether the WordPress media frame is on the page (the task page enqueues it for people
 * who can upload files).
 *
 * @param {Window} [win] Window.
 * @return {boolean} Available.
 */
export function hasMediaFrame( win = window ) {
	return typeof win?.wp?.media === 'function';
}

/**
 * Open the media frame to pick existing Media Library items (any type, several at once).
 *
 * @param {Function} onSelect     `( ids: number[] ) => void`.
 * @param {Window}   [win]        Window.
 * @param {string}   [buttonText] The frame's button (default "Add to task").
 * @return {boolean} Whether the frame opened.
 */
export function chooseFromLibrary( onSelect, win = window, buttonText ) {
	if ( ! hasMediaFrame( win ) ) {
		return false;
	}
	const frame = win.wp.media( {
		title: __( 'Add from Media Library', 'editorialorbit' ),
		button: { text: buttonText || __( 'Add to task', 'editorialorbit' ) },
		multiple: true,
	} );
	frame.on( 'select', () => {
		const ids = frame
			.state()
			.get( 'selection' )
			.map( ( attachment ) => Number( attachment.id ) )
			.filter( ( id ) => id > 0 );
		if ( ids.length ) {
			onSelect( ids );
		}
	} );
	frame.open();
	return true;
}
