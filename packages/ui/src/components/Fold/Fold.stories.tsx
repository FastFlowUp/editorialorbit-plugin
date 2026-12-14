import type { Meta, StoryObj } from '@storybook/react';
import { Input } from '../../primitives/Input';
import { Skeleton } from '../../primitives/Skeleton';
import { Button } from '../../primitives/Button';
import { FormField } from '../FormField';
import { EmptyState } from '../EmptyState';
import { Fold, FoldGroup } from './Fold';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/Fold',
	component: Fold,
	parameters: wikiPage( 'fold' ),
	args: {
		title: 'Search (SEO)',
		summary: 'Score 74 · Good',
		children: (
			<FormField label="Search title">
				<Input defaultValue="How Lumen cut onboarding by 40%" />
			</FormField>
		),
		style: { maxWidth: 640 },
	},
} satisfies Meta< typeof Fold >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (fold.md "States").
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-fold__header' ) };
export const Focus: Story = { parameters: forceFocus( '.eo-fold__header' ) };
export const Active: Story = {
	args: { defaultOpen: true },
	parameters: forceActive( '.eo-fold__header' ),
};
export const Disabled: Story = {
	args: {
		title: 'Brand rules',
		summary: 'Needs EditorialOrbit Cloud',
		disabled: true,
	},
};
export const Loading: Story = {
	args: { summary: <Skeleton width={ 96 } />, lazy: true },
};
export const Error: Story = {
	args: {
		title: 'Custom fields',
		summary: '1 field needs attention',
		children: (
			<FormField label="Product line" error="Pick a product line.">
				<Input />
			</FormField>
		),
	},
};
export const Empty: Story = {
	args: {
		title: 'Custom fields',
		summary: 'None yet',
		defaultOpen: true,
		children: (
			<EmptyState
				message="No custom fields yet."
				action={ <Button>Add field</Button> }
			/>
		),
	},
};

// Variants
export const Boxed: Story = { args: { variant: 'boxed', defaultOpen: true } };
export const Plain: Story = {
	args: {
		variant: 'plain',
		title: 'Details for support',
		summary: undefined,
		children: 'Error code eorb_publish_timeout · Request 7f3a…',
	},
};
export const VariantFoldGroup: Story = {
	render: ( args ) => (
		<FoldGroup single style={ args.style }>
			<Fold title="Basics" summary="Blog post · Launch week">
				Type and campaign.
			</Fold>
			<Fold title="Custom fields" summary="2 of 3 filled">
				Product line and region.
			</Fold>
			<Fold title="More options" summary="Comments on">
				Discussion settings.
			</Fold>
		</FoldGroup>
	),
};
