import type { Meta, StoryObj } from '@storybook/react';
import { Textarea } from './Textarea';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/Textarea',
	component: Textarea,
	parameters: wikiPage( 'textarea' ),
	args: {
		'aria-label': 'What needs to change?',
		defaultValue: 'The second paragraph repeats the intro.',
	},
	decorators: [
		( Story ) => (
			<div style={ { maxWidth: 'var(--eo-size-layout-dialog)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof Textarea >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (textarea.md "States"; Loading doesn't apply).
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-textarea' ) };
export const Focus: Story = { parameters: forceFocus( '.eo-textarea' ) };
export const Active: Story = { parameters: forceActive( '.eo-textarea' ) };
export const Disabled: Story = { args: { disabled: true } };
export const Error: Story = {
	args: { invalid: true, defaultValue: 'Too short' },
};
export const Empty: Story = {
	args: {
		defaultValue: '',
		placeholder: 'e.g. The second paragraph repeats the intro.',
	},
};

// Variants
export const Comment: Story = {
	args: {
		variant: 'comment',
		'aria-label': 'Comment',
		defaultValue: '',
		placeholder: 'e.g. Can we add a chart here?',
	},
};
export const Mono: Story = {
	args: {
		variant: 'mono',
		'aria-label': 'Brand terms',
		defaultValue: 'EditorialOrbit, Orbit UI, Lumen',
	},
};

export const Grown: Story = {
	args: {
		maxRows: 6,
		defaultValue:
			'Line one\nLine two\nLine three\nLine four\nLine five\nLine six\nLine seven\nLine eight',
	},
};
