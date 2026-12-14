/**
 * Reference IDs (EO-PLAN-032): `TSK-41` for tasks, `CPN-3` for campaigns.
 *
 *   const ref = parseRef( ' tsk-41 ' );                 // 'TSK-41'
 *   const { url } = await resolveRef( api, ref );       // GET /refs/TSK-41
 *
 * Matches Core/Refs.php: the prefix, a dash and the row ID; case and surrounding spaces don't
 * matter.
 */

/** A reference, as typed. */
export const REF_PATTERN = /^\s*(TSK|CPN)-(\d{1,19})\s*$/i;

/**
 * The reference in a typed text, in capitals, or null.
 *
 * @param {string} text What was typed.
 * @return {string|null} `TSK-41`, or null when the text isn't a reference.
 */
export function parseRef( text ) {
	const match = REF_PATTERN.exec( String( text ?? '' ) );
	if ( ! match || ! /[1-9]/.test( match[ 2 ] ) ) {
		return null;
	}
	return `${ match[ 1 ].toUpperCase() }-${ match[ 2 ].replace( /^0+/, '' ) }`;
}

/**
 * Ask the site where a reference opens.
 *
 * @param {Function} api  The REST client (common/api.js).
 * @param {string}   text What was typed.
 * @return {Promise<{type: string, id: number, url: string}>} Rejects with the API error
 *         (`404 eorb_not_found`, "No task or campaign TSK-999") when nothing matches.
 */
export function resolveRef( api, text ) {
	const ref = parseRef( text );
	if ( ! ref ) {
		return Promise.reject( {
			code: 'eorb_not_found',
			message: '',
			data: { status: 404 },
		} );
	}
	return api( `/refs/${ encodeURIComponent( ref ) }` );
}
