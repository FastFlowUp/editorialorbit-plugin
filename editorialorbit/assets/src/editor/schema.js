/**
 * The editor's document schema on the client: the same nodes, marks and attributes as
 * `Modules/Workflows/Editor/DocSchema::defaults()` (R107, data-model.md `eorb_contents.doc`).
 * The Tiptap extensions in extensions.js use exactly these names, and every save is checked
 * here first, so the server's `400 eorb_invalid_doc` is a last line, not the first
 * (TC-WF-024h). Keep both lists in step: an extension that adds a node also adds it here, to
 * DocSchema and to the block sync.
 */

/** Largest doc accepted, in bytes of JSON (EO-WF-024: ≤ 2 MB, DocSchema::MAX_BYTES). */
export const MAX_DOC_BYTES = 2097152;

/** Deepest nesting accepted (DocSchema::MAX_DEPTH). */
export const MAX_DEPTH = 40;

const STRING = [ 'string', 'null' ];
const INTEGER = [ 'integer', 'null' ];
const INT_LIST = [ 'int_list', 'null' ];
const BOOLEAN = [ 'boolean', 'null' ];
const LONG = [ 'long_string', 'null' ];
const OBJ_LIST = [ 'object_list', 'null' ];

/** Most items in an `object_list` attribute and keys per item (DocSchema). */
const MAX_ITEMS = 500;
const MAX_ITEM_KEYS = 20;

const CELL = {
	group: 'tableCell',
	content: 'block',
	attrs: { colspan: INTEGER, rowspan: INTEGER, colwidth: INT_LIST },
};

/**
 * Nodes: `{group, content, attrs}` like DocSchema (content = the group children belong to,
 * null = no children, 'text' = text only).
 */
export const DOC_SCHEMA = {
	nodes: {
		doc: { group: 'doc', content: 'block', attrs: {} },
		// `wpAttrs` (R947): a styled block's attributes, written back by the block sync.
		paragraph: {
			group: 'block',
			content: 'inline',
			attrs: { wpAttrs: STRING },
		},
		heading: {
			group: 'block',
			content: 'inline',
			attrs: { level: INTEGER, wpAttrs: STRING },
		},
		bulletList: { group: 'block', content: 'listItem', attrs: {} },
		orderedList: {
			group: 'block',
			content: 'listItem',
			attrs: { start: INTEGER, type: STRING },
		},
		listItem: { group: 'listItem', content: 'block', attrs: {} },
		blockquote: { group: 'block', content: 'block', attrs: {} },
		codeBlock: {
			group: 'block',
			content: 'text',
			attrs: { language: STRING },
		},
		horizontalRule: { group: 'block', content: null, attrs: {} },
		image: {
			group: 'block',
			content: null,
			attrs: {
				src: STRING,
				alt: STRING,
				title: STRING,
				id: INTEGER,
				caption: STRING,
				width: INTEGER,
				height: INTEGER,
			},
		},
		table: { group: 'block', content: 'tableRow', attrs: {} },
		tableRow: { group: 'tableRow', content: 'tableCell', attrs: {} },
		tableCell: CELL,
		tableHeader: CELL,
		embed: {
			group: 'block',
			content: null,
			attrs: {
				url: STRING,
				provider: STRING,
				type: STRING,
				caption: STRING,
			},
		},
		htmlBlock: { group: 'block', content: null, attrs: { html: STRING } },
		// M9-T02 (EO-WF-047, EO-WF-048, R895–R897): shortcodes, gallery, pullquote, video
		// and any other block, each keeping its markup as it came in `raw`.
		shortcode: { group: 'block', content: null, attrs: { text: STRING } },
		shortcodeInline: {
			group: 'inline',
			content: null,
			attrs: { text: STRING },
		},
		gallery: {
			group: 'block',
			content: null,
			attrs: {
				images: OBJ_LIST,
				columns: INTEGER,
				linkTo: STRING,
				caption: STRING,
				align: STRING,
				className: STRING,
				imageCrop: BOOLEAN,
				raw: LONG,
			},
		},
		pullquote: {
			group: 'block',
			content: 'pullquotePart',
			attrs: { raw: LONG },
		},
		pullquoteText: { group: 'pullquotePart', content: 'inline', attrs: {} },
		pullquoteCitation: {
			group: 'pullquotePart',
			content: 'inline',
			attrs: {},
		},
		video: {
			group: 'block',
			content: null,
			attrs: {
				src: STRING,
				id: INTEGER,
				caption: STRING,
				poster: STRING,
				autoplay: BOOLEAN,
				loop: BOOLEAN,
				muted: BOOLEAN,
				controls: BOOLEAN,
				playsInline: BOOLEAN,
				preload: STRING,
				raw: LONG,
			},
		},
		wpBlock: {
			group: 'block',
			content: null,
			attrs: { name: STRING, raw: LONG },
		},
		text: { group: 'inline', content: null, attrs: {} },
		hardBreak: { group: 'inline', content: null, attrs: {} },
	},
	marks: {
		bold: { attrs: {} },
		italic: { attrs: {} },
		strike: { attrs: {} },
		underline: { attrs: {} },
		code: { attrs: {} },
		subscript: { attrs: {} },
		superscript: { attrs: {} },
		link: {
			attrs: { href: STRING, target: STRING, rel: STRING, class: STRING },
		},
		eoComment: { attrs: { mark_id: STRING } },
		eoInsertion: {
			attrs: { mark_id: STRING, user_id: INTEGER, at: STRING },
		},
		eoDeletion: {
			attrs: { mark_id: STRING, user_id: INTEGER, at: STRING },
		},
		eoAi: { attrs: { pid: STRING } },
	},
};

