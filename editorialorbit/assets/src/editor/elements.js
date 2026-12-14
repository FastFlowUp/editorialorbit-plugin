/**
 * Shortcodes and rich elements in the editor (M9-T02, EO-WF-047, EO-WF-048, R895–R897).
 *
 * - `shortcode`: a `core/shortcode` block, shown as a card with its name, where it comes from
 *   (the theme, a plugin, WordPress) and its text.
 * - `shortcodeInline`: a shortcode inside text, shown as a chip. Typing or pasting
 *   `[name attr="…"]` of a registered shortcode makes one (not in code, not while suggesting).
 * - `gallery`, `video`: cards with thumbnails; edited in a dialog (images from the Library).
 * - `pullquote` with `pullquoteText` and `pullquoteCitation`: edited in place, like text.
 * - `wpBlock`: any other block (theme, plugin, dynamic or static) kept as its own markup and
 *   shown as a labelled card ("Carousel · from Acme Sliders").
 *
 * The gallery, pullquote, video and block nodes carry the block's markup as it came (`raw`);
 * the server writes it back unchanged while the node is unchanged, so the client never has to
 * clear it. Cards are plain DOM node views; clicking **Edit** (or Enter on a selected card or
 * chip) calls the bridge's `onEdit`, and Editor.js opens the dialogs (ElementDialogs.js, a lazy
 * chunk). The bridge also holds the shortcode and block lists from the server, so cards can
 * name their source once those arrive.
 */
import { InputRule, Node, PasteRule } from '@tiptap/core';
import { NodeSelection, TextSelection } from '@tiptap/pm/state';
import { __, _n, sprintf } from '@wordpress/i18n';

/** Node types edited in a dialog. */
export const DIALOG_ELEMENTS = [
	'shortcode',
	'shortcodeInline',
	'gallery',
	'video',
	'wpBlock',
];

/** A shortcode's name, as WordPress allows it. */
const TAG = `[^\\s\\[\\]\\/<>&="']+`;

/** Attribute text of a shortcode: quoted values may hold `]`. */
const ATTRS = `(?:[^\\]\\["']|"[^"]*"|'[^']*')*`;

/** A whole shortcode at the end of typed text (the input rule). */
const TYPED = new RegExp( `\\[(${ TAG })(${ ATTRS })\\]$` );

/** Shortcodes anywhere in text (the paste rule); escaped `[[…]]` are skipped. */
const IN_TEXT = new RegExp( `(\\[?)\\[(${ TAG })(${ ATTRS })\\](\\]?)`, 'g' );

/**
 * The shared state between the editor's nodes and the screen: the server's lists and what to
 * do when someone edits an element.
 *
 * @return {Object} Bridge.
 */
export function createElementsBridge() {
	const listeners = new Set();
	const bridge = {
		/** @type {Map<string, Object>} Offered shortcodes by tag. */
		shortcodes: new Map(),
		/** @type {Map<string, Object>} Block types by name. */
		blocks: new Map(),
		/** `( {pos, node} ) => void`: open the element's dialog. */
		onEdit: null,
		/** Whether new chips may be made (editable and not suggesting). */
		canTransform: () => true,
		setCatalog( { shortcodes, blocks } = {} ) {
			if ( Array.isArray( shortcodes ) ) {
				bridge.shortcodes = new Map(
					shortcodes
						.filter( ( item ) => item && item.tag )
						.map( ( item ) => [ item.tag, item ] )
				);
			}
			if ( Array.isArray( blocks ) ) {
				bridge.blocks = new Map(
					blocks
						.filter( ( item ) => item && item.name )
						.map( ( item ) => [ item.name, item ] )
				);
			}
			bridge.refresh();
		},
		isKnownTag: ( tag ) => bridge.shortcodes.has( tag ),
		subscribe( listener ) {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
		refresh() {
			listeners.forEach( ( listener ) => listener() );
		},
	};
	return bridge;
}

// Shortcode text.

/**
 * The attributes of a shortcode, as WordPress's shortcode_parse_atts() reads them, in order.
 * Positional values have an empty name.
 *
 * @param {string} text Attribute text.
 * @return {{name: string, value: string}[]} Attributes.
 */
export function parseShortcodeAttrs( text ) {
	const pattern =
		/([\w-]+)\s*=\s*"([^"]*)"(?:\s|$)|([\w-]+)\s*=\s*'([^']*)'(?:\s|$)|([\w-]+)\s*=\s*([^\s'"]+)(?:\s|$)|"([^"]*)"(?:\s|$)|'([^']*)'(?:\s|$)|(\S+)(?:\s|$)/g;
	const source = String( text || '' ).replace( /[\u00a0\u200b]/g, ' ' );
	const out = [];
	let match;
	while ( ( match = pattern.exec( source ) ) ) {
		if ( match[ 1 ] ) {
			out.push( { name: match[ 1 ], value: match[ 2 ] } );
		} else if ( match[ 3 ] ) {
			out.push( { name: match[ 3 ], value: match[ 4 ] } );
		} else if ( match[ 5 ] ) {
			out.push( { name: match[ 5 ], value: match[ 6 ] } );
		} else {
			const value = [ match[ 7 ], match[ 8 ], match[ 9 ] ].find(
				( item ) => item !== undefined
			);
			out.push( { name: '', value } );
		}
	}
	return out;
}

