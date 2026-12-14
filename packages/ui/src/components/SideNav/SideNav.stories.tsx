import type { Meta, StoryObj } from '@storybook/react';
import { SideNav } from './SideNav';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/SideNav',
	component: SideNav,
	parameters: wikiPage( 'side-nav' ),
	args: {
		currentId: 'sites',
		groups: [
			{
				label: 'Workspace',
				items: [
					{ id: 'general', label: 'General', href: '#general' },
					{
						id: 'brand',
						label: 'Brand rules',
						href: '#brand',
						cloud: true,
					},
					{ id: 'fields', label: 'Fields & labels', href: '#fields' },
				],
			},
			{
				label: 'Publishing',
				items: [
					{ id: 'workflows', label: 'Workflows', href: '#workflows' },
					{ id: 'sites', label: 'Sites & feeds', href: '#sites' },
				],
			},
			{
				label: 'Admin',
				items: [
					{ id: 'users', label: 'Users & roles', href: '#users' },
					{ id: 'modules', label: 'Modules', href: '#modules' },
				],
			},
		],
	},
} satisfies Meta< typeof SideNav >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (side-nav.md "States")
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-sidenav__item:not([aria-current])' ),
};
export const Focus: Story = {
	parameters: forceFocus( '.eo-sidenav__item[aria-current]' ),
};
export const Active: Story = {
	args: { currentId: 'general' },
	parameters: forceActive( '.eo-sidenav__item[aria-current]' ),
};
/** Items the user can't open are not passed in: Admin is gone for an editor. */
export const Disabled: Story = {
	args: {
		groups: [
			{
				label: 'Workspace',
				items: [
					{ id: 'general', label: 'General', href: '#general' },
				],
			},
			{ label: 'Admin', items: [] },
		],
		currentId: 'general',
	},
};
/** Renders from the server's list at once: no skeleton. */
export const Loading: Story = {};
/** A group with no visible items is not rendered. */
export const Empty: Story = {
	args: {
		groups: [
			{
				label: 'Workspace',
				items: [
					{ id: 'general', label: 'General', href: '#general' },
				],
			},
			{ label: 'Intelligence', items: [] },
		],
		currentId: 'general',
	},
};

// Variants
export const Column: Story = {};
/** Under 960px it collapses to a labelled select. */
export const Select: Story = { args: { collapseBelow: 100000 } };
export const Nested: Story = {
	args: {
		currentId: 'site-1',
		groups: [
			{
				label: 'Publishing',
				items: [
					{
						id: 'sites',
						label: 'Sites & feeds',
						href: '#sites',
						children: [
							{
								id: 'site-1',
								label: 'lumen.com',
								href: '#site-1',
							},
							{
								id: 'site-2',
								label: 'lumen.de',
								href: '#site-2',
							},
						],
					},
				],
			},
		],
	},
};
