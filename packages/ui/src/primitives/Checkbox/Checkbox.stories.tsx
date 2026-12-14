import type { Meta, StoryObj } from '@storybook/react';
import { Checkbox, CheckboxGroup } from './Checkbox';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/Checkbox',
	component: Checkbox,
	parameters: wikiPage( 'checkbox' ),
	args: {
		label: 'Email me when a task is assigned',
		description: 'Writers get an email when a task is assigned to them.',
	},
} satisfies Meta< typeof Checkbox >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (checkbox.md "States"; Loading and Empty don't apply).
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-checkbox' ) };
export const Focus: Story = {
	parameters: forceFocus( '.eo-checkbox__input' ),
};
export const Active: Story = { args: { defaultChecked: true } };
export const Mixed: Story = {
	args: {
		variant: 'row-select',
		label: 'Select all tasks on this page',
		defaultChecked: 'mixed',
	},
};
export const Disabled: Story = {
	args: {
		label: 'Steps',
		description: 'Required by Steps',
		defaultChecked: true,
		disabled: true,
	},
};
export const Error: Story = {
	args: {
		label: 'I checked the sources',
		description: 'Check this before you submit.',
		invalid: true,
	},
};

// Variants
export const RowSelect: Story = {
	args: {
		variant: 'row-select',
		label: 'Select Q4 launch plan',
		description: undefined,
	},
};
export const Card: Story = {
	args: {
		variant: 'card',
		label: 'Briefs',
		description: 'Write a brief before the draft starts.',
		defaultChecked: true,
	},
};

export const Group: Story = {
	render: () => (
		<CheckboxGroup label="Notify me about" defaultValue={ [ 'assigned' ] }>
			<Checkbox value="assigned" label="Tasks assigned to me" />
			<Checkbox value="mentions" label="Mentions" />
			<Checkbox value="due" label="Tasks due soon" />
		</CheckboxGroup>
	),
};
