import type { Meta, StoryObj } from '@storybook/react';
import { Badge } from './Badge';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/Badge',
	component: Badge,
	parameters: wikiPage( 'badge' ),
	args: { children: 'Product' },
} satisfies Meta< typeof Badge >;

export default meta;
type Story = StoryObj< typeof meta >;

const row = {
	display: 'flex',
	flexWrap: 'wrap',
	gap: 'var(--eo-space-2)',
	alignItems: 'center',
} as const;

// States (badge.md "States"): only `ref` and removable badges are interactive.
export const Default: Story = {};
export const Hover: Story = {
	args: { variant: 'ref', children: 'TSK-123' },
	parameters: forceHover( '.eo-badge--ref' ),
};
export const Focus: Story = {
	args: { variant: 'ref', children: 'TSK-123' },
	parameters: forceFocus( '.eo-badge--ref' ),
};
export const Active: Story = {
	args: { variant: 'ref', children: 'TSK-123' },
	parameters: forceActive( '.eo-badge--ref' ),
};
/** A zero count renders nothing: the heading stands alone. */
export const Empty: Story = {
	render: () => (
		<div style={ row }>
			<span>Comments</span>
			<Badge variant="count" count={ 0 } aria-label="0 comments" />
		</div>
	),
};

// Variants
export const Tag: Story = {
	render: () => (
		<div style={ row }>
			<Badge>Product</Badge>
			<Badge>EMEA</Badge>
			<Badge onRemove={ () => {} }>Q4</Badge>
		</div>
	),
};
export const Cloud: Story = { args: { variant: 'cloud', children: undefined } };
export const Count: Story = {
	render: () => (
		<div style={ row }>
			<Badge variant="count" count={ 3 } aria-label="3 tasks" />
			<Badge variant="count" count={ 1204 } aria-label="1,204 tasks" />
			<Badge
				variant="count"
				tone="error"
				count={ 3 }
				aria-label="3 unread"
			/>
		</div>
	),
};
export const Ref: Story = { args: { variant: 'ref', children: 'TSK-123' } };
export const Env: Story = {
	render: () => (
		<div style={ row }>
			<Badge variant="env" tone="ok">
				Production
			</Badge>
			<Badge variant="env" tone="warn">
				Staging
			</Badge>
			<Badge variant="env" tone="accent">
				Main site
			</Badge>
		</div>
	),
};
export const Result: Story = {
	render: () => (
		<div style={ row }>
			<Badge variant="result" tone="ok">
				Pass
			</Badge>
			<Badge variant="result" tone="warn">
				Improve
			</Badge>
			<Badge variant="result" tone="error">
				Fail
			</Badge>
			<Badge variant="result" tone="off">
				Not connected
			</Badge>
		</div>
	),
};
export const Agent: Story = {
	args: { variant: 'agent', children: 'by agent' },
};

// Sizes
export const SizeSm: Story = { args: { size: 'sm' } };
export const SizeMd: Story = { args: { size: 'md' } };
