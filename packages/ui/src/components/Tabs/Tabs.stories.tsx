import type { Meta, StoryObj } from '@storybook/react';
import type { ReactNode } from 'react';
import { SkeletonText } from '../../primitives/Skeleton';
import { Tab, TabList, TabPanel, Tabs } from './Tabs';
import type { TabsProps } from './Tabs';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const panelText = ( text: string ) => (
	<p style={ { margin: 0, color: 'var(--eo-color-ink-2)' } }>{ text }</p>
);

function TaskTabs( {
	write = panelText( 'The editor for the task’s content.' ),
	publish = true,
	...props
}: TabsProps & { write?: ReactNode; publish?: boolean } ) {
	return (
		<Tabs { ...props }>
			<TabList aria-label="Task sections">
				<Tab id="write">Write</Tab>
				<Tab id="details">Details</Tab>
				{ publish && <Tab id="publish">Publish</Tab> }
			</TabList>
			<TabPanel tabId="write">{ write }</TabPanel>
			<TabPanel tabId="details">
				{ panelText( 'Labels, fields and the featured image.' ) }
			</TabPanel>
			{ publish && (
				<TabPanel tabId="publish">
					{ panelText( 'Where to publish and when.' ) }
				</TabPanel>
			) }
		</Tabs>
	);
}

const meta = {
	title: 'Components/Tabs',
	component: Tabs,
	parameters: wikiPage( 'tabs' ),
	args: { defaultSelectedId: 'write' },
	render: ( args ) => <TaskTabs { ...args } />,
	decorators: [
		( Story ) => (
			<div style={ { padding: 'var(--eo-space-6)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof Tabs >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (tabs.md "States")
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-tabs__tab[aria-selected="false"]' ),
};
export const Focus: Story = {
	parameters: forceFocus( '.eo-tabs__tab[aria-selected="true"]' ),
};
export const Active: Story = {
	args: { defaultSelectedId: 'details' },
	parameters: forceActive( '.eo-tabs__tab[aria-selected="false"]' ),
};
/** A tab that isn't available is not rendered (module off): only Write and Details. */
export const Disabled: Story = {
	render: ( args ) => <TaskTabs { ...args } publish={ false } />,
};
export const Loading: Story = {
	render: ( args ) => (
		<TaskTabs { ...args } write={ <SkeletonText lines={ 3 } /> } />
	),
};
export const Error: Story = {
	render: ( args ) => (
		<TaskTabs
			{ ...args }
			write={
				<p role="alert" style={ { margin: 0 } }>
					{ "Couldn't load the content. Try again." }
				</p>
			}
		/>
	),
};
export const Empty: Story = {
	render: ( args ) => (
		<TaskTabs
			{ ...args }
			write={ panelText( 'Nothing written yet. Start with the brief.' ) }
		/>
	),
};

// Variants
export const Page: Story = { args: { variant: 'page' } };
export const Panel: Story = {
	args: { variant: 'panel', defaultSelectedId: 'steps' },
	render: ( args ) => (
		<div style={ { maxWidth: 'var(--eo-size-layout-rail)' } }>
			<Tabs { ...args }>
				<TabList aria-label="Task panel">
					<Tab id="steps">Steps</Tab>
					<Tab id="comments">Comments</Tab>
					<Tab id="files">Files</Tab>
				</TabList>
				<TabPanel tabId="steps">
					{ panelText( 'Write · Review · Publish' ) }
				</TabPanel>
				<TabPanel tabId="comments">
					{ panelText( 'No comments yet.' ) }
				</TabPanel>
				<TabPanel tabId="files">
					{ panelText( 'No files yet.' ) }
				</TabPanel>
			</Tabs>
		</div>
	),
};
export const Link: Story = {
	args: { selectedId: 'board' },
	render: ( args ) => (
		<Tabs { ...args }>
			<TabList aria-label="Plan views">
				<Tab id="calendar" href="?view=calendar">
					Calendar
				</Tab>
				<Tab id="board" href="?view=board">
					Board
				</Tab>
				<Tab id="list" href="?view=list">
					List
				</Tab>
				<Tab id="timeline" href="?view=timeline" cloud>
					Timeline
				</Tab>
			</TabList>
		</Tabs>
	),
};
