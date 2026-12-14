/**
 * Comments anchored to text (M1-T81, EO-WF-025): what the Write tab's editor and the
 * Comments panel share about them, one store per task.
 *
 * - `present`: the mark IDs in the text as it is now (null until the Write tab has the text).
 *   A comment whose mark isn't here any more shows "Text removed" with its quote.
 * - `open`: mark ID → comment ID of the anchored comments that aren't resolved. Only these
 *   are highlighted in the text.
 * - `active`: the mark ID focused last, from either side (amber ring on the thread, the text
 *   selected in the editor).
 *
 * Listeners get `( state, event )`; events are `{ type: 'present'|'open'|'focus'|'added',
 * markId?, from?, comment? }`. Mark IDs travel as strings, comment IDs as numbers.
 */

const stores = new Map();

/**
 * A new mark ID for a comment anchored in the editor: `c_` and 10 random base-36
 * characters (the server accepts `[A-Za-z0-9_-]{1,64}`).
 *
 * @return {string} Mark ID.
 */
export function newMarkId() {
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
	return `c_${ random.slice( 0, 10 ) }`;
}

/**
 * The mark IDs of the `eoComment` marks in a doc (ProseMirror JSON).
 *
 * @param {Object} doc Doc.
 * @return {Set<string>} Mark IDs.
 */
export function anchorIdsOf( doc ) {
	const ids = new Set();
	const walk = ( node ) => {
		if ( ! node || typeof node !== 'object' ) {
			return;
		}
		if ( Array.isArray( node.marks ) ) {
			node.marks.forEach( ( mark ) => {
				const id = mark?.attrs?.mark_id;
				if ( mark?.type === 'eoComment' && typeof id === 'string' ) {
					ids.add( id );
				}
			} );
		}
		if ( Array.isArray( node.content ) ) {
			node.content.forEach( walk );
		}
	};
	walk( doc );
	return ids;
}

/**
 * Open anchors (mark ID → comment ID) from threads as `GET /tasks/{id}/comments` lists them.
 *
 * @param {Object[]} threads Threads.
 * @return {Map<string, number>} Open anchors.
 */
export function openAnchorsOf( threads ) {
	const open = new Map();
	( threads || [] ).forEach( ( thread ) => {
		const markId = thread?.anchor?.mark_id;
		if ( markId && ! thread.resolved_at && ! thread.deleted ) {
			open.set( String( markId ), Number( thread.id ) );
		}
	} );
	return open;
}

const sameSet = ( a, b ) =>
	a === b ||
	( a !== null &&
		b !== null &&
		a.size === b.size &&
		[ ...a ].every( ( value ) => b.has( value ) ) );

const sameMap = ( a, b ) =>
	a.size === b.size &&
	[ ...a ].every( ( [ key, value ] ) => b.get( key ) === value );

function createStore() {
	let state = { present: null, open: new Map(), active: null };
	const listeners = new Set();
	const emit = ( event ) =>
		[ ...listeners ].forEach( ( listener ) => listener( state, event ) );

	return {
		getState: () => state,
		subscribe( listener ) {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
		/**
		 * The mark IDs in the text now.
		 *
		 * @param {Set<string>|null} ids IDs.
		 */
		setPresent( ids ) {
			if ( sameSet( state.present, ids ) ) {
				return;
			}
			state = { ...state, present: ids };
			emit( { type: 'present' } );
		},
		/**
		 * Replace the open anchors.
		 *
		 * @param {Map<string, number>} open Mark ID → comment ID.
		 */
		setOpen( open ) {
			if ( sameMap( state.open, open ) ) {
				return;
			}
			state = { ...state, open: new Map( open ) };
			emit( { type: 'open' } );
		},
		/**
		 * One anchor opened (posted, reopened) or closed (resolved, deleted).
		 *
		 * @param {string}      markId    Mark ID.
		 * @param {number|null} commentId Comment ID; null closes it.
		 */
		toggle( markId, commentId ) {
			const open = new Map( state.open );
			if ( commentId ) {
				open.set( String( markId ), Number( commentId ) );
			} else {
				open.delete( String( markId ) );
			}
			this.setOpen( open );
		},
		/**
		 * Focus an anchor's thread and text.
		 *
		 * @param {string|null} markId Mark ID (null clears).
		 * @param {string}      from   `editor` or `panel`.
		 */
		focus( markId, from ) {
			state = { ...state, active: markId ? String( markId ) : null };
			emit( { type: 'focus', markId: state.active, from } );
		},
		/**
		 * A comment was anchored in the editor: the panel adds it.
		 *
		 * @param {Object} comment The saved comment.
		 */
		added( comment ) {
			const markId = comment?.anchor?.mark_id;
			if ( markId ) {
				const open = new Map( state.open );
				open.set( String( markId ), Number( comment.id ) );
				state = { ...state, open, active: String( markId ) };
			}
			emit( { type: 'added', comment, markId } );
		},
	};
}

/**
 * The store of a task (made on first use).
 *
 * @param {number|string} taskId Task ID.
 * @return {ReturnType<typeof createStore>} Store.
 */
export function anchorStore( taskId ) {
	const key = String( taskId );
	if ( ! stores.has( key ) ) {
		stores.set( key, createStore() );
	}
	return stores.get( key );
}

/** Forget every store (tests). */
export function resetAnchorStores() {
	stores.clear();
}
