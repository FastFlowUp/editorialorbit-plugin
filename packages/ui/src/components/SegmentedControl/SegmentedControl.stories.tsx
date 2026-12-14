import type { Meta, StoryObj } from '@storybook/react';
import { SegmentedControl } from './SegmentedControl';
import { IconChartBar, IconChartLine, IconGrid, IconList } from '../../icons';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/SegmentedControl',
	component: SegmentedControl,
	parameters: wikiPage( 'segmented-control' ),
	args: {
		label: 'Calendar range',
		defaultValue: 'week',
		options: [
			{ value: 'month', label: 'Month' },
			{ value: 'week', label: 'Week' },
			{ value: 'day', label: 'Day' },
		],
	},
} satisfies Meta< typeof SegmentedControl >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (segmented-control.md "States")
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover(
		'.eo-segmented-control__segment[aria-checked="false"]'
	),
};
export const Focus: Story = {
	parameters: forceFocus(
		'.eo-segmented-control__segment[aria-checked="true"]'
	),
};
export const Active: Story = {
	parameters: forceActive(
		'.eo-segmented-control__segment[aria-checked="false"]'
	),
};
export const Disabled: Story = { args: { disabled: true } };
export const DisabledSegment: Story = {
	args: {
		label: 'Diff view',
		defaultValue: 'inline',
		options: [
			{ value: 'inline', label: 'Inline' },
			{ value: 'side', label: 'Side by side', disabled: true },
		],
	},
};

// Variants
export const Text: Story = {
	args: {
		variant: 'text',
		label: 'Date mode',
		defaultValue: 'planning',
		options: [
			{ value: 'planning', label: 'Planning' },
			{ value: 'scheduled', label: 'Scheduled' },
		],
	},
};
export const IconText: Story = {
	args: {
		variant: 'icon-text',
		label: 'Library view',
		defaultValue: 'grid',
		options: [
			{ value: 'grid', label: 'Grid', icon: IconGrid },
			{ value: 'list', label: 'List', icon: IconList },
		],
	},
};
export const Icon: Story = {
	args: {
		variant: 'icon',
		label: 'Chart type',
		defaultValue: 'line',
		options: [
			{ value: 'line', label: 'Line chart', icon: IconChartLine },
			{ value: 'bar', label: 'Bar chart', icon: IconChartBar },
		],
	},
};

// Sizes
export const SizeSm: Story = { args: { size: 'sm' } };
export const SizeMd: Story = { args: { size: 'md' } };
