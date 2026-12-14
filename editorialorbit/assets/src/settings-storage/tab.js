/**
 * Registers Settings › Storage & CDN in the Settings shell (`&tab=storage`). The server lists
 * the item in the side navigation only while the Storage module is on and for people with
 * `eorb_manage_integrations`.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const Section = lazy( () =>
	import( /* webpackChunkName: "storage-section" */ './StorageSection' )
);

/**
 * Register the section.
 *
 * @return {boolean} Whether the shell took it.
 */
export function registerStorage() {
	const registerTab = window.editorialOrbit?.settings?.registerTab;
	if ( typeof registerTab !== 'function' ) {
		return false;
	}
	return registerTab( {
		name: 'storage',
		title: __( 'Storage & CDN', 'editorialorbit' ),
		description: __(
			'Keep media files in cloud storage and serve them faster.',
			'editorialorbit'
		),
		component: Section,
	} );
}
