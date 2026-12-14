/**
 * The `yoastseo` paper from the editor (EO-WF-033, M3-T37): the doc as HTML (as it would be
 * published: pending insertions left out, pending deletions kept, like ContentSync), the
 * search title, search description, web address, focus keyphrase and locale. Pure, so it
 * runs on the main thread (the hash) and is tested in Jest; the worker builds the Paper.
 */

const BLOCK_TAGS = {
	paragraph: 'p',
	blockquote: 'blockquote',
	bulletList: 'ul',
	orderedList: 'ol',
	listItem: 'li',
	table: 'table',
	tableRow: 'tr',
	tableCell: 'td',
	tableHeader: 'th',
	pullquote: 'blockquote',
	pullquoteText: 'p',
	pullquoteCitation: 'cite',
};

const INLINE_TAGS = {
	bold: 'strong',
	italic: 'em',
	strike: 's',
	underline: 'u',
	code: 'code',
	subscript: 'sub',
	superscript: 'sup',
};

/**
 * Escape text for HTML.
 *
 * @param {string} value Text.
 * @return {string} Escaped.
 */
export function escapeHtml( value ) {
	return String( value ?? '' )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /"/g, '&quot;' );
}

/**
 * One text node with its marks.
 *
 * @param {Object} node Text node.
 * @return {string} HTML.
 */
function textHtml( node ) {
	const marks = Array.isArray( node.marks ) ? node.marks : [];
	if ( marks.some( ( mark ) => mark?.type === 'eoInsertion' ) ) {
		return '';
	}
	let html = escapeHtml( node.text || '' );
	marks.forEach( ( mark ) => {
		if ( mark?.type === 'link' && mark.attrs?.href ) {
			html = `<a href="${ escapeHtml( mark.attrs.href ) }">${ html }</a>`;
		} else if ( INLINE_TAGS[ mark?.type ] ) {
			const tag = INLINE_TAGS[ mark.type ];
			html = `<${ tag }>${ html }</${ tag }>`;
		}
	} );
	return html;
}

/**
 * HTML of a node and its children.
 *
 * @param {Object} node ProseMirror JSON node.
 * @return {string} HTML.
 */
export function nodeHtml( node ) {
	if ( ! node || typeof node !== 'object' ) {
		return '';
	}
	const inner = () =>
		( Array.isArray( node.content ) ? node.content : [] )
			.map( nodeHtml )
			.join( '' );
	switch ( node.type ) {
		case 'doc':
			return inner();
		case 'text':
			return textHtml( node );
		case 'hardBreak':
			return '<br>';
		case 'heading': {
			const level = Math.min(
				6,
				Math.max( 1, parseInt( node.attrs?.level, 10 ) || 2 )
			);
			return `<h${ level }>${ inner() }</h${ level }>`;
		}
		case 'codeBlock':
			return `<pre><code>${ inner() }</code></pre>`;
		case 'horizontalRule':
			return '<hr>';
		case 'image': {
			const attrs = node.attrs || {};
			const img = `<img src="${ escapeHtml(
				attrs.src
			) }" alt="${ escapeHtml( attrs.alt ) }">`;
			return attrs.caption
				? `<figure>${ img }<figcaption>${ escapeHtml(
						attrs.caption
				  ) }</figcaption></figure>`
				: img;
		}
		case 'embed':
		case 'shortcode':
		case 'shortcodeInline':
		case 'video':
		case 'wpBlock':
			return '';
		case 'gallery':
			// Each image counts for the analysis (alt text, image count).
			return (
				Array.isArray( node.attrs?.images ) ? node.attrs.images : []
			)
				.map(
					( image ) =>
						`<img src="${ escapeHtml(
							image?.src
						) }" alt="${ escapeHtml( image?.alt ) }">`
				)
				.join( '' );
		case 'htmlBlock':
			return String( node.attrs?.html || '' );
		default:
			if ( BLOCK_TAGS[ node.type ] ) {
				const tag = BLOCK_TAGS[ node.type ];
				return `<${ tag }>${ inner() }</${ tag }>`;
			}
			return inner();
	}
}

/**
 * The plain text of the doc (for counting words and the input hash).
 *
 * @param {string} html HTML.
 * @return {string} Text.
 */
export function htmlText( html ) {
	return String( html || '' )
		.replace( /<[^>]*>/g, ' ' )
		.replace( /&lt;/g, '<' )
		.replace( /&gt;/g, '>' )
		.replace( /&quot;/g, '"' )
		.replace( /&amp;/g, '&' )
		.replace( /\s+/g, ' ' )
		.trim();
}

/**
 * A short, stable hash of a string (FNV-1a, 32 bits, hex). Not for security: it only tells
 * whether the analysis input changed.
 *
 * @param {string} value Input.
 * @return {string} Hash.
 */
export function shortHash( value ) {
	let hash = 0x811c9dc5;
	const text = String( value );
	/* eslint-disable no-bitwise -- FNV-1a works on 32-bit integers. */
	for ( let i = 0; i < text.length; i++ ) {
		hash ^= text.charCodeAt( i );
		hash = Math.imul( hash, 0x01000193 ) >>> 0;
	}
	/* eslint-enable no-bitwise */
	return hash.toString( 16 ).padStart( 8, '0' );
}

/**
 * The paper fields from the Write tab's state.
 *
 * @param {Object} input
 * @param {Object} input.doc      Editor doc.
 * @param {string} input.title    Task (post) title.
 * @param {Object} [input.seo]    `{title, description, focus_keyword, slug}`.
 * @param {string} [input.locale] WordPress locale, e.g. `en_US`.
 * @return {{text: string, attributes: Object, hash: string}} Paper data.
 */
export function buildPaper( { doc, title = '', seo = {}, locale = 'en_US' } ) {
	const text = nodeHtml( doc );
	const searchTitle =
		String( seo?.title || '' ).trim() || String( title || '' );
	const attributes = {
		keyword: String( seo?.focus_keyword || '' ).trim(),
		synonyms: '',
		description: String( seo?.description || '' ).trim(),
		title: searchTitle,
		textTitle: String( title || '' ),
		slug: String( seo?.slug || '' ).trim(),
		locale: String( locale || 'en_US' ),
	};
	return {
		text,
		attributes,
		hash: shortHash( JSON.stringify( [ text, attributes ] ) ),
	};
}
