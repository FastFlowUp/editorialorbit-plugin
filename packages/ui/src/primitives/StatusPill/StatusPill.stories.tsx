import type { Meta, StoryObj } from '@storybook/react';
import { StatusPill } from './StatusPill';
import { flagSlugs, statusSlugs } from '../../tokens';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/StatusPill',
	component: StatusPill,
	parameters: wikiPage( 'status-pill' ),
	args: { status: 'in-review' },
} satisfies Meta< typeof StatusPill >;

export default meta;
type Story = StoryObj< typeof meta >;

const row = {
	display: 'flex',
	flexWrap: 'wrap',
	gap: 'var(--eo-space-2)',
	alignItems: 'center',
} as const;

// States (status-pill.md "States"; Disabled, Error and Empty don't apply).
export const Default: Story = {};
// Hover, Focus and Active only exist on an interactive pill (it opens "Change status").
export const Hover: Story = {
	args: { onClick: () => {} },
	parameters: forceHover( '.eo-status-pill' ),
};
export const Focus: Story = {
	args: { onClick: () => {} },
	parameters: forceFocus( '.eo-status-pill' ),
};
export const Active: Story = {
	args: { onClick: () => {} },
	parameters: forceActive( '.eo-status-pill' ),
};
/** The new status at 60% while the change saves. */
export const Loading: Story = {
	args: { status: 'approved', 'aria-busy': true },
};

// Variants
export const Status: Story = {
	render: ( args ) => (
		<div style={ row }>
			{ statusSlugs.map( ( slug ) => (
				<StatusPill key={ slug } { ...args } status={ slug } />
			) ) }
		</div>
	),
};
export const Flag: Story = {
	render: () => (
		<div style={ row }>
			{ flagSlugs.map( ( slug ) => (
				<StatusPill key={ slug } flag={ slug } />
			) ) }
		</div>
	),
};
export const Health: Story = {
	render: () => (
		<div style={ row }>
			<StatusPill variant="health" status="on-track" />
			<StatusPill variant="health" status="at-risk" />
			<StatusPill variant="health" status="off-track" />
		</div>
	),
};
export const Dot: Story = {
	render: () => (
		<div style={ row }>
			{ statusSlugs.map( ( slug ) => (
				<StatusPill key={ slug } variant="dot" status={ slug } />
			) ) }
		</div>
	),
};
export const Custom: Story = {
	render: () => (
		<div style={ row }>
			<StatusPill status="legal" label="Legal check" color="#B97510" />
			<StatusPill
				status="translate"
				label="Translating"
				color="#1E7FB8"
			/>
			<StatusPill status="hold" label="On hold" color="#C2417F" />
		</div>
	),
};

// Sizes
export const SizeSm: Story = {
	args: { size: 'sm' },
	render: Status.render,
};
export const SizeMd: Story = {
	args: { size: 'md' },
	render: Status.render,
};
