/**
 * The Activity log's Settings item (SCR-CORE-03): its title, its intro and the lazily loaded
 * section. The intro names how long entries are kept (R137).
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const Section = lazy( () =>
	import(
		/* webpackChunkName: "activity-log-section" */ './ActivityLogSection'
	)
);

/**
 * The intro under the title.
 *
 * @param {number|string|undefined} days Kept period in days: 365, 730, else forever.
 * @return {string} One sentence pair.
 */
export function retentionIntro( days ) {
	const lead = __(
		'Every change to tasks, campaigns, steps and publishing, newest first.',
		'editorialorbit'
	);
	switch ( Number( days ) ) {
		case 365:
			return `${ lead } ${ __(
				'Entries are kept for 1 year.',
				'editorialorbit'
			) }`;
		case 730:
			return `${ lead } ${ __(
				'Entries are kept for 2 years.',
				'editorialorbit'
			) }`;
		default:
			return `${ lead } ${ __(
				'Entries are kept forever.',
				'editorialorbit'
			) }`;
	}
}

/**
 * Register (or refresh) the section in the free Settings shell.
 *
 * @param {number|string|undefined} days Kept period in days.
 * @return {boolean} Whether the shell took it.
 */
export function registerActivityLog( days ) {
	const registerTab = window.editorialOrbit?.settings?.registerTab;
	if ( typeof registerTab !== 'function' ) {
		return false;
	}
	return registerTab( {
		name: 'activity',
		title: __( 'Activity log', 'editorialorbit' ),
		description: retentionIntro( days ),
		component: Section,
	} );
}
