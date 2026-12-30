/**
 * Small helpers for the SEO panel (EO-WF-029, M1-T88) that the Write tab also needs, so they
 * stay out of the panel's lazy chunk.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * The URL without the named query parameters (what the server kept, CanonicalParams).
 *
 * @param {string}   url   Canonical URL as typed.
 * @param {string[]} names Parameters the server removed.
 * @return {string} URL.
 */
export function withoutParams( url, names ) {
	try {
		const parsed = new URL( url );
		names.forEach( ( name ) => parsed.searchParams.delete( name ) );
		return parsed.toString();
	} catch {
		return url;
	}
}

/**
 * "Removed tracking parameters: ref, fbclid".
 *
 * @param {string[]} names Parameters.
 * @return {string} Notice.
 */
export function removedParamsText( names ) {
	return sprintf(
		/* translators: %s: comma-separated query parameter names. */
		__( 'Removed tracking parameters: %s', 'editorialorbit' ),
		names.join( ', ' )
	);
}

/**
 * The message after the server took code out of an HTML block (`removed_code`).
 *
 * @return {string} Message.
 */
export function removedCodeText() {
	return __(
		'Saved without its scripts. EditorialOrbit keeps only the HTML that WordPress allows in posts.',
		'editorialorbit'
	);
}