/**
 * A shortcode's parts, or null when the text isn't one shortcode.
 *
 * @param {string} text `[tag a="1"]` or `[tag]content[/tag]`.
 * @return {{tag: string, attrs: Object[], content: string|null, selfClosing: boolean}|null} Parts.
 */
export function parseShortcode( text ) {
	const value = String( text || '' ).trim();
	const match = new RegExp(
		`^\\[(${ TAG })(${ ATTRS }?)(\\/?)\\]([\\s\\S]*)$`
	).exec( value );
	if ( ! match ) {
		return null;
	}
	const [ , tag, attrText, slash, rest ] = match;
	let content = null;
	if ( rest ) {
		const close = `[/${ tag }]`;
		if ( slash || ! rest.endsWith( close ) ) {
			return null;
		}
		content = rest.slice( 0, -close.length );
	}
	return {
		tag,
		attrs: parseShortcodeAttrs( attrText ),
		content,
		selfClosing: slash === '/',
	};
}

/**
 * One attribute value, quoted so it reads back the same.
 *
 * @param {string} value Value.
 * @return {string} Quoted value.
 */
function quote( value ) {
	const text = String( value ?? '' );
	if ( ! text.includes( '"' ) ) {
		return `"${ text }"`;
	}
	return text.includes( "'" )
		? `"${ text.replace( /"/g, '&quot;' ) }"`
		: `'${ text }'`;
}

/**
 * The text of a shortcode from its parts.
 *
 * @param {Object}   parts               From parseShortcode() or the form.
 * @param {string}   parts.tag           Name.
 * @param {Object[]} [parts.attrs]       `[{name, value}]`.
 * @param {?string}  [parts.content]     Content between the tags (null: none).
 * @param {boolean}  [parts.selfClosing] Written `[tag /]`.
 * @return {string} Shortcode.
 */
