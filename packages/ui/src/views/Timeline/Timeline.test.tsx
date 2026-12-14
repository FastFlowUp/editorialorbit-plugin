/**
 * Timeline: the scale, rows that fold, roving focus, keyboard move and resize, "Change
 * dates…", refused changes and the list under 600px.
 *
 * @covers TC-DS-009f A bar 1–10 Nov focused: Shift + → makes the end 11 Nov, calls
 *        onChange and announces "1 to 11 November"
 * @covers TC-DS-003e (unit part) In RTL, → on a held bar moves it a day earlier on screen's
 *        right-to-left time line (visual direction)
 */
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { OrbitRoot } from '../../provider/OrbitRoot';
import { createIntlDateAdapter } from '../../provider/dateAdapter';
import { Timeline } from './Timeline';
import type { TimelineProps } from './Timeline';
import type { TimelineRowData } from './TimelineBar';
import { periods, rangeWords, snapRange } from './scale';

const adapter = {
	...createIntlDateAdapter( {
		timeZone: 'Europe/London',
		locale: 'en-GB',
		weekStartsOn: 1,
	} ),
	today: () => '2026-11-09',
};

const ROWS: TimelineRowData[] = [
	{
		id: 'c1',
		label: 'Q4 Product launch',
		kind: 'campaign',
		start: '2026-11-02',
		end: '2026-11-27',
		color: 'violet',
		health: 'at-risk',
		children: [
			{
				id: 't1',
				label: 'Lumen 3.0 FAQ',
				kind: 'task',
				start: '2026-11-01',
				end: '2026-11-10',
				status: 'draft',
			},
			{
				id: 'm1',
				label: 'Release notes',
				kind: 'milestone',
				start: '2026-11-12',
			},
		],
	},
	{
		id: 't2',
		label: 'Pricing page',
		kind: 'task',
		start: '2026-11-16',
		end: '2026-11-20',
		status: 'in-review',
		editable: false,
	},
];

function renderTimeline(
	props: Partial< TimelineProps > = {},
	{ dir }: { dir?: 'ltr' | 'rtl' } = {}
) {
	const announce = jest.fn();
	const result = render(
		<OrbitRoot
			announce={ announce }
			dateAdapter={ adapter }
			strict
			dir={ dir }
		>
			<Timeline label="Timeline" rows={ ROWS } { ...props } />
		</OrbitRoot>
	);
	return { ...result, announce };
}

const bar = ( id: string ) =>
	document.querySelector< HTMLElement >( `[data-tl-cell="${ id }:bar"]` )!;
const name = ( id: string ) =>
	document.querySelector< HTMLElement >( `[data-tl-cell="${ id }:label"]` )!;
const tabStops = () =>
	Array.from(
		document.querySelectorAll< HTMLElement >( '[data-tl-cell]' )
	).filter( ( element ) => element.tabIndex === 0 );

describe( 'Timeline scale', () => {
	it( 'snaps windows to whole periods and names ranges in words', () => {
		expect( snapRange( '2026-11-04', '2026-11-20', 'month', 1 ) ).toEqual( {
			start: '2026-11-02',
			end: '2026-11-22',
		} );
		expect( snapRange( '2026-11-04', '2027-01-20', 'quarter', 1 ) ).toEqual(
			{ start: '2026-11-01', end: '2027-01-31' }
		);
		expect(
			periods( '2026-11-01', '2027-01-31', 'quarter', 'en-GB' ).map(
				( period ) => [ period.label, period.days ]
			)
		).toEqual( [
			[ 'Nov 2026', 30 ],
			[ 'Dec', 31 ],
			[ 'Jan 2027', 31 ],
		] );
		const template = '{start} to {end}';
		expect(
			rangeWords( '2026-11-01', '2026-11-11', 'en-GB', template )
		).toBe( '1 to 11 November' );
		expect(
			rangeWords( '2026-10-30', '2026-11-05', 'en-GB', template )
		).toBe( '30 October to 5 November' );
		expect(
			rangeWords( '2026-12-30', '2027-01-05', 'en-GB', template )
		).toBe( '30 December 2026 to 5 January 2027' );
	} );
} );

