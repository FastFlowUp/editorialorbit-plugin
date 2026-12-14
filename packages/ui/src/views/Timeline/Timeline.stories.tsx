import { useEffect, useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react';
import { useToast } from '@editorialorbit/ui';
import { Timeline } from './Timeline';
import type { TimelineProps, TimelineZoom } from './Timeline';
import type { TimelineRowData } from './TimelineBar';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

// November 2026; the visual tests fix the clock on 9 Nov 2026 (today).
const ROWS: TimelineRowData[] = [
	{
		id: 'c1',
		label: 'Q4 Product launch',
		kind: 'campaign',
		start: '2026-10-19',
		end: '2026-12-11',
		color: 'violet',
		health: 'on-track',
		children: [
			{
				id: 'c2',
				label: 'Launch week',
				kind: 'campaign',
				start: '2026-11-09',
				end: '2026-11-15',
				color: 'amber',
				health: 'at-risk',
				children: [
					{
						id: 't1',
						label: 'Introducing Lumen 3.0',
						kind: 'task',
						start: '2026-11-02',
						end: '2026-11-10',
						status: 'in-review',
					},
					{
						id: 'm1',
						label: 'Release notes 3.0',
						kind: 'milestone',
						start: '2026-11-12',
					},
				],
			},
			{
				id: 't2',
				label: 'Lumen 3.0 launch FAQ',
				kind: 'task',
				start: '2026-11-03',
				end: '2026-11-13',
				status: 'draft',
			},
			{
				id: 't3',
				label: 'Launch webinar',
				kind: 'task',
				start: '2026-11-16',
				end: '2026-11-20',
				status: 'approved',
			},
		],
	},
	{
		id: 'c3',
		label: 'Customer stories',
		kind: 'campaign',
		start: '2026-11-02',
		end: '2026-11-27',
		color: 'green',
		health: 'off-track',
		children: [
			{
				id: 't4',
				label: 'Customer story: Northwind',
				kind: 'task',
				start: '2026-11-10',
				end: '2026-11-18',
				status: 'needs-changes',
				flag: 'overdue',
			},
		],
	},
	{
		id: 't5',
		label: 'Pricing page refresh',
		kind: 'task',
		start: '2026-11-23',
		end: '2026-11-30',
		status: 'in-review',
	},
];

const readOnly = ( rows: TimelineRowData[] ): TimelineRowData[] =>
	rows.map( ( row ) => ( {
		...row,
		editable: false,
		children: row.children && readOnly( row.children ),
	} ) );

const resolveLater = () =>
	new Promise< void >( ( resolve ) => setTimeout( resolve, 400 ) );

/** The screen keeps the zoom (`eorb_plan_prefs`); the story keeps it in state. */
const Stateful = ( args: TimelineProps ) => {
	const [ zoom, setZoom ] = useState< TimelineZoom >( args.zoom ?? 'month' );
	return (
		<Timeline
			{ ...args }
			zoom={ zoom }
			onZoomChange={ ( next ) => {
				setZoom( next );
				args.onZoomChange?.( next );
			} }
		/>
	);
};

/** Shows the toast a refused change leaves behind. */
const ErrorToast = () => {
	const toast = useToast();
	useEffect( () => {
		toast.show( {
			variant: 'error',
			message: "Couldn't change the dates. Try again.",
		} );
	}, [ toast ] );
	return null;
};

const meta = {
	title: 'Views/Timeline',
	component: Timeline,
	parameters: wikiPage( 'timeline' ),
	args: {
		label: 'Timeline',
		rows: ROWS,
		onChange: resolveLater,
		onZoomChange: () => {},
		moveMenu: () => [ { label: 'Pick dates…', onSelect: () => {} } ],
	},
	render: Stateful,
} satisfies Meta< typeof Timeline >;

export default meta;
type Story = StoryObj< typeof meta >;

const wait = ( ms: number ) =>
	new Promise( ( resolve ) => setTimeout( resolve, ms ) );

/** Presses a key the way a keyboard does (`code` is what dnd kit reads). */
const press = ( target: EventTarget, key: string, code = key ) =>
	target.dispatchEvent(
		new KeyboardEvent( 'keydown', { key, code, bubbles: true } )
	);

// States (timeline.md "States").
export const Default: Story = {};

/** Hover: handles at both ends and the exact dates above the bar. */
export const Hover: Story = {
	parameters: forceHover( '[data-tl-cell="t3:bar"]' ),
};

export const Focus: Story = {
	parameters: forceFocus( '[data-tl-cell="t2:bar"]' ),
};

/** A bar picked up with the keyboard (`Space`) and moved two days (`→ →`). */
export const Active: Story = {
	play: async ( { canvasElement } ) => {
		const bar = canvasElement.querySelector< HTMLElement >(
			'[data-tl-cell="t3:bar"]'
		);
		if ( ! bar ) {
			return;
		}
		bar.focus();
		press( bar, ' ', 'Space' );
		await wait( 50 );
		press( bar.ownerDocument, 'ArrowRight' );
		await wait( 20 );
		press( bar.ownerDocument, 'ArrowRight' );
		await wait( 50 );
	},
};

/** Rows people can't edit have no handles and no date steps (`aria-readonly`). */
export const Disabled: Story = {
	args: {
		moveMenu: undefined,
		rows: readOnly( ROWS ),
	},
};

export const Loading: Story = { args: { rows: [], busy: true } };

/** A refused change snapped back with a toast; a task outside its campaign shows "!". */
export const Error: Story = {
	render: ( args ) => (
		<>
			<Stateful { ...args } />
			<ErrorToast />
		</>
	),
	args: {
		onChange: () =>
			Promise.reject(
				new globalThis.Error( "Couldn't change the dates. Try again." )
			),
	},
};

export const Empty: Story = { args: { rows: [], onCreate: () => {} } };

// Variants (timeline.md "Variants and sizes").
export const ZoomWeek: Story = { args: { zoom: 'week' } };

export const Month: Story = { args: { zoom: 'month' } };

export const Quarter: Story = { args: { zoom: 'quarter' } };

/** Row kinds: campaign (tint and health), task (status dot), milestone (diamond). */
export const Kind: Story = {
	args: {
		rows: [
			{
				id: 'k1',
				label: 'Holiday campaign',
				kind: 'campaign',
				start: '2026-11-04',
				end: '2026-11-26',
				color: 'rose',
				health: 'at-risk',
			},
			{
				id: 'k2',
				label: 'Gift guide',
				kind: 'task',
				start: '2026-11-09',
				end: '2026-11-17',
				status: 'scheduled',
			},
			{
				id: 'k3',
				label: 'Gift guide goes live',
				kind: 'milestone',
				start: '2026-11-18',
			},
		],
	},
};

/** Campaigns folded to one bar with the number of rows inside. */
export const Collapsed: Story = { args: { expanded: [] } };
