/**
 * Calendar: month and week grid, roving focus, keyboard move and "Move to…".
 *
 * @covers TC-DS-009 One cell has tabindex 0; → ↓ Page Down T move to the next day, next
 *        week, same day next month and today; role="grid" with column headers
 * @covers TC-DS-009d `M` on a chip opens "Move to…" with date, status and campaign
 *        options; picking a date calls onMove like a drag
 * @covers TC-DS-003e (unit part) In RTL, → moves to the visually next day
 * @covers TC-PLAN-001b, TC-PLAN-001c (unit part) 4 tasks all show; 5 show 3 and "+2 more"
 * @covers TC-PLAN-002 (unit part) Week: timed tasks in their hour, others in "All day"
 * @covers TC-PLAN-002b (unit part) Instants placed on the site's clock across DST
 */
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { OrbitRoot } from '../../provider/OrbitRoot';
import { createIntlDateAdapter } from '../../provider/dateAdapter';
import { Calendar, eventTime, weekHours } from './Calendar';
import type { CalendarProps } from './Calendar';
import type { CalendarEvent } from './CalendarChip';

const adapter = {
	...createIntlDateAdapter( {
		timeZone: 'Europe/London',
		locale: 'en-GB',
		weekStartsOn: 1,
	} ),
	today: () => '2026-11-09',
};

const EVENTS: CalendarEvent[] = [
	{
		id: '1',
		date: '2026-11-10',
		title: 'Introducing Lumen 3.0',
		status: 'in-review',
	},
	{ id: '2', date: '2026-11-10', title: 'Launch FAQ', status: 'draft' },
	{ id: '3', date: '2026-11-10', title: 'Press release', status: 'draft' },
	{ id: '4', date: '2026-11-10', title: 'Webinar recap', status: 'approved' },
	{
		id: '5',
		date: '2026-11-12',
		title: 'Partner newsletter',
		status: 'scheduled',
	},
];

function renderCalendar(
	props: Partial< CalendarProps > = {},
	{ dir }: { dir?: 'ltr' | 'rtl' } = {}
) {
	const announce = jest.fn();
	function Harness() {
		const [ date, setDate ] = useState( '2026-11-09' );
		return (
			<Calendar
				events={ EVENTS }
				date={ date }
				onDateChange={ setDate }
				{ ...props }
			/>
		);
	}
	const result = render(
		<OrbitRoot
			announce={ announce }
			dateAdapter={ adapter }
			strict
			dir={ dir }
		>
			<Harness />
		</OrbitRoot>
	);
	return { ...result, announce };
}

const activeElement = () =>
	screen.getByRole( 'grid' ).ownerDocument
		.activeElement as HTMLElement | null;
/**
 * A day cell by the date summary its name starts with: the cell is named by its content
 * (the hidden summary, then its tasks), so the rest of the name is the chips.
 *
 * @param summary The cell's summary, e.g. "Tuesday 10 November, 4 tasks".
 */
const cellNamed =
	( summary: string ) =>
	( name: string ): boolean =>
		name.startsWith( summary ) &&
		! /^[,\d]/.test( name.slice( summary.length ) );
const focusedDate = () =>
	( activeElement() as HTMLElement | null )?.getAttribute( 'data-date' );
const rovingCells = () =>
	screen
		.getAllByRole( 'gridcell' )
		.filter( ( cell ) => cell.getAttribute( 'tabindex' ) === '0' );

