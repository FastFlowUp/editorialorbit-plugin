/**
 * Keep Orbit UI's overlay root readable while a `wp.media` modal is open.
 *
 * WordPress hides every other child of `<body>` from assistive technologies when its media
 * modal opens (`FocusManager.setAriaHiddenOnBodyChildren`, since 5.2.3). Orbit UI renders every
 * Select list, Menu, Dialog and toast into `body > div.eo-root.eo-portal`, so inside the
 * modal (File details, the folder pane) those overlays were `aria-hidden`: a screen reader
 * heard the Rights select open with no options, and no "Saved" toast (TC-LIB-005).
 */

/**
 * Patch `wp.media.view.FocusManager` (which hides the body children for the modal) so it
 * leaves the Orbit UI portal visible.
 *
 * @param {Function|undefined} Modal `wp.media.view.FocusManager`.
 * @return {boolean} Patched.
 */
export function keepPortalVisible( Modal ) {
	const proto = Modal?.prototype;
	const original = proto?.elementShouldBeHidden;
	if ( typeof original !== 'function' || proto._eoPortalVisible ) {
		return false;
	}
	proto._eoPortalVisible = true;
	proto.elementShouldBeHidden = function ( element, ...rest ) {
		if ( element?.hasAttribute?.( 'data-eo-portal' ) ) {
			return false;
		}
		return original.call( this, element, ...rest );
	};
	return true;
}
