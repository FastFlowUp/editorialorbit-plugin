/**
 * Featured image calls (rest-api.md, R213): `PUT|DELETE /tasks/{id}/featured-image`, the
 * image in `GET /tasks/{id}/content`, and the Library through core's `wp/v2/media`
 * (list, one item, and uploads as `multipart/form-data` through XMLHttpRequest so the row
 * can show progress).
 */
import { __ } from '@wordpress/i18n';
import { buildUrl, createApi } from '../../common/api';
import { PER_PAGE } from './model';

/**
 * The `wp/v2` root next to `editorialorbit/v1` (pretty or plain permalinks).
 *
 * @param {string} restRoot Boot `restRoot`.
 * @return {string} Root, without a trailing slash.
 */
export function wpRoot( restRoot ) {
	return String( restRoot || '' )
		.replace( /\/+$/, '' )
		.replace( /editorialorbit\/v1$/, 'wp/v2' );
}

/**
 * @param {Function} fetcher From common/api.js createApi().
 * @return {Object} Calls.
 */
export function featuredCalls( fetcher ) {
	return {
		content: ( id, signal ) =>
			fetcher( `/tasks/${ id }/content`, { signal } ),
		set: ( id, data ) =>
			fetcher( `/tasks/${ id }/featured-image`, {
				method: 'PUT',
				data,
			} ),
		remove: ( id ) =>
			fetcher( `/tasks/${ id }/featured-image`, { method: 'DELETE' } ),
		undo: ( id, token ) =>
			fetcher( `/tasks/${ id }/featured-image`, {
				method: 'PUT',
				data: { undo_token: token },
			} ),
	};
}

/**
 * From a link (R220) and Edit image (R221) calls.
 *
 * @param {Function} fetcher From common/api.js createApi().
 * @return {Object} Calls.
 */
export function imageCalls( fetcher ) {
	return {
		preview: ( url, taskId, signal ) =>
			fetcher( '/media/from-url/preview', {
				method: 'POST',
				data: { url, ...( taskId ? { task_id: taskId } : {} ) },
				signal,
			} ),
		import: ( data ) =>
			fetcher( '/media/from-url/import', { method: 'POST', data } ),
		edit: ( id, data ) =>
			fetcher( `/images/${ id }/edit`, { method: 'POST', data } ),
	};
}

/**
 * Send one file to `POST /wp/v2/media`. Resolves with the media item; rejects with
 * `{code, message, data: {status}}` like the shared client.
 *
 * @param {Object}      options
 * @param {string}      options.url          Route URL.
 * @param {string}      [options.nonce]      `wp_rest` nonce.
 * @param {File}        options.file         The file.
 * @param {Function}    [options.onProgress] `( percent ) => void`.
 * @param {AbortSignal} [options.signal]     Stops the upload.
 * @param {Function}    [options.Xhr]        XMLHttpRequest, replaceable in tests.
 * @return {Promise<Object>} The media item.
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

/** The fields the picker reads from `wp/v2/media`. */
const FIELDS = [
	'id',
	'title',
	'alt_text',
	'caption',
	'mime_type',
	'media_details',
	'source_url',
].join( ',' );

/**
 * Library calls against `wp/v2/media`.
 *
 * @param {Object}   boot      Boot data (`restRoot`, `restNonce`).
 * @param {Function} [fetcher] apiFetch, replaceable in tests.
 * @return {Object} Calls.
 */
export function mediaCalls( boot = {}, fetcher ) {
	const root = boot.restRoot
		? wpRoot( boot.restRoot )
		: String( window.wpApiSettings?.root || '/wp-json/' ).replace(
				/\/?$/,
				'/wp/v2'
		  );
	const nonce = boot.restNonce || window.wpApiSettings?.nonce || '';
	const wp = createApi( { restRoot: root, restNonce: nonce }, fetcher );
	return {
		list: ( { search = '', page = 1, folder = '', signal } = {} ) =>
			wp.list( '/media', {
				query: {
					media_type: 'image',
					search: search.trim(),
					page,
					per_page: PER_PAGE,
					orderby: 'date',
					order: 'desc',
					_fields: FIELDS,
					eorb_folder: folder || undefined,
				},
				signal,
			} ),
		// `eorb_edit`: whether Edit image works on it (M1-T136); only asked for one image.
		get: ( id ) =>
			wp( `/media/${ id }`, {
				query: { _fields: `${ FIELDS },eorb_edit`, context: 'view' },
			} ),
		upload: ( file, onProgress, signal ) =>
			uploadMedia( {
				url: buildUrl( root, '/media' ),
				nonce,
				file,
				onProgress,
				signal,
			} ),
	};
}
