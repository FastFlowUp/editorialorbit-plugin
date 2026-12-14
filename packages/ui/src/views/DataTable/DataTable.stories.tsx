import { useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react';
import {
	Avatar,
	Banner,
	Button,
	Card,
	EmptyState,
	StatusPill,
} from '@editorialorbit/ui';
import { DataTable } from './DataTable';
import type {
	DataTableColumn,
	DataTableProps,
	RowSelectionState,
} from './DataTable';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

interface Task {
	id: string;
	title: string;
	status: 'draft' | 'in-review' | 'needs-changes' | 'approved' | 'scheduled';
	campaign: string;
	due: string;
	words: number;
	owner: string;
	ref: string;
	subRows?: Task[];
}

const STATUSES: Task[ 'status' ][] = [
	'draft',
	'in-review',
	'needs-changes',
	'approved',
	'scheduled',
];
const TITLES = [
	'Introducing Lumen 3.0',
	'Webinar recap',
	'Lumen 3.0 launch FAQ',
	'Customer story: Northwind',
	'Pricing page refresh',
	'Release notes 3.0.1',
];
const OWNERS = [ 'Priya Shah', 'Sam Lee', 'Ana Ruiz', 'Tom Berg' ];

const makeTasks = ( count: number ): Task[] =>
	Array.from( { length: count }, ( _, i ) => ( {
		id: String( i + 1 ),
		title: `${ TITLES[ i % TITLES.length ] }${
			i >= TITLES.length ? ` (${ i + 1 })` : ''
		}`,
		status: STATUSES[ i % STATUSES.length ],
		campaign: i % 2 ? 'Launch week' : 'Evergreen',
		due: `2026-11-${ String( ( i % 28 ) + 1 ).padStart( 2, '0' ) }`,
		words: 400 + ( ( i * 137 ) % 1600 ),
		owner: OWNERS[ i % OWNERS.length ],
		ref: `TSK-${ 100 + i }`,
	} ) );

const columns: DataTableColumn< Task >[] = [
	{
		accessorKey: 'title',
		header: 'Title',
		minWidth: 240,
		cell: ( { row } ) => (
			<a href={ `#task-${ row.original.id }` }>{ row.original.title }</a>
		),
	},
	{
		accessorKey: 'status',
		header: 'Status',
		cell: ( { row } ) => <StatusPill status={ row.original.status } />,
	},
	{ accessorKey: 'campaign', header: 'Campaign', hideable: true },
	{ accessorKey: 'due', header: 'Due', hideable: true },
	{ accessorKey: 'words', header: 'Words', align: 'end', hideable: true },
	{
		accessorKey: 'owner',
		header: 'Owner',
		enableSorting: false,
		hideable: true,
		cell: ( { row } ) => <Avatar name={ row.original.owner } size="sm" />,
	},
	{ accessorKey: 'ref', header: 'ID', mono: true, hideable: true },
];

const data = makeTasks( 6 );

const Selectable = ( args: DataTableProps< Task > ) => {
	const [ selection, setSelection ] = useState< RowSelectionState >(
		args.selection ?? {}
	);
	return (
		<TaskTable
			{ ...args }
			selection={ selection }
			onSelectionChange={ setSelection }
			bulkActions={
				<>
					<Button size="sm">Change status</Button>
					<Button size="sm">Move to…</Button>
				</>
			}
		/>
	);
};

/** DataTable is generic; the stories use it with Task rows. */
const TaskTable = DataTable as ( props: DataTableProps< Task > ) => JSX.Element;

const meta = {
	title: 'Components/DataTable',
	component: TaskTable,
	parameters: {
		...wikiPage( 'data-table' ),
		// Only selectable stories pass onSelectionChange (it switches the checkbox column on).
		actions: { argTypesRegex: '^on(Sorting|ColumnVisibility)Change$' },
	},
	args: {
		caption: 'Tasks',
		columns,
		data,
		getRowId: ( row: Task ) => row.id,
	},
} satisfies Meta< typeof TaskTable >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (data-table.md "States").
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-table__row:nth-child(2) > td' ),
};
export const Focus: Story = {
	parameters: forceFocus( '.eo-table__header .eo-table__sort' ),
};
export const Active: Story = {
	args: { selection: { '2': true, '3': true } },
	render: Selectable,
	parameters: forceActive( '.eo-table__header:nth-child(2) .eo-table__sort' ),
};
export const Disabled: Story = {
	args: {
		getRowDisabledReason: ( row: Task ) =>
			row.status === 'scheduled'
				? 'Scheduled tasks can’t be moved. Unschedule it first.'
				: undefined,
	},
	render: Selectable,
};
export const Loading: Story = { args: { data: [], busy: true } };
export const Error: Story = {
	args: {
		error: (
			<Banner
				kind="error"
				actions={ <Button size="sm">Try again</Button> }
			>
				Couldn&apos;t load tasks. Check your connection and try again.
			</Banner>
		),
	},
};
export const Empty: Story = {
	args: {
		data: [],
		empty: (
			<EmptyState
				kind="filtered"
				message="No tasks match these filters."
				onClearFilters={ () => {} }
			/>
		),
	},
};

// Variants
export const Flush: Story = {
	render: ( args ) => (
		<Card padding="none" title="Recent tasks">
			<TaskTable { ...args } />
		</Card>
	),
};
export const VariantSelectable: Story = { render: Selectable };
export const Hierarchical: Story = {
	args: {
		data: [
			{
				...data[ 0 ],
				title: 'Q4 Product launch',
				subRows: [
					{ ...data[ 1 ], id: '1a', title: 'EMEA launch' },
					{ ...data[ 2 ], id: '1b', title: 'Launch week' },
				],
			},
			...data.slice( 3 ),
		],
		getSubRows: ( row: Task ) => row.subRows,
	},
};
/** One density only: 56px rows. */
export const Density: Story = { args: { density: 'compact' } };
export const Sorted: Story = {
	args: { sorting: [ { id: 'due', desc: true } ] },
};
/** 2,000 rows, virtualised (TC-DS-007c). */
export const Virtualised: Story = { args: { data: makeTasks( 2000 ) } };
