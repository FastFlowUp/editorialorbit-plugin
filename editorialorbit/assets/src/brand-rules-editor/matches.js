/**
 * Blocked-term matches in a draft, worked out in the browser for the Write tab's line
 * (EO-SET-015): whole words, any case, the same rule as the server's TermMatcher.
 */

/**
 * The plain text of a ProseMirror doc (paragraphs on their own lines).
 *
 * @param {Object} doc Doc JSON.
 * @return {string} Text.
 */
export function docText( doc ) {
	const parts = [];
	const walk = ( node ) => {
		if ( ! node || typeof node !== 'object' ) {
			return;
		}
		if ( node.type === 'text' && typeof node.text === 'string' ) {
			parts.push( node.text );
			return;
		}
		( node.content || [] ).forEach( walk );
		if ( node.content && node.type !== 'doc' ) {
			parts.push( '\n' );
		}
	};
	walk( doc );
	return parts.join( '' );
}

const escape = ( value ) =>
	String( value ).replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );

/**
 * The regex for a term.
 *
 * @param {string} term Term.
 * @return {RegExp} Pattern.
 */
export function termPattern( term ) {
	const body = String( term )
		.trim()
		.split( /\s+/ )
		.map( escape )
		.join( '\\s+' );
	return new RegExp(
		`(?<![\\p{L}\\p{N}_])${ body }(?![\\p{L}\\p{N}_])`,
		'giu'
	);
}

/**
 * Terms found in a text, with how often.
 *
 * @param {string} text  Text.
 * @param {Array}  terms `[{term, reason, replacement}]`.
 * @return {Array<{term: string, reason: string, replacement: string, quote: string, count: number}>} Found.
 */
export function findTerms( text, terms ) {
	const found = [];
	( terms || [] ).forEach( ( row ) => {
		if ( ! row?.term?.trim() ) {
			return;
		}
		const hits = text.match( termPattern( row.term ) );
		if ( hits?.length ) {
			found.push( {
				term: row.term,
				reason: row.reason || '',
				replacement: row.replacement || '',
				quote: hits[ 0 ],
				count: hits.length,
			} );
		}
	} );
	return found;
}

/**
 * The run route of a request, or null.
 *
 * @param {Object} options apiFetch options.
 * @return {string|null} Action.
 */
export function runAction( options ) {
	if ( String( options?.method || 'GET' ).toUpperCase() !== 'POST' ) {
		return null;
	}
	const target = decodeURIComponent(
		String( options?.path || options?.url || '' )
	);
	const match = /\/tasks\/\d+\/run\/(submit|approve|complete)(?:[?#]|$)/.exec(
		target
	);
	return match ? match[ 1 ] : null;
}
