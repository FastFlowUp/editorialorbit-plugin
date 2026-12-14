/**
 * One Library file (`GET /assets/{id}`, SCR-LIB-03): the pure helpers the details panel,
 * the duplicate notice and the delete warning share.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Rights types with their labels; exactly these five (TC-LIB-005).
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export function rightsOptions() {
	return [
		{ value: 'owned', label: __( 'Owned', 'editorialorbit' ) },
		{ value: 'licensed', label: __( 'Licensed', 'editorialorbit' ) },
		{ value: 'cc', label: __( 'Creative Commons', 'editorialorbit' ) },
		{ value: 'editorial', label: __( 'Editorial only', 'editorialorbit' ) },
		{ value: 'unknown', label: __( 'Unknown', 'editorialorbit' ) },
	];
}

/**
 * Editable rights fields from an asset.
 *
 * @param {Object} asset Asset.
 * @return {{rights_type: string, credit: string, source_url: string, license_notes: string, expires_on: string}} Fields.
 */
export function rightsFields( asset ) {
	const rights = asset?.rights || {};
	return {
		rights_type: rights.type || '',
		credit: rights.credit || '',
		source_url: rights.source_url || '',
		license_notes: rights.notes || '',
		expires_on: rights.expires_on || '',
	};
}

/**
 * The PATCH body for what changed; empty strings clear a nullable field.
 *
 * @param {Object} before Fields as loaded.
 * @param {Object} after  Fields now.
 * @return {Object} Changed fields only.
 */
export function rightsPatch( before, after ) {
	const out = {};
	Object.keys( after ).forEach( ( key ) => {
		if ( ( before[ key ] ?? '' ) === ( after[ key ] ?? '' ) ) {
			return;
		}
		const value = after[ key ] ?? '';
		out[ key ] =
			( key === 'rights_type' || key === 'expires_on' ) && value === ''
				? null
				: value;
	} );
	return out;
}

/**
 * Published posts using the file (TC-LIB-007c), each post once.
 *
 * @param {Object} asset Asset.
 * @return {number} Count.
 */
export function publishedUsage( asset ) {
	const ids = new Set(
		( asset?.usage || [] )
			.filter( ( use ) => use?.status === 'publish' )
			.map( ( use ) => use.post_id )
	);
	return ids.size;
}

/**
 * Usage rows, each post once (a post can use a file as featured image and in a block).
 *
 * @param {Object} asset Asset.
 * @return {Array} Rows.
 */
export function usageRows( asset ) {
	const seen = new Set();
	return ( asset?.usage || [] ).filter( ( use ) => {
		if ( seen.has( use.post_id ) ) {
			return false;
		}
		seen.add( use.post_id );
		return true;
	} );
}

/**
 * The storage line (EO-STO-005), or null when the file isn't offloaded.
 *
 * @param {Object|undefined} offload `asset.offload`.
 * @return {{tone: string, text: string}|null} Line.
 */
export function offloadLine( offload ) {
	if ( ! offload ) {
		return null;
	}
	if ( offload.state === 'offloaded' ) {
		return {
			tone: 'ok',
			text:
				offload.local_present === false
					? __( 'In storage · local copy removed', 'editorialorbit' )
					: __( 'In storage', 'editorialorbit' ),
		};
	}
	if ( offload.state === 'failed' ) {
		return {
			tone: 'error',
			text: sprintf(
				/* translators: %s: why the file couldn't be moved to storage. */
				__( 'Couldn’t be moved: %s', 'editorialorbit' ),
				offload.error?.message ||
					__( 'the storage service refused it.', 'editorialorbit' )
			),
		};
	}
	if ( offload.state === 'queued' ) {
		return {
			tone: 'neutral',
			text: __( 'Waiting to move to storage', 'editorialorbit' ),
		};
	}
	return null;
}

/**
 * The first duplicate of a freshly hashed upload, or 0.
 *
 * @param {Object} asset Asset.
 * @return {number} Existing attachment ID.
 */
export function firstDuplicate( asset ) {
	const ids = ( asset?.duplicates || [] )
		.map( ( id ) => parseInt( id?.id ?? id, 10 ) )
		.filter( ( id ) => id > 0 && id !== asset?.id );
	return ids.length ? Math.min( ...ids ) : 0;
}

/**
 * Wait for a new upload to be hashed (LIB rule 5: hashing runs after the upload), then
 * return the asset. Gives up after `attempts` tries.
 *
 * @param {number}   id                 Attachment.
 * @param {Object}   options
 * @param {Function} options.load       `( id ) => Promise<asset>`.
 * @param {number}   [options.interval] Milliseconds between tries.
 * @param {number}   [options.attempts] Tries.
 * @param {Function} [options.wait]     `( ms ) => Promise`, replaceable in tests.
 * @param {Function} [options.stopped]  Returns true to stop early.
 * @return {Promise<Object|null>} The hashed asset, or null.
 */
export async function waitForHash(
	id,
	{
		load,
		interval = 2000,
		attempts = 10,
		wait = ( ms ) =>
			new Promise( ( resolve ) => setTimeout( resolve, ms ) ),
		stopped = () => false,
	}
) {
	for ( let attempt = 0; attempt < attempts; attempt++ ) {
		if ( attempt > 0 ) {
			await wait( interval );
		}
		if ( stopped() ) {
			return null;
		}
		try {
			const asset = await load( id );
			if ( asset?.sha256 ) {
				return asset;
			}
		} catch ( error ) {
			// 404 once the file is gone, 403 without access: stop.
			if ( [ 403, 404 ].includes( error?.data?.status ) ) {
				return null;
			}
		}
	}
	return null;
}