/** An empty doc, as Tiptap starts and DocSchema::empty_doc() stores. */
export function emptyDoc() {
	return { type: 'doc', content: [ { type: 'paragraph' } ] };
}

/**
 * The size of a doc as the server measures it: bytes of its JSON in UTF-8.
 *
 * @param {Object} doc Doc.
 * @return {number} Bytes.
 */
export function docBytes( doc ) {
	const json = JSON.stringify( doc ) || '';
	if ( typeof TextEncoder !== 'undefined' ) {
		return new TextEncoder().encode( json ).length;
	}
	// Fallback: count UTF-8 bytes by hand.
	let bytes = 0;
	for ( let index = 0; index < json.length; index++ ) {
		const code = json.charCodeAt( index );
		if ( code < 0x80 ) {
			bytes += 1;
		} else if ( code < 0x800 ) {
			bytes += 2;
		} else if ( code >= 0xd800 && code <= 0xdbff ) {
			bytes += 4;
			index++;
		} else {
			bytes += 3;
		}
	}
	return bytes;
}

const isObject = ( value ) =>
	value !== null && typeof value === 'object' && ! Array.isArray( value );

/**
 * A list of flat objects (a gallery's images), like DocSchema's `object_list`.
 *
 * @param {any} value Value.
 * @return {boolean} Matches.
 */
function isObjectList( value ) {
	return (
		Array.isArray( value ) &&
		value.length <= MAX_ITEMS &&
		value.every(
			( item ) =>
				isObject( item ) &&
				Object.keys( item ).length <= MAX_ITEM_KEYS &&
				Object.values( item ).every(
					( field ) =>
						field === null ||
						typeof field === 'boolean' ||
						( typeof field === 'number' &&
							Number.isFinite( field ) ) ||
						( typeof field === 'string' && field.length <= 65535 )
				)
		)
	);
}

/**
 * Whether a value has one of the allowed attribute types (DocSchema::type_matches()).
 *
 * @param {any}      value Value.
 * @param {string[]} types Allowed types.
 * @return {boolean} Matches.
 */
function typeMatches( value, types ) {
	return types.some( ( type ) => {
		switch ( type ) {
			case 'string':
				return typeof value === 'string' && value.length <= 65535;
			case 'long_string':
				return (
					typeof value === 'string' && value.length <= MAX_DOC_BYTES
				);
			case 'object_list':
				return isObjectList( value );
			case 'integer':
				return Number.isInteger( value );
			case 'number':
				return typeof value === 'number' && Number.isFinite( value );
			case 'boolean':
				return typeof value === 'boolean';
			case 'null':
				return value === null;
			case 'int_list':
				return (
					Array.isArray( value ) &&
					value.length <= 100 &&
					value.every(
						( item ) => item === null || Number.isInteger( item )
					)
				);
			default:
				return false;
		}
	} );
}

class DocError extends Error {
	constructor( path, reason = 'schema' ) {
		super( reason );
		this.path = path;
		this.reason = reason;
	}
}

function checkAttrs( attrs, spec, path ) {
	if ( attrs === undefined || attrs === null ) {
		return;
	}
	if ( ! isObject( attrs ) ) {
		throw new DocError( path );
	}
	for ( const [ name, value ] of Object.entries( attrs ) ) {
		if ( ! spec[ name ] || ! typeMatches( value, spec[ name ] ) ) {
			throw new DocError( `${ path }.${ name }` );
		}
	}
}

