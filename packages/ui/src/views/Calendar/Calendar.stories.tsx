import { useEffect, useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react';
import { SegmentedControl, useToast } from '@editorialorbit/ui';
import { Calendar } from './Calendar';
import type { CalendarProps } from './Calendar';
import { CalendarChip } from './CalendarChip';
import type { CalendarEvent } from './CalendarChip';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

// November 2026; the visual tests fix the clock on 9 Nov 2026 (today). Events with a
// time sit in their hour in the week view; the rest are in its "All day" row.
const EVENTS: CalendarEvent[] = [
	{
		id: '1',
		date: '2026-11-05',
		title: 'Webinar recap',
		status: 'published',
	},
	{
		id: '2',
		date: '2026-11-09T11:00',
		title: 'Customer webinar: content ops',
		status: 'approved',
		campaignColor: 'violet',
	},
	{
		id: '3',
		date: '2026-11-10T09:00',
		title: 'Introducing Lumen 3.0',
		status: 'in-review',
		campaignColor: 'violet',
	},
	{
		id: '4',
		date: '2026-11-10',
		title: 'Lumen 3.0 launch FAQ',
		status: 'draft',
	},
	{
		id: '5',
		date: '2026-11-10',
		title: 'Press release',
		status: 'needs-changes',
		flag: 'overdue',
	},
	{
		id: '6',
		date: '2026-11-10T14:30',
		title: 'Release notes 3.0',
		status: 'scheduled',
	},
	{
		id: '7',
		date: '2026-11-10',
		title: 'Partner email',
		status: 'draft',
	},
	{
		id: '8',
		date: '2026-11-12T09:00',
		title: 'Partner newsletter',
		status: 'scheduled',
	},
	{
		id: '9',
		date: '2026-11-18',
		title: 'Customer story: Northwind',
		status: 'draft',
		campaignColor: 'green',
	},
	{
		id: '10',
		date: '2026-11-24',
		title: 'Pricing page refresh',
		status: 'in-review',
	},
];

const resolveLater = () =>
	new Promise< void >( ( resolve ) => setTimeout( resolve, 400 ) );

const Stateful = ( args: CalendarProps ) => {
	const [ date, setDate ] = useState( args.date ?? '2026-11-09' );
	return <Calendar { ...args } date={ date } onDateChange={ setDate } />;
};

/** The Planning screen's Month ↔ Week control in the toolbar's `actions`. */
const WithRange = ( args: CalendarProps ) => {
	const [ view, setView ] = useState< CalendarProps[ 'view' ] >( args.view );
	return (
		<Stateful
			{ ...args }
			view={ view }
			actions={
				<SegmentedControl
					label="Range"
					size="sm"
					value={ view ?? 'month' }
					onChange={ ( value ) =>
						setView( value as CalendarProps[ 'view' ] )
					}
					options={ [
						{ value: 'month', label: 'Month' },
						{ value: 'week', label: 'Week' },
					] }
				/>
			}
		/>
	);
};

/** Shows the toast a refused drop leaves behind. */
const ErrorToast = () => {
	const toast = useToast();
	useEffect( () => {
		toast.show( {
			variant: 'error',
			message: 'Needs approval before publishing',
		} );
	}, [ toast ] );
	return null;
};

const meta = {
	title: 'Views/Calendar',
	component: Calendar,
	parameters: wikiPage( 'calendar' ),
	args: {
		date: '2026-11-09',
		events: EVENTS,
		onMove: resolveLater,
		onCreate: () => {},
		moveMenu: () => [
			{
				group: 'Status',
				items: [
					{ label: 'In review', onSelect: () => {} },
					{ label: 'Approved', onSelect: () => {} },
				],
			},
		],
	},
	render: Stateful,
} satisfies Meta< typeof Calendar >;

export default meta;
type Story = StoryObj< typeof meta >;

const wait = ( ms: number ) =>
	new Promise( ( resolve ) => setTimeout( resolve, ms ) );

/** Presses a key the way a keyboard does (`code` is what dnd kit reads). */
const press = ( target: EventTarget, key: string, code = key ) =>
	target.dispatchEvent(
		new KeyboardEvent( 'keydown', { key, code, bubbles: true } )
	);

// States (calendar.md "States").
export const Default: Story = {};

export const Hover: Story = {
	parameters: forceHover(
		'.eo-calendar__cell[data-date="2026-11-12"], .eo-calendar__cell[data-date="2026-11-12"] .eo-calendar__chip'
	),
};

export const Focus: Story = {
	parameters: forceFocus( '.eo-calendar__cell[data-date="2026-11-11"]' ),
};

/** A chip picked up with the keyboard (`Space`) and moved one day (`→`). */
export const Active: Story = {
	play: async ( { canvasElement } ) => {
		const chip = canvasElement.querySelector< HTMLElement >(
			'[data-event-chip="8"]'
		);
		if ( ! chip ) {
			return;
		}
		chip.focus();
		press( chip, ' ', 'Space' );
		await wait( 50 );
		press( chip.ownerDocument, 'ArrowRight' );
		await wait( 50 );
	},
};

/** Days outside `min`/`max` are greyed; a chip people can't move has no ⋯. */
export const Disabled: Story = {
	args: {
		min: '2026-11-04',
		max: '2026-11-27',
		events: EVENTS.map( ( event ) =>
			event.id === '8' ? { ...event, movable: false } : event
		),
	},
};

export const Loading: Story = { args: { events: [], busy: true } };

/** A refused drop: the chip is back in place and the toast says why. */
export const Error: Story = {
	render: ( args ) => (
		<>
			<Stateful { ...args } />
			<ErrorToast />
		</>
	),
	args: {
		onMove: () =>
			Promise.reject(
				new globalThis.Error( 'Needs approval before publishing' )
			),
	},
};

export const Empty: Story = { args: { events: [] } };

// Variants (calendar.md "Variants and sizes").
export const Month: Story = {};

export const Week: Story = {
	args: { view: 'week' },
	render: ( args ) => <WithRange { ...args } />,
};

/** Month: exactly `dayLimit` (4) tasks on a day all show; a 5th turns into "+N more". */
export const FourADay: Story = {
	args: {
		events: [ 'a', 'b', 'c', 'd' ].map( ( id, index ) => ( {
			id,
			date: '2026-11-18',
			title: `Task ${ index + 1 }`,
			status: 'draft',
		} ) ),
	},
};

/** The list by day; also what the grid becomes under 600px. */
export const Agenda: Story = { args: { view: 'agenda' } };

/** The "No date" tray beside the grid: drag from it, or back onto it. */
export const Tray: Story = {
	args: {
		tray: {
			label: 'No date',
			events: [
				{
					id: 't1',
					date: '',
					title: 'Brand guidelines',
					status: 'draft',
				},
				{
					id: 't2',
					date: '',
					title: 'Holiday campaign ideas',
					status: 'draft',
				},
			],
		},
	},
};

/** Chip `density="dot"`: the network calendar's site rows. */
export const Density: Story = {
	args: {
		renderChip: ( event ) => <CalendarChip event={ event } density="dot" />,
	},
};