describe( 'Timeline', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'renders a labelled treegrid with a scale and one tab stop', () => {
		renderTimeline();
		const grid = screen.getByRole( 'treegrid', { name: 'Timeline' } );
		// Month zoom: week columns, plus the name column.
		expect(
			within( grid ).getAllByRole( 'columnheader' ).length
		).toBeGreaterThan( 8 );
		expect( within( grid ).getAllByRole( 'rowheader' ) ).toHaveLength( 4 );
		expect( tabStops() ).toEqual( [ bar( 'c1' ) ] );
		expect( bar( 'c1' ) ).toHaveAccessibleName(
			'Q4 Product launch, 2 to 27 November, At risk'
		);
		expect(
			screen.getByRole( 'row', { name: /Q4 Product launch/ } )
		).toHaveAttribute( 'aria-expanded', 'true' );
		// A child outside its campaign's dates is a warning, not a block.
		expect( bar( 't1' ) ).toHaveAccessibleName(
			"Lumen 3.0 FAQ, 1 to 10 November, Outside its campaign's dates"
		);
		// Read-only rows: no handles, aria-readonly on the cell.
		expect( bar( 't2' ).closest( '[role="gridcell"]' ) ).toHaveAttribute(
			'aria-readonly',
			'true'
		);
	} );

	it( 'names a bar by everything it shows, its flag included, with no aria-label', () => {
		renderTimeline( {
			rows: [ { ...ROWS[ 1 ], flag: 'overdue' } ],
		} );
		const pricing = bar( 't2' );
		// WCAG 2.5.3: named from its content (a hidden summary), so the name always
		// holds the visible title and flag word.
		expect( pricing ).not.toHaveAttribute( 'aria-label' );
		expect( pricing ).toHaveAccessibleName(
			expect.stringMatching( /^Pricing page, .*Overdue/ )
		);
	} );

	it( 'tints any bar with a colour: campaigns, tasks and milestones (R207)', () => {
		renderTimeline( {
			rows: [
				{
					...ROWS[ 0 ],
					children: [
						{ ...ROWS[ 0 ].children![ 0 ], color: 'sky' },
						{ ...ROWS[ 0 ].children![ 1 ], color: '#123456' },
					],
				},
				ROWS[ 1 ],
			],
		} );
		expect( bar( 'c1' ) ).toHaveClass( 'eo-timeline__bar--tinted' );
		expect( bar( 't1' ) ).toHaveClass( 'eo-timeline__bar--tinted' );
		expect(
			bar( 't1' ).style.getPropertyValue( '--eo-timeline-tint' )
		).toBe( 'var(--eo-color-campaign-sky)' );
		expect(
			bar( 'm1' ).style.getPropertyValue( '--eo-timeline-tint' )
		).toBe( '#123456' );
		expect( bar( 't2' ) ).not.toHaveClass( 'eo-timeline__bar--tinted' );
	} );

	it( 'moves between rows and cells, folds with ← and → and opens with Enter', async () => {
		const user = userEvent.setup();
		const onOpen = jest.fn();
		renderTimeline( { onOpen } );
		// Past Today, ‹ and ›.
		await user.tab();
		await user.tab();
		await user.tab();
		await user.tab();
		expect( bar( 'c1' ) ).toHaveFocus();
		await user.keyboard( '{ArrowDown}' );
		expect( bar( 't1' ) ).toHaveFocus();
		await user.keyboard( '{ArrowUp}{Home}' );
		expect( name( 'c1' ) ).toHaveFocus();
		await user.keyboard( '{ArrowLeft}' );
		expect(
			screen.getByRole( 'row', { name: /Q4 Product launch/ } )
		).toHaveAttribute( 'aria-expanded', 'false' );
		expect( document.querySelector( '[data-row-id="t1"]' ) ).toBeNull();
		expect( bar( 'c1' ) ).toHaveAccessibleName(
			'Q4 Product launch, 2 to 27 November, At risk, 2 tasks'
		);
		await user.keyboard( '{ArrowRight}' );
		expect( bar( 't1' ) ).not.toBeNull();
		await user.keyboard( '{ArrowRight}' );
		expect( bar( 'c1' ) ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		expect( onOpen ).toHaveBeenCalledWith(
			expect.objectContaining( { id: 'c1' } )
		);
		expect( tabStops() ).toHaveLength( 1 );
	} );

	it( 'changes the end date with Shift + → (TC-DS-009f)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn( () => Promise.resolve() );
		const { announce } = renderTimeline( { onChange } );
		act( () => bar( 't1' ).focus() );
		await user.keyboard( '{Shift>}{ArrowRight}{/Shift}' );
		await flush();
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		expect( onChange ).toHaveBeenCalledWith( 't1', {
			start: '2026-11-01',
			end: '2026-11-11',
		} );
		expect( announce ).toHaveBeenCalledWith(
			'Dates changed to 1 to 11 November'
		);
		expect( bar( 't1' ) ).toHaveAccessibleName(
			expect.stringContaining( '1 to 11 November' )
		);
	} );

	it( 'picks up, moves a day, a week and drops with the keyboard', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn( () => Promise.resolve() );
		const { announce } = renderTimeline( { onChange } );
		act( () => bar( 't1' ).focus() );
		await user.keyboard( ' ' );
		await flush();
		expect( announce ).toHaveBeenLastCalledWith(
			'Picked up Lumen 3.0 FAQ. 1 to 10 November.'
		);
		await user.keyboard( '{ArrowRight}' );
		expect( announce ).toHaveBeenLastCalledWith( '2 to 11 November' );
		await user.keyboard( '{Shift>}{ArrowRight}{/Shift}' );
		expect( announce ).toHaveBeenLastCalledWith( '9 to 18 November' );
		// A ghost marks the old dates while the bar is held.
		expect(
			document.querySelector( '.eo-timeline__ghost' )
		).not.toBeNull();
		await user.keyboard( ' ' );
		await flush();
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		expect( onChange ).toHaveBeenCalledWith( 't1', {
			start: '2026-11-09',
			end: '2026-11-18',
		} );
		expect( announce ).toHaveBeenCalledWith( 'Moved to 9 to 18 November' );
		expect( bar( 't1' ) ).toHaveFocus();
	} );

	it( 'resizes the end with Alt + → while held, and Esc cancels', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn( () => Promise.resolve() );
		const { announce } = renderTimeline( { onChange } );
		act( () => bar( 'c1' ).focus() );
		await user.keyboard( ' ' );
		await flush();
		await user.keyboard( '{Alt>}{ArrowRight}{/Alt}' );
		expect( announce ).toHaveBeenLastCalledWith( '2 to 28 November' );
		await user.keyboard( '{Escape}' );
		await flush();
		expect( announce ).toHaveBeenLastCalledWith( 'Move cancelled.' );
		expect( onChange ).not.toHaveBeenCalled();
		expect( bar( 'c1' ) ).toHaveAccessibleName(
			expect.stringContaining( '2 to 27 November' )
		);

		await user.keyboard( ' ' );
		await flush();
		await user.keyboard( '{Alt>}{ArrowRight}{/Alt}' );
		await user.keyboard( ' ' );
		await flush();
		expect( onChange ).toHaveBeenCalledWith( 'c1', {
			start: '2026-11-02',
			end: '2026-11-28',
		} );
		expect( announce ).toHaveBeenCalledWith(
			'Dates changed to 2 to 28 November'
		);
	} );

	it( 'follows the visual direction in RTL (TC-DS-003e)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn( () => Promise.resolve() );
		renderTimeline( { onChange }, { dir: 'rtl' } );
		act( () => bar( 't1' ).focus() );
		await user.keyboard( ' ' );
		await flush();
		// → points back in time on a right-to-left time line.
		await user.keyboard( '{ArrowRight}' );
		await user.keyboard( ' ' );
		await flush();
		expect( onChange ).toHaveBeenCalledWith( 't1', {
			start: '2026-10-31',
			end: '2026-11-09',
		} );
	} );

	it( 'puts a refused change back and shows why', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn( () =>
			Promise.reject(
				new Error( "Couldn't change the dates. Try again." )
			)
		);
		renderTimeline( { onChange } );
		act( () => bar( 't1' ).focus() );
		await user.keyboard( '{Shift>}{ArrowRight}{/Shift}' );
		await flush();
		expect(
			await screen.findByText( "Couldn't change the dates. Try again." )
		).toBeInTheDocument();
		expect( bar( 't1' ) ).toHaveAccessibleName(
			expect.stringContaining( '1 to 10 November' )
		);
	} );

	it( 'opens "Change dates…" with M and moves from it', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn( () => Promise.resolve() );
		renderTimeline( {
			onChange,
			moveMenu: () => [ { label: 'Pick dates…', onSelect: () => {} } ],
		} );
		act( () => bar( 't1' ).focus() );
		await user.keyboard( 'm' );
		await flush();
		const menu = await screen.findByRole( 'menu' );
		expect(
			within( menu ).getByRole( 'menuitem', { name: /Pick dates/ } )
		).toBeInTheDocument();
		const items = within( menu ).getAllByRole( 'menuitem', {
			name: /Next day/,
		} );
		// Date group first, then the end date group.
		await user.click( items[ 0 ] );
		await flush();
		expect( onChange ).toHaveBeenCalledWith( 't1', {
			start: '2026-11-02',
			end: '2026-11-11',
		} );
	} );

	it( 'shows the empty state with New campaign, and skeleton rows while busy', async () => {
		const user = userEvent.setup();
		const onCreate = jest.fn();
		const { rerender } = renderTimeline( { rows: [], onCreate } );
		expect(
			screen.getByText( 'No campaigns in this period.' )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'New campaign' } )
		);
		expect( onCreate ).toHaveBeenCalled();
		// The scale stays.
		expect( screen.getAllByRole( 'columnheader' ).length ).toBeGreaterThan(
			1
		);
		rerender(
			<OrbitRoot announce={ jest.fn() } dateAdapter={ adapter }>
				<Timeline label="Timeline" rows={ [] } busy />
			</OrbitRoot>
		);
		expect( screen.getByRole( 'grid' ) ).toHaveAttribute(
			'aria-busy',
			'true'
		);
		expect(
			screen.queryByText( 'No campaigns in this period.' )
		).toBeNull();
	} );

	it( 'pages the window and switches zoom', async () => {
		const user = userEvent.setup();
		const onRangeChange = jest.fn();
		const onZoomChange = jest.fn();
		renderTimeline( { onRangeChange, onZoomChange } );
		expect( screen.getByRole( 'heading', { level: 2 } ) ).toHaveTextContent(
			'28 Sept 2026 – 3 Jan 2027'
		);
		await user.click(
			screen.getByRole( 'button', { name: 'Next month' } )
		);
		expect( onRangeChange ).toHaveBeenCalledWith( {
			start: '2026-10-26',
			end: '2027-02-07',
		} );
		await user.click( screen.getByRole( 'radio', { name: 'Week' } ) );
		expect( onZoomChange ).toHaveBeenCalledWith( 'week' );
		// Week zoom: one column per day.
		const headers = screen.getAllByRole( 'columnheader' );
		// A new zoom opens on its own window around today.
		expect( headers[ 1 ] ).toHaveAccessibleName( 'Monday 2 November' );
	} );
} );
