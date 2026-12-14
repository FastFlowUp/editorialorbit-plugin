import type { Meta, StoryObj } from '@storybook/react';
import { FormField } from '../FormField';
import { DatePicker } from './DatePicker';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';
import { openByClick } from '../../../.storybook/open';

const open = openByClick( '.eo-date-picker', '.eo-date-picker__popover' );

const meta = {
	title: 'Components/DatePicker',
	component: DatePicker,
	parameters: wikiPage( 'date-picker' ),
	args: { defaultValue: '2026-11-10' },
	render: ( args ) => (
		<FormField label="Due date">
			<DatePicker { ...args } />
		</FormField>
	),
	decorators: [
		( Story ) => (
			<div
				style={ {
					minHeight: 'calc(var(--eo-space-16) * 7)',
					padding: 'var(--eo-space-4)',
				} }
			>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof DatePicker >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (date-picker.md "States")
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-date-picker' ) };
export const Focus: Story = { parameters: forceFocus( '.eo-date-picker' ) };
/** Open: the selected day is focused. */
export const Active: Story = { play: open };
/** Days outside min/max are struck through and not selectable. */
export const Disabled: Story = {
	args: { min: '2026-11-09', max: '2026-11-27' },
	play: open,
};
export const Error: Story = {
	args: { invalid: true, mode: 'datetime', defaultValue: '2026-11-02T09:00' },
	render: ( args ) => (
		<FormField label="Publish time" error="Pick a time in the future.">
			<DatePicker { ...args } />
		</FormField>
	),
};
export const Empty: Story = { args: { defaultValue: null } };

// Variants
export const Date: Story = {};
export const Datetime: Story = {
	args: { mode: 'datetime', defaultValue: '2026-11-10T09:00' },
	play: open,
};
export const Range: Story = {
	args: {
		mode: 'range',
		defaultValue: { start: '2026-11-02', end: '2026-11-08' },
	},
	play: open,
};
export const Inline: Story = {
	args: { inline: true },
	render: ( args ) => <DatePicker { ...args } />,
};

// Sizes
export const SizeSm: Story = { args: { size: 'sm' } };
export const SizeMd: Story = { args: { size: 'md' } };
