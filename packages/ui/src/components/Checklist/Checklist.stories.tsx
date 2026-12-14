import type { Meta, StoryObj } from '@storybook/react';
import { Button } from '../../primitives/Button';
import { Checklist } from './Checklist';
import type { ChecklistItemData } from './Checklist';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

const setupItems: ChecklistItemData[] = [
	{ id: 'team', label: 'Invite your team', status: 'done' },
	{ id: 'steps', label: 'Choose your review steps', status: 'done' },
	{
		id: 'sites',
		label: 'Connect your other sites',
		description: 'Publish to blog.lumen.com too.',
		status: 'open',
		action: <Button size="sm">Connect a site</Button>,
	},
	{
		id: 'labels',
		label: 'Add labels for your topics',
		status: 'open',
		action: <Button size="sm">Add labels</Button>,
	},
	{
		id: 'brand',
		label: 'Set your brand rules',
		href: '#brand',
		status: 'open',
		action: <Button size="sm">Set rules</Button>,
	},
];

const checkItems: ChecklistItemData[] = [
	{ id: 'image', label: 'Featured image', status: 'done' },
	{
		id: 'seo',
		label: 'Add a Search description',
		status: 'missing',
		href: '#seo-description',
	},
	{
		id: 'alt',
		label: 'Add alt text to 2 images',
		status: 'missing',
		href: '#alt-text',
	},
];

const meta = {
	title: 'Components/Checklist',
	component: Checklist,
	parameters: wikiPage( 'checklist' ),
	args: {
		title: 'Set up EditorialOrbit',
		items: setupItems,
		onDismiss: () => {},
		style: { maxWidth: 560 },
	},
} satisfies Meta< typeof Checklist >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (checklist.md "States"; Active is not applicable: people don't tick items).
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-checklist__link' ),
};
export const Focus: Story = {
	parameters: forceFocus( '.eo-checklist__item .eo-button' ),
};
export const Disabled: Story = {
	args: {
		items: [
			...setupItems.slice( 0, 3 ),
			{
				id: 'sso',
				label: 'Turn on single sign-on',
				status: 'unavailable',
			},
		],
	},
};
export const Loading: Story = {
	args: {
		variant: 'check',
		title: 'Approval check',
		items: checkItems,
		busy: true,
		onDismiss: undefined,
	},
};
export const Error: Story = {
	args: {
		variant: 'check',
		title: 'Approval check',
		onDismiss: undefined,
		items: [
			...checkItems,
			{
				id: 'brand',
				label: 'Add a Search description before you submit.',
				status: 'blocking',
				href: '#seo-description',
			},
		],
	},
};
export const Empty: Story = {
	args: {
		items: setupItems.map( ( item ) => ( {
			...item,
			status: 'done',
			action: undefined,
		} ) ),
	},
};

// Variants
export const Setup: Story = { args: { variant: 'setup' } };
export const Check: Story = {
	args: {
		variant: 'check',
		title: 'Approval check',
		items: checkItems,
		onDismiss: undefined,
	},
};
export const Compact: Story = {
	args: {
		variant: 'compact',
		title: undefined,
		items: checkItems,
		onDismiss: undefined,
		style: { maxWidth: 320 },
	},
};
