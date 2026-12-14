import type { Meta, StoryObj } from '@storybook/react';
import { Button } from './Button';
import { IconChevronDown, IconPlus } from '../../icons';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/Button',
	component: Button,
	parameters: wikiPage( 'button' ),
	args: { children: 'Approve', variant: 'primary' },
} satisfies Meta< typeof Button >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (button.md "States"; Error and Empty don't apply).
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-button' ) };
export const Focus: Story = { parameters: forceFocus( '.eo-button' ) };
export const Active: Story = { parameters: forceActive( '.eo-button' ) };
export const Disabled: Story = {
	args: { disabled: true, disabledReason: 'Assign a reviewer first' },
};
export const Loading: Story = {
	args: { loading: true, children: 'Submit for review' },
};

// Variants
export const Primary: Story = {
	args: { variant: 'primary', children: 'Submit for review' },
};
export const Secondary: Story = {
	args: { variant: 'secondary', children: 'Preview' },
};
export const Tertiary: Story = {
	args: { variant: 'tertiary', children: 'Cancel' },
};
export const Danger: Story = {
	args: { variant: 'danger', children: 'Delete campaign' },
};
export const DangerSecondary: Story = {
	args: { variant: 'danger-secondary', children: 'Turn off agent access' },
};
export const Link: Story = {
	args: { variant: 'link', children: 'View on site' },
};

// Sizes
export const SizeSm: Story = {
	args: { size: 'sm', variant: 'secondary', children: 'Approve' },
};
export const SizeMd: Story = {
	args: { size: 'md', variant: 'secondary', children: 'Approve' },
};

// Slots and width
export const WithIcon: Story = {
	args: { variant: 'secondary', icon: IconPlus, children: 'New task' },
};
export const MenuButton: Story = {
	args: {
		variant: 'secondary',
		children: 'Status',
		trailing: <IconChevronDown aria-hidden="true" />,
	},
};
export const FullWidth: Story = {
	args: { fullWidth: true, children: 'Continue' },
};
