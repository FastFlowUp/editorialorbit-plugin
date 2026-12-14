import type { Meta, StoryObj } from '@storybook/react';
import { ProgressBar } from './ProgressBar';
import { wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/ProgressBar',
	component: ProgressBar,
	parameters: wikiPage( 'progress-bar' ),
	args: {
		label: 'Campaign progress',
		value: 12,
		max: 18,
		valueText: '12 of 18 published',
		showLabel: true,
	},
	decorators: [
		( Story ) => (
			<div style={ { maxWidth: 'calc(var(--eo-space-16) * 5)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof ProgressBar >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (progress-bar.md "States"; Hover, Focus, Active and Disabled don't apply).
export const Default: Story = {};
/** Indeterminate: the total isn't known yet. */
export const Loading: Story = {
	args: {
		label: 'Importing posts',
		value: undefined,
		valueText: undefined,
	},
};
export const Error: Story = {
	args: {
		label: 'Import',
		value: 340,
		max: 1200,
		valueText: undefined,
		tone: 'error',
	},
};
export const Empty: Story = {
	args: { value: 0, valueText: '0 of 18 published' },
};
export const Paused: Story = {
	args: {
		label: 'Moving files to storage',
		value: 64,
		max: 100,
		valueText: undefined,
		tone: 'paused',
	},
};

// Variants
export const Split: Story = {
	args: {
		variant: 'split',
		value: 3,
		late: 2,
		max: 8,
		valueText: '3 of 8 published · 2 late',
	},
};
export const Success: Story = {
	args: {
		label: 'Import',
		variant: 'success',
		value: 1200,
		max: 1200,
		valueText: undefined,
	},
};
export const WithoutLabel: Story = { args: { showLabel: false } };

// Sizes (progress-bar.md lists them as variants)
export const Sm: Story = { args: { size: 'sm' } };
export const Md: Story = { args: { size: 'md' } };