function checkMarks( marks, schema, path ) {
	if ( marks === undefined || marks === null ) {
		return;
	}
	if ( ! Array.isArray( marks ) ) {
		throw new DocError( path );
	}
	marks.forEach( ( mark, index ) => {
		const at = `${ path }[${ index }]`;
		if (
			! isObject( mark ) ||
			typeof mark.type !== 'string' ||
			! schema.marks[ mark.type ] ||
			Object.keys( mark ).some(
				( key ) => key !== 'type' && key !== 'attrs'
			)
		) {
			throw new DocError( at );
		}
		checkAttrs(
			mark.attrs,
			schema.marks[ mark.type ].attrs,
			`${ at }.attrs`
		);
	} );
}

const NODE_KEYS = [ 'type', 'attrs', 'content', 'marks', 'text' ];

function checkNode( node, schema, path, depth ) {
	if ( depth > MAX_DEPTH ) {
		throw new DocError( path );
	}
	const type = node?.type;
	const spec = typeof type === 'string' ? schema.nodes[ type ] : null;
	if ( ! isObject( node ) || ! spec ) {
		throw new DocError( path );
	}
	if ( Object.keys( node ).some( ( key ) => ! NODE_KEYS.includes( key ) ) ) {
		throw new DocError( path );
	}
	checkAttrs( node.attrs, spec.attrs, `${ path }.attrs` );

	if ( type === 'text' ) {
		if ( typeof node.text !== 'string' || node.text === '' ) {
			throw new DocError( path );
		}
		checkMarks( node.marks, schema, `${ path }.marks` );
		return;
	}
	if (
		node.text !== undefined ||
		( Array.isArray( node.marks ) && node.marks.length )
	) {
		throw new DocError( path );
	}

	const children = node.content ?? [];
	if ( ! Array.isArray( children ) ) {
		throw new DocError( `${ path }.content` );
	}
	if ( ! children.length ) {
		return;
	}
	if ( spec.content === null ) {
		throw new DocError( `${ path }.content` );
	}
	children.forEach( ( child, index ) => {
		const at = `${ path }.content[${ index }]`;
		const childType = typeof child?.type === 'string' ? child.type : '';
		const group = schema.nodes[ childType ]?.group;
		const allowed =
			spec.content === 'text'
				? childType === 'text'
				: group === spec.content;
		if ( group !== undefined && ! allowed ) {
			throw new DocError( at );
		}
		if (
			spec.content === 'text' &&
			Array.isArray( child.marks ) &&
			child.marks.length
		) {
			throw new DocError( at );
		}
		checkNode( child, schema, at, depth + 1 );
	} );
}

/**
 * Check a doc before it's saved, as DocSchema::validate() will.
 *
 * @param {any}    doc      The doc.
 * @param {Object} [schema] Schema (DOC_SCHEMA; a test may pass another).
 * @return {{ok: true}|{ok: false, reason: 'too_large'|'schema', path: string}} Result.
 */
export function validateDoc( doc, schema = DOC_SCHEMA ) {
	if ( ! isObject( doc ) ) {
		return { ok: false, reason: 'schema', path: 'doc' };
	}
	if ( docBytes( doc ) > MAX_DOC_BYTES ) {
		return { ok: false, reason: 'too_large', path: 'doc' };
	}
	if ( doc.type !== 'doc' ) {
		return { ok: false, reason: 'schema', path: 'doc' };
	}
	try {
		checkNode( doc, schema, 'doc', 0 );
	} catch ( error ) {
		if ( error instanceof DocError ) {
			return { ok: false, reason: error.reason, path: error.path };
		}
		throw error;
	}
	return { ok: true };
}

/**
 * The plain text of a node (DocSchema::text_of()).
 *
 * @param {Object} node      Node.
 * @param {string} separator Between blocks.
 * @return {string} Text.
 */
export function textOf( node, separator = '\n' ) {
	if ( ! node ) {
		return '';
	}
	if ( node.type === 'text' ) {
		return typeof node.text === 'string' ? node.text : '';
	}
	if ( node.type === 'hardBreak' ) {
		return ' ';
	}
	const children = Array.isArray( node.content ) ? node.content : [];
	const inline =
		children[ 0 ] &&
		( children[ 0 ].type === 'text' || children[ 0 ].type === 'hardBreak' );
	return children
		.map( ( child ) => textOf( child, separator ) )
		.join( inline ? '' : separator );
}

/**
 * Words in a doc, counted like DocSchema::word_count(), so the strip and the server agree.
 *
 * @param {Object} doc Doc.
 * @return {number} Words.
 */
export function wordCount( doc ) {
	const text = textOf( doc, ' ' ).replace( /\s+/gu, ' ' ).trim();
	return text === '' ? 0 : text.split( /\s+/u ).length;
}

/**
 * Minutes to read at 238 words a minute (at least 1 once there are words).
 *
 * @param {number} words Words.
 * @return {number} Minutes.
 */
export function readMinutes( words ) {
	return words > 0 ? Math.max( 1, Math.round( words / 238 ) ) : 0;
}