export function buildShortcode( {
	tag,
	attrs = [],
	content = null,
	selfClosing = false,
} ) {
	const parts = attrs
		.filter( ( attr ) => attr.name || String( attr.value ?? '' ) !== '' )
		.map( ( { name, value } ) => {
			const text = String( value ?? '' );
			if ( ! name ) {
				return /^[^\s"'[\]]+$/.test( text ) ? text : quote( text );
			}
			return `${ name }=${ quote( text ) }`;
		} );
	const open = `[${ tag }${ parts.length ? ` ${ parts.join( ' ' ) }` : '' }${
		selfClosing && content === null ? ' /' : ''
	}]`;
	return content === null || content === undefined
		? open
		: `${ open }${ content }[/${ tag }]`;
}

/**
 * Why a shortcode can't be saved, or '' when it can.
 *
 * @param {string} text Shortcode text.
 * @return {string} Reason.
 */
export function shortcodeProblem( text ) {
	const value = String( text || '' ).trim();
	if ( ! value ) {
		return __(
			'Type a shortcode, like [gallery ids="1,2"].',
			'editorialorbit'
		);
	}
	const parts = parseShortcode( value );
	if ( ! parts ) {
		return __(
			'A shortcode starts with [name and ends with ]. Content between tags ends with [/name].',
			'editorialorbit'
		);
	}
	if (
		parts.attrs.some(
			( attr ) => /[[\]]/.test( attr.value ) || /[^\w-]/.test( attr.name )
		)
	) {
		return __(
			'Attribute names use letters, numbers, - and _. Values can’t contain [ or ].',
			'editorialorbit'
		);
	}
	if ( value.includes( '<!--' ) || value.includes( '-->' ) ) {
		return __( 'A shortcode can’t contain <!-- or -->.', 'editorialorbit' );
	}
	return '';
}

/**
 * Registered shortcodes in plain text, for the paste rule.
 *
 * @param {string}   text    Text.
 * @param {Function} isKnown `( tag ) => boolean`.
 * @return {{index: number, text: string}[]} Matches.
 */
export function findShortcodes( text, isKnown ) {
	const found = [];
	for ( const match of String( text || '' ).matchAll( IN_TEXT ) ) {
		if ( match[ 1 ] === '[' && match[ 4 ] === ']' ) {
			continue; // [[escaped]]
		}
		if ( ! isKnown( match[ 2 ] ) ) {
			continue;
		}
		const offset = match[ 1 ].length;
		found.push( {
			index: match.index + offset,
			text: match[ 0 ].slice(
				offset,
				match[ 0 ].length - match[ 4 ].length
			),
		} );
	}
	return found;
}

// Block markup.

const DELIMITER =
	/^<!--\s+wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+(\{[\s\S]*?\}\s+)?(\/)?-->/;

/**
 * A block's name, attributes and whether it's void, from its markup.
 *
 * @param {string} raw Block markup.
 * @return {{name: string, attrs: Object|null, isVoid: boolean}|null} Parts.
 */
export function blockParts( raw ) {
	const match = DELIMITER.exec( String( raw || '' ) );
	if ( ! match ) {
		return null;
	}
	let attrs = {};
	if ( match[ 3 ] ) {
		try {
			attrs = JSON.parse( match[ 3 ].trim() );
		} catch {
			attrs = null;
		}
	}
	return {
		name: `${ match[ 1 ] || 'core/' }${ match[ 2 ] }`,
		attrs,
		isVoid: match[ 4 ] === '/',
	};
}

/**
 * Block attributes as JSON, escaped like WordPress's serialize_block_attributes().
 *
 * @param {Object} attrs Attributes.
 * @return {string} JSON.
 */
export function serializeBlockAttrs( attrs ) {
	return JSON.stringify( attrs )
		.replace( /--/g, '\\u002d\\u002d' )
		.replace( /</g, '\\u003c' )
		.replace( />/g, '\\u003e' )
		.replace( /&/g, '\\u0026' )
		.replace( /\\"/g, '\\u0022' );
}

/**
 * The block's markup with new attributes in its opening delimiter (the rest kept as it is).
 *
 * @param {string} raw   Block markup.
 * @param {Object} attrs New attributes.
 * @return {string} Markup.
 */
export function withBlockAttrs( raw, attrs ) {
	const text = String( raw || '' );
	const match = DELIMITER.exec( text );
	if ( ! match ) {
		return text;
	}
	const json = Object.keys( attrs || {} ).length
		? `${ serializeBlockAttrs( attrs ) } `
		: '';
	const open = `<!-- wp:${ match[ 1 ] || '' }${ match[ 2 ] } ${ json }${
		match[ 4 ] ? '/' : ''
	}-->`;
	return open + text.slice( match[ 0 ].length );
}

/**
 * Whether block attributes can be edited as a simple form (scalar values only).
 *
 * @param {Object|null} attrs Attributes.
 * @return {boolean} Simple.
 */
export function isSimpleAttrs( attrs ) {
	return (
		!! attrs &&
		typeof attrs === 'object' &&
		! Array.isArray( attrs ) &&
		Object.values( attrs ).every(
			( value ) =>
				value === null ||
				[ 'string', 'number', 'boolean' ].includes( typeof value )
		)
	);
}

/**
 * `acme/image-carousel` → "Image carousel".
 *
 * @param {string} name Block or shortcode name.
 * @return {string} Words.
 */
export function humanize( name ) {
	const words = String( name || '' )
		.replace( /^.*\//, '' )
		.replace( /[\s_-]+/g, ' ' )
		.trim()
		.toLowerCase();
	return words ? words[ 0 ].toUpperCase() + words.slice( 1 ) : String( name );
}

/**
 * Where something comes from, for people: "from Acme Sliders", "from your theme (Lumen)".
 *
 * @param {Object|undefined} source `{type, slug, name}`.
 * @return {string} Text ('' when unknown).
 */
export function sourceText( source ) {
	if ( ! source || ! source.type || source.type === 'other' ) {
		return source?.name
			? /* translators: %s: plugin or theme name. */ sprintf(
					__( 'from %s', 'editorialorbit' ),
					source.name
			  )
			: '';
	}
	if ( source.type === 'theme' ) {
		return sprintf(
			/* translators: %s: theme name. */
			__( 'from your theme (%s)', 'editorialorbit' ),
			source.name
		);
	}
	if ( source.type === 'wordpress' ) {
		return __( 'from WordPress', 'editorialorbit' );
	}
	return sprintf(
		/* translators: %s: plugin name. */
		__( 'from %s', 'editorialorbit' ),
		source.name
	);
}

/**
 * What a card or chip says: its title, a line about it, and details.
 *
 * @param {Object} node   ProseMirror node (or JSON `{type, attrs}`).
 * @param {Object} bridge Bridge.
 * @return {{title: string, meta: string, detail: string}} Text.
 */
export function describeElement( node, bridge ) {
	const type = node.type?.name || node.type;
	const attrs = node.attrs || {};
	if ( type === 'shortcode' || type === 'shortcodeInline' ) {
		const parts = parseShortcode( attrs.text );
		const tag = parts?.tag || '';
		const known = bridge?.shortcodes?.get( tag );
		const from = sourceText( known?.source );
		return {
			title:
				known?.label ||
				humanize( tag ) ||
				__( 'Shortcode', 'editorialorbit' ),
			meta: from
				? sprintf(
						/* translators: %s: "from Contact Form 7". */
						__( 'Shortcode · %s', 'editorialorbit' ),
						from
				  )
				: __( 'Shortcode', 'editorialorbit' ),
			detail: String( attrs.text || '' ),
		};
	}
	if ( type === 'gallery' ) {
		const count = Array.isArray( attrs.images ) ? attrs.images.length : 0;
		const columns = attrs.columns
			? sprintf(
					/* translators: %d: number of columns. */
					_n(
						'%d column',
						'%d columns',
						attrs.columns,
						'editorialorbit'
					),
					attrs.columns
			  )
			: __( 'Automatic columns', 'editorialorbit' );
		return {
			title: __( 'Gallery', 'editorialorbit' ),
			meta: `${ sprintf(
				/* translators: %d: number of images. */
				_n( '%d image', '%d images', count, 'editorialorbit' ),
				count
			) } · ${ columns }`,
			detail: String( attrs.caption || '' ),
		};
	}
	if ( type === 'video' ) {
		const file = String( attrs.src || '' )
			.split( /[?#]/ )[ 0 ]
			.split( '/' )
			.pop();
		return {
			title: __( 'Video', 'editorialorbit' ),
			meta: file || '',
			detail: String( attrs.caption || '' ),
		};
	}
	if ( type === 'wpBlock' ) {
		const name = String(
			attrs.name || blockParts( attrs.raw )?.name || ''
		);
		const known = bridge?.blocks?.get( name );
		const from = sourceText( known?.source );
		const parts = blockParts( attrs.raw );
		const details = isSimpleAttrs( parts?.attrs )
			? Object.entries( parts.attrs )
					.slice( 0, 3 )
					.map( ( [ key, value ] ) => `${ key }: ${ value }` )
					.join( ' · ' )
			: '';
		return {
			title: known?.title || humanize( name ),
			meta: from
				? sprintf(
						/* translators: %s: "from Acme Sliders". */
						__( 'Block · %s', 'editorialorbit' ),
						from
				  )
				: __( 'Block', 'editorialorbit' ),
			detail: details,
		};
	}
	return { title: type, meta: '', detail: '' };
}

// Node views.

/**
 * An element with text and optional class and attributes.
 *
 * @param {Document} doc       Document.
 * @param {string}   tag       Tag.
 * @param {string}   className Class.
 * @param {string}   [text]    Text.
 * @return {HTMLElement} Element.
 */
function el( doc, tag, className, text ) {
	const node = doc.createElement( tag );
	if ( className ) {
		node.className = className;
	}
	if ( text !== undefined ) {
		node.textContent = text;
	}
	return node;
}

// Each card's tile (R869 IconTile classes, the same icons and tints as "Add a
// block"): Lucide outlines (ISC), drawn here because node views are plain DOM.
const TILES = {
	gallery: [
		'sky',
		[
			[ 'rect', { width: 18, height: 18, x: 3, y: 3, rx: 2 } ],
			[ 'circle', { cx: 9, cy: 9, r: 2 } ],
			[ 'path', { d: 'm21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21' } ],
		],
	],
	video: [
		'pink',
		[
			[
				'path',
				{
					d: 'm16 13 5.223 3.482a.5.5 0 0 0 .777-.416V7.87a.5.5 0 0 0-.752-.432L16 10.5',
				},
			],
			[ 'rect', { width: 14, height: 12, x: 2, y: 6, rx: 2 } ],
		],
	],
	shortcode: [
		'teal',
		[
			[ 'path', { d: 'm16 18 6-6-6-6' } ],
			[ 'path', { d: 'm8 6-6 6 6 6' } ],
		],
	],
	wpBlock: [
		'lilac',
		[
			[ 'rect', { width: 7, height: 7, x: 14, y: 3, rx: 1 } ],
			[
				'path',
				{
					d: 'M10 21V8a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1v12a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-5a1 1 0 0 0-1-1H3',
				},
			],
		],
	],
};

/**
 * A card's decorative tile.
 *
 * @param {Document} doc  Document.
 * @param {string}   type Node type.
 * @return {HTMLElement} The tile.
 */
function tile( doc, type ) {
	const [ tint, shapes ] = TILES[ type ] || TILES.wpBlock;
	const span = el(
		doc,
		'span',
		`eo-el__icon eo-icon-tile eo-icon-tile--md eo-icon-tile--${ tint }`
	);
	span.setAttribute( 'aria-hidden', 'true' );
	const ns = 'http://www.w3.org/2000/svg';
	const svg = doc.createElementNS( ns, 'svg' );
	Object.entries( {
		width: 17,
		height: 17,
		viewBox: '0 0 24 24',
		fill: 'none',
		stroke: 'currentColor',
		'stroke-width': 1.75,
		'stroke-linecap': 'round',
		'stroke-linejoin': 'round',
		focusable: 'false',
	} ).forEach( ( [ name, value ] ) =>
		svg.setAttribute( name, String( value ) )
	);
	shapes.forEach( ( [ tag, attrs ] ) => {
		const shape = doc.createElementNS( ns, tag );
		Object.entries( attrs ).forEach( ( [ name, value ] ) =>
			shape.setAttribute( name, String( value ) )
		);
		svg.append( shape );
	} );
	span.append( svg );
	return span;
}

/**
 * Draw a card: an icon, title, meta line, a body (thumbnails…), details and an Edit button.
 *
 * @param {HTMLElement} dom      The card.
 * @param {Object}      node     Node.
 * @param {Object}      bridge   Bridge.
 * @param {Function}    edit     Open the dialog.
 * @param {boolean}     editable Whether the editor is editable.
 */
function drawCard( dom, node, bridge, edit, editable ) {
	const doc = dom.ownerDocument;
	const { title, meta, detail } = describeElement( node, bridge );
	const type = node.type.name;
	dom.replaceChildren();
	dom.setAttribute( 'aria-label', meta ? `${ title }, ${ meta }` : title );

	const head = el( doc, 'div', 'eo-el__head' );
	const icon = tile( doc, type );
	const text = el( doc, 'div', 'eo-el__text' );
	text.append(
		el( doc, 'span', 'eo-el__title', title ),
		el( doc, 'span', 'eo-el__meta', meta )
	);
	head.append( icon, text );
	if ( editable && bridge?.onEdit ) {
		const button = el(
			doc,
			'button',
			'eo-el__edit',
			__( 'Edit', 'editorialorbit' )
		);
		button.type = 'button';
		button.setAttribute(
			'aria-label',
			sprintf(
				/* translators: %s: element name, e.g. Gallery. */
				__( 'Edit %s', 'editorialorbit' ),
				title
			)
		);
		button.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			edit();
		} );
		head.append( button );
	}
	dom.append( head );

	if ( type === 'gallery' ) {
		const images = Array.isArray( node.attrs.images )
			? node.attrs.images
			: [];
		const grid = el( doc, 'div', 'eo-el__thumbs' );
		images.slice( 0, 8 ).forEach( ( image ) => {
			if ( /^https?:\/\//i.test( String( image?.src || '' ) ) ) {
				const img = el( doc, 'img', 'eo-el__thumb' );
				img.src = image.src;
				img.alt = String( image.alt || '' );
				img.loading = 'lazy';
				grid.append( img );
			}
		} );
		if ( images.length > 8 ) {
			grid.append(
				el( doc, 'span', 'eo-el__more', `+${ images.length - 8 }` )
			);
		}
		dom.append( grid );
	}
	if (
		type === 'video' &&
		/^https?:\/\//i.test( String( node.attrs.poster || '' ) )
	) {
		const img = el( doc, 'img', 'eo-el__poster' );
		img.src = node.attrs.poster;
		img.alt = '';
		dom.append( img );
	}
	if ( detail ) {
		const code = type === 'shortcode' || type === 'wpBlock';
		const line = el(
			doc,
			code ? 'code' : 'p',
			'eo-el__detail',
			detail.length > 240 ? `${ detail.slice( 0, 239 ) }…` : detail
		);
		if ( detail.length > 240 ) {
			line.title = detail;
		}
		dom.append( line );
	}
}

/**
 * A card node view for a block element.
 *
 * @param {Object} bridge Bridge.
 * @return {Function} Node view factory.
 */
function cardView( bridge ) {
	return ( { node, getPos, editor } ) => {
		const dom = document.createElement( 'div' );
		dom.className = `eo-el eo-el--${ node.type.name }`;
		dom.contentEditable = 'false';
		dom.setAttribute( 'role', 'group' );
		dom.setAttribute( 'data-eo-element', node.type.name );
		let current = node;
		const draw = () =>
			drawCard(
				dom,
				current,
				bridge,
				() => bridge?.onEdit?.( { pos: getPos(), node: current } ),
				editor.isEditable
			);
		draw();
		const off = bridge?.subscribe?.( draw );
		return {
			dom,
			update( next ) {
				if ( next.type !== current.type ) {
					return false;
				}
				current = next;
				draw();
				return true;
			},
			selectNode: () => dom.classList.add( 'is-selected' ),
			deselectNode: () => dom.classList.remove( 'is-selected' ),
			stopEvent: ( event ) =>
				Boolean( event.target?.closest?.( 'button' ) ),
			ignoreMutation: () => true,
			destroy: () => off?.(),
		};
	};
}

/**
 * The chip of a shortcode in text.
 *
 * @param {Object} bridge Bridge.
 * @return {Function} Node view factory.
 */
function chipView( bridge ) {
	return ( { node, getPos, editor } ) => {
		const dom = document.createElement( 'span' );
		dom.className = 'eo-chip';
		dom.contentEditable = 'false';
		dom.setAttribute( 'data-eo-element', 'shortcodeInline' );
		let current = node;
		const draw = () => {
			const parts = parseShortcode( current.attrs.text );
			const { title, meta } = describeElement( current, bridge );
			dom.replaceChildren(
				el(
					dom.ownerDocument,
					'span',
					'eo-chip__tag',
					parts?.tag || title
				)
			);
			const rest = parts
				? parts.attrs
						.map( ( attr ) =>
							attr.name
								? `${ attr.name }=${ attr.value }`
								: attr.value
						)
						.join( ' ' )
				: '';
			if ( rest ) {
				dom.append(
					el(
						dom.ownerDocument,
						'span',
						'eo-chip__attrs',
						rest.length > 48 ? `${ rest.slice( 0, 47 ) }…` : rest
					)
				);
			}
			dom.title = String( current.attrs.text || '' );
			dom.setAttribute(
				'aria-label',
				`${ title }, ${ meta }: ${ current.attrs.text || '' }`
			);
		};
		draw();
		const off = bridge?.subscribe?.( draw );
		dom.addEventListener( 'click', ( event ) => {
			if ( ! editor.isEditable || ! bridge?.onEdit ) {
				return;
			}
			event.preventDefault();
			bridge.onEdit( { pos: getPos(), node: current } );
		} );
		return {
			dom,
			update( next ) {
				if ( next.type !== current.type ) {
					return false;
				}
				current = next;
				draw();
				return true;
			},
			selectNode: () => dom.classList.add( 'is-selected' ),
			deselectNode: () => dom.classList.remove( 'is-selected' ),
			ignoreMutation: () => true,
			destroy: () => off?.(),
		};
	};
}

/**
 * Attributes kept in the clipboard HTML (`data-eo-attrs`), so copy and paste inside the editor
 * keeps an element whole.
 *
 * @param {string} type Node type.
 * @param {string} tag  Tag for the clipboard element.
 * @return {Object} parseHTML and renderHTML.
 */
function clipboard( type, tag = 'div' ) {
	return {
		parseHTML() {
			return [
				{
					tag: `${ tag }[data-eo-element="${ type }"]`,
					getAttrs: ( element ) => {
						try {
							const attrs = JSON.parse(
								element.getAttribute( 'data-eo-attrs' ) || '{}'
							);
							return attrs && typeof attrs === 'object'
								? attrs
								: false;
						} catch {
							return false;
						}
					},
				},
			];
		},
		renderHTML( { node } ) {
			return [
				tag,
				{
					'data-eo-element': type,
					'data-eo-attrs': JSON.stringify( node.attrs ),
				},
				type === 'shortcode' || type === 'shortcodeInline'
					? String( node.attrs.text || '' )
					: '',
			];
		},
	};
}

/**
 * Attributes with null defaults.
 * @param {...any} names
 */
const nullAttrs = ( ...names ) =>
	Object.fromEntries( names.map( ( name ) => [ name, { default: null } ] ) );

export const Shortcode = Node.create( {
	name: 'shortcode',
	group: 'block',
	atom: true,
	selectable: true,
	draggable: true,
	addOptions: () => ( { bridge: null } ),
	addAttributes: () => nullAttrs( 'text' ),
	...clipboard( 'shortcode' ),
	addNodeView() {
		return cardView( this.options.bridge );
	},
} );

export const ShortcodeInline = Node.create( {
	name: 'shortcodeInline',
	group: 'inline',
	inline: true,
	atom: true,
	selectable: true,
	addOptions: () => ( { bridge: null } ),
	addAttributes: () => nullAttrs( 'text' ),
	...clipboard( 'shortcodeInline', 'span' ),
	renderText: ( { node } ) => String( node.attrs.text || '' ),
	addNodeView() {
		return chipView( this.options.bridge );
	},
	addInputRules() {
		const bridge = this.options.bridge;
		const type = this.type;
		return [
			new InputRule( {
				find: TYPED,
				handler: ( { state, range, match } ) => {
					const $from = state.doc.resolve( range.from );
					if (
						! bridge?.canTransform() ||
						! bridge.isKnownTag( match[ 1 ] ) ||
						$from.parent.type.spec.code ||
						state.storedMarks?.length ||
						$from.marks().length
					) {
						return null;
					}
					state.tr.replaceWith(
						range.from,
						range.to,
						type.create( { text: match[ 0 ] } )
					);
				},
			} ),
		];
	},
	addPasteRules() {
		const bridge = this.options.bridge;
		const type = this.type;
		return [
			new PasteRule( {
				find: ( text ) =>
					bridge?.canTransform()
						? findShortcodes( text, ( tag ) =>
								bridge.isKnownTag( tag )
						  )
						: [],
				handler: ( { state, range, match } ) => {
					state.tr.replaceWith(
						range.from,
						range.to,
						type.create( { text: match[ 0 ] } )
					);
				},
			} ),
		];
	},
} );

export const Gallery = Node.create( {
	name: 'gallery',
	group: 'block',
	atom: true,
	selectable: true,
	draggable: true,
	addOptions: () => ( { bridge: null } ),
	addAttributes: () => ( {
		images: { default: [] },
		...nullAttrs(
			'columns',
			'caption',
			'align',
			'className',
			'imageCrop',
			'raw'
		),
		linkTo: { default: 'none' },
	} ),
	...clipboard( 'gallery' ),
	addNodeView() {
		return cardView( this.options.bridge );
	},
} );

export const Video = Node.create( {
	name: 'video',
	group: 'block',
	atom: true,
	selectable: true,
	draggable: true,
	addOptions: () => ( { bridge: null } ),
	addAttributes: () =>
		nullAttrs(
			'src',
			'id',
			'caption',
			'poster',
			'autoplay',
			'loop',
			'muted',
			'controls',
			'playsInline',
			'preload',
			'raw'
		),
	...clipboard( 'video' ),
	addNodeView() {
		return cardView( this.options.bridge );
	},
} );

export const WpBlock = Node.create( {
	name: 'wpBlock',
	group: 'block',
	atom: true,
	selectable: true,
	draggable: true,
	addOptions: () => ( { bridge: null } ),
	addAttributes: () => nullAttrs( 'name', 'raw' ),
	...clipboard( 'wpBlock' ),
	addNodeView() {
		return cardView( this.options.bridge );
	},
} );

export const PullquoteText = Node.create( {
	name: 'pullquoteText',
	group: 'pullquotePart',
	content: 'inline*',
	parseHTML: () => [ { tag: 'p', context: 'pullquote/' } ],
	renderHTML: () => [
		'p',
		{
			class: 'eo-pullquote__text',
			'data-placeholder': __( 'Pull quote', 'editorialorbit' ),
		},
		0,
	],
} );

export const PullquoteCitation = Node.create( {
	name: 'pullquoteCitation',
	group: 'pullquotePart',
	content: 'inline*',
	parseHTML: () => [ { tag: 'cite', context: 'pullquote/' } ],
	renderHTML: () => [
		'cite',
		{
			class: 'eo-pullquote__cite',
			'data-placeholder': __(
				'Who said it (optional)',
				'editorialorbit'
			),
		},
		0,
	],
} );

export const Pullquote = Node.create( {
	name: 'pullquote',
	// Its Enter runs before the core keymap's split.
	priority: 1000,
	group: 'block',
	content: 'pullquoteText pullquoteCitation',
	defining: true,
	isolating: true,
	addAttributes: () => ( { raw: { default: null, rendered: false } } ),
	parseHTML: () => [ { tag: 'figure[data-eo-element="pullquote"]' } ],
	renderHTML: () => [
		'figure',
		{
			'data-eo-element': 'pullquote',
			class: 'eo-pullquote',
			'aria-label': __( 'Pull quote', 'editorialorbit' ),
		},
		[ 'blockquote', 0 ],
	],
	addKeyboardShortcuts() {
		return {
			// Enter in the quote goes to the citation; in the citation, to a new paragraph.
			Enter: ( { editor } ) => {
				const { $from, empty } = editor.state.selection;
				if ( ! empty ) {
					return false;
				}
				const parent = $from.parent.type.name;
				if ( parent === 'pullquoteText' ) {
					const at = $from.after() + 1;
					editor.view.dispatch(
						editor.state.tr.setSelection(
							TextSelection.create( editor.state.doc, at )
						)
					);
					return true;
				}
				if ( parent === 'pullquoteCitation' ) {
					const after = $from.after( $from.depth - 1 );
					return editor
						.chain()
						.insertContentAt( after, { type: 'paragraph' } )
						.setTextSelection( after + 1 )
						.run();
				}
				return false;
			},
		};
	},
} );

/**
 * Insert a pull quote and put the caret in its text. An empty paragraph at the caret is
 * replaced; otherwise the quote goes after the block the caret is in (or the selected block).
 *
 * @param {Object} editor Tiptap editor.
 * @return {boolean} Inserted.
 */
export function insertPullquote( editor ) {
	const { selection } = editor.state;
	const { $from } = selection;
	const node = {
		type: 'pullquote',
		content: [ { type: 'pullquoteText' }, { type: 'pullquoteCitation' } ],
	};
	let range;
	if ( selection.node ) {
		range = { from: selection.to, to: selection.to };
	} else if (
		$from.depth >= 1 &&
		$from.parent.type.name === 'paragraph' &&
		$from.parent.content.size === 0
	) {
		range = {
			from: $from.before( $from.depth ),
			to: $from.after( $from.depth ),
		};
	} else {
		const after = $from.depth >= 1 ? $from.after( 1 ) : selection.to;
		range = { from: after, to: after };
	}
	return editor
		.chain()
		.focus()
		.insertContentAt( range, node )
		.setTextSelection( range.from + 2 )
		.run();
}

/**
 * The element at a position when a dialog element is selected, for Enter.
 *
 * @param {Object} state Editor state.
 * @return {{pos: number, node: Object}|null} Selected element.
 */
export function selectedElement( state ) {
	const { selection } = state;
	if (
		selection instanceof NodeSelection &&
		DIALOG_ELEMENTS.includes( selection.node.type.name )
	) {
		return { pos: selection.from, node: selection.node };
	}
	return null;
}

/**
 * The element nodes, configured with the bridge.
 *
 * @param {Object} [bridge] Bridge (createElementsBridge()).
 * @return {Array} Extensions.
 */
export function elementExtensions( bridge = null ) {
	return [
		Shortcode.configure( { bridge } ),
		ShortcodeInline.configure( { bridge } ),
		Gallery.configure( { bridge } ),
		Video.configure( { bridge } ),
		WpBlock.configure( { bridge } ),
		Pullquote,
		PullquoteText,
		PullquoteCitation,
	];
}
