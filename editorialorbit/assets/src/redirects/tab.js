/**
 * Settings › Publishing › Redirects (SCR-SET-19, EO-CORE-022): registers the section in the
 * Settings shell; its code is a lazy chunk fetched when someone opens it.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const Section = lazy( () =>
	import( /* webpackChunkName: "redirects-section" */ './RedirectsSection' )
);

/**
 * Register the section.
 *
 * @return {boolean} Whether the shell took it.
 */
export function registerRedirects() {
	const registerTab = window.editorialOrbit?.settings?.registerTab;
	if ( typeof registerTab !== 'function' ) {
		return false;
	}
	return registerTab( {
		name: 'redirects',
		title: __( 'Redirects', 'editorialorbit' ),
		description: __(
			'Send people from old addresses to the right page. When a published post’s address changes, a redirect is added for you.',
			'editorialorbit'
		),
		component: Section,
	} );
}
