/**
 * The Tiptap extensions of the EditorialOrbit editor (R35, EO-WF-024). Every node and mark
 * name and every attribute matches DocSchema (R107, schema.js), so what the editor saves is
 * what the server accepts and the block sync (EO-WF-028) knows how to write:
 *
 * - StarterKit (MIT): paragraph, heading, bulletList, orderedList, listItem, blockquote,
 *   codeBlock, horizontalRule, hardBreak; bold, italic, strike, code; history, drop and gap
 *   cursors.
 * - Link (target, rel and class left empty, so links don't open new tabs or turn nofollow).
 * - Image from the Media Library with its attachment `id`, `caption`, `width`, `height`.
 * - Table with our own `tableRow`, `tableCell`, `tableHeader` (the Tiptap row and cell
 *   packages aren't dependencies; these are the same few lines).
 * - Our own `underline` mark, `embed` node (a URL WordPress embeds on sync) and `htmlBlock`
 *   (HTML the editor can't edit, kept as it is; shown as code, never rendered).
 *
 * - The `eoComment` mark of comments anchored to text (comments.js, M1-T81).
 * - The suggestion marks `eoInsertion`, `eoDeletion` and the "Suggesting" mode that tracks
 *   changes with them (suggestions.js, M1-T82).
 *
 * - Shortcodes, gallery, pull quote, video and any other block (elements.js, M9-T02).
 * - `wpAttrs` on paragraphs and headings: a styled block's attributes from the post (R947),
 *   kept through edits and never shown or copied to a new block.
 *
 * `eoAi` comes with M3.
 */
import { Extension, Mark, Node, mergeAttributes } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import Image from '@tiptap/extension-image';
import Link from '@tiptap/extension-link';
import Table from '@tiptap/extension-table';
import { CommentMark } from './comments';
import { DeletionMark, InsertionMark, Suggestions } from './suggestions';
import { elementExtensions } from './elements';

/** Heading levels the editor offers: H1 is the post title. */
export const HEADING_LEVELS = [ 2, 3, 4 ];

/**
 * An integer from an HTML attribute, else null.
 *
 * @param {string|null} value Attribute value.
 * @return {number|null} Integer.
 */
export function intAttr( value ) {
	const number = parseInt( value || '', 10 );
	return Number.isFinite( number ) ? number : null;
}

/**
 * Whether a URL is safe to link to from the canvas (http or https only).
 *
 * @param {any} url URL.
 * @return {boolean} Safe.
 */
export function isWebUrl( url ) {
	return typeof url === 'string' && /^https?:\/\//i.test( url.trim() );
}

/**
 * The provider name of an embed URL: "youtube", "vimeo", "x" … from the host name.
 *
 * @param {string} url URL.
 * @return {string|null} Provider, or null for a URL that isn't one.
 */
export function embedProvider( url ) {
	if ( ! isWebUrl( url ) ) {
		return null;
	}
	try {
		const host = new URL( url.trim() ).hostname
			.toLowerCase()
			.replace( /^(www|m)\./, '' );
		if ( host === 'youtu.be' ) {
			return 'youtube';
		}
		if ( host === 'twitter.com' ) {
			return 'x';
		}
		const parts = host.split( '.' );
		return parts.length > 1 ? parts[ parts.length - 2 ] : host;
	} catch {
		return null;
	}
}

export const Underline = Mark.create( {
	name: 'underline',
	parseHTML() {
		return [
			{ tag: 'u' },
			{
				style: 'text-decoration',
				consuming: false,
				getAttrs: ( style ) =>
					String( style ).includes( 'underline' ) ? {} : false,
			},
		];
	},
	renderHTML( { HTMLAttributes } ) {
		return [ 'u', mergeAttributes( HTMLAttributes ), 0 ];
	},
	addKeyboardShortcuts() {
		return {
			'Mod-u': () => this.editor.commands.toggleMark( this.name ),
		};
	},
} );

/**
 * `wpAttrs` on paragraphs and headings (R947): the JSON of a styled block's attributes that
 * the server read from the post and writes back when the text changes. It is data only: never
 * read from pasted HTML, never rendered, and not kept by the new block Enter makes, so a new
 * paragraph is plain and an anchor isn't copied (the server also drops a repeated anchor).
 */
export const BlockAttributes = Extension.create( {
	name: 'eoBlockAttributes',
	addGlobalAttributes() {
		return [
			{
				types: [ 'paragraph', 'heading' ],
				attributes: {
					wpAttrs: {
						default: null,
						keepOnSplit: false,
						parseHTML: () => null,
						renderHTML: () => ( {} ),
					},
				},
			},
		];
	},
} );

const cellAttributes = () => ( {
	colspan: {
		default: 1,
		parseHTML: ( element ) =>
			intAttr( element.getAttribute( 'colspan' ) ) || 1,
	},
	rowspan: {
		default: 1,
		parseHTML: ( element ) =>
			intAttr( element.getAttribute( 'rowspan' ) ) || 1,
	},
	colwidth: {
		default: null,
		parseHTML: ( element ) => {
			const value = element.getAttribute( 'colwidth' );
			return value ? value.split( ',' ).map( intAttr ) : null;
		},
		renderHTML: () => ( {} ),
	},
} );

