import type { Meta, StoryObj } from '@storybook/react';
import { FormField } from '../FormField';
import { Select } from './Select';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';
import { openWith } from '../../../.storybook/open';

const open = openWith( '.eo-select', '.eo-select__list' );

const meta = {
	title: 'Components/Select',
	component: Select,
	parameters: wikiPage( 'select' ),
	args: {
		defaultValue: 'review',
		placeholder: 'Choose a step',
		options: [
			{ value: 'write', label: 'Write' },
			{ value: 'review', label: 'Review' },
			{
				value: 'legal',
				label: 'Legal check',
				description: 'Only for product claims',
			},
			{ value: 'publish', label: 'Publish' },
		],
	},
	render: ( args ) => (
		<FormField label="Send it back to">
			<Select { ...args } />
		</FormField>
	),
	decorators: [
		( Story ) => (
			<div
				style={ {
					maxWidth: 'calc(var(--eo-space-16) * 5)',
					minHeight: 'calc(var(--eo-space-16) * 4)',
					padding: 'var(--eo-space-4)',
				} }
			>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof Select >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (select.md "States")
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-select' ) };
export const Focus: Story = { parameters: forceFocus( '.eo-select' ) };
/** Open: focus on the selected option. */
export const Active: Story = { play: open };
export const Disabled: Story = { args: { disabled: true } };
export const Loading: Story = {
	args: { loading: true, options: [], defaultValue: undefined },
};
export const Error: Story = {
	args: { invalid: true, defaultValue: undefined },
	render: ( args ) => (
		<FormField label="Send it back to" error="Choose a step.">
			<Select { ...args } />
		</FormField>
	),
};
export const Empty: Story = {
	args: { options: [], defaultValue: undefined },
	play: open,
};

// Variants
export const Field: Story = { args: { variant: 'field' } };
export const Compact: Story = {
	args: {
		variant: 'compact',
		inlineLabel: 'Show',
		defaultValue: 'mine',
		options: [
			{ value: 'mine', label: 'Mine' },
			{ value: 'team', label: 'My team' },
			{ value: 'following', label: 'Following' },
		],
	},
	render: ( args ) => <Select aria-label="Show" { ...args } />,
};
export const Ghost: Story = {
	args: {
		variant: 'ghost',
		size: 'sm',
		defaultValue: 'views',
		options: [
			{ value: 'views', label: 'Views' },
			{ value: 'visitors', label: 'Visitors' },
		],
	},
	render: ( args ) => <Select aria-label="Chart unit" { ...args } />,
};

// Sizes
export const SizeSm: Story = { args: { size: 'sm' } };
export const SizeMd: Story = { args: { size: 'md' } };
