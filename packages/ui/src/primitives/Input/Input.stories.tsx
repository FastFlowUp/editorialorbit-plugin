import type { Meta, StoryObj } from '@storybook/react';
import { Input } from './Input';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/Input',
	component: Input,
	parameters: wikiPage( 'input' ),
	args: {
		'aria-label': 'Campaign name',
		defaultValue: 'Partner newsletter',
	},
} satisfies Meta< typeof Input >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (input.md "States")
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-input' ) };
export const Focus: Story = {
	parameters: forceFocus( '.eo-input__field' ),
};
// "Same as Focus while typing".
export const Active: Story = {
	parameters: {
		pseudo: {
			...forceFocus( '.eo-input__field' ).pseudo,
			...forceActive( '.eo-input__field' ).pseudo,
		},
	},
};
export const Disabled: Story = { args: { disabled: true } };
export const Loading: Story = {
	args: {
		'aria-label': 'Web address',
		defaultValue: 'https://blog.lumen.com',
		loading: true,
		width: 'wide',
	},
};
export const Error: Story = { args: { invalid: true, defaultValue: '' } };
export const Empty: Story = {
	args: { defaultValue: '', placeholder: 'e.g. Partner newsletter' },
};

// Variants
export const Text: Story = { args: { variant: 'text' } };
export const Search: Story = {
	args: {
		variant: 'search',
		'aria-label': 'Search tasks',
		defaultValue: 'launch',
	},
};
export const Readonly: Story = {
	args: {
		variant: 'readonly',
		'aria-label': 'Feed link',
		defaultValue: 'https://blog.lumen.com/feed/editorial',
		width: 'wide',
	},
};
export const Mono: Story = {
	args: { variant: 'mono', 'aria-label': 'Slug', defaultValue: 'q4-launch' },
};
export const Number: Story = {
	args: {
		variant: 'number',
		'aria-label': 'Word limit',
		defaultValue: '1200',
		suffix: 'words',
	},
};

// Sizes and widths
export const SizeSm: Story = { args: { size: 'sm' } };
export const SizeMd: Story = { args: { size: 'md' } };
export const Wide: Story = { args: { width: 'wide' } };
export const Full: Story = { args: { width: 'full' } };
export const WithPrefix: Story = {
	args: {
		'aria-label': 'Web address',
		prefix: 'https://',
		defaultValue: 'blog.lumen.com',
		width: 'wide',
	},
};
