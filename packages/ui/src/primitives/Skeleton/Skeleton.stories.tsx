import type { Meta, StoryObj } from '@storybook/react';
import { Skeleton, SkeletonRows as Rows, SkeletonText } from './Skeleton';
import { Button } from '../Button';
import { wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/Skeleton',
	component: Skeleton,
	parameters: wikiPage( 'skeleton' ),
	decorators: [
		( Story ) => (
			<div style={ { maxWidth: 'calc(var(--eo-space-16) * 6)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof Skeleton >;

export default meta;
type Story = StoryObj< typeof meta >;

const card = {
	padding: 'var(--eo-space-4)',
	borderRadius: 'var(--eo-radius-md)',
	background: 'var(--eo-color-surface)',
	boxShadow: 'var(--eo-shadow-raised)',
} as const;

// States (skeleton.md "States"). Loading is what a skeleton is; Error and Empty show
// what replaces it once the load ends.
export const Default: Story = {
	render: () => <SkeletonText lines={ 2 } label="Loading summary" />,
};
export const Loading: Story = {
	render: () => (
		<div style={ { ...card, padding: 0 } }>
			<Rows rows={ 3 } label="Loading tasks" />
		</div>
	),
};
export const Error: Story = {
	render: () => (
		<div style={ card }>
			<p style={ { margin: '0 0 var(--eo-space-3)' } }>
				Couldn&apos;t load tasks.
			</p>
			<Button variant="secondary" size="sm">
				Try again
			</Button>
		</div>
	),
};
export const Empty: Story = {
	render: () => (
		<div style={ card }>
			<p style={ { margin: 0 } }>No tasks yet.</p>
		</div>
	),
};

// Variants
export const Text: Story = {
	render: () => <SkeletonText lines={ 3 } />,
};
export const Circle: Story = { args: { variant: 'circle', width: 32 } };
export const Block: Story = { args: { variant: 'block' } };
export const SkeletonRows: Story = {
	render: () => (
		<div style={ { ...card, padding: 0 } }>
			<Rows rows={ 5 } rowHeight={ 56 } label="Loading tasks" />
		</div>
	),
};
