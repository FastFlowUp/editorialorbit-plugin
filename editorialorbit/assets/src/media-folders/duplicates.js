/**
 * Duplicate check after an upload (EO-LIB-006, TC-LIB-006b): each new upload is polled until
 * the hashing job has run; a match becomes a notice "This file matches {title}. Use existing ·
 * Keep both" in the folder pane, resolved through `POST /duplicates/resolve-upload`.
 */
import { api } from './store';
import { firstDuplicate, waitForHash } from './asset';

let notices = [];
const listeners = new Set();
const watching = new Set();

const emit = () => listeners.forEach( ( listener ) => listener() );

export const duplicateNotices = {
	getState: () => notices,
	subscribe: ( listener ) => {
		listeners.add( listener );
		return () => listeners.delete( listener );
	},
	dismiss: ( newId ) => {
		notices = notices.filter( ( notice ) => notice.newId !== newId );
		emit();
	},
};

/**
 * Watch a fresh upload for a duplicate.
 *
 * @param {number}   id        New attachment.
 * @param {Object}   [options] Options for waitForHash (tests).
 * @param {Function} [client]  REST client.
 * @return {Promise<Object|null>} The notice, or null.
 */
export async function watchUpload( id, options = {}, client = api ) {
	if ( ! id || watching.has( id ) ) {
		return null;
	}
	watching.add( id );
	try {
		const asset = await waitForHash( id, {
			load: ( assetId ) => client( `/assets/${ assetId }` ),
			...options,
		} );
		const existing = firstDuplicate( asset );
		if ( ! existing ) {
			return null;
		}
		let title = '';
		try {
			title = ( await client( `/assets/${ existing }` ) )?.title || '';
		} catch {
			title = '';
		}
		const notice = { newId: id, existingId: existing, title };
		notices = [
			...notices.filter( ( item ) => item.newId !== id ),
			notice,
		];
		emit();
		return notice;
	} finally {
		watching.delete( id );
	}
}

/**
 * Resolve a notice.
 *
 * @param {Object}   notice   The notice.
 * @param {string}   action   `use_existing` or `keep_both`.
 * @param {Function} [client] REST client.
 * @return {Promise<number>} The attachment to use.
 */
export async function resolveUpload( notice, action, client = api ) {
	const result = await client( '/duplicates/resolve-upload', {
		method: 'POST',
		data: {
			new_id: notice.newId,
			existing_id: notice.existingId,
			action,
		},
	} );
	duplicateNotices.dismiss( notice.newId );
	return parseInt( result?.use_id, 10 ) || notice.existingId;
}
