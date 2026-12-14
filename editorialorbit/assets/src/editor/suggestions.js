/**
 * Suggested edits in the editor (M1-T82, EO-WF-026, R107).
 *
 * In "Suggesting" mode nothing is changed until someone accepts it:
 * - typed or pasted text gets an `eoInsertion` mark (`mark_id`, `user_id`, `at`); typing next
 *   to your own insertion extends it;
 * - deleted text stays, with an `eoDeletion` mark (backspacing next to your own deletion
 *   extends it); deleting your own pending insertion really removes it;
 * - anything a mark can't show (new paragraphs, formatting, images, tables, lists) is refused
 *   while suggesting: switch to Editing for those.
 *
 * Accepting an insertion drops its mark, rejecting it drops its text; accepting a deletion drops
 * its text, rejecting it drops its mark (decideSuggestions()). The block sync leaves pending
 * insertions out of `post_content` and keeps pending deletions (ContentSync), and the version
 * diff ignores both marks (R184).
 *
 * The plugin is driven by options read on every transaction (`isSuggesting()`, `userId()`),
 * so the mode can change without rebuilding the editor.
 */
import { Extension, Mark } from '@tiptap/core';
import { Plugin, PluginKey, TextSelection } from '@tiptap/pm/state';
import { AddMarkStep, RemoveMarkStep, ReplaceStep } from '@tiptap/pm/transform';
import { Decoration, DecorationSet } from '@tiptap/pm/view';
import { KINDS, suggestionsOf } from './suggestion-list';

export { suggestionsOf };

/** Transactions with this meta are never tracked (loading a doc, applying decisions). */
export const SKIP_META = 'eoSuggestSkip';

export const suggestionsKey = new PluginKey( 'eoSuggestions' );

const MARK_ID = /^[A-Za-z0-9_-]{1,64}$/;

/**
 * A new suggestion mark ID (`s_` and 10 letters or digits).
 *
 * @return {string} ID.
 */
export function newSuggestionId() {
	const crypto = typeof window !== 'undefined' ? window.crypto : undefined;
	let random = '';
	if ( crypto?.getRandomValues ) {
		random = Array.from(
			crypto.getRandomValues( new Uint8Array( 10 ) ),
			( byte ) => ( byte % 36 ).toString( 36 )
		).join( '' );
	}
	while ( random.length < 10 ) {
		random += Math.floor( Math.random() * 36 ).toString( 36 );
	}
	return `s_${ random.slice( 0, 10 ) }`;
}

const suggestionAttributes = ( prefix ) => () => ( {
	mark_id: {
		default: null,
		parseHTML: ( element ) => element.getAttribute( `data-eo-${ prefix }` ),
		renderHTML: ( attrs ) =>
			attrs.mark_id ? { [ `data-eo-${ prefix }` ]: attrs.mark_id } : {},
	},
	user_id: {
		default: null,
		parseHTML: ( element ) => {
			const id = parseInt(
				element.getAttribute( 'data-user' ) || '',
				10
			);
			return Number.isFinite( id ) ? id : null;
		},
		renderHTML: ( attrs ) =>
			attrs.user_id ? { 'data-user': String( attrs.user_id ) } : {},
	},
	at: {
		default: null,
		parseHTML: ( element ) => element.getAttribute( 'data-at' ) || null,
		renderHTML: ( attrs ) => ( attrs.at ? { 'data-at': attrs.at } : {} ),
	},
} );

export const InsertionMark = Mark.create( {
	name: 'eoInsertion',
	inclusive: false,
	spanning: true,
	addAttributes: suggestionAttributes( 'insertion' ),
	parseHTML() {
		return [
			{
				tag: 'ins[data-eo-insertion]',
				getAttrs: ( element ) =>
					MARK_ID.test( element.getAttribute( 'data-eo-insertion' ) )
						? null
						: false,
			},
		];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'ins',
			{ ...HTMLAttributes, class: 'eo-editor__insertion' },
			0,
		];
	},
} );

export const DeletionMark = Mark.create( {
	name: 'eoDeletion',
	inclusive: false,
	spanning: true,
	addAttributes: suggestionAttributes( 'deletion' ),
	parseHTML() {
		return [
			{
				tag: 'del[data-eo-deletion]',
				getAttrs: ( element ) =>
					MARK_ID.test( element.getAttribute( 'data-eo-deletion' ) )
						? null
						: false,
			},
		];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'del',
			{ ...HTMLAttributes, class: 'eo-editor__deletion' },
			0,
		];
	},
} );