describe( 'Calendar', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'moves through the month grid with one tab stop (TC-DS-009)', async () => {
		const user = userEvent.setup();
		renderCalendar();
		const grid = screen.getByRole( 'grid', { name: 'November 2026' } );
		expect( within( grid ).getAllByRole( 'columnheader' ) ).toHaveLength(
			7
		);
		expect( within( grid ).getAllByRole( 'gridcell' ) ).toHaveLength( 42 );
		expect( rovingCells() ).toHaveLength( 1 );

		// Tab past Today, ‹ and › into the grid: today has the tab stop.
		await user.tab();
		await user.tab();
		await user.tab();
		await user.tab();
		expect( focusedDate() ).toBe( '2026-11-09' );
		expect( activeElement() ).toHaveAttribute( 'aria-current', 'date' );

		await user.keyboard( '{ArrowRight}' );
		expect( focusedDate() ).toBe( '2026-11-10' );
		// Named by its content, date first (WCAG 2.5.3): no aria-label.
		expect( activeElement() ).not.toHaveAttribute( 'aria-label' );
		expect( activeElement()?.textContent ).toMatch(
			/^Tuesday 10 November, 4 tasks/
		);
		expect( rovingCells() ).toHaveLength( 1 );

		await user.keyboard( '{ArrowDown}' );
		expect( focusedDate() ).toBe( '2026-11-17' );
		expect( rovingCells() ).toHaveLength( 1 );

		await user.keyboard( '{PageDown}' );
		expect( focusedDate() ).toBe( '2026-12-17' );
		expect(
			screen.getByRole( 'grid', { name: 'December 2026' } )
		).toBeInTheDocument();
		expect( rovingCells() ).toHaveLength( 1 );

		await user.keyboard( 't' );
		expect( focusedDate() ).toBe( '2026-11-09' );
		expect(
			screen.getByRole( 'grid', { name: 'November 2026' } )
		).toBeInTheDocument();
		expect( rovingCells() ).toHaveLength( 1 );

		await user.keyboard( '{Home}' );
		expect( focusedDate() ).toBe( '2026-11-09' );
		await user.keyboard( '{End}' );
		expect( focusedDate() ).toBe( '2026-11-15' );
	} );

	it( 'mirrors left and right in RTL (TC-DS-003e)', async () => {
		const user = userEvent.setup();
		renderCalendar( {}, { dir: 'rtl' } );
		act( () => rovingCells()[ 0 ].focus() );
		await user.keyboard( '{ArrowRight}' );
		expect( focusedDate() ).toBe( '2026-11-08' );
	} );

	it( 'shows all 4 tasks of a day with no "+N more" (TC-PLAN-001c)', () => {
		renderCalendar();
		const day = screen.getByRole( 'gridcell', {
			name: cellNamed( 'Tuesday 10 November, 4 tasks' ),
		} );
		expect(
			within( day ).getAllByRole( 'button', {
				name: /Lumen|FAQ|Press|Webinar/,
			} )
		).toHaveLength( 4 );
		expect( within( day ).queryByText( /more$/ ) ).toBeNull();
	} );

	it( 'shows 3 chips and "+N more" past 4 tasks (TC-PLAN-001b)', async () => {
		const user = userEvent.setup();
		renderCalendar( {
			events: [
				...EVENTS,
				{
					id: '6',
					date: '2026-11-10',
					title: 'Extra',
					status: 'draft',
				},
			],
		} );
		const day = screen.getByRole( 'gridcell', {
			name: cellNamed( 'Tuesday 10 November, 5 tasks' ),
		} );
		expect(
			within( day ).getAllByRole( 'button', {
				name: /Lumen|FAQ|Press|Webinar|Extra/,
			} )
		).toHaveLength( 3 );
		await user.click( within( day ).getByText( '+2 more' ) );
		await flush();
		const dialog = screen.getByRole( 'dialog', {
			name: 'Tuesday 10 November, 5 tasks',
		} );
		expect(
			within( dialog ).getByRole( 'button', { name: /Extra/ } )
		).toBeInTheDocument();
	} );

	it( 'takes another limit through dayLimit', () => {
		renderCalendar( { dayLimit: 3 } );
		const day = screen.getByRole( 'gridcell', {
			name: cellNamed( 'Tuesday 10 November, 4 tasks' ),
		} );
		expect(
			within( day ).getAllByRole( 'button', {
				name: /Lumen|FAQ|Press|Webinar/,
			} )
		).toHaveLength( 2 );
		expect( within( day ).getByText( '+2 more' ) ).toBeInTheDocument();
	} );

	it( 'steps into a day’s chips with Tab and quick creates with Enter', async () => {
		const user = userEvent.setup();
		const onCreate = jest.fn();
		renderCalendar( { onCreate } );
		const empty = screen.getByRole( 'gridcell', {
			name: cellNamed( 'Wednesday 11 November' ),
		} );
		act( () => empty.focus() );
		await user.keyboard( '{Enter}' );
		expect( onCreate ).toHaveBeenCalledWith( '2026-11-11' );

		const busy = screen.getByRole( 'gridcell', {
			name: cellNamed( 'Thursday 12 November, 1 task' ),
		} );
		act( () => busy.focus() );
		await user.keyboard( '{Tab}' );
		expect( activeElement() ).toHaveAccessibleName(
			'Add task on Thursday 12 November'
		);
		await user.keyboard( '{Tab}' );
		expect( activeElement() ).toHaveAttribute( 'data-event-chip', '5' );
		await user.keyboard( '{Shift>}{Tab}{/Shift}' );
		await user.keyboard( '{Shift>}{Tab}{/Shift}' );
		expect( activeElement() ).toBe( busy );
	} );

	it( 'picks up a chip with Space, moves it with arrows and drops it', async () => {
		const user = userEvent.setup();
		const onMove = jest.fn( () => Promise.resolve() );
		const { announce } = renderCalendar( { onMove } );
		const chip = document.querySelector< HTMLElement >(
			'[data-event-chip="5"]'
		)!;
		act( () => chip.focus() );
		await user.keyboard( ' ' );
		await flush();
		expect( announce ).toHaveBeenLastCalledWith(
			'Picked up Partner newsletter. Thursday 12 November.'
		);
		await user.keyboard( '{ArrowRight}' );
		expect( announce ).toHaveBeenLastCalledWith(
			'Over Friday 13 November'
		);
		expect(
			screen.getByRole( 'gridcell', {
				name: cellNamed( 'Friday 13 November' ),
			} )
		).toHaveClass( 'eo-calendar__cell--target' );
		await user.keyboard( '{ArrowDown}' );
		expect( announce ).toHaveBeenLastCalledWith(
			'Over Friday 20 November'
		);
		await user.keyboard( ' ' );
		await flush();
		expect( onMove ).toHaveBeenCalledTimes( 1 );
		expect( onMove ).toHaveBeenCalledWith( '5', '2026-11-20' );
		expect( announce ).toHaveBeenCalledWith(
			'Moved to Friday 20 November'
		);
		const day = screen.getByRole( 'gridcell', {
			name: cellNamed( 'Friday 20 November, 1 task' ),
		} );
		expect( within( day ).getByText( 'Partner newsletter' ) ).toBeVisible();
	} );

	it( 'puts a chip back with Esc', async () => {
		const user = userEvent.setup();
		const onMove = jest.fn( () => Promise.resolve() );
		const { announce } = renderCalendar( { onMove } );
		const chip = document.querySelector< HTMLElement >(
			'[data-event-chip="5"]'
		)!;
		act( () => chip.focus() );
		await user.keyboard( ' ' );
		await flush();
		await user.keyboard( '{ArrowRight}' );
		await user.keyboard( '{Escape}' );
		await flush();
		expect( onMove ).not.toHaveBeenCalled();
		expect( announce ).toHaveBeenLastCalledWith( 'Move cancelled.' );
		expect(
			screen.getByRole( 'gridcell', {
				name: cellNamed( 'Thursday 12 November, 1 task' ),
			} )
		).toBeInTheDocument();
	} );

	it( 'opens "Move to…" with M and moves by a date step (TC-DS-009d)', async () => {
		const user = userEvent.setup();
		const onMove = jest.fn( () => Promise.resolve() );
		const onStatus = jest.fn();
		renderCalendar( {
			onMove,
			moveMenu: () => [
				{
					group: 'Status',
					items: [ { label: 'Approved', onSelect: onStatus } ],
				},
				{
					group: 'Campaign',
					items: [ { label: 'Launch week', onSelect: jest.fn() } ],
				},
			],
		} );
		const chip = document.querySelector< HTMLElement >(
			'[data-event-chip="5"]'
		)!;
		act( () => chip.focus() );
		await user.keyboard( 'm' );
		await flush();
		const menu = screen.getByRole( 'menu', { name: 'Move to…' } );
		expect(
			within( menu ).getByRole( 'group', { name: 'Date' } )
		).toBeInTheDocument();
		expect(
			within( menu ).getByRole( 'group', { name: 'Status' } )
		).toBeInTheDocument();
		expect(
			within( menu ).getByRole( 'group', { name: 'Campaign' } )
		).toBeInTheDocument();
		await user.click(
			within( menu ).getByRole( 'menuitem', { name: /Next day/ } )
		);
		await flush();
		expect( onMove ).toHaveBeenCalledWith( '5', '2026-11-13' );
		expect( onStatus ).not.toHaveBeenCalled();
	} );

	it( 'snaps a refused move back and shows the reason', async () => {
		const user = userEvent.setup();
		const onMove = jest.fn( () =>
			Promise.reject( new Error( 'Needs approval before publishing' ) )
		);
		const { announce } = renderCalendar( { onMove } );
		const chip = document.querySelector< HTMLElement >(
			'[data-event-chip="5"]'
		)!;
		act( () => chip.focus() );
		await user.keyboard( ' ' );
		await flush();
		await user.keyboard( '{ArrowRight}' );
		await user.keyboard( ' ' );
		await flush();
		expect( onMove ).toHaveBeenCalledWith( '5', '2026-11-13' );
		expect(
			screen.getByRole( 'gridcell', {
				name: cellNamed( 'Thursday 12 November, 1 task' ),
			} )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Needs approval before publishing' )
		).toBeInTheDocument();
		expect( announce ).toHaveBeenCalledWith(
			'Needs approval before publishing',
			'assertive'
		);
	} );

	it( 'shows a week and its empty sentence', () => {
		renderCalendar( { view: 'week', events: [] } );
		expect( screen.getAllByRole( 'gridcell' ) ).toHaveLength( 7 );
		expect(
			screen.getByRole( 'grid', { name: /^9\s–\s15 November 2026$/ } )
		).toBeInTheDocument();
		expect( screen.getByText( 'No tasks this week.' ) ).toBeInTheDocument();
	} );

	it( 'puts timed tasks in their hour and the rest in "All day" (TC-PLAN-002)', () => {
		renderCalendar( {
			view: 'week',
			events: [
				{
					id: 't1',
					date: '2026-11-10T09:00',
					title: 'Morning post',
					status: 'draft',
				},
				{
					id: 't2',
					date: '2026-11-11',
					title: 'All-day post',
					status: 'draft',
				},
				{
					id: 't3',
					// 14:30 UTC is 14:30 in London in November.
					date: '2026-11-12T14:30:00Z',
					title: 'Afternoon post',
					status: 'draft',
				},
				{
					id: 't4',
					date: '2026-11-13',
					time: '06:15',
					title: 'Early post',
					status: 'draft',
				},
			],
		} );
		const tuesday = screen.getByRole( 'gridcell', {
			name: /^Tuesday 10 November/,
		} );
		const nine = within( tuesday ).getByRole( 'group', { name: '9:00' } );
		expect( nine.closest( '[data-hour]' ) ).toHaveAttribute(
			'data-hour',
			'9'
		);
		expect(
			within( nine ).getByText( 'Morning post' )
		).toBeInTheDocument();

		const wednesday = screen.getByRole( 'gridcell', {
			name: /^Wednesday 11 November/,
		} );
		expect(
			within(
				within( wednesday ).getByRole( 'group', { name: 'All day' } )
			).getByText( 'All-day post' )
		).toBeInTheDocument();

		const thursday = screen.getByRole( 'gridcell', {
			name: /^Thursday 12 November/,
		} );
		expect(
			within(
				within( thursday ).getByRole( 'group', { name: '14:00' } )
			).getByText( 'Afternoon post' )
		).toBeInTheDocument();

		// The axis widens from 08:00 to fit the 06:15 task.
		const friday = screen.getByRole( 'gridcell', {
			name: /^Friday 13 November/,
		} );
		expect(
			within( friday ).getByRole( 'group', { name: '6:00' } )
		).toBeInTheDocument();
		expect(
			document.querySelector( '.eo-calendar__gutter' )
		).toHaveTextContent( /^All day6:007:008:00/ );
	} );

	it( 'lists the period by day in the agenda view', () => {
		renderCalendar( { view: 'agenda' } );
		expect( screen.queryByRole( 'grid' ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { name: /Tuesday 10 November/ } )
		).toBeInTheDocument();
		expect( screen.getAllByRole( 'listitem' ) ).toHaveLength( 5 );
	} );

	it( 'marks the grid busy with skeleton chips', () => {
		renderCalendar( { busy: true } );
		expect( screen.getByRole( 'grid' ) ).toHaveAttribute(
			'aria-busy',
			'true'
		);
		expect( screen.queryByText( 'No tasks this month.' ) ).toBeNull();
	} );
} );

