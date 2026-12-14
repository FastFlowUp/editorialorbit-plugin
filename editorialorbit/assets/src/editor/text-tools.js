/**
 * Find, reveal, replace and highlight passages of the draft by their text (M3: AI panel
 * EO-AI-002/004, brand-rule underlines EO-SET-015, SEO checks EO-WF-033, AI use EO-AI-015).
 *
 * Panels never touch ProseMirror positions: they pass the quoted text. `onReady` in Editor.js
 * adds these to the editor API:
 *
 *   revealText( quote )                 select and scroll to the first match; false if none
 *   replaceText( quote, text, { ai } )  one undoable edit; in Suggesting mode the suggestion
 *                                       plugin turns it into a suggestion (EO-WF-026); with
 *                                       `ai` (a provenance id) the text carries the invisible
 *                                       `eoAi` mark (EO-AI-015)
 *   insertAiText( text, { ai, at } )    insert at the cursor (or `at: 'start'|'end'`) with the
 *                                       mark
 *   insertAiBlocks( blocks, { ai, at } ) insert whole paragraphs and headings
 *                                       (`[{type: 'paragraph'|'heading', level?, text}]`) after
 *                                       the cursor's block, or at `'start'` / `'end'`, as one
 *                                       undoable edit with the mark (AI tips, EO-AI-012)
 *   showAiMarks( on )                   highlight every `eoAi` passage ("Show in the text")
 *   setHighlights( group, items )       `items = [{ text, title, className, wholeWord }]`:
 *                                       every match is decorated (no change to the doc);
 *                                       `[]` clears the group
 *   getText()                           the plain text of the draft
 *   getSelectionText()                  the selected text, or ''
 *
 * Images (alt text, EO-AI-005, M3-T27):
 *
 *   images()                            `[{pos, id, src, alt}]`, in order
 *   selectedImage()                     the selected image node as above, or null
 *   setImageAlt( pos, alt )             one undoable change of the image's alt text
 *   revealImage( pos )                  select the image and scroll to it
 *   onSelectionChange( fn )             call `fn` after each selection or doc change;
 *                                       returns the function that stops it
 */
import { Extension, Mark } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';

export const highlightsKey = new PluginKey( 'eoHighlights' );

/**
 * The invisible AI mark (EO-AI-015): accepted AI text carries it; people's later edits drop it
 * from what they change. Stripped on sync, so it never reaches `post_content`.
 */
