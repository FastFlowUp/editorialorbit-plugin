/**
 * Moving files into a folder (EO-LIB-002, TC-LIB-002, TC-LIB-002f): counts change at once,
 * the request runs, and a failure puts every count and tile back.
 */
import { planMove } from './tree';

/**
 * Run a move optimistically.
 *
 * @param {Object}   options
 * @param {number[]} options.ids      Attachment IDs (at most 500 per request).
 * @param {number}   options.to       Target folder; 0 = Unfiled.
 * @param {?number}  options.from     Where the files are, when known.
 * @param {Function} options.getState Returns `{folders, unfiled, total}`.
 * @param {Function} options.setState Takes the next state.
 * @param {Function} options.request  `( ids, to ) => Promise<{moved, counts}>`.
 * @param {Function} [options.hide]   Takes the tiles off screen; returns an undo function.
 * @return {Promise<{ok: boolean, moved: number, counts?: Object, error?: any}>} Outcome.
 */
export async function optimisticMove( {
	ids,
	to,
	from = null,
	getState,
	setState,
	request,
	hide,
} ) {
	const unique = [ ...new Set( ( ids || [] ).map( Number ) ) ].filter(
		( id ) => id > 0
	);
	if ( ! unique.length ) {
		return { ok: true, moved: 0 };
	}
	const before = getState();
	setState( planMove( before, { n: unique.length, from, to } ) );
	const restore = hide ? hide( unique ) : null;
	try {
		const result = await request( unique, to );
		return {
			ok: true,
			moved: parseInt( result?.moved, 10 ) || unique.length,
			counts: result?.counts,
		};
	} catch ( error ) {
		setState( before );
		if ( typeof restore === 'function' ) {
			restore();
		}
		return { ok: false, moved: 0, error };
	}
}

/**
 * Split IDs into request-sized batches.
 *
 * @param {number[]} ids  IDs.
 * @param {number}   size Batch size.
 * @return {number[][]} Batches.
 */
export function batches( ids, size = 500 ) {
	const out = [];
	for ( let i = 0; i < ids.length; i += size ) {
		out.push( ids.slice( i, i + size ) );
	}
	return out;
}
