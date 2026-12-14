/**
 * The folder list every pane on the page shares (the grid, the list view and each media
 * modal), so a count changed in one shows in all of them without a reload (TC-LIB-002).
 */
import { useSyncExternalStore } from '@wordpress/element';
import { createApi } from '../common/api';
import { applyCounts, normaliseFolder } from './tree';
import { batches } from './move';

export const api = createApi( {} );

/**
 * A small store: `{folders, total, unfiled, status: 'idle'|'loading'|'ready'|'error', error}`.
 *
 * @param {Function} client REST client (`createApi`), replaceable in tests.
 * @return {Object} Store.
 */
export function createFolderStore( client = api ) {
	let state = {
		folders: [],
		total: 0,
		unfiled: 0,
		status: 'idle',
		error: null,
	};
	const listeners = new Set();
	let loading = null;

	const set = ( next ) => {
		state = { ...state, ...next };
		listeners.forEach( ( listener ) => listener() );
	};

	const load = () => {
		if ( state.status === 'idle' || state.status === 'error' ) {
			set( { status: 'loading', error: null } );
		}
		loading = client
			.list( '/folders' )
			.then( ( { data, headers } ) => {
				const total = parseInt(
					headers?.get?.( 'X-EO-Total-Files' ) ?? '',
					10
				);
				const unfiled = parseInt(
					headers?.get?.( 'X-EO-Unfiled' ) ?? '',
					10
				);
				set( {
					folders: ( Array.isArray( data ) ? data : [] ).map(
						normaliseFolder
					),
					total: Number.isFinite( total ) ? total : state.total,
					unfiled: Number.isFinite( unfiled )
						? unfiled
						: state.unfiled,
					status: 'ready',
				} );
			} )
			.catch( ( error ) => {
				if ( state.status !== 'ready' ) {
					set( { status: 'error', error } );
				}
			} )
			.finally( () => {
				loading = null;
			} );
		return loading;
	};

	return {
		getState: () => state,
		subscribe: ( listener ) => {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
		/**
		 * Replace the counts part of the state (optimistic moves).
		 *
		 * @param {Object} next `{folders, unfiled, total}`.
		 */
		setCounts: ( next ) =>
			set( {
				folders: next.folders,
				unfiled: next.unfiled,
				total: next.total ?? state.total,
			} ),
		load: () => loading || load(),
		reload: load,
		create: async ( name, parent ) => {
			const folder = normaliseFolder(
				await client( '/folders', {
					method: 'POST',
					data: { name, parent },
				} )
			);
			set( { folders: [ ...state.folders, folder ] } );
			return folder;
		},
		rename: async ( id, name ) => {
			const folder = normaliseFolder(
				await client( `/folders/${ id }`, {
					method: 'PATCH',
					data: { name },
				} )
			);
			set( {
				folders: state.folders.map( ( item ) =>
					item.id === id
						? { ...item, name: folder.name || name }
						: item
				),
			} );
			return folder;
		},
		remove: async ( id ) => {
			const result = await client( `/folders/${ id }`, {
				method: 'DELETE',
			} );
			await load();
			return result;
		},
		/**
		 * `POST /assets/move` in batches of 500; resolves with the last counts.
		 *
		 * @param {number[]} ids Attachments.
		 * @param {number}   to  Folder; 0 = Unfiled.
		 * @return {Promise<{moved: number, counts: ?Object}>} Outcome.
		 */
		move: async ( ids, to ) => {
			let moved = 0;
			let counts = null;
			for ( const batch of batches( ids ) ) {
				const result = await client( '/assets/move', {
					method: 'POST',
					data: { ids: batch, folder_id: to },
				} );
				moved += parseInt( result?.moved, 10 ) || 0;
				counts = result?.counts || counts;
			}
			if ( counts ) {
				set( { folders: applyCounts( state.folders, counts ) } );
			}
			// Unfiled isn't in `counts`: read it back.
			load();
			return { moved, counts };
		},
	};
}

export const folderStore = createFolderStore();

/**
 * The shared folder state in a component.
 *
 * @return {Object} State.
 */
export function useFolders() {
	return useSyncExternalStore( folderStore.subscribe, folderStore.getState );
}
