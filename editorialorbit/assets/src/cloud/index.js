/**
 * Settings › Admin › EditorialOrbit Cloud (SCR-CLD-06, M8-T06): loaded only on the Settings
 * screen, after `editorialorbit-settings`; the section is a lazy chunk.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const Section = lazy( () =>
	import( /* webpackChunkName: "cloud-section" */ './CloudSection' )
);

const registerTab = window.editorialOrbit?.settings?.registerTab;
if ( typeof registerTab === 'function' ) {
	registerTab( {
		name: 'cloud',
		title: __( 'EditorialOrbit Cloud', 'editorialorbit' ),
		description: __(
			'Optional services that run on editorialorbit.com. Nothing is sent until you connect.',
			'editorialorbit'
		),
		component: Section,
	} );
}
