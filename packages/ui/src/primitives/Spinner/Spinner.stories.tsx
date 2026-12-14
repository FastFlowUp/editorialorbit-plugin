import type { Meta, StoryObj } from '@storybook/react';
import { Spinner } from './Spinner';
import { wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/Spinner',
	component: Spinner,
	parameters: wikiPage( 'spinner' ),
} satisfies Meta< typeof Spinner >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (spinner.md: the spinner is the loading state; nothing else applies).
export const Default: Story = {};
export const Loading: Story = {
	args: { label: 'Checking connection…', visibleLabel: true },
};

// Variants
export const Inline: Story = { args: { variant: 'inline' } };
export const Page: Story = {
	args: { variant: 'page', label: 'Loading tasks', delay: 0 },
};

// Sizes
export const SizeSm: Story = { args: { size: 'sm' } };
export const SizeMd: Story = { args: { size: 'md' } };
export const SizeLg: Story = { args: { size: 'lg' } };
