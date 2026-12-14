/**
 * The shared REST client for every EditorialOrbit screen (M1-T11; codebase.md §1).
 *
 *   const api = createApi( boot );              // or apiFromBoot()
 *   const task = await api( '/tasks/42' );
 *   await api( '/tasks', { method: 'POST', data: { title } } );
 *   const { data, total, totalPages, headers } = await api.list( '/tasks', { query } );
 *
 * Paths are below `editorialorbit/v1`. With `boot.restRoot` (screens) the URL is built from
 * it and the boot nonce is sent; without it (admin bar mounts) apiFetch's own root and nonce
 * middleware are used, which WordPress sets up on every wp-admin page. Query strings work
 * with pretty and plain permalinks (`?rest_route=`). Errors reject with apiFetch's
 * `{code, message, data}`; `errorMessage()` turns one into a sentence.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { readBoot } from './boot';

export const NAMESPACE = '/editorialorbit/v1';

/**
 * A query object as URL parameters. Arrays become `key[]=a&key[]=b`; `undefined`, `null`,
 * `''`, `false` and empty arrays are left out; `true` becomes `1`.
 *
 * @param {Object<string, any>} query Parameters.
 * @return {string} `a=1&b[]=x`, without a leading `?`.
 */
export function toQueryString( query = {} ) {
	const params = new URLSearchParams();
	for ( const [ key, value ] of Object.entries( query || {} ) ) {
		if ( value === undefined || value === null || value === '' ) {
			continue;
		}
		if ( Array.isArray( value ) ) {
			value
				.filter( ( item ) => item !== undefined && item !== null )
				.forEach( ( item ) =>
					params.append( `${ key }[]`, String( item ) )
				);
			continue;
		}
		if ( value === false ) {
			continue;
		}
		params.append( key, value === true ? '1' : String( value ) );
	}
	return params.toString();
}

/**
 * Join a REST root, a route path (which may carry its own `?query`) and extra parameters.
 * Handles plain permalinks, whose root already holds `?rest_route=`.
 *
 * @param {string} root  REST root, e.g. `https://site/wp-json/editorialorbit/v1`.
 * @param {string} path  Route below the root, e.g. `/tasks?per_page=5`.
 * @param {Object} query Extra parameters.
 * @return {string} The URL.
 */
export function buildUrl( root, path, query = {} ) {
	const [ route, inline = '' ] = String( path || '' ).split( '?' );
	const base = String( root || '' ).replace( /\/+$/, '' ) + route;
	const extra = toQueryString( query );
	const search = [ inline, extra ].filter( Boolean ).join( '&' );
	if ( ! search ) {
		return base;
	}
	return base + ( base.includes( '?' ) ? '&' : '?' ) + search;
}

/**
 * Whole-number response header, or the fallback.
 *
 * @param {Headers|undefined} headers  Headers.
 * @param {string}            name     Name.
 * @param {number}            fallback Fallback.
 * @return {number} The value.
 */
export function intHeader( headers, name, fallback = 0 ) {
	const value = parseInt( headers?.get?.( name ) ?? '', 10 );
	return Number.isFinite( value ) ? value : fallback;
}

/**
 * apiFetch rejects a raw Response when `parse: false`; read its JSON error body.
 *
 * @param {any} error The rejection.
 * @return {Promise<never>} Always rejects with `{code, message, data}`.
 */
async function rethrow( error ) {
	if ( error && typeof error.json === 'function' ) {
		let body = null;
		try {
			body = await error.json();
		} catch {
			body = null;
		}
		throw body && typeof body === 'object'
			? body
			: {
					code: 'unknown_error',
					message: '',
					data: { status: error.status },
			  };
	}
	throw error;
}

/**
 * @typedef {Object} ApiOptions
 * @property {string}      [method] HTTP method, default GET.
 * @property {Object}      [data]   JSON body.
 * @property {Object}      [query]  URL parameters (see toQueryString()).
 * @property {AbortSignal} [signal] Abort signal.
 */

/**
 * @typedef {Object} ApiList
 * @property {Array}   data       Parsed body.
 * @property {number}  total      `X-WP-Total` (the body length when missing).
 * @property {number}  totalPages `X-WP-TotalPages`.
 * @property {boolean} truncated  `X-EO-Truncated: 1` (more than 500 in a date range).
 * @property {Headers} headers    All headers.
 */

/**
 * A client for `editorialorbit/v1`.
 *
 * @param {{restRoot?: string, restNonce?: string}} [boot]    Boot data; empty uses apiFetch's root.
 * @param {Function}                                [fetcher] apiFetch, replaceable in tests.
 * @return {((path: string, options?: ApiOptions) => Promise<any>) & {list: (path: string, options?: ApiOptions) => Promise<ApiList>}} The client.
 */
export function createApi( boot = {}, fetcher = apiFetch ) {
	const root = boot?.restRoot ? String( boot.restRoot ) : '';
	const headers =
		root && boot.restNonce ? { 'X-WP-Nonce': boot.restNonce } : {};

	const request = (
		path,
		{ method = 'GET', data, query, signal } = {},
		parse = true
	) => {
		const target = root
			? { url: buildUrl( root, path, query ) }
			: { path: buildUrl( NAMESPACE, path, query ) };
		return fetcher( { ...target, method, data, headers, signal, parse } );
	};

	const api = ( path, options ) => request( path, options );

	api.list = async ( path, options ) => {
		let response;
		try {
			response = await request( path, options, false );
		} catch ( error ) {
			return rethrow( error );
		}
		const data = await response.json();
		const list = Array.isArray( data ) ? data : [];
		return {
			data: list,
			total: intHeader( response.headers, 'X-WP-Total', list.length ),
			totalPages: intHeader( response.headers, 'X-WP-TotalPages', 1 ),
			truncated: response.headers?.get?.( 'X-EO-Truncated' ) === '1',
			headers: response.headers,
		};
	};

	return api;
}

let shared = null;

/**
 * The page's client, from the `#eo-app` boot data when there is one. Admin bar mounts
 * (no `#eo-app`) fall back to apiFetch's root and nonce.
 *
 * @return {ReturnType<typeof createApi>} The client.
 */
export function apiFromBoot() {
	if ( ! shared ) {
		shared = createApi( readBoot() );
	}
	return shared;
}

/**
 * A plain sentence for a failed request.
 *
 * @param {any}    error    What the client rejected with (`{code, message, data}`).
 * @param {string} [action] What failed, as a fallback sentence ("Couldn't load tasks.").
 * @return {string} The message.
 */
export function errorMessage( error, action ) {
	if ( error?.code === 'fetch_error' || error?.name === 'TypeError' ) {
		return __(
			'Couldn’t reach the site. Check your connection and try again.',
			'editorialorbit'
		);
	}
	if ( error && typeof error.message === 'string' && error.message ) {
		return error.message;
	}
	return action || __( 'Something went wrong. Try again.', 'editorialorbit' );
}

/**
 * Field errors from a `400 rest_invalid_param` (`data.params`), else null.
 *
 * @param {any} error What the client rejected with.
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
