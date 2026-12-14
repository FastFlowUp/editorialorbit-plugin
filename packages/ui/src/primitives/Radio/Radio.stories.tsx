import type { Meta, StoryObj } from '@storybook/react';
import { RadioGroup } from './Radio';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

const OPTIONS = [
	{
		value: 'all',
		label: 'Everyone listed',
		description: 'All reviewers approve before the step is done.',
	},
	{ value: 'any', label: 'Any one of them' },
];

const meta = {
	title: 'Components/Radio',
	component: RadioGroup,
	parameters: wikiPage( 'radio' ),
	args: {
		label: 'Who must approve',
		options: OPTIONS,
		defaultValue: 'all',
	},
} satisfies Meta< typeof RadioGroup >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (radio.md "States"; Loading doesn't apply).
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-radio' ) };
export const Focus: Story = {
	parameters: forceFocus( '.eo-radio__input:checked' ),
};
export const Active: Story = { args: { defaultValue: 'any' } };
export const Disabled: Story = { args: { disabled: true } };
export const Error: Story = {
	args: { defaultValue: undefined, invalid: true },
};
export const Empty: Story = { args: { defaultValue: undefined } };

// Variants
export const Inline: Story = {
	args: {
		variant: 'inline',
		label: 'Show the AI-use note',
		defaultValue: 'auto',
		options: [
			{ value: 'auto', label: 'Automatic' },
			{ value: 'always', label: 'Always' },
			{ value: 'never', label: 'Never' },
		],
	},
};
export const Card: Story = {
	args: {
		variant: 'card',
		label: 'Import from',
		defaultValue: 'csv',
		options: [
			{
				value: 'csv',
				label: 'A spreadsheet',
				description: 'Upload a CSV file with one task per row.',
			},
			{
				value: 'cmp',
				label: 'Optimizely CMP',
				description: 'Bring tasks, campaigns and files across.',
			},
		],
	},
};
