/**
 * Dragging files onto a folder (EO-LIB-002): grid tiles and list rows start a drag carrying
 * the attachment IDs; the folder pane reads them on drop. The IDs are kept here too, because
 * `dataTransfer.getData()` is empty during `dragover`.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export const DRAG_TYPE = 'application/x-eorb-files';

let current = [];

/**
 * Start a drag.
 *
 * @param {DragEvent} event Native dragstart.
 * @param {number[]}  ids   Attachment IDs.
 */
export function startDrag( event, ids ) {
	current = [ ...new Set( ids.map( Number ) ) ].filter( ( id ) => id > 0 );
	if ( ! event?.dataTransfer || ! current.length ) {
		return;
	}
	event.dataTransfer.effectAllowed = 'move';
	try {
		event.dataTransfer.setData( DRAG_TYPE, JSON.stringify( current ) );
		event.dataTransfer.setData(
			'text/plain',
			sprintf(
				/* translators: %d: number of files. */
				_n( '%d file', '%d files', current.length, 'editorialorbit' ),
				current.length
			)
		);
	} catch {
		// Some browsers refuse custom types; the module copy still works.
	}
	if ( current.length > 1 && event.dataTransfer.setDragImage ) {
		const badge = document.createElement( 'div' );
		badge.className = 'eo-mf-drag-badge';
		badge.textContent = sprintf(
			/* translators: %d: number of files being moved. */
			__( 'Move %d files', 'editorialorbit' ),
			current.length
		);
		document.body.appendChild( badge );
		event.dataTransfer.setDragImage( badge, 12, 12 );
		setTimeout( () => badge.remove(), 0 );
	}
}

/**
 * The IDs being dragged.
 *
 * @param {DragEvent} [event] The drop, whose data wins over the module copy.
 * @return {number[]} IDs.
 */
export function readDrag( event ) {
	try {
		const raw = event?.dataTransfer?.getData?.( DRAG_TYPE );
		if ( raw ) {
			const ids = JSON.parse( raw );
			if ( Array.isArray( ids ) ) {
				return ids.map( Number ).filter( ( id ) => id > 0 );
			}
		}
	} catch {
		// Fall back to the module copy.
	}
	return current;
}

/** End a drag. */
export function clearDrag() {
	current = [];
}
