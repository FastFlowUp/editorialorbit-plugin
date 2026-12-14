import { useState } from 'react';
import type { ReactNode } from 'react';
import type { Meta, StoryObj } from '@storybook/react';
import { Banner } from '../../components/Banner';
import { EmptyState } from '../../components/EmptyState';
import { StepsList } from '../../components/StepsList';
import type { Step } from '../../components/StepsList';
import { IconComments, IconFile, IconSteps } from '../../icons';
import { Button } from '../../primitives/Button';
import { Skeleton } from '../../primitives/Skeleton';
import { SidePanel } from './SidePanel';
import type { SidePanelProps, SidePanelTab } from './SidePanel';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

const STEPS: Step[] = [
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

const tabs = ( panels: Partial< Record< string, ReactNode > > = {} ) =>
	[
		{
			id: 'steps',
			label: 'Steps',
			icon: IconSteps,
			panel: panels.steps ?? <StepsList steps={ STEPS } />,
		},
		{
			id: 'comments',
			label: 'Comments',
			icon: IconComments,
			badge: 2,
			panel: panels.comments ?? (
				<p style={ { margin: 0 } }>
					Priya: Can we add the pricing table before Thursday?
				</p>
			),
		},
		{
			id: 'files',
			label: 'Files',
			icon: IconFile,
			panel: panels.files ?? (
				<EmptyState
					size="inline"
					message="No files on this task."
					action={ <Button>Add files</Button> }
				/>
			),
		},
	] as SidePanelTab[];

/** The task page: the editor's sheet beside the rail; the screen keeps `rail=` in the URL. */
const Page = ( args: SidePanelProps ) => {
	const [ selected, setSelected ] = useState( args.selected ?? 'steps' );
	const [ collapsed, setCollapsed ] = useState( args.collapsed ?? false );
	return (
		<div
			style={ {
				display: 'flex',
				minHeight: 560,
				background: 'var(--eo-color-page)',
			} }
		>
			<main
				style={ {
					flex: '1 1 auto',
					minWidth: 0,
					padding: 'var(--eo-space-8)',
				} }
			>
				<h1 style={ { margin: 0, font: 'var(--eo-text-xl)' } }>
					Introducing Lumen 3.0
				</h1>
				<p style={ { color: 'var(--eo-color-ink-2)' } }>
					The editor sits here; the panel keeps its own scroll.
				</p>
			</main>
			<SidePanel
				{ ...args }
				selected={ selected }
				onSelectedChange={ setSelected }
				collapsed={ collapsed }
				onCollapsedChange={ setCollapsed }
			/>
		</div>
	);
};

const meta = {
	title: 'Views/SidePanel',
	component: SidePanel,
	parameters: { ...wikiPage( 'side-panel' ), orbitLayout: 'fullscreen' },
	args: {
		label: 'Task panel',
		tabs: tabs(),
	},
	render: Page,
} satisfies Meta< typeof SidePanel >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (side-panel.md "States").
export const Default: Story = {};

export const Hover: Story = {
	parameters: forceHover( '[role="tab"]:nth-child(2)' ),
};

export const Focus: Story = {
	parameters: forceFocus( '[role="tab"]:nth-child(2)' ),
};

/** Comments selected: underlined, `aria-selected="true"`. */
export const Active: Story = { args: { selected: 'comments' } };

/** A tab whose module is off isn't rendered (principles §6): no Steps here. */
export const Disabled: Story = {
	args: { tabs: tabs().slice( 1 ), selected: 'comments' },
};

/** Each panel loads on first open: a skeleton while it does; the tabs stay usable. */
export const Loading: Story = {
	args: {
		tabs: tabs( {
			steps: (
				<Skeleton
					variant="block"
					height={ 160 }
					label="Loading steps"
				/>
			),
		} ),
	},
};

/** A panel that couldn't load shows a Banner; the other tabs keep working. */
export const Error: Story = {
	args: {
		tabs: tabs( {
			steps: (
				<Banner
					kind="error"
					actions={ <Button size="sm">Try again</Button> }
				>
					Couldn&apos;t load the steps. Check your connection.
				</Banner>
			),
		} ),
	},
};

export const Empty: Story = { args: { selected: 'files' } };

// Variants (side-panel.md "Variants and sizes").
export const Docked: Story = { args: { variant: 'docked' } };

/** 782–1279px: the strip stays; the panel opens over the content without a scrim. */
export const Overlay: Story = {
	args: { variant: 'overlay', selected: 'comments' },
};

/** Under 782px: a full-screen Drawer opened from one button. */
export const Sheet: Story = { args: { variant: 'sheet' } };

/** The 48px strip, with the unread badge on Comments. */
export const Collapsed: Story = {
	args: { variant: 'docked', collapsed: true },
};
