/**
 * REST calls for the Settings screen, against `editorialorbit/v1` from the boot data.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

import { buildUrl } from '../common/api';

/**
 * @param {{restRoot?: string, restNonce?: string}} boot Boot data.
 * @return {(path: string, options?: {method?: string, data?: Object}) => Promise<any>} A fetcher.
 */
export function createApi( boot ) {
	const root = String( boot.restRoot || '' ).replace( /\/+$/, '' );

	return ( path, { method = 'GET', data } = {} ) =>
		apiFetch( {
			// buildUrl keeps a path's own query working with plain permalinks, where the root
			// is `…/index.php?rest_route=/editorialorbit/v1`.
			url: buildUrl( root, path ),
			method,
			data,
			headers: boot.restNonce ? { 'X-WP-Nonce': boot.restNonce } : {},
		} );
}

/**
 * A plain sentence for a failed request.
 *
 * @param {any} error What apiFetch rejected with (`{code, message, data}`).
 * @return {string} The message.
 */
export function errorMessage( error ) {
	if ( error && typeof error.message === 'string' && error.message ) {
		if ( error.code === 'fetch_error' ) {
			return __(
				'Couldn’t reach the site. Check your connection and try again.',
				'editorialorbit'
			);
		}
		return error.message;
	}
	return __( 'Something went wrong. Try again.', 'editorialorbit' );
}

/**
 * Field errors from a `400 rest_invalid_param` (`data.params`), else null.
 *
 * @param {any} error What apiFetch rejected with.
 * @return {Object<string, string>|null} Field key => message.
 */
export function fieldErrors( error ) {
	const params = error?.data?.params;
	if ( ! params || typeof params !== 'object' ) {
		return null;
	}
	const errors = {};
	for ( const [ key, message ] of Object.entries( params ) ) {
		errors[ key ] = String( message );
	}
	return Object.keys( errors ).length ? errors : null;
}