describe( 'eventTime', () => {
	it( 'reads the site clock, not the browser, across a DST change (TC-PLAN-002b)', () => {
		// 1 Nov 2026 is the US change: 13:00Z is 09:00 EDT on 31 Oct, 08:00 EST on 2 Nov.
		expect(
			eventTime( { date: '2026-10-31T13:00:00Z' }, 'America/New_York' )
		).toBe( '09:00' );
		expect(
			eventTime( { date: '2026-11-02T13:00:00Z' }, 'America/New_York' )
		).toBe( '08:00' );
	} );

	it( 'keeps wall times and treats plain dates and empty times as all day', () => {
		expect( eventTime( { date: '2026-11-10T09:30' }, 'UTC' ) ).toBe(
			'09:30'
		);
		expect( eventTime( { date: '2026-11-10' }, 'UTC' ) ).toBeNull();
		expect(
			eventTime( { date: '2026-11-10T09:30', time: '' }, 'UTC' )
		).toBeNull();
	} );

	it( 'shows 08:00 to 17:00, widened to fit', () => {
		expect( weekHours( [] ) ).toEqual( [
			8, 9, 10, 11, 12, 13, 14, 15, 16, 17,
		] );
		expect( weekHours( [ '06:15', null, '20:00' ] ) ).toHaveLength( 15 );
	} );
} );
