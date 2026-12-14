import type { Meta, StoryObj } from '@storybook/react';
import type { ReactNode } from 'react';
import { Button } from '../../primitives/Button';
import { Checklist } from '../Checklist';
import { StepsList } from './StepsList';
import type { Step } from './StepsList';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const steps: Step[] = [
	{
		id: 'write',
		name: 'Write',
		state: 'done',
		assignee: { name: 'Daniel Okafor', id: 12 },
		completedAt: '2026-11-06T10:00:00Z',
	},
	{
		id: 'review',
		name: 'Review',
		state: 'current',
		assignee: { name: 'Priya Raman', id: 42 },
		due: '2026-11-12T17:00:00Z',
	},
	{
		id: 'legal',
		name: 'Legal check',
		state: 'upcoming',
		assignee: { name: 'Legal', id: 'team-3', kind: 'team' },
	},
	{
		id: 'publish',
		name: 'Publish',
		state: 'upcoming',
		assignee: { name: 'Maya Chen', id: 7 },
	},
];

const detail = ( step: Step ): ReactNode =>
	step.state === 'current' ? (
		<div style={ { display: 'grid', gap: 12 } }>
			<Checklist
				variant="compact"
				items={ [
					{ id: 'image', label: 'Featured image', status: 'done' },
					{
						id: 'seo',
						label: 'Search description',
						status: 'missing',
						href: '#seo',
					},
				] }
			/>
			<div
				style={ {
					display: 'grid',
					gridTemplateColumns: '1fr 1fr',
					gap: 8,
				} }
			>
				<Button size="sm">Ask for changes</Button>
				<Button size="sm">Approve</Button>
			</div>
		</div>
	) : (
		<p style={ { margin: 0 } }>
			{ step.state === 'done'
				? 'Submitted for review on 6 Nov.'
				: 'Waiting for the step before.' }
		</p>
	);

const meta = {
	title: 'Components/StepsList',
	component: StepsList,
	parameters: wikiPage( 'steps-list' ),
	args: {
		steps,
		renderDetail: detail,
		style: { maxWidth: 360 },
	},
} satisfies Meta< typeof StepsList >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (steps-list.md "States").
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover(
		'.eo-steps-list__step:first-child .eo-steps-list__header'
	),
};
export const Focus: Story = {
	parameters: forceFocus(
		'.eo-steps-list__step:first-child .eo-steps-list__header'
	),
};
export const Active: Story = {
	parameters: forceActive(
		'.eo-steps-list__step:nth-child(2) .eo-steps-list__header'
	),
};
export const Disabled: Story = {
	args: {
		renderDetail: ( step ) =>
			step.state === 'current' ? (
				<p style={ { margin: 0 } }>Waiting for Priya</p>
			) : null,
	},
};
export const Loading: Story = { args: { steps: [], busy: true } };
export const Error: Story = {
	args: {
		renderDetail: ( step ) =>
			step.state === 'current' ? (
				<Checklist
					variant="compact"
					items={ [
						{
							id: 'product',
							label: 'Fill in Product line before you submit.',
							status: 'blocking',
							href: '#product-line',
						},
						{
							id: 'seo',
							label: 'Add a Search description',
							status: 'missing',
							href: '#seo',
						},
					] }
				/>
			) : null,
	},
};
export const Empty: Story = { args: { steps: [] } };

// Variants
export const Run: Story = {
	args: {
		steps: [
			steps[ 0 ],
			{
				...steps[ 1 ],
				state: 'sent-back',
				note: 'Priya asked for changes',
			},
			{
				...steps[ 2 ],
				state: 'skipped',
				note: 'Skipped: not a product post',
			},
			{ ...steps[ 3 ], state: 'current' },
			{
				id: 'social',
				name: 'Social post',
				state: 'not-needed',
				note: 'Only when: label is Launch',
			},
		],
		currentId: 'publish',
	},
};
export const Template: Story = { args: { variant: 'template' } };
export const Compact: Story = { args: { variant: 'compact' } };
