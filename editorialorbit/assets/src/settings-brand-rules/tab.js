/**
 * Registers Settings › Brand rules in the Settings shell; the section is a lazy chunk.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const Section = lazy( () =>
	import(
		/* webpackChunkName: "brand-rules-section" */ './BrandRulesSection'
	)
);

/**
 * Register the section.
 *
 * @return {boolean} Whether the shell took it.
 */
export function registerBrandRules() {
	const registerTab = window.editorialOrbit?.settings?.registerTab;
	if ( typeof registerTab !== 'function' ) {
		return false;
	}
	return registerTab( {
		name: 'brand-rules',
		title: __( 'Brand rules', 'editorialorbit' ),
		description: __(
			'Words your team shouldn’t publish and the notes some posts must carry. Checked when a task is submitted or approved, even with AI off.',
			'editorialorbit'
		),
		component: Section,
	} );
}
