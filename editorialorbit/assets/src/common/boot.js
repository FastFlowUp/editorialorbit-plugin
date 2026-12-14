/**
 * Boot data that Core/Admin/ScreenRegistry prints in `data-eo-boot` on the mount node.
 *
 * @param {string} selector Mount node selector.
 * @return {Object} Parsed boot data, or an empty object.
 */
export function readBoot( selector = '#eo-app' ) {
	const node = document.querySelector( selector );

	try {
		return JSON.parse( node?.dataset.eoBoot || '{}' );
	} catch {
		return {};
	}
}

/**
 * Whether single-key shortcuts are on (EO-CORE-006, WCAG 2.1.4): `boot.user.shortcuts`,
 * false only when the user turned them off in their profile. Pass it to `mount()` as
 * `shortcutsEnabled`, which every shortcut handler and `Kbd` read through `useOrbit()`.
 *
 * @param {Object} boot Boot data.
 * @return {boolean} On.
 */
export function shortcutsOn( boot ) {
	return boot?.user?.shortcuts !== false;
}