export const TableRow = Node.create( {
	name: 'tableRow',
	content: '(tableCell | tableHeader)*',
	tableRole: 'row',
	parseHTML() {
		return [ { tag: 'tr' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [ 'tr', mergeAttributes( HTMLAttributes ), 0 ];
	},
} );

export const TableCell = Node.create( {
	name: 'tableCell',
	content: 'block+',
	tableRole: 'cell',
	isolating: true,
	addAttributes: cellAttributes,
	parseHTML() {
		return [ { tag: 'td' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [ 'td', mergeAttributes( HTMLAttributes ), 0 ];
	},
} );

export const TableHeader = Node.create( {
	name: 'tableHeader',
	content: 'block+',
	tableRole: 'header_cell',
	isolating: true,
	addAttributes: cellAttributes,
	parseHTML() {
		return [ { tag: 'th' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [ 'th', mergeAttributes( HTMLAttributes ), 0 ];
	},
} );

export const Embed = Node.create( {
	name: 'embed',
	group: 'block',
	atom: true,
	selectable: true,
	draggable: true,
	addAttributes() {
		return {
			url: { default: null },
			provider: { default: null },
			type: { default: null },
			caption: { default: null },
		};
	},
	parseHTML() {
		return [
			{
				tag: 'figure[data-eo-embed]',
				getAttrs: ( element ) => {
					const url = element.getAttribute( 'data-url' );
					return isWebUrl( url )
						? {
								url,
								provider: embedProvider( url ),
								caption:
									element.getAttribute( 'data-caption' ) ||
									null,
						  }
						: false;
				},
			},
		];
	},
	renderHTML( { node } ) {
		const { url, provider, caption } = node.attrs;
		const safe = isWebUrl( url ) ? url : '';
		return [
			'figure',
			{
				'data-eo-embed': '',
				'data-url': safe,
				'data-caption': caption || '',
				class: 'eo-editor__embed',
			},
			[
				'span',
				{ class: 'eo-editor__embed-provider' },
				provider || 'embed',
			],
			[ 'span', { class: 'eo-editor__embed-url' }, safe ],
		];
	},
} );

export const HtmlBlock = Node.create( {
	name: 'htmlBlock',
	group: 'block',
	atom: true,
	selectable: true,
	addAttributes() {
		return { html: { default: null } };
	},
	parseHTML() {
		return [
			{
				tag: 'div[data-eo-html]',
				getAttrs: ( element ) => ( {
					html: element.querySelector( 'pre' )?.textContent || '',
				} ),
			},
		];
	},
	renderHTML( { node } ) {
		// Shown as text, never rendered: the HTML is kept as it is and synced unchanged.
		return [
			'div',
			{ 'data-eo-html': '', class: 'eo-editor__html' },
			[ 'span', { class: 'eo-editor__html-label' }, 'HTML' ],
			[ 'pre', {}, String( node.attrs.html || '' ) ],
		];
	},
} );

export const EditorImage = Image.extend( {
	addAttributes() {
		return {
			...this.parent?.(),
			id: {
				default: null,
				parseHTML: ( element ) =>
					intAttr( element.getAttribute( 'data-id' ) ),
				renderHTML: ( attrs ) =>
					attrs.id ? { 'data-id': String( attrs.id ) } : {},
			},
			caption: {
				default: null,
				parseHTML: ( element ) =>
					element.getAttribute( 'data-caption' ) || null,
				renderHTML: ( attrs ) =>
					attrs.caption ? { 'data-caption': attrs.caption } : {},
			},
			width: {
				default: null,
				parseHTML: ( element ) =>
					intAttr( element.getAttribute( 'width' ) ),
			},
			height: {
				default: null,
				parseHTML: ( element ) =>
					intAttr( element.getAttribute( 'height' ) ),
			},
		};
	},
} ).configure( { inline: false, allowBase64: false } );

/**
 * Insert a block that holds no text (image, embed) and leave the caret in a paragraph after
 * it, adding one when the block ends the doc, so typing never replaces what was inserted. A
 * selected block isn't replaced: the new one goes after it.
 *
 * @param {Object} editor Tiptap editor.
 * @param {Object} node   Node JSON (`{type, attrs}`).
 * @return {boolean} Whether it was inserted.
 */
export function insertBlock( editor, node ) {
	let caret = null;
	// A selected block (an image, say) stays: the new one goes after it.
	const { selection } = editor.state;
	const chain = editor.chain().focus();
	const done = (
		selection.node
			? chain.insertContentAt( selection.to, node )
			: chain.insertContent( node )
	)
		.command( ( { tr, state } ) => {
			const { $to } = tr.selection;
			const after =
				tr.selection.node || $to.depth < 1
					? tr.selection.to
					: $to.after( 1 );
			const next = tr.doc.resolve( after ).nodeAfter;
			if ( ! next || ! next.isTextblock ) {
				tr.insert( after, state.schema.nodes.paragraph.create() );
			}
			caret = after + 1;
			return true;
		} )
		.run();
	if ( done && caret !== null ) {
		editor.commands.setTextSelection( caret );
	}
	return done;
}

/**
 * The extensions, in a fresh list each time (an extension instance belongs to one editor).
 *
 * @param {Object} [options]             Options.
 * @param {Object} [options.suggestions] Options of the Suggesting mode (suggestions.js).
 * @param {Object} [options.elements]    `{bridge}` for the element nodes (elements.js).
 * @return {Array} Extensions.
 */
export function createExtensions( options = {} ) {
	return [
		StarterKit.configure( {
			heading: { levels: [ 1, 2, 3, 4, 5, 6 ] },
		} ),
		BlockAttributes,
		Underline,
		Link.configure( {
			openOnClick: false,
			autolink: true,
			defaultProtocol: 'https',
			HTMLAttributes: { target: null, rel: null, class: null },
		} ),
		EditorImage,
		Table.configure( { resizable: false } ),
		TableRow,
		TableHeader,
		TableCell,
		Embed,
		HtmlBlock,
		...elementExtensions( options.elements?.bridge || null ),
		CommentMark,
		InsertionMark,
		DeletionMark,
		Suggestions.configure( options.suggestions || {} ),
	];
}
