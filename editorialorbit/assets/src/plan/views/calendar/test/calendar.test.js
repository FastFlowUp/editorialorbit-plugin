/*
 * Plan › Calendar helpers (M1-T26, M1-T27, M1-T67): site time zone maths, the URL, which
 * tasks show where, who can move what and the messages after a move.
 *
 * @covers TC-PLAN-002b slots use the site time zone across a daylight saving change.
 * @covers TC-PLAN-002 (unit part) all-day tasks first, timed tasks by their time.
 * @covers TC-PLAN-002c (unit part) the period is written to and read from the URL.
 * @covers TC-PLAN-002d (unit part) the grid starts on the site's first day of the week.
 * @covers TC-PLAN-003 (unit part) a moved task keeps its time of day.
 * @covers TC-PLAN-003e (unit part) a refused schedule says it needs approval.
 * @covers TC-PLAN-003f (unit part) published tasks can't be dragged.
 * @covers TC-PLAN-003i (unit part) a failed save says "Couldn't move the task. Try again."
 * @covers TC-PLAN-003j (unit part) no drag without edit rights.
 * @covers TC-PLAN-009 (unit part) the tray lists undated tasks newest first.
 * @covers TC-PLAN-040 (unit part) Planning vs Scheduled dates.
 * @covers TC-PLAN-040c (unit part) the mode is in the URL.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@editorialorbit/ui/date', () => ( {} ), { virtual: true } );
jest.mock( '@editorialorbit/ui/filters', () => ( {} ), { virtual: true } );

import {
	addDays,
	narrowRange,
	plannedOnDay,
	rangeBounds,
	startOfWeek,
	visibleDays,
	wallTime,
	zonedToIso,
} from '../calendar-dates';
import { readCalendarUrl, startState, writeCalendarUrl } from '../calendar-url';
import {
	canMove,
	moveErrorMessage,
	movedMessage,
	taskDate,
	toEvents,
	trayEvents,
} from '../calendar-events';
import { rememberedChoices } from '../../CalendarView';

const NY = 'America/New_York';

describe( 'site time zone', () => {
	it( 'reads wall time in the site zone, not the browser’s, across DST', () => {
		// DST ends in New York on Sunday 1 November 2026.
		expect( wallTime( '2026-10-31T13:00:00Z', NY ) ).toEqual( {
			day: '2026-10-31',
			time: '09:00:00',
		} );
		expect( wallTime( '2026-11-02T14:00:00Z', NY ) ).toEqual( {
			day: '2026-11-02',
			time: '09:00:00',
		} );
		// Late evening UTC is still the day before in New York.
		expect( wallTime( '2026-11-03T03:30:00Z', NY ).day ).toBe(
			'2026-11-02'
		);
	} );

	it( 'turns site wall time into UTC on both sides of the change', () => {
		expect( zonedToIso( '2026-10-31', '09:00', NY ) ).toBe(
			'2026-10-31T13:00:00Z'
		);
		expect( zonedToIso( '2026-11-02', '09:00', NY ) ).toBe(
			'2026-11-02T14:00:00Z'
		);
		expect( zonedToIso( '2026-11-10', '09:00', '+05:30' ) ).toBe(
			'2026-11-10T03:30:00Z'
		);
		expect( zonedToIso( '2026-11-10', '09:00', 'UTC' ) ).toBe(
			'2026-11-10T09:00:00Z'
		);
	} );

	it( 'keeps the time of day when a task moves across the change', () => {
		const task = { planned_at: '2026-10-31T13:00:00Z' };
		expect( plannedOnDay( task, '2026-11-02', NY ) ).toEqual( {
			planned_at: '2026-11-02T14:00:00Z',
			planned_all_day: false,
		} );
	} );

	it( 'gives all-day and undated tasks a dateless day', () => {
		expect(
			plannedOnDay(
				{ planned_at: '2026-11-10T12:00:00Z', planned_all_day: true },
				'2026-11-12',
				NY
			)
		).toEqual( {
			planned_at: '2026-11-12T12:00:00Z',
			planned_all_day: true,
		} );
		expect(
			plannedOnDay( { planned_at: null }, '2026-11-12', NY )
		).toEqual( {
			planned_at: '2026-11-12T12:00:00Z',
			planned_all_day: true,
		} );
	} );
} );

describe( 'visible range', () => {
	it( 'starts the week on the site’s first day', () => {
		// 10 Nov 2026 is a Tuesday.
		expect( startOfWeek( '2026-11-10', 1 ) ).toBe( '2026-11-09' );
		expect( startOfWeek( '2026-11-10', 0 ) ).toBe( '2026-11-08' );
		expect( visibleDays( '2026-11-10', 'week', 0 ) ).toEqual( {
			first: '2026-11-08',
			last: '2026-11-14',
		} );
		expect( visibleDays( '2026-11-10', 'week', 1 ) ).toEqual( {
			first: '2026-11-09',
			last: '2026-11-15',
		} );
	} );

	it( 'covers six whole weeks for a month', () => {
		const days = visibleDays( '2026-11-20', 'month', 1 );
		expect( days.first ).toBe( '2026-10-26' );
		expect( days.last ).toBe( addDays( '2026-10-26', 41 ) );
	} );

	it( 'asks for the range on the site’s clock, narrowed by the filters', () => {
		const range = rangeBounds(
			{ first: '2026-11-09', last: '2026-11-15' },
			NY
		);
		expect( range ).toEqual( {
			start: '2026-11-09T05:00:00Z',
			end: '2026-11-16T04:59:59Z',
		} );
		expect(
			narrowRange( { start: '2026-11-11T00:00:00Z' }, range )
		).toEqual( { start: '2026-11-11T00:00:00Z', end: range.end } );
		expect( narrowRange( {}, range ) ).toEqual( range );
	} );
} );

describe( 'URL', () => {
	it( 'reads and writes mode, range and date', () => {
		expect(
			readCalendarUrl(
				'?view=calendar&mode=scheduled&range=week&date=2026-11-10'
			)
		).toEqual( { mode: 'scheduled', range: 'week', date: '2026-11-10' } );
		expect( readCalendarUrl( '?date=2026-11' ) ).toEqual( {
			mode: '',
			range: '',
			date: '2026-11-01',
		} );
		expect( readCalendarUrl( '?mode=x&range=day&date=nope' ) ).toEqual( {
			mode: '',
			range: '',
			date: '',
		} );
		const month = new URL(
			writeCalendarUrl(
				'https://site/wp-admin/admin.php?page=eorb-plan&view=calendar&f[status]=draft',
				{ mode: 'planning', range: 'month', date: '2026-11-20' }
			)
		);
		expect( month.searchParams.get( 'date' ) ).toBe( '2026-11' );
		expect( month.searchParams.get( 'f[status]' ) ).toBe( 'draft' );
		const week = new URL(
			writeCalendarUrl(
				'https://site/wp-admin/admin.php?page=eorb-plan',
				{
					mode: 'scheduled',
					range: 'week',
					date: '2026-11-20',
				}
			)
		);
		expect( week.searchParams.get( 'mode' ) ).toBe( 'scheduled' );
		expect( week.searchParams.get( 'date' ) ).toBe( '2026-11-20' );
	} );

	it( 'opens the URL’s state, else the remembered one, else Planning, Month, today', () => {
		expect(
			startState(
				{ mode: '', range: '', date: '' },
				{ mode: 'scheduled', range: 'week' },
				'2026-12-04'
			)
		).toEqual( { mode: 'scheduled', range: 'week', date: '2026-12-04' } );
		expect(
			startState(
				{ mode: 'planning', range: '', date: '2026-11-01' },
				{ mode: 'scheduled' },
				'2026-12-04'
			)
		).toEqual( { mode: 'planning', range: 'month', date: '2026-11-01' } );
	} );

	it( 'remembers choices from the preferences, else this browser', () => {
		window.localStorage.setItem(
			'eorb_plan_calendar_7',
			JSON.stringify( { mode: 'scheduled', tray: false } )
		);
		expect( rememberedChoices( { calendar_view: 'week' }, 7 ) ).toEqual( {
			mode: 'scheduled',
			range: 'week',
			tray: false,
		} );
		expect(
			rememberedChoices(
				{ calendar_mode: 'planning', calendar_tray: true },
				7
			)
		).toEqual( { mode: 'planning', range: undefined, tray: true } );
	} );
} );

describe( 'events', () => {
	const can = { edit: true, publish: false };
	const tasks = [
		{
			id: 1,
			title: 'Timed late',
			status: 'draft',
			planned_at: '2026-11-10T15:00:00Z',
			can,
		},
		{
			id: 2,
			title: 'All day',
			status: 'draft',
			planned_at: '2026-11-10T12:00:00Z',
			planned_all_day: true,
			can,
		},
		{
			id: 3,
			title: 'Timed early',
			status: 'in-review',
			planned_at: '2026-11-10T09:00:00Z',
			can,
		},
		{
			id: 41,
			title: 'Scheduled',
			status: 'scheduled',
			planned_at: '2026-11-10T09:00:00Z',
			scheduled_at: '2026-11-12T09:00:00Z',
			can,
		},
		{
			id: 5,
			title: 'Published',
			status: 'published',
			planned_at: '2026-11-01T09:00:00Z',
			published_at: '2026-11-03T08:00:00Z',
			can: { edit: true, publish: true },
		},
	];
	const options = { mode: 'planning', timeZone: 'UTC', statuses: [] };

	it( 'lists a day’s all-day tasks first, then by time', () => {
		const events = toEvents( tasks, options ).filter(
			( event ) => event.date === '2026-11-10'
		);
		expect( events.map( ( event ) => event.id ) ).toEqual( [
			'2',
			'41',
			'3',
			'1',
		] );
		expect( events[ 0 ].time ).toBe( '' );
		expect( events[ 2 ].time ).toBe( '09:00' );
		expect( events[ 0 ].href ).toBeUndefined();
	} );

	it( 'shows planned dates in Planning, publish dates in Scheduled', () => {
		expect( taskDate( tasks[ 3 ], 'planning' ) ).toBe(
			'2026-11-10T09:00:00Z'
		);
		expect( taskDate( tasks[ 3 ], 'scheduled' ) ).toBe(
			'2026-11-12T09:00:00Z'
		);
		expect( taskDate( tasks[ 4 ], 'scheduled' ) ).toBe(
			'2026-11-03T08:00:00Z'
		);
		expect( taskDate( tasks[ 0 ], 'scheduled' ) ).toBeNull();
		const scheduled = toEvents( tasks, { ...options, mode: 'scheduled' } );
		expect(
			scheduled.map( ( event ) => [ event.id, event.date ] )
		).toEqual( [
			[ '5', '2026-11-03' ],
			[ '41', '2026-11-12' ],
		] );
	} );

	it( 'lets only people who may edit move unpublished tasks', () => {
		expect( canMove( tasks[ 0 ] ) ).toBe( true );
		expect( canMove( { ...tasks[ 0 ], can: { edit: false } } ) ).toBe(
			false
		);
		expect( canMove( tasks[ 4 ] ) ).toBe( false );
		// Scheduled moves without the publish right too; the server takes it out of
		// Scheduled (TC-PLAN-003d).
		expect( canMove( tasks[ 3 ] ) ).toBe( true );
		expect(
			canMove( { ...tasks[ 3 ], can: { edit: false, publish: true } } )
		).toBe( false );
	} );

	it( 'takes custom status colours from Settings', () => {
		const [ event ] = toEvents(
			[ { ...tasks[ 0 ], status: 'legal-check' } ],
			{
				...options,
				statuses: [
					{
						slug: 'legal-check',
						label: 'Legal check',
						color: '#0a7',
					},
				],
			}
		);
		expect( event.statusColor ).toBe( '#0a7' );
		expect( event.statusLabel ).toBe( 'Legal check' );
	} );

	it( 'fills the tray newest first, leaving dated tasks out', () => {
		const tray = trayEvents(
			[
				{ id: 7, planned_at: null, created_at: '2026-11-01T00:00:00Z' },
				{ id: 8, planned_at: null, created_at: '2026-11-05T00:00:00Z' },
				{ id: 9, planned_at: '2026-11-05T00:00:00Z' },
			],
			options
		);
		expect( tray.map( ( event ) => event.id ) ).toEqual( [ '8', '7' ] );
	} );
} );

describe( 'messages', () => {
	it( 'explains refused and failed moves', () => {
		expect( moveErrorMessage( { code: 'eorb_publish_gate' } ) ).toBe(
			'Needs approval before publishing'
		);
		expect(
			moveErrorMessage( {
				code: 'eorb_published_locked',
				message: 'This task is published.',
			} )
		).toBe( 'This task is published.' );
		expect(
			moveErrorMessage( {
				code: 'rest_invalid_param',
				data: { params: { planned_at: 'Needs a future date.' } },
			} )
		).toBe( 'Needs a future date.' );
		expect(
			moveErrorMessage( { code: 'internal', message: 'boom' } )
		).toBe( 'Couldn’t move the task. Try again.' );
	} );

	it( 'confirms moves', () => {
		expect( movedMessage( { status: 'draft' }, '12 Nov', '14:00' ) ).toBe(
			'Moved to 12 Nov'
		);
		expect(
			movedMessage( { status: 'scheduled' }, '12 Nov', '09:00' )
		).toBe( 'Rescheduled for 12 Nov, 09:00' );
		expect( movedMessage( { status: 'draft' }, null, '' ) ).toBe(
			'Date cleared'
		);
	} );
} );
