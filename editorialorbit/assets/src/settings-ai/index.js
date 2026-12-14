/**
 * Settings › Intelligence › AI (SCR-SET-06; EO-SET-010, EO-AI-001, EO-AI-007, EO-AI-008,
 * EO-AI-010, EO-AI-013, EO-AI-014): loaded only on the Settings screen, after
 * `editorialorbit-settings`, while the AI module is on. Registers the `ai` section; its code
 * is a lazy chunk fetched when someone opens it.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './settings-ai.scss';

const registerTab = window.editorialOrbit?.settings?.registerTab;
if ( typeof registerTab === 'function' ) {
	registerTab( {
		name: 'ai',
		title: __( 'AI', 'editorialorbit' ),
		description: __(
			'Use your own AI account, or EditorialOrbit Cloud, for brief drafts, search suggestions, image descriptions and brand voice checks.',
			'editorialorbit'
		),
		component: lazy( () =>
			import(
				/* webpackChunkName: "settings-ai-section" */ './AiSection'
			)
		),
	} );
}
