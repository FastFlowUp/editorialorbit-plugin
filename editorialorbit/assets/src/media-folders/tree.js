/**
 * Library folders (EO-LIB-001, EO-LIB-002): the pure parts of the folder tree, so they can be
 * tested without a page. `GET /folders` returns a flat list, parents first:
 * `[{id, name, parent, count, count_with_children}]`; `count` is the files filed directly in
 * the folder, `count_with_children` adds every folder under it.
 */

/** Deepest folder level (`eorb_folder_depth`, TC-LIB-001b). */
export const MAX_DEPTH = 5;

/**
 * Normalise one folder from the API.
 *
 * @param {Object} folder Folder.
 * @return {{id: number, name: string, parent: number, count: number, count_with_children: number}} Folder.
 */
export function normaliseFolder( folder ) {
	const count = Math.max( 0, parseInt( folder?.count, 10 ) || 0 );
	return {
		id: parseInt( folder?.id, 10 ) || 0,
		name: String( folder?.name ?? '' ),
		parent: parseInt( folder?.parent, 10 ) || 0,
		count,
		count_with_children:
			parseInt( folder?.count_with_children, 10 ) || count,
	};
}

/**
 * Folders keyed by parent ID, each list sorted by name.
 *
 * @param {Array} flat Flat folders.
 * @return {Map<number, Array>} Children by parent.
 */
function byParent( flat ) {
	const ids = new Set( flat.map( ( folder ) => folder.id ) );
	const map = new Map();
	for ( const folder of flat ) {
		// A folder whose parent isn't in the list sits at the top.
		const parent = ids.has( folder.parent ) ? folder.parent : 0;
		if ( ! map.has( parent ) ) {
			map.set( parent, [] );
		}
		map.get( parent ).push( folder );
	}
	for ( const list of map.values() ) {
		list.sort( ( a, b ) =>
			a.name.localeCompare( b.name, undefined, { sensitivity: 'base' } )
		);
	}
	return map;
}

/**
 * The nested tree from the flat list.
 *
 * @param {Array} flat Flat folders.
 * @return {Array<Object>} Top-level folders, each with `children` and `level` (1 at the top).
 */
export function buildTree( flat ) {
	const map = byParent( flat );
	const seen = new Set();
	const walk = ( parent, level ) =>
		( map.get( parent ) || [] )
			.filter( ( folder ) => ! seen.has( folder.id ) )
			.map( ( folder ) => {
				seen.add( folder.id );
				return {
					...folder,
					level,
					children: walk( folder.id, level + 1 ),
				};
			} );
	return walk( 0, 1 );
}

/**
 * Recompute `count_with_children` from the direct counts (after an optimistic change).
 *
 * @param {Array} flat Flat folders.
 * @return {Array} New flat list.
 */
export function rollUp( flat ) {
	const map = byParent( flat );
	const totals = new Map();
	const visiting = new Set();
	const total = ( folder ) => {
		if ( totals.has( folder.id ) ) {
			return totals.get( folder.id );
		}
		if ( visiting.has( folder.id ) ) {
			return 0;
		}
		visiting.add( folder.id );
		const sum = ( map.get( folder.id ) || [] ).reduce(
			( acc, child ) => acc + total( child ),
			folder.count
		);
		totals.set( folder.id, sum );
		return sum;
	};
	return flat.map( ( folder ) => ( {
		...folder,
		count_with_children: total( folder ),
	} ) );
}

/**
 * Apply the direct counts `POST /assets/move` returns (`{folder_id: count}`).
 *
 * @param {Array}  flat   Flat folders.
 * @param {Object} counts Direct counts by folder ID.
 * @return {Array} New flat list, rolled up.
 */
export function applyCounts( flat, counts ) {
	if ( ! counts || typeof counts !== 'object' ) {
		return flat;
	}
	return rollUp(
		flat.map( ( folder ) =>
			Object.prototype.hasOwnProperty.call( counts, folder.id )
				? {
						...folder,
						count: Math.max(
							0,
							parseInt( counts[ folder.id ], 10 ) || 0
						),
				  }
				: folder
		)
	);
}

/**
 * Optimistic counts for a move of `n` files into `to` (0 = Unfiled). `from` is where the
 * files were when the view tells us (a folder without subfolders, or Unfiled); `null` when
 * unknown, then only the target grows until the server's counts arrive.
 *
 * @param {{folders: Array, unfiled: number, total: number}} state Counts.
 * @param {{n: number, from: (number|null), to: number}}     move  The move.
 * @return {{folders: Array, unfiled: number, total: number}} New state; the same object when nothing changes.
 */
export function planMove( state, { n, from, to } ) {
	const count = Math.max( 0, parseInt( n, 10 ) || 0 );
	if ( ! count || from === to ) {
		return state;
	}
	let unfiled = state.unfiled;
	const delta = new Map();
	const add = ( id, value ) => {
		if ( id === 0 ) {
			unfiled = Math.max( 0, unfiled + value );
		} else {
			delta.set( id, ( delta.get( id ) || 0 ) + value );
		}
	};
	if ( from !== null && from !== undefined ) {
		add( from, -count );
	}
	add( to, count );
	const folders = rollUp(
		state.folders.map( ( folder ) =>
			delta.has( folder.id )
				? {
						...folder,
						count: Math.max(
							0,
							folder.count + delta.get( folder.id )
						),
				  }
				: folder
		)
	);
	return { ...state, folders, unfiled };
}

/**
 * A folder and every folder under it.
 *
 * @param {Array}  flat Flat folders.
 * @param {number} id   Folder.
 * @return {number[]} IDs, the folder first.
 */
export function withDescendants( flat, id ) {
	const map = byParent( flat );
	const out = [];
	const walk = ( parent ) => {
		if ( out.includes( parent ) ) {
			return;
		}
		out.push( parent );
		( map.get( parent ) || [] ).forEach( ( child ) => walk( child.id ) );
	};
	walk( id );
	return out;
}

/**
 * Level of a folder: 1 at the top, 0 when unknown.
 *
 * @param {Array}  flat Flat folders.
 * @param {number} id   Folder.
 * @return {number} Level.
 */
export function levelOf( flat, id ) {
	const byId = new Map( flat.map( ( folder ) => [ folder.id, folder ] ) );
	let level = 0;
	let current = byId.get( id );
	while ( current && level <= flat.length ) {
		level++;
		current = byId.get( current.parent );
	}
	return level;
}

/**
 * The folder's path for display: "Campaigns › Q4 Launch".
 *
 * @param {Array}  flat Flat folders.
 * @param {number} id   Folder.
 * @return {string} Path, or '' when unknown.
 */
export function folderPath( flat, id ) {
	const byId = new Map( flat.map( ( folder ) => [ folder.id, folder ] ) );
	const names = [];
	let current = byId.get( id );
	while ( current && names.length <= flat.length ) {
		names.unshift( current.name );
		current = byId.get( current.parent );
	}
	return names.join( ' › ' );
}

/**
 * Folders in tree order with their level, for a flat picker ("Move to folder").
 *
 * @param {Array} flat Flat folders.
 * @return {Array<{id: number, name: string, level: number}>} Rows.
 */
export function flattenTree( flat ) {
	const out = [];
	const walk = ( nodes ) =>
		nodes.forEach( ( node ) => {
			out.push( { id: node.id, name: node.name, level: node.level } );
			walk( node.children );
		} );
	walk( buildTree( flat ) );
	return out;
}
