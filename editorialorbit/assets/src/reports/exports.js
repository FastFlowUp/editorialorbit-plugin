/**
 * Queue a CSV export and offer the file when it's ready (`GET /exports/{id}` until done).
 */
import { __ } from '@wordpress/i18n';
import { errorMessage } from '../common/api';

/**
 * Wait for an export.
 *
 * @param {Function} api      REST client.
 * @param {number}   id       Export ID.
 * @param {number}   attempts Polls left.
 * @return {Promise<Object>} The finished export.
 */
export async function waitForExport( api, id, attempts = 60 ) {
	for ( let i = 0; i < attempts; i++ ) {
		const exported = await api( `/exports/${ id }` );
		if (
			exported.status === 'done' ||
			exported.status === 'failed' ||
			exported.status === 'expired'
		) {
			return exported;
		}
		await new Promise( ( resolve ) =>
			setTimeout( resolve, Math.min( 4000, 800 + i * 400 ) )
		);
	}
	throw new Error(
		__(
			'The export is taking longer than usual. Find it later under Exports.',
			'editorialorbit'
		)
	);
}

/**
 * Ask for an export, tell the person, then offer the download.
 *
 * @param {Function} api   REST client.
 * @param {string}   path  Route that queues it.
 * @param {Object}   data  Body.
 * @param {Object}   toast Toast API.
 */
export async function runExport( api, path, data, toast ) {
	try {
		const queued = await api( path, { method: 'POST', data } );
		toast.show( {
			message: __( 'Preparing your CSV…', 'editorialorbit' ),
		} );
		const done = await waitForExport( api, queued.export_id );
		if ( done.status !== 'done' || ! done.download_url ) {
			throw new Error(
				done.error ||
					__( 'The export couldn’t be made.', 'editorialorbit' )
			);
		}
		toast.show( {
			variant: 'success',
			message: __( 'Export ready', 'editorialorbit' ),
			action: {
				label: __( 'Download', 'editorialorbit' ),
				onClick: () => window.location.assign( done.download_url ),
			},
		} );
		window.location.assign( done.download_url );
	} catch ( failed ) {
		toast.show( { variant: 'error', message: errorMessage( failed ) } );
	}
}
