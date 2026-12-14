import type { Meta, StoryObj } from '@storybook/react';
import { useState } from 'react';
import { FilterBar } from './FilterBar';
import type { FilterDef, FilterValue } from './FilterBar';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

const people = [
	{ value: '42', label: 'Priya Raman', avatarId: 42 },
	{ value: '12', label: 'Daniel Okafor', avatarId: 12 },
	{ value: '7', label: 'Maya Chen', avatarId: 7 },
];

const filters: FilterDef[] = [
	{
		id: 'status',
		label: 'Status',
		type: 'multiple',
		group: 'Status',
		options: [
			{ value: 'draft', label: 'Draft' },
			{ value: 'in-review', label: 'In review' },
			{ value: 'needs-changes', label: 'Needs changes' },
			{ value: 'approved', label: 'Approved' },
			{ value: 'scheduled', label: 'Scheduled' },
			{ value: 'published', label: 'Published' },
		],
	},
	{
		id: 'assignee',
		label: 'Assignee',
		type: 'person',
		group: 'People',
		options: people,
	},
	{
		id: 'campaign',
		label: 'Campaign',
		type: 'single',
		group: 'Campaign',
		options: [
			{ value: '3', label: 'Launch week' },
			{ value: '4', label: 'Webinar: Content ops' },
		],
	},
	{ id: 'due', label: 'Due', type: 'date-range', group: 'Dates' },
	{ id: 'overdue', label: 'Overdue only', type: 'boolean', group: 'Dates' },
	{
		id: 'words',
		label: 'Word count',
		type: 'number-range',
		group: 'Content',
	},
];

const active: Record< string, FilterValue > = {
	status: [ 'in-review' ],
	campaign: '3',
};

const openFirstChip = async ( {
	canvasElement,
}: {
	canvasElement: HTMLElement;
} ) => {
	canvasElement
		.querySelector< HTMLButtonElement >( '.eo-filter-chip__button' )
		?.click();
	await new Promise( ( done ) => setTimeout( done, 100 ) );
};

const meta = {
	title: 'Components/FilterBar',
	component: FilterBar,
	parameters: wikiPage( 'filter-bar' ),
	args: {
		filters,
		value: active,
		onChange: () => {},
		onSearchChange: () => {},
		searchPlaceholder: 'Search tasks',
		'aria-label': 'Filter tasks',
	},
	render: function Render( args ) {
		const [ value, setValue ] = useState( args.value );
		return (
			<div style={ { minHeight: 'calc(var(--eo-space-16) * 5)' } }>
				<FilterBar { ...args } value={ value } onChange={ setValue } />
			</div>
		);
	},
} satisfies Meta< typeof FilterBar >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (filter-bar.md "States").
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-filter-chip' ),
};
export const Focus: Story = {
	parameters: forceFocus( '.eo-filter-chip__button' ),
};
export const Active: Story = { args: { panel: true }, play: openFirstChip };
/** A filter whose module is off isn't rendered: Campaign is missing here. */
export const Disabled: Story = {
	args: {
		filters: filters.filter( ( filter ) => filter.id !== 'campaign' ),
		value: { status: [ 'in-review' ] },
	},
};
export const Loading: Story = {
	args: {
		value: { assignee: [ '42' ] },
		filters: [
			{
				...filters[ 1 ],
				options: undefined,
				loadOptions: () => new Promise( () => {} ),
				formatValue: () => 'Priya Raman',
			},
		],
	},
	play: async ( context ) => {
		await openFirstChip( context );
		context.canvasElement.ownerDocument
			.querySelector< HTMLInputElement >(
				'.eo-portal .eo-combobox__input'
			)
			?.click();
		await new Promise( ( done ) => setTimeout( done, 100 ) );
	},
};
export const Error: Story = {
	args: {
		value: { campaign: '3' },
		filters: [
			{
				...filters[ 2 ],
				options: undefined,
				loadOptions: () =>
					Promise.reject( new globalThis.Error( 'offline' ) ),
				formatValue: () => 'Launch week',
			},
		],
	},
	play: async ( context ) => {
		await openFirstChip( context );
		context.canvasElement.ownerDocument
			.querySelector< HTMLInputElement >(
				'.eo-portal .eo-combobox__input'
			)
			?.click();
		await new Promise( ( done ) => setTimeout( done, 400 ) );
	},
};
export const Empty: Story = { args: { value: {} } };

// Variants
export const Bar: Story = {
	args: {
		variant: 'bar',
		panel: true,
		value: {
			...active,
			assignee: [ '42', '7' ],
			due: { from: '2026-11-01', to: '2026-11-09' },
			overdue: true,
		},
	},
};
export const Compact: Story = { args: { variant: 'compact' } };
/** `bar` + `FilterPanel`: every filter grouped in the Filters panel. */
export const VariantFilterPanel: Story = {
	args: { panel: true },
	play: async ( { canvasElement } ) => {
		canvasElement
			.querySelector< HTMLButtonElement >(
				'.eo-filter-bar__panel-trigger'
			)
			?.click();
		await new Promise( ( done ) => setTimeout( done, 300 ) );
	},
};
