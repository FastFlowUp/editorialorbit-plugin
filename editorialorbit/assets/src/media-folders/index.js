/**
 * Library folders inside WordPress's own Media Library and every media modal (SCR-LIB-01,
 * SCR-LIB-03, SCR-LIB-06; EO-LIB-001, EO-LIB-002, EO-LIB-003, EO-LIB-005, EO-LIB-006,
 * EO-LIB-007, EO-LIB-009). LibraryServiceProvider enqueues this entry on `wp_enqueue_media`
 * in wp-admin and prints `window.editorialOrbitMediaFolders` before it.
 *
 * The entry loads in the footer after the media scripts, before the Media Library grid and
 * any modal are created (both wait for DOM ready or a click), so the patches are in place
 * when the first attachments browser is built.
 */
import { patchMedia } from './media';
import { mountListView } from './list-view';
import './media-folders.scss';

const boot = window.editorialOrbitMediaFolders;

// Without Orbit UI (its script failed or was dequeued) WordPress's media screens stay as they are.
if ( boot && window.editorialOrbit?.ui ) {
	const start = () => {
		patchMedia( boot );
		if ( boot.screen === 'library' ) {
			mountListView( boot );
		}
	};
	if ( window.wp?.media?.view ) {
		patchMedia( boot );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}
