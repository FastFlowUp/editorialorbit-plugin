/**
 * lodash for the analysis worker, from WordPress itself.
 *
 * `yoastseo` needs lodash. WordPress ships it (`wp-includes/js/dist/vendor/lodash.min.js`), so
 * the plugin doesn't carry a second copy (R1003): the page tells the worker where it is in its
 * own address (analyzer.js), this file loads it before anything that uses it, and webpack
 * leaves `lodash` as the global `_`.
 */
/* eslint-env worker */

/**
 * The address of core's lodash named in the worker's address, or ''. Only a lodash file.
 *
 * @param {string} href The worker's address.
 * @return {string} Address.
 */
export function coreLodash( href ) {
	const src = new URL( href ).searchParams.get( 'lodash' ) || '';
	try {
		const url = new URL( src, href );
		return /^https?:$/.test( url.protocol ) &&
			/\/lodash(\.min)?\.js$/.test( url.pathname )
			? url.href
			: '';
	} catch ( error ) {
		return '';
	}
}

if (
	typeof self !== 'undefined' &&
	typeof self.importScripts === 'function' &&
	! self._
) {
	const src = coreLodash( self.eorbSeoAnalysisUrl || self.location.href );
	if ( src ) {
		self.importScripts( src );
	}
}
