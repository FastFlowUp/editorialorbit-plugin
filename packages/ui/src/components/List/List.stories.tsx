import type { Meta, StoryObj } from '@storybook/react';
import { Button } from '../../primitives/Button';
import { StatusPill } from '../../primitives/StatusPill';
import { Avatar } from '../../primitives/Avatar';
import { Banner } from '../Banner';
import { EmptyState } from '../EmptyState';
import { List, ListGroup, ListItem } from './List';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

interface Task {
	id: string;
	title: string;
	status: 'draft' | 'in-review' | 'approved';
	campaign: string;
	due: string;
	owner: string;
}

const tasks: Task[] = [
	{
		id: '1',
		title: 'Webinar recap',
		status: 'draft',
		campaign: 'Webinar: Content ops',
		due: '6 Nov',
		owner: 'Priya Shah',
	},
	{
		id: '2',
		title: 'Lumen 3.0 launch FAQ',
		status: 'in-review',
		campaign: 'Launch week',
		due: '8 Nov',
		owner: 'Sam Lee',
	},
	{
		id: '3',
		title: 'Customer story: Northwind',
		status: 'approved',
		campaign: 'Launch week',
		due: '10 Nov',
		owner: 'Ana Ruiz',
	},
];

const renderTask = ( task: Task ) => (
	<ListItem
		key={ task.id }
		title={ task.title }
		href={ `#task-${ task.id }` }
		leading={ <Avatar name={ task.owner } size="sm" /> }
		meta={ <StatusPill status={ task.status } /> }
		secondary={ `${ task.campaign } · Your step: Write` }
		trailing={ task.due }
	/>
);

const meta = {
	title: 'Components/List',
	component: List,
	parameters: wikiPage( 'list' ),
	args: {
		label: 'My tasks',
		items: tasks,
		renderItem: renderTask as ( item: unknown ) => JSX.Element,
	},
} satisfies Meta< typeof List >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (list.md "States").
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-list__item--linked:first-child' ),
};
export const Focus: Story = {
	parameters: forceFocus( '.eo-list__item:first-child .eo-list__link' ),
};
export const Active: Story = {
	args: {
		variant: 'selectable',
		items: undefined,
		renderItem: undefined,
		children: tasks.map( ( task, index ) => (
			<ListItem
				key={ task.id }
				title={ task.title }
				href={ `#task-${ task.id }` }
				current={ index === 1 }
				secondary={ task.campaign }
			/>
		) ),
	},
	parameters: forceActive( '.eo-list__item[data-current]' ),
};
export const Disabled: Story = {
	args: {
		items: undefined,
		renderItem: undefined,
		children: [
			<ListItem
				key="1"
				title="Lumen 3.0 launch FAQ"
				secondary="Read only"
				meta={ <StatusPill status="in-review" /> }
				disabled
				actions={ <Button size="sm">Approve</Button> }
			/>,
		],
	},
};
export const Loading: Story = { args: { busy: true } };
export const Error: Story = {
	args: {
		items: [],
		empty: (
			<Banner
				kind="error"
				actions={ <Button size="sm">Try again</Button> }
			>
				Couldn&apos;t load your tasks.
			</Banner>
		),
	},
};
export const Empty: Story = {
	args: {
		items: [],
		empty: (
			<EmptyState
				message="No tasks this week."
				action={ <Button>New task</Button> }
			/>
		),
	},
};

// Variants
export const Static: Story = {
	args: {
		items: undefined,
		renderItem: undefined,
		children: tasks.slice( 0, 2 ).map( ( task ) => (
			<ListItem
				key={ task.id }
				title={ task.title }
				href={ `#task-${ task.id }` }
				meta={ <StatusPill status={ task.status } /> }
				actions={
					<>
						<Button size="sm">Ask for changes</Button>
						<Button size="sm">Approve</Button>
					</>
				}
			/>
		) ),
	},
};
export const Selectable: Story = {
	args: {
		variant: 'selectable',
		items: undefined,
		renderItem: undefined,
		children: tasks.map( ( task, index ) => (
			<ListItem
				key={ task.id }
				title={ task.title }
				href={ `#task-${ task.id }` }
				current={ index === 0 }
				secondary={ task.campaign }
			/>
		) ),
	},
};
export const Flush: Story = { args: { variant: 'flush' } };
export const VariantSize: Story = { args: { size: 'lg' } };
export const VariantMd: Story = { args: { size: 'md' } };
export const VariantLg: Story = { args: { size: 'lg' } };
export const Grouped: Story = {
	render: ( args ) => (
		<ListGroup label="Due today" count={ 3 }>
			<List { ...args } label={ undefined } />
		</ListGroup>
	),
};
