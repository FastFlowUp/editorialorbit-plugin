/**
 * Client-side diff of two editor docs (M1-T84, EO-WF-027, rest-api.md: "diff computed
 * client-side"). No library: the docs are ProseMirror JSON (editor/schema.js), so the diff
 * works on their structure instead of on HTML.
 *
 * 1. Each doc is flattened into blocks: text blocks (paragraph, heading, code block), table
 *    rows (cells side by side) and atoms (image, embed, HTML block, separator). A block keeps
 *    the wrappers it sits in (lists, quotes), so a paragraph that becomes a list item shows
 *    as changed rather than removed and added.
 * 2. Blocks are lined up with a longest common subsequence on their full signature (text,
 *    marks and attributes). Between two lined-up blocks, a removed and an added block of the
 *    same kind that share enough words are paired as one changed block.
 * 3. A changed text block gets a word-level diff: inserted and deleted runs, and runs whose
 *    text stayed but whose marks (bold, link, …) changed. A changed image whose file is
 *    different is "replaced"; otherwise its changed attributes (alt, caption, …) are listed.
 *
 * `diffDocs( before, after )` returns `{blocks, stats}`; `blocks` is in reading order, each
 * `{op: 'equal'|'added'|'removed'|'changed'|'replaced', before, after, segments, attrs,
 * retyped}` and `stats` is `{wordsAdded, wordsRemoved, changes}`.
 */

/** Marks that annotate the text rather than change it: left out of the comparison. */
const IGNORED_MARKS = [ 'eoComment', 'eoAi', 'eoInsertion', 'eoDeletion' ];

/** Text blocks: their inline content is diffed word by word. */
const TEXT_BLOCKS = [
	'paragraph',
	'heading',
	'codeBlock',
	'title',
	'pullquoteText',
	'pullquoteCitation',
];

/** Wrappers a block can sit in. */
const WRAPPERS = [
	'bulletList',
	'orderedList',
	'listItem',
	'blockquote',
	'pullquote',
];

/** Above this many cells a sequence is compared as a whole (removed, then added). */
const MAX_CELLS = 1000000;

/** Paired blocks must share at least this share of their words. */
const MIN_SIMILARITY = 0.3;

/** Inline ops that change the text. */
const CHANGES = [ 'delete', 'insert' ];

