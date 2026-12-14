/**
 * The open suggestions of a doc (M1-T82, EO-WF-026), without Tiptap, so the Write tab and the
 * task page can count and list them without loading the editor chunk.
 */

/** Suggestion mark names and their kinds. */
export const KINDS = { eoInsertion: 'insertion', eoDeletion: 'deletion' };

/**
 * Every open suggestion in a doc, in reading order: one per mark ID and kind.
 *
 * @param {Object} doc ProseMirror doc node, or doc JSON.
 * @return {{mark_id: string, kind: string, user_id: number|null, at: string|null, text: string}[]} Suggestions.
 */
export function suggestionsOf( doc ) {
	const found = new Map();
	const visit = ( node ) => {
		const isText = node.isText ?? node.type === 'text';
		if ( isText ) {
			const marks = node.marks || [];
			marks.forEach( ( mark ) => {
				const name = mark.type?.name ?? mark.type;
				const kind = KINDS[ name ];
				const attrs = mark.attrs || {};
				if ( ! kind || ! attrs.mark_id ) {
					return;
				}
				const key = `${ attrs.mark_id }:${ name }`;
				const entry = found.get( key ) || {
					mark_id: attrs.mark_id,
					kind,
					user_id: attrs.user_id ?? null,
					at: attrs.at ?? null,
					text: '',
				};
				entry.text += node.text || '';
				found.set( key, entry );
			} );
			return;
		}
		if (
			typeof node.forEach === 'function' &&
			node.content?.size !== undefined
		) {
			node.forEach( visit );
			return;
		}
		( Array.isArray( node.content ) ? node.content : [] ).forEach( visit );
	};
	if ( doc ) {
		visit( doc );
	}
	return [ ...found.values() ];
}
