import type { Meta, StoryObj } from '@storybook/react';
import { SkeletonText } from '../../primitives/Skeleton';
import { Breadcrumb } from './Breadcrumb';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/Breadcrumb',
	component: Breadcrumb,
	parameters: wikiPage( 'breadcrumb' ),
	args: {
		items: [
			{ label: 'Q4 Product Launch', href: '#cpn-12', color: 'violet' },
			{ label: 'EMEA launch', href: '#cpn-14' },
			{ label: 'Launch week' },
		],
	},
	decorators: [
		( Story ) => (
			<div style={ { padding: 'var(--eo-space-4)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof Breadcrumb >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (breadcrumb.md "States")
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-breadcrumb__link' ),
};
export const Focus: Story = {
	parameters: forceFocus( '.eo-breadcrumb__link' ),
};
export const Active: Story = {
	parameters: forceActive( '.eo-breadcrumb__link' ),
};
/** An ancestor the user can't open is plain text. */
export const Disabled: Story = {
	args: {
		items: [
			{ label: 'Q4 Product Launch', color: 'violet' },
			{ label: 'EMEA launch', href: '#cpn-14' },
			{ label: 'Launch week' },
		],
	},
};
export const Loading: Story = {
	render: () => <SkeletonText width={ 160 } />,
};
/** Names that failed to load fall back to the ref. */
export const Error: Story = {
	args: {
		items: [
			{ label: 'CPN-12', href: '#cpn-12' },
			{ label: 'Launch week' },
		],
	},
};
/** No ancestors: nothing renders. */
export const Empty: Story = { args: { items: [] } };

// Variants
export const Collapsed: Story = {
	args: {
		items: [
			{ label: 'Q4 Product Launch', href: '#1', color: 'violet' },
			{ label: 'EMEA launch', href: '#2' },
			{ label: 'Germany', href: '#3' },
			{ label: 'Berlin', href: '#4' },
			{ label: 'Launch week' },
		],
	},
};
/** Task page: the h1 is the current item. */
export const WithCurrentFalse: Story = {
	args: {
		withCurrent: false,
		items: [
			{ label: 'Q4 Product Launch', href: '#cpn-12', color: 'violet' },
			{ label: 'Launch week', href: '#cpn-15' },
		],
	},
};
