/**
 * The Settings screen entry (M1-T16, M1-T22). Mounts the shell into the node
 * Core/Admin/ScreenRegistry prints and exposes the section registry:
 *
 *   window.editorialOrbit.settings.registerTab( { name, title, description?, component } )
 *
 * Sections load as their own chunks (React.lazy), so a section's code arrives only
 * when someone opens it.
 */
import { lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { mount } from '@editorialorbit/ui/wp';
import { readBoot, shortcutsOn } from '../common/boot';
import { createApi } from './api';
import { createTabRegistry } from './registry';
import { SettingsApp } from './SettingsApp';
import { useSettingsForm } from './useSettingsForm';
import {
	registerCustomFields,
	registerStepsBuilder,
	registerTemplates,
} from './slots';
import './settings.scss';

const registry = createTabRegistry();

registry.registerTab( {
	name: 'general',
	title: __( 'General', 'editorialorbit' ),
	description: __(
		'Basic rules for publishing and tasks. The defaults work for most teams.',
		'editorialorbit'
	),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-general" */ './sections/GeneralSection'
		)
	),
} );

registry.registerTab( {
	name: 'fields',
	title: __( 'Fields & labels', 'editorialorbit' ),
	description: __(
		'Extra information people fill in on a task, such as audience or content pillar.',
		'editorialorbit'
	),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-fields" */ './sections/FieldsSection'
		)
	),
} );

// Templates (SCR-BRF-03): Brief templates, then Campaign and Task templates
// (SCR-PLAN-14) through `registerTemplates`.
registry.registerTab( {
	name: 'templates',
	title: __( 'Templates', 'editorialorbit' ),
	description: __(
		'Start new campaigns, tasks and briefs from a ready-made layout.',
		'editorialorbit'
	),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-templates" */ './sections/TemplatesSection'
		)
	),
} );

registry.registerTab( {
	name: 'steps',
	title: __( 'Steps', 'editorialorbit' ),
	description: __(
		'How a task moves from draft to published, and who approves it.',
		'editorialorbit'
	),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-steps" */ './sections/StepsSection'
		)
	),
} );

registry.registerTab( {
	name: 'users',
	title: __( 'Users & roles', 'editorialorbit' ),
	description: __(
		'Choose what each role can do, and group people into teams. Add or remove people in WordPress Users.',
		'editorialorbit'
	),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-users" */ './users/UsersSection'
		)
	),
} );

registry.registerTab( {
	name: 'modules',
	title: __( 'Modules', 'editorialorbit' ),
	description: __(
		'Turn features on or off. Turning one off hides it; nothing is deleted.',
		'editorialorbit'
	),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-modules" */ './sections/ModulesSection'
		)
	),
} );

registry.registerTab( {
	name: 'sign-in',
	title: __( 'Sign-in', 'editorialorbit' ),
	description: __( 'Choose how people sign in.', 'editorialorbit' ),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-sign-in" */ '../settings-sign-in/SignInSection'
		)
	),
} );

// Single sign-on (SCR-SSO-01, SCR-SSO-02): listed only while module `sso` is on.
registry.registerTab( {
	name: 'sso',
	title: __( 'Single sign-on', 'editorialorbit' ),
	description: __(
		'Let your team sign in with their company account.',
		'editorialorbit'
	),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-sso" */ '../settings-sso/SsoSection'
		)
	),
} );

// Analytics connection (SCR-SET-07): listed only while module `analytics` is on.
registry.registerTab( {
	name: 'analytics',
	title: __( 'Analytics connection', 'editorialorbit' ),
	description: __(
		'Connect Google so Reports can show visits and searches for every post.',
		'editorialorbit'
	),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-analytics" */ '../settings-analytics/AnalyticsSection'
		)
	),
} );

// Agents (SCR-AGT-01): listed only while module `agents` is on.
registry.registerTab( {
	name: 'agents',
	title: __( 'Agents', 'editorialorbit' ),
	description: __(
		'Let AI assistants such as Claude and ChatGPT find tasks, write drafts and run checks, as the person who connects them.',
		'editorialorbit'
	),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-agents" */ '../settings-agents/AgentsSection'
		)
	),
} );

// Branding (SCR-SET-08): listed only while module `focused_admin` is on.
registry.registerTab( {
	name: 'branding',
	title: __( 'Branding', 'editorialorbit' ),
	description: __(
		'Make wp-admin simpler for your team and show your brand on the login page and in emails.',
		'editorialorbit'
	),
	component: lazy( () =>
		import(
			/* webpackChunkName: "settings-branding" */ '../settings-branding/BrandingSection'
		)
	),
} );

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.settings = {
	...( window.editorialOrbit.settings || {} ),
	registerTab: registry.registerTab,
	registerStepsBuilder,
	registerCustomFields,
	registerTemplates,
	useSettingsForm,
};

const boot = readBoot();

mount(
	'#eo-app',
	<SettingsApp
		boot={ boot }
		registry={ registry }
		api={ createApi( boot ) }
	/>,
	{ shortcutsEnabled: shortcutsOn( boot ) }
);