const WORD = /[\p{L}\p{N}]/u;
const TOKEN = /\s+|[\p{L}\p{N}_’'-]+|[^\s\p{L}\p{N}_]/gu;

/**
 * The marks that count on an inline node, as a stable key and a list.
 *
 * @param {Object[]|undefined} marks Node marks.
 * @return {{key: string, marks: Object[]}} Marks.
 */
function markInfo( marks ) {
	const kept = ( Array.isArray( marks ) ? marks : [] )
		.filter(
			( mark ) =>
				mark &&
				typeof mark.type === 'string' &&
				! IGNORED_MARKS.includes( mark.type )
		)
		.map( ( mark ) =>
			mark.type === 'link'
				? { type: 'link', href: String( mark.attrs?.href || '' ) }
				: { type: mark.type }
		)
		.sort( ( a, b ) => a.type.localeCompare( b.type ) );
	return {
		key: kept
			.map( ( mark ) =>
				mark.href !== undefined
					? `${ mark.type }(${ mark.href })`
					: mark.type
			)
			.join( ',' ),
		marks: kept,
	};
}

/**
 * Inline nodes as tokens: words, spaces and single punctuation, each with its marks.
 *
 * @param {Object[]|undefined} nodes Inline nodes.
 * @return {{text: string, key: string, marks: Object[], br?: boolean}[]} Tokens.
 */
export function tokenize( nodes ) {
	const tokens = [];
	for ( const node of Array.isArray( nodes ) ? nodes : [] ) {
		if ( node?.type === 'hardBreak' ) {
			tokens.push( { text: '\n', key: '', marks: [], br: true } );
			continue;
		}
		if ( node?.type === 'shortcodeInline' ) {
			// A shortcode in text compares as one word: its whole text.
			const text = String( node.attrs?.text || '' );
			if ( text ) {
				tokens.push( { text, key: 'shortcode', marks: [] } );
			}
			continue;
		}
		if ( node?.type !== 'text' || typeof node.text !== 'string' ) {
			continue;
		}
		const { key, marks } = markInfo( node.marks );
		for ( const text of node.text.match( TOKEN ) || [] ) {
			tokens.push( { text, key, marks } );
		}
	}
	return tokens;
}

/**
 * Attributes that matter for a block, without empty values, as a stable object.
 *
 * @param {Object|undefined} attrs Node attrs.
 * @return {Object} Attrs.
 */
function cleanAttrs( attrs ) {
	const out = {};
	for ( const key of Object.keys( attrs || {} ).sort() ) {
		const value = attrs[ key ];
		if ( value !== null && value !== undefined && value !== '' ) {
			out[ key ] = value;
		}
	}
	return out;
}

/**
 * A doc as blocks in reading order.
 *
 * @param {Object|null} doc     Editor doc.
 * @param {string|null} [title] The title, shown as the first block when given.
 * @return {Object[]} Blocks `{kind, type, attrs, context, tokens?, cells?, sig}`.
 */
export function flatten( doc, title = null ) {
	const blocks = [];
	if ( typeof title === 'string' ) {
		blocks.push( {
			kind: 'text',
			type: 'title',
			attrs: {},
			context: [],
			tokens: tokenize( [ { type: 'text', text: title } ] ),
		} );
	}

	// The first block in a list item carries its bullet or number.
	const marker = ( context ) => {
		const item = context[ context.length - 1 ];
		if ( item?.type !== 'listItem' || item.marked ) {
			return undefined;
		}
		item.marked = true;
		return item.marker;
	};

	const walk = ( nodes, context ) => {
		const list = context[ context.length - 1 ];
		( Array.isArray( nodes ) ? nodes : [] ).forEach( ( node, index ) => {
			if ( ! node || typeof node.type !== 'string' ) {
				return;
			}
			if ( WRAPPERS.includes( node.type ) ) {
				const entry = { type: node.type };
				if ( node.type === 'listItem' ) {
					entry.marker =
						list?.type === 'orderedList'
							? `${ list.start + index }.`
							: '•';
				}
				if ( node.type === 'orderedList' ) {
					entry.start = Number( node.attrs?.start ) || 1;
				}
				walk( node.content, [ ...context, entry ] );
				return;
			}
			if ( node.type === 'table' ) {
				for ( const row of node.content || [] ) {
					const cells = ( row?.content || [] ).map( ( cell ) => {
						const inline = [];
						( cell?.content || [] ).forEach(
							( child, position ) => {
								if ( position > 0 ) {
									inline.push( { type: 'text', text: ' ' } );
								}
								inline.push( ...( child?.content || [] ) );
							}
						);
						return {
							header: cell?.type === 'tableHeader',
							tokens: tokenize( inline ),
						};
					} );
					blocks.push( {
						kind: 'row',
						type: 'tableRow',
						attrs: {},
						context,
						cells,
						tokens: rowTokens( cells ),
					} );
				}
				return;
			}
			if ( TEXT_BLOCKS.includes( node.type ) ) {
				blocks.push( {
					kind: 'text',
					type: node.type,
					attrs: cleanAttrs( node.attrs ),
					context,
					marker: marker( context ),
					tokens: tokenize( node.content ),
				} );
				return;
			}
			// A block's markup as it came (`raw`) is compared for other blocks only: for a
			// gallery or video their own attributes say what changed.
			const { raw, ...own } = node.attrs || {};
			blocks.push( {
				kind: 'atom',
				type: node.type,
				attrs: cleanAttrs(
					node.type === 'wpBlock' ? { ...own, raw } : own
				),
				context,
				marker: marker( context ),
			} );
		} );
	};
	walk( doc?.content, [] );

	return blocks.map( ( block ) => ( { ...block, sig: signature( block ) } ) );
}

/**
 * A table row's cells as one token list, cells split by separator tokens.
 *
 * @param {Object[]} cells Cells `{tokens}`.
 * @return {Object[]} Tokens.
 */
function rowTokens( cells ) {
	const tokens = [];
	cells.forEach( ( cell, index ) => {
		if ( index > 0 ) {
			tokens.push( { text: '␟', key: '', marks: [], sep: true } );
		}
		tokens.push( ...cell.tokens );
	} );
	return tokens;
}

/**
 * The context's wrapper types, e.g. `bulletList>listItem`.
 *
 * @param {Object[]} context Wrappers.
 * @return {string} Key.
 */
function contextKey( context ) {
	return context.map( ( entry ) => entry.type ).join( '>' );
}

/**
 * Everything that makes two blocks the same.
 *
 * @param {Object} block Block.
 * @return {string} Signature.
 */
function signature( block ) {
	return JSON.stringify( [
		block.kind,
		block.type,
		block.attrs,
		contextKey( block.context ),
		( block.tokens || [] ).map( ( token ) => [ token.text, token.key ] ),
		( block.cells || [] ).map( ( cell ) => cell.header ),
	] );
}

/**
 * Longest common subsequence of two lists, as aligned index pairs. Common ends are taken
 * off first; when the middle is too big to compare it counts as all different.
 *
 * @param {any[]}    a     First list.
 * @param {any[]}    b     Second list.
 * @param {Function} equal `( x, y ) => boolean`.
 * @return {number[][]} `[i, j]` pairs in order.
 */
export function lcs( a, b, equal ) {
	let start = 0;
	while (
		start < a.length &&
		start < b.length &&
		equal( a[ start ], b[ start ] )
	) {
		start++;
	}
	let endA = a.length;
	let endB = b.length;
	while (
		endA > start &&
		endB > start &&
		equal( a[ endA - 1 ], b[ endB - 1 ] )
	) {
		endA--;
		endB--;
	}

	const pairs = [];
	for ( let i = 0; i < start; i++ ) {
		pairs.push( [ i, i ] );
	}

	const n = endA - start;
	const m = endB - start;
	if ( n > 0 && m > 0 && n * m <= MAX_CELLS ) {
		// lengths[ i ][ j ]: LCS of a[ start + i … ] and b[ start + j … ].
		const width = m + 1;
		const lengths = new Uint32Array( ( n + 1 ) * width );
		for ( let i = n - 1; i >= 0; i-- ) {
			for ( let j = m - 1; j >= 0; j-- ) {
				lengths[ i * width + j ] = equal(
					a[ start + i ],
					b[ start + j ]
				)
					? lengths[ ( i + 1 ) * width + j + 1 ] + 1
					: Math.max(
							lengths[ ( i + 1 ) * width + j ],
							lengths[ i * width + j + 1 ]
					  );
			}
		}
		let i = 0;
		let j = 0;
		while ( i < n && j < m ) {
			if ( equal( a[ start + i ], b[ start + j ] ) ) {
				pairs.push( [ start + i, start + j ] );
				i++;
				j++;
			} else if (
				lengths[ ( i + 1 ) * width + j ] >= lengths[ i * width + j + 1 ]
			) {
				i++;
			} else {
				j++;
			}
		}
	}

	for ( let k = 0; k < a.length - endA; k++ ) {
		pairs.push( [ endA + k, endB + k ] );
	}
	return pairs;
}

/**
 * Whether a token is a word (counts towards "+42 words").
 *
 * @param {Object} token Token.
 * @return {boolean} Word.
 */
function isWord( token ) {
	return ! token.sep && WORD.test( token.text );
}

/**
 * Words in a token list.
 *
 * @param {Object[]} tokens Tokens.
 * @return {number} Count.
 */
export function countWords( tokens ) {
	return ( tokens || [] ).filter( isWord ).length;
}

/**
 * How alike two blocks' words are: shared words over all words, 0–1.
 *
 * @param {Object} a Block.
 * @param {Object} b Block.
 * @return {number} Similarity.
 */
export function similarity( a, b ) {
	const words = ( block ) =>
		( block.tokens || [] )
			.filter( isWord )
			.map( ( token ) => token.text.toLowerCase() );
	const left = words( a );
	const right = words( b );
	if ( ! left.length && ! right.length ) {
		return 1;
	}
	const counts = new Map();
	left.forEach( ( word ) =>
		counts.set( word, ( counts.get( word ) || 0 ) + 1 )
	);
	let shared = 0;
	right.forEach( ( word ) => {
		const count = counts.get( word ) || 0;
		if ( count > 0 ) {
			shared++;
			counts.set( word, count - 1 );
		}
	} );
	return ( 2 * shared ) / ( left.length + right.length );
}

/**
 * Whether a removed and an added block can show as one changed block.
 *
 * @param {Object} a Removed block.
 * @param {Object} b Added block.
 * @return {boolean} Pair them.
 */
function canPair( a, b ) {
	if ( a.kind !== b.kind ) {
		return false;
	}
	if ( a.kind === 'atom' ) {
		return a.type === b.type;
	}
	if ( ( a.type === 'title' ) !== ( b.type === 'title' ) ) {
		return false;
	}
	return a.type === 'title' || similarity( a, b ) >= MIN_SIMILARITY;
}

/**
 * Inline segments between two token lists: runs of `equal`, `insert`, `delete` and
 * `format` (same text, other marks; `marks` are the new ones, `before` the old).
 *
 * @param {Object[]} before Old tokens.
 * @param {Object[]} after  New tokens.
 * @return {Object[]} Segments `{op, text, marks, before?, br?, sep?}`.
 */
export function diffTokens( before, after ) {
	const pairs = lcs( before, after, ( x, y ) => x.text === y.text );
	const ops = [];
	let i = 0;
	let j = 0;
	const push = ( op, token, old ) => ops.push( { op, token, old } );
	for ( const [ pi, pj ] of [ ...pairs, [ before.length, after.length ] ] ) {
		while ( i < pi ) {
			push( 'delete', before[ i++ ] );
		}
		while ( j < pj ) {
			push( 'insert', after[ j++ ] );
		}
		if ( pi < before.length && pj < after.length ) {
			const old = before[ i++ ];
			const token = after[ j++ ];
			push( old.key === token.key ? 'equal' : 'format', token, old );
		}
	}

	// A space alone between two changes reads better as part of them: "~~on average~~
	// ++(median)++", not "~~on~~ ~~average~~".
	const cleaned = [];
	for ( let k = 0; k < ops.length; k++ ) {
		const current = ops[ k ];
		if (
			current.op === 'equal' &&
			/^\s+$/u.test( current.token.text ) &&
			k > 0 &&
			k < ops.length - 1 &&
			CHANGES.includes( ops[ k - 1 ].op ) &&
			CHANGES.includes( ops[ k + 1 ].op ) &&
			! current.token.sep
		) {
			cleaned.push( { op: 'delete', token: current.old } );
			cleaned.push( { op: 'insert', token: current.token } );
		} else {
			cleaned.push( current );
		}
	}

	// Deletions before insertions inside one changed run, then merge neighbours.
	const ordered = [];
	let run = [];
	const flush = () => {
		ordered.push( ...run.filter( ( item ) => item.op === 'delete' ) );
		ordered.push( ...run.filter( ( item ) => item.op === 'insert' ) );
		run = [];
	};
	for ( const item of cleaned ) {
		if ( item.op === 'delete' || item.op === 'insert' ) {
			run.push( item );
		} else {
			flush();
			ordered.push( item );
		}
	}
	flush();

	const segments = [];
	for ( const { op, token, old } of ordered ) {
		const last = segments[ segments.length - 1 ];
		const special = token.br || token.sep;
		if (
			last &&
			! special &&
			! last.br &&
			! last.sep &&
			last.op === op &&
			last.key === token.key &&
			( op !== 'format' || last.beforeKey === old.key )
		) {
			last.text += token.text;
			if ( isWord( token ) ) {
				last.words++;
			}
			continue;
		}
		const segment = {
			op,
			text: token.text,
			key: token.key,
			marks: token.marks,
			words: isWord( token ) ? 1 : 0,
		};
		if ( op === 'format' ) {
			segment.before = old.marks;
			segment.beforeKey = old.key;
		}
		if ( token.br ) {
			segment.br = true;
		}
		if ( token.sep ) {
			segment.sep = true;
		}
		segments.push( segment );
	}
	return segments;
}

/**
 * Segments for a block shown whole (added, removed or equal).
 *
 * @param {Object} block Block.
 * @param {string} op    `equal`, `insert` or `delete`.
 * @return {Object[]} Segments.
 */
function wholeSegments( block, op ) {
	return diffTokens( block.tokens || [], block.tokens || [] ).map(
		( segment ) => ( { ...segment, op } )
	);
}

/**
 * The attributes that differ between two blocks.
 *
 * @param {Object} a Old block.
 * @param {Object} b New block.
 * @return {{name: string, before: any, after: any}[]} Changes.
 */
function attrChanges( a, b ) {
	const names = new Set( [
		...Object.keys( a.attrs || {} ),
		...Object.keys( b.attrs || {} ),
	] );
	return [ ...names ]
		.sort()
		.filter(
			( name ) =>
				JSON.stringify( a.attrs?.[ name ] ) !==
				JSON.stringify( b.attrs?.[ name ] )
		)
		.map( ( name ) => ( {
			name,
			before: a.attrs?.[ name ] ?? null,
			after: b.attrs?.[ name ] ?? null,
		} ) );
}

/**
 * Whether an atom now shows a different thing (another image file, another embed URL).
 *
 * @param {Object} a Old atom.
 * @param {Object} b New atom.
 * @return {boolean} Replaced.
 */
function isReplaced( a, b ) {
	if ( a.type === 'image' ) {
		return a.attrs.src !== b.attrs.src || a.attrs.id !== b.attrs.id;
	}
	if ( a.type === 'embed' ) {
		return a.attrs.url !== b.attrs.url;
	}
	if ( a.type === 'htmlBlock' ) {
		return a.attrs.html !== b.attrs.html;
	}
	if ( a.type === 'video' ) {
		return a.attrs.src !== b.attrs.src;
	}
	if ( a.type === 'shortcode' ) {
		return a.attrs.text !== b.attrs.text;
	}
	if ( a.type === 'wpBlock' ) {
		return a.attrs.name !== b.attrs.name;
	}
	return false;
}

/**
 * One changed block from a paired removed and added block.
 *
 * @param {Object} a Old block.
 * @param {Object} b New block.
 * @return {Object} Diff block.
 */
function changedBlock( a, b ) {
	if ( a.kind === 'atom' ) {
		return isReplaced( a, b )
			? { op: 'replaced', before: a, after: b }
			: {
					op: 'changed',
					before: a,
					after: b,
					attrs: attrChanges( a, b ),
			  };
	}
	const retyped =
		a.type !== b.type ||
		JSON.stringify( a.attrs ) !== JSON.stringify( b.attrs ) ||
		contextKey( a.context ) !== contextKey( b.context );
	return {
		op: 'changed',
		before: a,
		after: b,
		segments: diffTokens( a.tokens || [], b.tokens || [] ),
		retyped,
	};
}

/**
 * The diff of two docs.
 *
 * @param {Object|null} before          Old doc.
 * @param {Object|null} after           New doc.
 * @param {Object}      [titles]        Titles to compare too.
 * @param {string}      [titles.before] Old title.
 * @param {string}      [titles.after]  New title.
 * @return {{blocks: Object[], stats: {wordsAdded: number, wordsRemoved: number, changes: number}}} Diff.
 */
export function diffDocs( before, after, titles = {} ) {
	const hasTitles =
		typeof titles.before === 'string' && typeof titles.after === 'string';
	const a = flatten( before, hasTitles ? titles.before : null );
	const b = flatten( after, hasTitles ? titles.after : null );
	const anchors = lcs( a, b, ( x, y ) => x.sig === y.sig );

	const blocks = [];
	let i = 0;
	let j = 0;
	const gap = ( endA, endB ) => {
		const removed = a.slice( i, endA );
		const added = b.slice( j, endB );
		let r = 0;
		let s = 0;
		while ( r < removed.length ) {
			let match = -1;
			for ( let k = s; k < added.length; k++ ) {
				if ( canPair( removed[ r ], added[ k ] ) ) {
					match = k;
					break;
				}
			}
			if ( match === -1 ) {
				blocks.push( { op: 'removed', before: removed[ r ] } );
				r++;
				continue;
			}
			while ( s < match ) {
				blocks.push( { op: 'added', after: added[ s++ ] } );
			}
			blocks.push( changedBlock( removed[ r++ ], added[ s++ ] ) );
		}
		while ( s < added.length ) {
			blocks.push( { op: 'added', after: added[ s++ ] } );
		}
		i = endA;
		j = endB;
	};
	for ( const [ ai, bi ] of anchors ) {
		gap( ai, bi );
		blocks.push( { op: 'equal', before: a[ ai ], after: b[ bi ] } );
		i = ai + 1;
		j = bi + 1;
	}
	gap( a.length, b.length );

	const stats = { wordsAdded: 0, wordsRemoved: 0, changes: 0 };
	for ( const block of blocks ) {
		if ( block.op === 'equal' ) {
			block.segments = block.after.tokens
				? wholeSegments( block.after, 'equal' )
				: undefined;
			continue;
		}
		stats.changes++;
		if ( block.op === 'added' ) {
			block.segments = block.after.tokens
				? wholeSegments( block.after, 'insert' )
				: undefined;
			stats.wordsAdded += countWords( block.after.tokens );
		} else if ( block.op === 'removed' ) {
			block.segments = block.before.tokens
				? wholeSegments( block.before, 'delete' )
				: undefined;
			stats.wordsRemoved += countWords( block.before.tokens );
		} else if ( block.segments ) {
			for ( const segment of block.segments ) {
				if ( segment.op === 'insert' ) {
					stats.wordsAdded += segment.words;
				} else if ( segment.op === 'delete' ) {
					stats.wordsRemoved += segment.words;
				}
			}
		}
	}
	return { blocks, stats };
}
