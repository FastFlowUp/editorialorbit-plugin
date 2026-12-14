/**
 * Insert a paragraph at the start or end of the draft as one undoable edit (EO-SET-018: **Add
 * it** in the missing-disclosure warning). In Suggesting mode the suggestion plugin turns it
 * into a suggestion, like any other edit (EO-WF-026). `onReady` in Editor.js adds:
 *
 *   insertParagraph( text, position )   `position` is `start` or `end`; false when read-only
 */

/**
 * The API added to the editor's onReady.
 *
 * @param {Object} editor Tiptap editor.
 * @return {Object} Functions.
 */
export function insertTools( editor ) {
	return {
		insertParagraph( text, position = 'end' ) {
			const value = String( text || '' ).trim();
			if ( ! editor.isEditable || ! value ) {
				return false;
			}
			const at = position === 'start' ? 0 : editor.state.doc.content.size;
			editor
				.chain()
				.focus()
				.insertContentAt( at, {
					type: 'paragraph',
					content: [ { type: 'text', text: value } ],
				} )
				.run();
			return true;
		},
	};
}
