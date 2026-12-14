/**
 * Settings › Brand rules › Words to avoid (SCR-SET-13, M3-T35; EO-SET-015): a lazy chunk.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { registerBrandRulesSection } from '../sections';
import './terms.scss';

registerBrandRulesSection( {
	key: 'terms',
	label: __( 'Words to avoid', 'editorialorbit' ),
	order: 10,
	component: lazy( () =>
		import( /* webpackChunkName: "brand-rules-terms" */ './TermsSection' )
	),
} );
