import type { Meta, StoryObj } from '@storybook/react';
import { DescriptionList } from './DescriptionList';
import { Avatar } from '../../primitives/Avatar';
import { Button } from '../../primitives/Button';
import { SkeletonText } from '../../primitives/Skeleton';
import { wikiPage } from '../../../.storybook/states';

const owner = (
	<>
		<Avatar name="Daniel Okafor" id={ 3 } decorative /> Daniel Okafor
	</>
);

const meta = {
	title: 'Components/DescriptionList',
	component: DescriptionList,
	parameters: wikiPage( 'description-list' ),
	args: {
		items: [
			{ term: 'Owner', value: owner },
			{ term: 'Due', value: 'Thu 12 Nov · in 2 days' },
			{ term: 'Campaign', value: 'Launch week' },
			{ term: 'Labels', value: null },
		],
	},
	decorators: [
		( Story ) => (
			<div style={ { maxWidth: 'calc(var(--eo-space-16) * 7)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof DescriptionList >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (description-list.md "States").
export const Default: Story = {};
/** Terms stay real; values load. */
export const Loading: Story = {
	args: {
		items: [ 'Owner', 'Due', 'Campaign' ].map( ( term ) => ( {
			term,
			value: <SkeletonText width="60%" style={ { flex: 1 } } />,
		} ) ),
		'aria-busy': true,
	},
};
export const Error: Story = {
	args: {
		items: [
			{ term: 'Site', value: 'blog.lumen.com' },
			{
				term: 'Version',
				value: (
					<span style={ { color: 'var(--eo-color-ink-2)' } }>
						Couldn&apos;t load
					</span>
				),
				action: (
					<Button variant="tertiary" size="sm">
						Try again
					</Button>
				),
			},
		],
	},
};
/** A value that isn't set: "—", read as "Not set". */
export const Empty: Story = {
	args: {
		items: [
			{ term: 'Owner', value: owner },
			{ term: 'Labels', value: null },
			{ term: 'Publish date', value: '' },
		],
	},
};

// Variants
export const Grid: Story = {
	args: {
		variant: 'grid',
		items: [
			{ term: 'Site', value: 'blog.lumen.com' },
			{
				term: 'Feed address',
				value: 'https://lumen.com/feed/editorial',
				mono: true,
				action: (
					<Button variant="tertiary" size="sm">
						Copy
					</Button>
				),
			},
			{ term: 'Where to publish', value: 'Main site, Blog' },
		],
	},
};
export const Compact: Story = {
	args: {
		variant: 'compact',
		items: [
			{ term: 'Site', value: 'blog.lumen.com' },
			{ term: 'Version', value: '1.4.2' },
			{ term: 'Checked', value: '2 min ago' },
		],
	},
};
export const Stacked: Story = { args: { variant: 'stacked' } };
export const Divided: Story = {
	args: {
		variant: 'divided',
		items: [
			{ term: 'Approved by', value: 'Maya Chen' },
			{ term: 'Approved on', value: 'Mon 9 Nov 2026, 10:12' },
			{ term: 'Version', value: '7' },
		],
	},
};
export const WithItems: Story = {
	render: () => (
		<DescriptionList variant="compact">
			<DescriptionList.Item term="Due" value="Thu 12 Nov" />
			<DescriptionList.Item term="Assignee" value="Priya Shah" />
		</DescriptionList>
	),
};