/**
 * Whether a slice holds only inline content (text typed or pasted into one paragraph).
 *
 * @param {Object} slice ProseMirror Slice.
 * @return {boolean} Inline only.
 */
export function isInlineSlice( slice ) {
	if ( slice.size === 0 && slice.content.size === 0 ) {
		return true;
	}
	if ( slice.openStart !== slice.openEnd ) {
		return false;
	}
	let content = slice.content;
	for ( let depth = 0; depth < slice.openStart; depth++ ) {
		if ( content.childCount !== 1 ) {
			return false;
		}
		content = content.firstChild.content;
	}
	let inline = true;
	content.forEach( ( node ) => {
		if ( ! node.isInline ) {
			inline = false;
		}
	} );
	return inline;
}

/**
 * Whether a step can be shown as a suggestion: text replaced, or a comment mark (comments work
 * in both modes).
 *
 * @param {Object} step ProseMirror Step.
 * @return {boolean} Trackable.
 */
export function isTrackableStep( step ) {
	if ( step instanceof ReplaceStep ) {
		return isInlineSlice( step.slice );
	}
	if ( step instanceof AddMarkStep || step instanceof RemoveMarkStep ) {
		return step.mark.type.name === 'eoComment';
	}
	return false;
}

function untracked( tr ) {
	return Boolean( tr.getMeta( SKIP_META ) || tr.getMeta( 'history$' ) );
}

function suggestionMark( marks, name ) {
	return marks.find( ( mark ) => mark.type.name === name ) || null;
}

/**
 * The ID of the same person's suggestion right next to a range, to grow it instead of starting
 * another one.
 *
 * @param {Object} doc    Doc.
 * @param {number} from   Range start.
 * @param {number} to     Range end.
 * @param {string} name   `eoInsertion` or `eoDeletion`.
 * @param {number} userId Person.
 * @return {Object|null} The neighbour's attrs.
 */
function neighbour( doc, from, to, name, userId ) {
	const sides = [
		doc.resolve( from ).nodeBefore,
		doc.resolve( to ).nodeAfter,
	];
	for ( const node of sides ) {
		const mark = node?.isText ? suggestionMark( node.marks, name ) : null;
		if (
			mark &&
			Number( mark.attrs.user_id ) === Number( userId ) &&
			mark.attrs.mark_id
		) {
			return mark.attrs;
		}
	}
	return null;
}

function newAttrs( options, attrs ) {
	return (
		attrs || {
			mark_id: options.newId(),
			user_id: Number( options.userId() ) || null,
			at: options.now(),
		}
	);
}

/**
 * Mark a range as this person's insertion (dropping any suggestion marks the text inherited).
 *
 * @param {Object} tr      Transaction.
 * @param {number} from    Start.
 * @param {number} to      End.
 * @param {Object} options Plugin options.
 */
function markInsertion( tr, from, to, options ) {
	if ( from >= to ) {
		return;
	}
	const { eoInsertion, eoDeletion } = tr.doc.type.schema.marks;
	tr.removeMark( from, to, eoDeletion );
	tr.removeMark( from, to, eoInsertion );
	const attrs = newAttrs(
		options,
		neighbour( tr.doc, from, to, 'eoInsertion', options.userId() )
	);
	tr.addMark( from, to, eoInsertion.create( attrs ) );
}

/**
 * Mark restored text as this person's deletion: text that is their own pending insertion goes
 * for real, someone else's insertion and text already marked deleted stay as they are.
 *
 * @param {Object} tr      Transaction.
 * @param {number} from    Start.
 * @param {number} to      End.
 * @param {Object} options Plugin options.
 * @return {number} Characters removed for real (own insertions).
 */
function markDeletion( tr, from, to, options ) {
	const userId = Number( options.userId() );
	const toMark = [];
	const toRemove = [];
	tr.doc.nodesBetween( from, to, ( node, pos ) => {
		if ( ! node.isText ) {
			return true;
		}
		const start = Math.max( from, pos );
		const end = Math.min( to, pos + node.nodeSize );
		if ( start >= end ) {
			return false;
		}
		const inserted = suggestionMark( node.marks, 'eoInsertion' );
		if ( inserted ) {
			if ( Number( inserted.attrs.user_id ) === userId ) {
				toRemove.push( [ start, end ] );
			}
			return false;
		}
		if ( ! suggestionMark( node.marks, 'eoDeletion' ) ) {
			toMark.push( [ start, end ] );
		}
		return false;
	} );

	if ( toMark.length ) {
		const attrs = newAttrs(
			options,
			neighbour( tr.doc, from, to, 'eoDeletion', userId )
		);
		const mark = tr.doc.type.schema.marks.eoDeletion.create( attrs );
		toMark.forEach( ( [ start, end ] ) => tr.addMark( start, end, mark ) );
	}
	let removed = 0;
	toRemove
		.sort( ( a, b ) => b[ 0 ] - a[ 0 ] )
		.forEach( ( [ start, end ] ) => {
			tr.delete( start, end );
			removed += end - start;
		} );
	return removed;
}

