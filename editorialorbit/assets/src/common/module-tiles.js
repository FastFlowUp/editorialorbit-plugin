/**
 * One pastel IconTile per module (R869), shared by Settings › Modules and the setup
 * wizard's Features step, so a module looks the same wherever it is chosen. Modules
 * added later fall back to a stable tint from their key.
 */
import {
	IconAgent,
	IconAI,
	IconCampaign,
	IconChartBar,
	IconImage,
	IconLibrary,
	IconModules,
	IconPlan,
	IconShield,
	IconSignIn,
	IconSend,
	IconSites,
	IconSteps,
	IconStorage,
	IconTemplates,
	IconUsers,
	tileTint,
} from '@editorialorbit/ui';

const TILES = {
	plan: [ IconPlan, 'sky' ],
	workflows: [ IconSteps, 'lilac' ],
	briefs: [ IconTemplates, 'yellow' ],
	plan_pro: [ IconCampaign, 'pink' ],
	library: [ IconLibrary, 'peach' ],
	storage: [ IconStorage, 'teal' ],
	ai: [ IconAI, 'yellow' ],
	analytics: [ IconChartBar, 'lime' ],
	feeds: [ IconSend, 'peach' ],
	focused_admin: [ IconUsers, 'sky' ],
	sites: [ IconSites, 'teal' ],
	sso: [ IconShield, 'mint' ],
	agents: [ IconAgent, 'lilac' ],
	images: [ IconImage, 'pink' ],
	sign_in: [ IconSignIn, 'mint' ],
};

/**
 * @param {string} key Module key.
 * @return {{icon: Function, tint: string}} The module's tile.
 */
export function moduleTile( key ) {
	const [ icon, tint ] = TILES[ key ] || [ IconModules, tileTint( key ) ];
	return { icon, tint };
}
