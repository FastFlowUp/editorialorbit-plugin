import type { Meta, StoryObj } from '@storybook/react';
import { FormField } from '../FormField';
import { ColorPicker } from './ColorPicker';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';
import { openByClick } from '../../../.storybook/open';

const meta = {
	title: 'Components/ColorPicker',
	component: ColorPicker,
	parameters: wikiPage( 'color-picker' ),
	args: { defaultValue: '#6D3FD6', previewLabel: 'Launch week' },
	render: ( args ) => (
		<FormField label="Campaign colour">
			<ColorPicker { ...args } />
		</FormField>
	),
	decorators: [
		( Story ) => (
			<div
				style={ {
					minHeight: 'calc(var(--eo-space-16) * 3)',
					padding: 'var(--eo-space-4)',
				} }
			>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof ColorPicker >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (color-picker.md "States")
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-color-picker__swatch[aria-checked="false"]' ),
};
export const Focus: Story = {
	parameters: forceFocus( '.eo-color-picker__swatch[aria-checked="true"]' ),
};
export const Active: Story = {
	args: { defaultValue: '#0F8A5C' },
	parameters: forceActive( '.eo-color-picker__swatch[aria-checked="true"]' ),
};
/** Inside a disabled fieldset the swatches are 45% opacity and inert. */
export const Disabled: Story = {
	render: ( args ) => (
		<fieldset disabled style={ { margin: 0, padding: 0, border: 0 } }>
			<FormField label="Campaign colour">
				<ColorPicker { ...args } />
			</FormField>
		</fieldset>
	),
};
/** A light custom colour: dark text is used and a warning explains why. */
export const Error: Story = {
	args: {
		variant: 'palette-custom',
		defaultValue: '#F5E663',
		previewLabel: 'Legal check',
	},
};

// Variants
export const Palette: Story = { args: { variant: 'palette' } };
export const PaletteCustom: Story = {
	args: { variant: 'palette-custom', previewLabel: 'Legal check' },
};
export const Compact: Story = {
	args: { variant: 'compact', defaultValue: '#C2417F' },
	play: openByClick( '.eo-color-picker__trigger', '.eo-popover' ),
};
