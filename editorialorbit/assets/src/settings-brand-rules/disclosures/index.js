/**
 * Settings › Brand rules › Disclosures (SCR-SET-18, M3-T42): the section is a lazy chunk.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { registerBrandRulesSection } from '../sections';

registerBrandRulesSection( {
	key: 'disclosures',
	label: __( 'Disclosures', 'editorialorbit' ),
	order: 20,
	component: lazy( () =>
		import(
			/* webpackChunkName: "brand-rules-disclosures" */ './DisclosuresSection'
		)
	),
} );
