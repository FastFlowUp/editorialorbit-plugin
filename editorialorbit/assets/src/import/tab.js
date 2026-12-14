/**
 * The Import & export item of Settings › Admin (R911; SCR-SET-20, SCR-IMP-01): its title,
 * intro and lazy section.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const Section = lazy( () =>
	import( /* webpackChunkName: "import-export" */ './ImportExportSection' )
);

/**
 * Register the section in the Settings shell.
 *
 * @return {boolean} Whether the shell took it.
 */
export function registerImport() {
	const registerTab = window.editorialOrbit?.settings?.registerTab;
	if ( typeof registerTab !== 'function' ) {
		return false;
	}
	return registerTab( {
		name: 'import',
		title: __( 'Import & export', 'editorialorbit' ),
		description: __(
			'Move posts in and out with a spreadsheet or WordPress XML, or bring campaigns, tasks and files over from Optimizely CMP.',
			'editorialorbit'
		),
		component: Section,
	} );
}