/**
 * Turn what a person just typed or deleted into suggestions: the transaction that tracks the
 * changes of `transactions` (applied to `newState`), or null when there's nothing to track.
 *
 * @param {Object[]} transactions Transactions just applied.
 * @param {Object}   oldState     State before them.
 * @param {Object}   newState     State after them.
 * @param {Object}   options      `{userId, now, newId}`.
 * @return {Object|null} Transaction.
 */
export function trackChanges( transactions, oldState, newState, options ) {
	let ops = [];
	transactions.forEach( ( tr ) => {
		if ( ! tr.docChanged ) {
			return;
		}
		tr.steps.forEach( ( step, index ) => {
			const map = step.getMap();
			ops = ops.map( ( op ) => ( {
				...op,
				pos: map.map( op.pos, -1 ),
				insFrom: map.map( op.insFrom, 1 ),
				insTo: map.map( op.insTo, -1 ),
			} ) );
			if ( untracked( tr ) || ! ( step instanceof ReplaceStep ) ) {
				return;
			}
			const before = tr.docs[ index ];
			const deleted =
				step.to > step.from ? before.slice( step.from, step.to ) : null;
			ops.push( {
				pos: step.from,
				deleted,
				insFrom: step.from,
				insTo: step.from + step.slice.size,
			} );
		} );
	} );
	ops = ops.filter(
		( op ) =>
			( op.deleted && op.deleted.content.size ) || op.insTo > op.insFrom
	);
	if ( ! ops.length ) {
		return null;
	}

	const tr = newState.tr;
	tr.setMeta( SKIP_META, true );
	const first = transactions[ 0 ];
	let caret = null;
	ops.sort( ( a, b ) => b.pos - a.pos );
	for ( const op of ops ) {
		const startStep = tr.steps.length;
		let insFrom = tr.mapping.map( op.insFrom, 1 );
		let insTo = tr.mapping.map( op.insTo, -1 );
		if ( op.deleted && op.deleted.content.size ) {
			const at = tr.mapping.map( op.pos, -1 );
			const size = tr.doc.content.size;
			try {
				tr.replace( at, at, op.deleted );
			} catch {
				continue;
			}
			const end = at + ( tr.doc.content.size - size );
			markDeletion( tr, at, end, options );
			const since = tr.mapping.slice( startStep );
			insFrom = since.map( insFrom, 1 );
			insTo = since.map( insTo, -1 );
			// Backspace (nothing typed, the caret was after the text): keep going left.
			const head = oldState.selection.head;
			if (
				ops.length === 1 &&
				op.insTo === op.insFrom &&
				oldState.selection.empty &&
				first &&
				head > op.pos
			) {
				caret = tr.mapping.slice( startStep ).map( at, -1 );
			}
		}
		markInsertion( tr, insFrom, insTo, options );
	}
	if ( caret !== null ) {
		tr.setSelection( TextSelection.create( tr.doc, caret ) );
	}
	return tr.docChanged || tr.steps.length ? tr : null;
}

/**
 * Apply decisions in the doc, in one transaction that isn't tracked: an accepted insertion and
 * a rejected deletion lose their mark; a rejected insertion and an accepted deletion lose their
 * text.
 *
 * @param {Object} editor    Tiptap editor.
 * @param {Array}  decisions `[{mark_id, decision: 'accept'|'reject'}]`.
 * @return {boolean} Whether the doc changed.
 */
