import type { Meta, StoryObj } from '@storybook/react';
import { Button } from '../../primitives/Button';
import { SkeletonRows } from '../../primitives/Skeleton';
import { EmptyState } from './EmptyState';
import { forceFocus, wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/EmptyState',
	component: EmptyState,
	parameters: wikiPage( 'empty-state' ),
	args: {
		message: 'No tasks this week.',
		action: <Button>New task</Button>,
	},
} satisfies Meta< typeof EmptyState >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (empty-state.md "States"; hover, active, disabled and error don't apply).
export const Default: Story = {};
export const Focus: Story = {
	parameters: forceFocus( '.eo-empty-state .eo-button' ),
};
/** Never shown while loading: the parent shows Skeleton rows instead. */
export const Loading: Story = {
	render: () => <SkeletonRows rows={ 3 } label="Loading tasks" />,
};
export const Empty: Story = {
	args: {
		size: 'page',
		title: 'No campaigns yet',
		message: 'Group related tasks into a campaign.',
		illustration: 'no-campaigns',
		action: <Button variant="primary">New campaign</Button>,
		docsHref: '#docs',
	},
};

// Variants
export const SizeInline: Story = { args: { size: 'inline' } };
export const SizePage: Story = {
	args: {
		size: 'page',
		message: 'No other sites yet. Add one to publish there from here.',
		illustration: 'no-sites',
		action: <Button variant="primary">Add site</Button>,
	},
};
export const KindFiltered: Story = {
	args: {
		kind: 'filtered',
		message: 'No tasks match these filters.',
		action: undefined,
		onClearFilters: () => {},
	},
};
export const KindDone: Story = {
	args: {
		kind: 'done',
		message: 'Nothing waiting for your approval.',
		action: undefined,
	},
};
export const NotSetUp: Story = {
	args: {
		size: 'page',
		message:
			'Connect Google to see traffic, search and conversions for your content.',
		illustration: 'reports-not-connected',
		action: <Button variant="primary">Connect Google</Button>,
		docsHref: '#docs',
	},
};
