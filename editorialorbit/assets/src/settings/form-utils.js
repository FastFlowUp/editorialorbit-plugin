/**
 * Pure helpers for settings forms: which keys changed and what to send.
 */

import { __, sprintf } from '@wordpress/i18n';

/**
 * Deep equality for JSON-like values (settings values come from JSON).
 *
 * @param {any} a First value.
 * @param {any} b Second value.
 * @return {boolean} Whether they hold the same data.
 */
export function isEqual( a, b ) {
	if ( a === b ) {
		return true;
	}
	if (
		typeof a !== 'object' ||
		typeof b !== 'object' ||
		a === null ||
		b === null ||
		Array.isArray( a ) !== Array.isArray( b )
	) {
		return false;
	}
	const keysA = Object.keys( a );
	const keysB = Object.keys( b );
	if ( keysA.length !== keysB.length ) {
		return false;
	}
	return keysA.every(
		( key ) =>
			Object.prototype.hasOwnProperty.call( b, key ) &&
			isEqual( a[ key ], b[ key ] )
	);
}

/**
 * Keys whose value differs from the saved one, leaving out keys set in wp-config.php.
 *
 * @param {Object} values Current values.
 * @param {Object} saved  Saved values.
 * @param {Object} locked Key => constant name.
 * @return {string[]} Changed keys.
 */
export function changedKeys( values, saved, locked = {} ) {
	return Object.keys( values || {} ).filter(
		( key ) =>
			! Object.prototype.hasOwnProperty.call( locked, key ) &&
			! isEqual( values[ key ], saved?.[ key ] )
	);
}

/**
 * The `values` object for `PUT /settings/{tab}`: only what changed.
 *
 * @param {Object}   values Current values.
 * @param {string[]} keys   Changed keys.
 * @return {Object} Key => value.
 */
export function pick( values, keys ) {
	return Object.fromEntries( keys.map( ( key ) => [ key, values[ key ] ] ) );
}

/**
 * The `tab` the URL asks for, with old keys redirected (IA §1.3).
 *
 * @param {string} search    `location.search`.
 * @param {Object} redirects Old key => new key.
 * @return {string} Tab key, or '' when none.
 */
export function tabFromSearch( search, redirects = {} ) {
	const tab = new URLSearchParams( search ).get( 'tab' ) || '';
	return redirects[ tab ] || tab;
}

/**
 * The same page URL with another `tab`. Section-specific parameters (`&section=`,
 * `&workflow=`…) belong to the old section, so only `page` is kept.
 *
 * @param {string} href Current URL.
 * @param {string} tab  Tab key.
 * @return {string} New URL.
 */
export function urlForTab( href, tab ) {
	const url = new URL( href );
	const page = url.searchParams.get( 'page' );
	url.search = '';
	if ( page ) {
		url.searchParams.set( 'page', page );
	}
	url.searchParams.set( 'tab', tab );
	return url.toString();
}

/**
 * What a side-nav item without its screen says.
 *
 * @param {string} label Section name.
 * @return {string} Sentence.
 */
export function sectionOffMessage( label ) {
	return sprintf(
		/* translators: %s: settings section name, e.g. "Sites & feeds". */
		__(
			'%s is turned off on this site. Turn it on in Modules to use these settings.',
			'editorialorbit'
		),
		label
	);
}
