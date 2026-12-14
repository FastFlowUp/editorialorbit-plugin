/**
 * The dialog in the address (SCR-WF-22): `&dialog=featured-image&source=library|upload|…`,
 * so reloading or sharing the link opens Choose featured image again.
 */

const DIALOG = 'featured-image';

/**
 * The tab the address asks the dialog to open on, or '' when it doesn't ask.
 *
 * @param {string} search `location.search`.
 * @return {string} `library`, `upload`, … or ''.
 */
export function dialogFromUrl( search ) {
	const params = new URLSearchParams( search || '' );
	if ( params.get( 'dialog' ) !== DIALOG ) {
		return '';
	}
	return params.get( 'source' ) || 'library';
}

/**
 * Write or clear the dialog in the address without a reload.
 *
 * @param {string} source Tab, or '' to clear.
 */
export function writeDialogUrl( source ) {
	if ( typeof window === 'undefined' || ! window.history?.replaceState ) {
		return;
	}
	const url = new URL( window.location.href );
	if ( source ) {
		url.searchParams.set( 'dialog', DIALOG );
		url.searchParams.set( 'source', source );
	} else if ( url.searchParams.get( 'dialog' ) === DIALOG ) {
		url.searchParams.delete( 'dialog' );
		url.searchParams.delete( 'source' );
	} else {
		return;
	}
	window.history.replaceState( window.history.state, '', url.toString() );
}

const EDIT_DIALOG = 'edit-image';

/**
 * The image Edit image was open on (`&dialog=edit-image&image={id}`, SCR-WF-23), or 0.
 *
 * @param {string} search `location.search`.
 * @return {number} Attachment id.
 */
export function editFromUrl( search ) {
	const params = new URLSearchParams( search || '' );
	return params.get( 'dialog' ) === EDIT_DIALOG
		? Number( params.get( 'image' ) ) || 0
		: 0;
}

/**
 * Write Edit image in the address, or clear it (0).
 *
 * @param {number} id Attachment id, or 0.
 */
export function writeEditUrl( id ) {
	if ( typeof window === 'undefined' || ! window.history?.replaceState ) {
		return;
	}
	const url = new URL( window.location.href );
	if ( id ) {
		url.searchParams.set( 'dialog', EDIT_DIALOG );
		url.searchParams.set( 'image', String( id ) );
		url.searchParams.delete( 'source' );
	} else if ( url.searchParams.get( 'dialog' ) === EDIT_DIALOG ) {
		url.searchParams.delete( 'dialog' );
		url.searchParams.delete( 'image' );
	} else {
		return;
	}
	window.history.replaceState( window.history.state, '', url.toString() );
}
