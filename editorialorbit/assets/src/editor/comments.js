/**
 * Comments anchored to text in the editor (M1-T81, EO-WF-025, R107).
 *
 * The range is an `eoComment` mark with a `mark_id` (the comment's `anchor.mark_id`), so it
 * follows every edit; deleting the text removes the mark, and the comment shows "Text removed"
 * with its quote. Several comments can cover the same words (`excludes: ''`), and typing at
 * either edge doesn't grow the range (`inclusive: false`). The mark is a plain
 * `<span data-eo-comment>`: which marks are highlighted (open, not resolved) and which one is
 * active is CSS the editor writes from its `comments` prop (anchorStyles()), so resolving
 * never changes the doc. The block sync strips the mark (ContentSync), so it never reaches
 * `post_content`.
 */
import { Mark } from '@tiptap/core';

/** Longest quote sent with a comment (the server keeps 1,000 characters). */
export const MAX_QUOTE = 1000;

const MARK_ID = /^[A-Za-z0-9_-]{1,64}$/;

export const CommentMark = Mark.create( {
	name: 'eoComment',
	inclusive: false,
	excludes: '',
	spanning: true,
	addAttributes() {
		return {
			mark_id: {
				default: null,
				parseHTML: ( element ) =>
					element.getAttribute( 'data-eo-comment' ),
				renderHTML: ( attrs ) =>
					attrs.mark_id ? { 'data-eo-comment': attrs.mark_id } : {},
			},
		};
	},
	parseHTML() {
		return [
			{
				tag: 'span[data-eo-comment]',
				getAttrs: ( element ) =>
					MARK_ID.test( element.getAttribute( 'data-eo-comment' ) )
						? null
						: false,
			},
		];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'span',
			{ ...HTMLAttributes, class: 'eo-editor__comment' },
			0,
		];
	},
} );

/**
 * Whether a string can be a mark ID (letters, digits, `_` and `-`, at most 64).
 *
 * @param {any} id ID.
 * @return {boolean} Valid.
 */
export function isMarkId( id ) {
	return typeof id === 'string' && MARK_ID.test( id );
}

/**
 * The selected text to comment on: `{from, to, quote}`, or null when nothing with text is
 * selected (an image, a caret).
 *
 * @param {Object} editor Tiptap editor.
 * @return {{from: number, to: number, quote: string}|null} Range and quote.
 */
export function selectionAnchor( editor ) {
	const { from, to, empty, node } = editor.state.selection;
	if ( empty || node ) {
		return null;
	}
	let quote = editor.state.doc
		.textBetween( from, to, ' ', ' ' )
		.replace( /\s+/g, ' ' )
		.trim();
	if ( ! quote ) {
		return null;
	}
	if ( quote.length > MAX_QUOTE ) {
		quote = `${ quote.slice( 0, MAX_QUOTE - 1 ).trimEnd() }…`;
	}
	return { from, to, quote };
}

/**
 * Put a comment mark on a range (text only; the doc changes, so it's saved).
 *
 * @param {Object} editor Tiptap editor.
 * @param {Object} range  `{from, to}`.
 * @param {string} markId Mark ID.
 * @return {boolean} Whether the mark was added.
 */
export function addCommentMark( editor, range, markId ) {
	if ( ! editor || editor.isDestroyed || ! isMarkId( markId ) ) {
		return false;
	}
	const size = editor.state.doc.content.size;
	const from = Math.max( 0, Math.min( range.from, size ) );
	const to = Math.max( from, Math.min( range.to, size ) );
	if ( from === to ) {
		return false;
	}
	return editor
		.chain()
		.command( ( { tr, state } ) => {
			tr.addMark(
				from,
				to,
				state.schema.marks.eoComment.create( { mark_id: markId } )
			);
			return true;
		} )
		.run();
}

/**
 * Where a comment mark is: from its first to its last character, or null when its text was
 * deleted.
 *
 * @param {Object} editor Tiptap editor.
 * @param {string} markId Mark ID.
 * @return {{from: number, to: number}|null} Range.
 */
export function markRange( editor, markId ) {
	let from = null;
	let to = null;
	editor.state.doc.descendants( ( node, pos ) => {
		if (
			node.isText &&
			node.marks.some(
				( mark ) =>
					mark.type.name === 'eoComment' &&
					mark.attrs.mark_id === markId
			)
		) {
			from = from === null ? pos : Math.min( from, pos );
			to = Math.max( to ?? 0, pos + node.nodeSize );
		}
		return true;
	} );
	return from === null ? null : { from, to };
}

/**
 * The CSS that highlights open anchors (and rings the active one) inside one canvas.
 *
 * @param {string}   canvasId Canvas element ID.
 * @param {string[]} open     Mark IDs of open (unresolved) comments.
 * @param {string}   [active] Mark ID of the active comment.
 * @return {string} CSS ('' when nothing is open).
 */
export function anchorStyles( canvasId, open, active ) {
	const scope = `#${ String( canvasId ).replace( /[^\w-]/g, '' ) }`;
	const ids = ( open || [] ).filter( isMarkId );
	if ( ! ids.length ) {
		return '';
	}
	const selector = ( id ) => `${ scope } [data-eo-comment="${ id }"]`;
	let css = `${ ids
		.map( selector )
		.join(
			','
		) }{background:var(--eo-color-notice-warning-bg,#fbf5e8);border-bottom:2px solid var(--eo-color-notice-warning-border,#f1dfb6);cursor:pointer}`;
	if ( isMarkId( active ) && ids.includes( active ) ) {
		css += `${ selector(
			active
		) }{background:var(--eo-color-notice-warning-border,#f1dfb6);border-bottom-color:var(--eo-color-status-in-review-dot,#b97a14)}`;
	}
	return css;
}
