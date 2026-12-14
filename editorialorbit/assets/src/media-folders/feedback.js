/**
 * Orbit UI confirm and toast for code outside React (the `wp.media` delete action, the list
 * view): one hidden root whose component hands its hooks to the bridge.
 */
import { useEffect } from '@wordpress/element';
import { useConfirm, useToast } from '@editorialorbit/ui';
import { mount } from '@editorialorbit/ui/wp';

const bridge = { confirm: null, toast: null };
let mounted = false;

function Bridge() {
	const confirm = useConfirm();
	const toast = useToast();
	useEffect( () => {
		bridge.confirm = confirm;
		bridge.toast = toast;
	}, [ confirm, toast ] );
	return null;
}

function ensure() {
	if ( mounted || ! document.body ) {
		return;
	}
	mounted = true;
	const node = document.createElement( 'div' );
	node.className = 'eo-mf-bridge';
	document.body.appendChild( node );
	mount( node, <Bridge /> );
}

/**
 * Ask in an Orbit dialog; falls back to `window.confirm` until the bridge is ready.
 *
 * @param {Object} options ConfirmOptions.
 * @return {Promise<boolean>} Confirmed.
 */
export async function confirmDialog( options ) {
	ensure();
	for ( let i = 0; i < 20 && ! bridge.confirm; i++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 25 ) );
	}
	if ( ! bridge.confirm ) {
		// eslint-disable-next-line no-alert -- fallback when Orbit UI couldn't mount.
		return window.confirm( options.title );
	}
	return bridge.confirm( options );
}

/**
 * Show a toast.
 *
 * @param {Object} options ToastOptions.
 */
export function showToast( options ) {
	ensure();
	if ( bridge.toast ) {
		bridge.toast.show( options );
	} else {
		setTimeout( () => bridge.toast?.show( options ), 100 );
	}
}