export const AiMark = Mark.create( {
	name: 'eoAi',
	inclusive: false,
	excludes: '',
	addAttributes() {
		return {
			pid: {
				default: '',
				parseHTML: ( element ) =>
					element.getAttribute( 'data-eo-ai' ) || '',
				renderHTML: ( attributes ) => ( {
					'data-eo-ai': attributes.pid || '1',
				} ),
			},
		};
	},
	parseHTML() {
		return [ { tag: 'span[data-eo-ai]' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [ 'span', { ...HTMLAttributes, class: 'eo-editor__ai' }, 0 ];
	},
} );

/**
 * Text and a position map: one entry per text character back to its doc position. Block
 * boundaries become a newline so a quote never spans two paragraphs by accident.
 *
 * @param {Object} doc ProseMirror doc.
 * @return {{text: string, positions: number[]}} Flattened text.
 */
export function flatten( doc ) {
	let text = '';
	const positions = [];
	let lastBlock = null;
	doc.descendants( ( node, pos ) => {
		if ( node.isText ) {
			for ( let i = 0; i < node.text.length; i++ ) {
				text += node.text[ i ];
				positions.push( pos + i );
			}
			return false;
		}
		if ( node.isBlock && node.isTextblock ) {
			if ( lastBlock !== null && text.length ) {
				text += '\n';
				positions.push( -1 );
			}
			lastBlock = pos;
		}
		return true;
	} );
	return { text, positions };
}

const escapeRegExp = ( value ) =>
	String( value ).replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );

/**
 * Doc ranges of every match of `quote`.
 *
 * @param {Object}  doc                 ProseMirror doc.
 * @param {string}  quote               Text to find.
 * @param {Object}  [options]
 * @param {boolean} [options.wholeWord] Match whole words only.
 * @param {boolean} [options.all]       Every match (else the first).
 * @return {Array<{from: number, to: number}>} Ranges.
 */
export function findRanges(
	doc,
	quote,
	{ wholeWord = false, all = false } = {}
) {
	const needle = String( quote || '' )
		.replace( /\s+/g, ' ' )
		.trim();
	if ( ! needle ) {
		return [];
	}
	const { text, positions } = flatten( doc );
	const body = escapeRegExp( needle ).replace( / /g, '\\s+' );
	const pattern = wholeWord
		? new RegExp(
				`(?<![\\p{L}\\p{N}_])${ body }(?![\\p{L}\\p{N}_])`,
				'giu'
		  )
		: new RegExp( body, 'giu' );
	const ranges = [];
	let match;
	while ( ( match = pattern.exec( text ) ) !== null ) {
		if ( match[ 0 ].length === 0 ) {
			pattern.lastIndex++;
			continue;
		}
		const start = positions[ match.index ];
		const end = positions[ match.index + match[ 0 ].length - 1 ];
		if ( start >= 0 && end >= 0 ) {
			ranges.push( { from: start, to: end + 1 } );
			if ( ! all ) {
				break;
			}
		}
	}
	return ranges;
}

/**
 * Highlights by group, drawn as inline decorations.
 */
export const Highlights = Extension.create( {
	name: 'eoHighlights',
	addProseMirrorPlugins() {
		return [
			new Plugin( {
				key: highlightsKey,
				state: {
					init: () => ( { groups: {}, set: DecorationSet.empty } ),
					apply( tr, value, oldState, newState ) {
						const change = tr.getMeta( highlightsKey );
						if ( ! change && ! tr.docChanged ) {
							return value;
						}
						const groups = change
							? {
									...value.groups,
									[ change.group ]: change.items,
							  }
							: value.groups;
						const decorations = [];
						Object.entries( groups ).forEach(
							( [ group, items ] ) => {
								( items || [] ).forEach( ( item ) => {
									findRanges( newState.doc, item.text, {
										wholeWord: Boolean( item.wholeWord ),
										all: true,
									} ).forEach( ( range ) => {
										decorations.push(
											Decoration.inline(
												range.from,
												range.to,
												{
													class: [
														'eo-editor__highlight',
														`eo-editor__highlight--${ group }`,
														item.className || '',
													]
														.join( ' ' )
														.trim(),
													title: item.title || '',
													'data-eo-highlight': group,
												}
											)
										);
									} );
								} );
							}
						);
						return {
							groups,
							set: DecorationSet.create(
								newState.doc,
								decorations
							),
						};
					},
				},
				props: {
					decorations( state ) {
						return highlightsKey.getState( state )?.set;
					},
				},
			} ),
		];
	},
} );

/**
 * Text content for an insert, with the AI mark when `ai` is set.
 *
 * @param {string} text Text.
 * @param {string} ai   Provenance id, or ''.
 * @return {string|Object} Content.
 */
function aiText( text, ai ) {
	return ai
		? {
				type: 'text',
				text: String( text ),
				marks: [ { type: 'eoAi', attrs: { pid: String( ai ) } } ],
		  }
		: String( text );
}

/**
 * The API added to the editor's onReady.
 *
 * @param {Object} editor Tiptap editor.
 * @return {Object} Functions.
 */
export function textTools( editor ) {
	const reveal = ( range ) => {
		editor.commands.setTextSelection( range );
		editor.view.focus();
		editor.view
			.domAtPos( range.from )
			?.node?.parentElement?.scrollIntoView?.( { block: 'center' } );
	};
	return {
		revealText( quote, options = {} ) {
			const [ range ] = findRanges( editor.state.doc, quote, options );
			if ( ! range ) {
				return false;
			}
			reveal( range );
			return true;
		},
		replaceText( quote, text, { ai = '' } = {} ) {
			if ( ! editor.isEditable ) {
				return false;
			}
			const [ range ] = findRanges( editor.state.doc, quote );
			if ( ! range ) {
				return false;
			}
			editor
				.chain()
				.focus()
				.insertContentAt( range, aiText( text, ai ) )
				.run();
			return true;
		},
		insertAiText( text, { ai = '', at = '' } = {} ) {
			if ( ! editor.isEditable ) {
				return false;
			}
			let position = editor.state.selection.to;
			if ( at === 'start' ) {
				position = 1;
			} else if ( at === 'end' ) {
				position = editor.state.doc.content.size - 1;
			}
			editor
				.chain()
				.focus()
				.insertContentAt( position, aiText( text, ai ) )
				.run();
			return true;
		},
		insertAiBlocks( blocks, { ai = '', at = '' } = {} ) {
			const nodes = ( Array.isArray( blocks ) ? blocks : [] )
				.filter( ( block ) => String( block?.text || '' ).trim() )
				.map( ( block ) => ( {
					type: block.type === 'heading' ? 'heading' : 'paragraph',
					...( block.type === 'heading'
						? {
								attrs: {
									level: Math.min(
										4,
										Math.max(
											2,
											Number( block.level ) || 2
										)
									),
								},
						  }
						: {} ),
					content: [ aiText( String( block.text ).trim(), ai ) ].map(
						( part ) =>
							typeof part === 'string'
								? { type: 'text', text: part }
								: part
					),
				} ) );
			if ( ! editor.isEditable || ! nodes.length ) {
				return false;
			}
			let position = editor.state.doc.content.size;
			if ( at === 'start' ) {
				position = 0;
			} else if ( at !== 'end' ) {
				const { $to } = editor.state.selection;
				position = $to.depth > 0 ? $to.after( 1 ) : $to.pos;
			}
			editor.chain().focus().insertContentAt( position, nodes ).run();
			return true;
		},
		showAiMarks( on ) {
			editor.view.dom.classList.toggle(
				'eo-editor--show-ai',
				Boolean( on )
			);
			if ( on ) {
				editor.view.dom
					.querySelector( '[data-eo-ai]' )
					?.scrollIntoView?.( { block: 'center' } );
			}
		},
		setHighlights( group, items ) {
			editor.view.dispatch(
				editor.state.tr.setMeta( highlightsKey, {
					group: String( group ),
					items: Array.isArray( items ) ? items : [],
				} )
			);
		},
		getText() {
			return flatten( editor.state.doc ).text;
		},
		getSelectionText() {
			const { from, to } = editor.state.selection;
			return from === to
				? ''
				: editor.state.doc.textBetween( from, to, '\n' );
		},
		images() {
			const out = [];
			editor.state.doc.descendants( ( node, pos ) => {
				if ( node.type.name === 'image' ) {
					out.push( imageInfo( node, pos ) );
					return false;
				}
				return true;
			} );
			return out;
		},
		selectedImage() {
			const { node, from } = editor.state.selection;
			return node && node.type.name === 'image'
				? imageInfo( node, from )
				: null;
		},
		setImageAlt( pos, alt ) {
			const node = editor.state.doc.nodeAt( pos );
			if ( ! editor.isEditable || ! node || node.type.name !== 'image' ) {
				return false;
			}
			editor.view.dispatch(
				editor.state.tr.setNodeMarkup( pos, undefined, {
					...node.attrs,
					alt: String( alt ),
				} )
			);
			return true;
		},
		revealImage( pos ) {
			const node = editor.state.doc.nodeAt( pos );
			if ( ! node || node.type.name !== 'image' ) {
				return false;
			}
			editor.commands.setNodeSelection( pos );
			editor.view.focus();
			editor.view
				.nodeDOM?.( pos )
				?.scrollIntoView?.( { block: 'center' } );
			return true;
		},
		onSelectionChange( fn ) {
			const handler = () => fn();
			editor.on( 'selectionUpdate', handler );
			editor.on( 'update', handler );
			return () => {
				editor.off( 'selectionUpdate', handler );
				editor.off( 'update', handler );
			};
		},
	};
}

/**
 * An image node as `{pos, id, src, alt}`.
 *
 * @param {Object} node Image node.
 * @param {number} pos  Its position.
 * @return {Object} Info.
 */
function imageInfo( node, pos ) {
	return {
		pos,
		id: Number( node.attrs.id ) || 0,
		src: String( node.attrs.src || '' ),
		alt: String( node.attrs.alt || '' ),
	};
}