export function decideSuggestions( editor, decisions ) {
	if ( ! editor || editor.isDestroyed || ! decisions?.length ) {
		return false;
	}
	const wanted = new Map(
		decisions.map( ( item ) => [ item.mark_id, item.decision ] )
	);
	const { state } = editor;
	const keepText = [];
	const dropText = [];
	state.doc.descendants( ( node, pos ) => {
		if ( ! node.isText ) {
			return true;
		}
		node.marks.forEach( ( mark ) => {
			const kind = KINDS[ mark.type.name ];
			const decision = kind ? wanted.get( mark.attrs.mark_id ) : null;
			if ( ! decision ) {
				return;
			}
			const range = { from: pos, to: pos + node.nodeSize, mark };
			const keep = ( kind === 'insertion' ) === ( decision === 'accept' );
			( keep ? keepText : dropText ).push( range );
		} );
		return false;
	} );
	if ( ! keepText.length && ! dropText.length ) {
		return false;
	}
	const tr = state.tr;
	tr.setMeta( SKIP_META, true );
	keepText.forEach( ( { from, to, mark } ) =>
		tr.removeMark( from, to, mark )
	);
	dropText
		.sort( ( a, b ) => b.from - a.from )
		.forEach( ( { from, to } ) => tr.delete( from, to ) );
	editor.view.dispatch( tr );
	return true;
}

/**
 * Where a suggestion is: from its first to its last character, or null.
 *
 * @param {Object} editor Tiptap editor.
 * @param {string} markId Mark ID.
 * @return {{from: number, to: number}|null} Range.
 */
export function suggestionRange( editor, markId ) {
	let from = null;
	let to = null;
	editor.state.doc.descendants( ( node, pos ) => {
		if (
			node.isText &&
			node.marks.some(
				( mark ) =>
					KINDS[ mark.type.name ] && mark.attrs.mark_id === markId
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
 * Hover titles ("Suggested by Maya Chen · 4 Dec, 10:21") on suggestions, from `describe()`.
 *
 * @param {Object}   doc      Doc.
 * @param {Function} describe `( attrs, kind ) => string`.
 * @param {string}   [active] Mark ID shown as active.
 * @return {Object} DecorationSet.
 */
export function suggestionDecorations( doc, describe, active ) {
	const decorations = [];
	doc.descendants( ( node, pos ) => {
		if ( ! node.isText ) {
			return true;
		}
		node.marks.forEach( ( mark ) => {
			const kind = KINDS[ mark.type.name ];
			if ( ! kind ) {
				return;
			}
			const title = describe ? describe( mark.attrs, kind ) : '';
			const attrs = {};
			if ( title ) {
				attrs.title = title;
			}
			if ( active && mark.attrs.mark_id === active ) {
				attrs.class = 'eo-editor__suggestion--active';
			}
			if ( Object.keys( attrs ).length ) {
				decorations.push(
					Decoration.inline( pos, pos + node.nodeSize, attrs )
				);
			}
		} );
		return false;
	} );
	return DecorationSet.create( doc, decorations );
}

/**
 * The extension that tracks changes while suggesting. Options are functions read on every
 * transaction: `isSuggesting()`, `userId()`, `describe( attrs, kind )`, `active()` and
 * `revision()` (change it when `describe()` would say something else); `now()` and `newId()`
 * can be replaced in tests.
 */
export const Suggestions = Extension.create( {
	name: 'eoSuggestions',
	addOptions() {
		return {
			isSuggesting: () => false,
			userId: () => 0,
			now: () => new Date().toISOString().replace( /\.\d{3}Z$/, 'Z' ),
			newId: newSuggestionId,
			describe: null,
			active: () => null,
			revision: () => 0,
		};
	},
	addProseMirrorPlugins() {
		const options = this.options;
		let cache = { doc: null, key: '', set: null };
		return [
			new Plugin( {
				key: suggestionsKey,
				filterTransaction( tr ) {
					if (
						! tr.docChanged ||
						! options.isSuggesting() ||
						untracked( tr ) ||
						tr.getMeta( 'appendedTransaction' )
					) {
						return true;
					}
					return tr.steps.every( isTrackableStep );
				},
				appendTransaction( transactions, oldState, newState ) {
					if ( ! options.isSuggesting() ) {
						return null;
					}
					return trackChanges(
						transactions,
						oldState,
						newState,
						options
					);
				},
				props: {
					decorations( state ) {
						const active = options.active?.() || '';
						const key = `${ active }|${
							options.revision?.() || 0
						}`;
						if ( cache.doc !== state.doc || cache.key !== key ) {
							cache = {
								doc: state.doc,
								key,
								set: suggestionDecorations(
									state.doc,
									options.describe,
									active
								),
							};
						}
						return cache.set;
					},
				},
			} ),
		];
	},
} );
