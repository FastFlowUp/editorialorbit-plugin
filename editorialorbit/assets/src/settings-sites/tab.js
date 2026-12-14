/**
 * Settings › Sites & feeds (SCR-HUB-01, M2-T35): registers the section in the free Settings
 * shell; its code is a lazy chunk fetched when someone opens it.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const Section = lazy( () =>
	import( /* webpackChunkName: "sites-section" */ '../sites/SitesSection' )
);

/**
 * Register the section.
 *
 * @return {boolean} Whether the shell took it.
 */
export function registerSites() {
	const registerTab = window.editorialOrbit?.settings?.registerTab;
	if ( typeof registerTab !== 'function' ) {
		return false;
	}
	return registerTab( {
		name: 'sites',
		title: __( 'Sites & feeds', 'editorialorbit' ),
		description: __(
			'The WordPress sites and feeds your team publishes to.',
			'editorialorbit'
		),
		component: Section,
	} );
}
