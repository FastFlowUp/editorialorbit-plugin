/**
 * Each Settings section's tile (R869): an icon and one of the eight tints, shown in the
 * side navigation and the section's page header, so a section is recognised by its colour
 * as well as its name. Sections added later without an entry get a stable tint from their
 * key and the settings cog.
 */
import { IconSettings, tileTint } from '@editorialorbit/ui';
import * as ui from '@editorialorbit/ui';

const MAP = {
	general: [ 'IconSettings', 'lilac' ],
	'brand-rules': [ 'IconBrandRules', 'pink' ],
	fields: [ 'IconLabels', 'peach' ],
	templates: [ 'IconTemplates', 'sky' ],
	steps: [ 'IconSteps', 'mint' ],
	sites: [ 'IconSites', 'teal' ],
	redirects: [ 'IconRedirect', 'lime' ],
	ai: [ 'IconAI', 'yellow' ],
	analytics: [ 'IconChartLine', 'lime' ],
	users: [ 'IconUsers', 'pink' ],
	modules: [ 'IconModules', 'lilac' ],
	import: [ 'IconImport', 'sky' ],
	activity: [ 'IconActivity', 'peach' ],
	'sign-in': [ 'IconSignIn', 'mint' ],
	images: [ 'IconImage', 'peach' ],
	storage: [ 'IconStorage', 'teal' ],
	agents: [ 'IconAgent', 'yellow' ],
	notifications: [ 'IconBell', 'sky' ],
	branding: [ 'IconBranding', 'pink' ],
	cloud: [ 'IconCloud', 'sky' ],
};

/**
 * @param {string} key Settings tab key.
 * @return {{icon: Function, tint: string}} The section's tile.
 */
export function sectionTile( key ) {
	const [ name, tint ] = MAP[ key ] || [];
	return {
		icon: ( name && ui[ name ] ) || IconSettings,
		tint: tint || tileTint( key || 'settings' ),
	};
}
