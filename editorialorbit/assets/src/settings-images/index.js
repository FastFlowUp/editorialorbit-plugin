/**
 * Settings › Publishing › Images (SCR-IMG-01, 02, 04, 06; M3-T53): registers the section in the
 * Settings shell; its code is a lazy chunk fetched when someone opens it.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './images.scss';

const Section = lazy( () =>
	import( /* webpackChunkName: "images-section" */ './ImagesSection' )
);

const registerTab = window.editorialOrbit?.settings?.registerTab;
if ( typeof registerTab === 'function' ) {
	registerTab( {
		name: 'images',
		title: __( 'Images', 'editorialorbit' ),
		description: __(
			'Make uploaded images smaller and faster, on this server.',
			'editorialorbit'
		),
		component: Section,
	} );
}
