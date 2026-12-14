/**
 * upload.php list view (SCR-LIB-06): the folder pane beside the table, filters as URL
 * parameters (MediaModalFilters::list_view reads them), rows draggable onto a folder, a
 * "Move to folder" bulk action, and the published-posts warning on "Delete permanently".
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { mount } from '@editorialorbit/ui/wp';
import { FolderPane } from './FolderPane';
import { QUERY_KEYS, filterFromParams, filterToUrl } from './query';
import { startDrag, clearDrag } from './drag';
import { publishedUsage } from './asset';
import { api } from './store';
import { confirmDialog, showToast } from './feedback';

const MOVE_ACTION = 'eorb-move-to-folder';

const rowId = ( row ) => {
	const match = /^post-(\d+)$/.exec( row?.id || '' );
	return match ? parseInt( match[ 1 ], 10 ) : 0;
};

/**
 * Checked rows.
 *
 * @param {HTMLElement} form `#posts-filter`.
 * @return {number[]} IDs.
 */
function checkedIds( form ) {
	return [
		...form.querySelectorAll( '#the-list input[name="media[]"]:checked' ),
	]
		.map( ( input ) => parseInt( input.value, 10 ) )
		.filter( ( id ) => id > 0 );
}

/**
 * Mount on the list view.
 *
 * @param {Object} boot Boot data.
 * @return {boolean} Mounted.
 */
export function mountListView( boot ) {
	const form = document.getElementById( 'posts-filter' );
	const table = form?.querySelector( '.wp-list-table.media' );
	if ( ! form || ! table || form.dataset.eoFolders ) {
		return false;
	}
	form.dataset.eoFolders = '1';

	const layout = document.createElement( 'div' );
	layout.className = 'eo-mf-list';
	const paneNode = document.createElement( 'aside' );
	paneNode.className = 'eo-mf-pane';
	form.parentNode.insertBefore( layout, form );
	layout.appendChild( paneNode );
	layout.appendChild( form );

	const host = {
		el: paneNode,
		filter: filterFromParams(
			new URLSearchParams( window.location.search )
		),
		apply( filter ) {
			window.location.assign(
				filterToUrl( filter, window.location.href )
			);
		},
		selectedIds: () => checkedIds( form ),
		onSelection( listener ) {
			const handler = () => listener( checkedIds( form ) );
			form.addEventListener( 'change', handler );
			return () => form.removeEventListener( 'change', handler );
		},
		hide( ids ) {
			const rows = ids
				.map( ( id ) => document.getElementById( `post-${ id }` ) )
				.filter( Boolean );
			rows.forEach( ( row ) => {
				row.hidden = true;
				const box = row.querySelector( 'input[name="media[]"]' );
				if ( box ) {
					box.checked = false;
				}
			} );
			form.dispatchEvent( new Event( 'change' ) );
			return () =>
				rows.forEach( ( row ) => {
					row.hidden = false;
				} );
		},
		refresh: () => window.location.reload(),
	};

	mount( paneNode, <FolderPane boot={ boot } host={ host } /> );

	// Keep our filters when the table's own Filter or Search submits the form.
	const params = new URLSearchParams( window.location.search );
	QUERY_KEYS.forEach( ( key ) => {
		if (
			params.get( key ) &&
			! form.querySelector( `[name="${ key }"]` )
		) {
			const input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = key;
			input.value = params.get( key );
			form.appendChild( input );
		}
	} );

	if ( boot.canManage ) {
		// Bulk actions › Move to folder: opens the pane's folder menu (keyboard path, TC-LIB-002g).
		form.querySelectorAll(
			'select[name="action"], select[name="action2"]'
		).forEach( ( select ) => {
			const option = document.createElement( 'option' );
			option.value = MOVE_ACTION;
			option.textContent = __( 'Move to folder', 'editorialorbit' );
			select.appendChild( option );
		} );
		form.addEventListener( 'submit', ( event ) => {
			const submitter = event.submitter;
			const which = submitter?.id === 'doaction2' ? 'action2' : 'action';
			const select = form.querySelector( `select[name="${ which }"]` );
			if ( select?.value !== MOVE_ACTION ) {
				return;
			}
			event.preventDefault();
			if ( ! checkedIds( form ).length ) {
				showToast( {
					message: __(
						'Select files to move first.',
						'editorialorbit'
					),
				} );
				return;
			}
			const trigger = paneNode.querySelector( '.eo-mf__bulk button' );
			trigger?.focus();
			trigger?.click();
		} );

		// Rows: drag onto a folder; the checked rows go together.
		form.querySelectorAll( '#the-list > tr' ).forEach( ( row ) => {
			if ( ! rowId( row ) ) {
				return;
			}
			row.setAttribute( 'draggable', 'true' );
			row.addEventListener( 'dragstart', ( event ) => {
				const id = rowId( row );
				const checked = checkedIds( form );
				startDrag( event, checked.includes( id ) ? checked : [ id ] );
			} );
			row.addEventListener( 'dragend', clearDrag );
		} );
	}

	// EO-LIB-007, TC-LIB-007c: "Delete permanently" on a row.
	document.addEventListener(
		'click',
		( event ) => {
			const link = event.target.closest?.( '#the-list a.submitdelete' );
			if ( ! link || link.dataset.eoChecked ) {
				return;
			}
			const id = rowId( link.closest( 'tr' ) );
			if ( ! id ) {
				return;
			}
			event.preventDefault();
			event.stopPropagation();
			api( `/assets/${ id }` )
				.then( publishedUsage, () => 0 )
				.then( async ( published ) => {
					let ok;
					if ( published ) {
						ok = await confirmDialog( {
							title: sprintf(
								/* translators: %d: number of published posts. */
								_n(
									'Used in %d published post. Delete anyway?',
									'Used in %d published posts. Delete anyway?',
									published,
									'editorialorbit'
								),
								published
							),
							description: __(
								'Those posts will show a broken image or link. Archive the file instead to keep it working there.',
								'editorialorbit'
							),
							confirmLabel: __(
								'Delete permanently',
								'editorialorbit'
							),
							tone: 'danger',
						} );
					} else {
						ok =
							typeof window.showNotice?.warn === 'function'
								? window.showNotice.warn()
								: true;
					}
					if ( ok ) {
						window.location.assign( link.href );
					}
				} );
		},
		true
	);

	return true;
}
