import type { Meta, StoryObj } from '@storybook/react';
import { IconButton } from './IconButton';
import { IconChevronLeft, IconClose, IconMore } from '../../icons';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/IconButton',
	component: IconButton,
	parameters: wikiPage( 'icon-button' ),
	args: { icon: IconMore, label: 'More actions' },
} satisfies Meta< typeof IconButton >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (icon-button.md "States"; Error and Empty don't apply).
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-icon-button' ) };
export const Focus: Story = { parameters: forceFocus( '.eo-icon-button' ) };
export const Active: Story = { args: { pressed: true, label: 'Follow' } };
export const Pressing: Story = {
	parameters: forceActive( '.eo-icon-button' ),
};
export const Disabled: Story = {
	args: { disabled: true, disabledReason: 'Only editors can do this' },
};
export const Loading: Story = { args: { loading: true } };

// Variants
export const Ghost: Story = { args: { variant: 'ghost' } };
export const Bordered: Story = {
	args: {
		variant: 'bordered',
		icon: IconChevronLeft,
		label: 'Previous month',
	},
};
export const Danger: Story = {
	args: { variant: 'danger', icon: IconClose, label: 'Remove' },
};

// Sizes
export const SizeSm: Story = { args: { size: 'sm' } };
export const SizeMd: Story = { args: { size: 'md' } };

export const WithBadge: Story = {
	args: { label: 'Notifications', badge: 3 },
};
