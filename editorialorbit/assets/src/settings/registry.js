/**
 * Settings sections registered in the browser (codebase.md §2, M1-T16).
 *
 * The settings screen registers its own sections here; other bundles and later tabs call
 * `window.editorialOrbit.settings.registerTab( { name, title, component } )` from their
 * own script. A section only shows when the server also lists it in the side navigation
 * (boot `settings.groups`), so module and capability rules stay on the server.
 */

/**
 * @typedef {Object} SettingsTab
 * @property {string}   name          The `&tab=` key, e.g. `general`.
 * @property {string}   title         The section name shown as the page title.
 * @property {string}   [description] One sentence under the title.
 * @property {Function} component     The section component (often React.lazy).
 */

/**
 * A small store of sections with subscribe, for `useSyncExternalStore`.
 *
 * @return {{registerTab: Function, getTab: Function, subscribe: Function, getVersion: Function}} The store.
 */
export function createTabRegistry() {
	const tabs = new Map();
	const listeners = new Set();
	let version = 0;

	return {
		/**
		 * Add or replace a section.
		 *
		 * @param {SettingsTab} tab The section.
		 * @return {boolean} Whether it was registered.
		 */
		registerTab( tab ) {
			if (
				! tab ||
				typeof tab.name !== 'string' ||
				! /^[a-z0-9-]{1,40}$/.test( tab.name ) ||
				! tab.component
			) {
				// eslint-disable-next-line no-console
				console.warn(
					'EditorialOrbit: registerTab() needs a name (a-z, 0-9, -) and a component.'
				);
				return false;
			}
			tabs.set( tab.name, {
				name: tab.name,
				title: typeof tab.title === 'string' ? tab.title : '',
				description:
					typeof tab.description === 'string' ? tab.description : '',
				component: tab.component,
			} );
			version += 1;
			listeners.forEach( ( listener ) => listener() );
			return true;
		},

		/**
		 * @param {string} name Tab key.
		 * @return {SettingsTab|undefined} The section, if registered.
		 */
		getTab( name ) {
			return tabs.get( name );
		},

		/**
		 * @param {Function} listener Called after every registration.
		 * @return {Function} Unsubscribe.
		 */
		subscribe( listener ) {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},

		/**
		 * @return {number} Changes on every registration.
		 */
		getVersion() {
			return version;
		},
	};
}
