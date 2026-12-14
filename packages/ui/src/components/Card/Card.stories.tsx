import type { Meta, StoryObj } from '@storybook/react';
import { Button } from '../../primitives/Button';
import { IconButton } from '../../primitives/IconButton';
import { IconMore } from '../../icons';
import { Banner } from '../Banner';
import { EmptyState } from '../EmptyState';
import { Card, CardBody, CardFooter, CardHeader } from './Card';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const meta = {
	title: 'Components/Card',
	component: Card,
	parameters: wikiPage( 'card' ),
	args: {
		title: 'Where to publish',
		actions: <IconButton icon={ IconMore } label="More actions" />,
		children: (
			<CardBody>
				This site · Publishes when the task is approved.
			</CardBody>
		),
		style: { maxWidth: 480 },
	},
} satisfies Meta< typeof Card >;

export default meta;
type Story = StoryObj< typeof meta >;

const interactive = {
	variant: 'interactive' as const,
	title: 'Launch week',
	href: '#launch-week',
	actions: undefined,
	children: <CardBody>3 of 8 published</CardBody>,
};

// States (card.md "States"; disabled doesn't apply).
export const Default: Story = {};
export const Hover: Story = {
	args: interactive,
	parameters: forceHover( '.eo-card' ),
};
export const Focus: Story = {
	args: interactive,
	parameters: forceFocus( '.eo-card__link' ),
};
export const Active: Story = {
	args: interactive,
	parameters: forceActive( '.eo-card' ),
};
export const Loading: Story = { args: { busy: true } };
export const Error: Story = {
	args: {
		children: (
			<Banner
				kind="error"
				actions={ <Button size="sm">Try again</Button> }
			>
				Couldn&apos;t load the sites.
			</Banner>
		),
	},
};
export const Empty: Story = {
	args: {
		title: 'Files',
		children: (
			<EmptyState
				message="No files on this task."
				action={ <Button>Add files</Button> }
			/>
		),
	},
};

// Variants
export const Interactive: Story = { args: interactive };
export const Selected: Story = {
	args: {
		variant: 'selected',
		title: 'Blog post',
		actions: undefined,
		children: <CardBody>Brief, draft, review, publish.</CardBody>,
	},
};
export const Dashed: Story = {
	args: {
		variant: 'dashed',
		title: undefined,
		actions: undefined,
		children: <Button variant="tertiary">Add a site</Button>,
	},
};

// Padding and composition
export const PaddingSm: Story = { args: { padding: 'sm' } };
export const WithHeaderAndFooter: Story = {
	args: {
		title: undefined,
		actions: undefined,
		children: (
			<>
				<CardHeader
					title="Campaign health"
					description="How the launch is going this week."
				/>
				<CardBody>5 on track · 2 at risk</CardBody>
				<CardFooter>
					<Button variant="tertiary">Dismiss</Button>
					<Button>Open campaign</Button>
				</CardFooter>
			</>
		),
	},
};
