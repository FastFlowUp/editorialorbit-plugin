/**
 * Fetch a file with the REST nonce and save it, so failures stay in the dialog.
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Download a REST file.
 *
 * @param {string} url      URL.
 * @param {string} fallback File name when the answer doesn't say.
 * @return {Promise<void>} Done.
 */
export async function download( url, fallback ) {
	const response = await apiFetch( { url, parse: false } );
	const blob = await response.blob();
	const header = response.headers?.get?.( 'Content-Disposition' ) || '';
	const match = /filename="([^"]+)"/.exec( header );
	const link = document.createElement( 'a' );
	const href = URL.createObjectURL( blob );
	link.href = href;
	link.download = match ? match[ 1 ] : fallback;
	document.body.appendChild( link );
	link.click();
	link.remove();
	window.setTimeout( () => URL.revokeObjectURL( href ), 1000 );
}
