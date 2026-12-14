/*
 * The Plan page shell (M1-T66): remembered view, view keys and the interim views' grouping.
 *
 * @covers TC-PLAN-004 (unit part) board columns follow the statuses in Settings order.
 * @covers TC-PLAN-014b (unit part) `view=timeline` without the Timeline asks for the notice,
 *         read before the URL is rewritten to Calendar.
 * @covers TC-PLAN-014i (unit part) no Timeline view until its bundle registers one.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@editorialorbit/ui/date', () => ( {} ), { virtual: true } );
jest.mock( '@editorialorbit/ui/filters', () => ( {} ), { virtual: true } );

import { startView } from '../usePlanUrl';
import { asksForMissingTimeline, viewShortcut } from '../PlanApp';
import { boardColumns, groupByStatus } from '../views/BoardView';
import { groupByDay } from '../views/CalendarView';
import { exposeRegistry, hasView, viewComponent } from '../views/registry';

describe( 'view registry', () => {
	it( 'has no Timeline until its bundle registers it, queued or direct', () => {
		expect( hasView( 'calendar' ) ).toBe( true );
		expect( hasView( 'timeline' ) ).toBe( false );
		const Queued = () => null;
		window.editorialOrbit = {
			plan: { views: { timeline: { component: Queued } } },
		};
		exposeRegistry();
		expect( hasView( 'timeline' ) ).toBe( true );
		expect( viewComponent( 'timeline' ) ).toBe( Queued );
		const Direct = () => null;
		window.editorialOrbit.plan.registerView( 'timeline', {
			component: Direct,
		} );
		expect( viewComponent( 'timeline' ) ).toBe( Direct );
		delete window.editorialOrbit;
	} );
} );

describe( 'startView', () => {
	it( 'opens the URL view, else the remembered one, else Calendar', () => {
		expect( startView( 'list', 'board', false ) ).toBe( 'list' );
		expect( startView( '', 'board', false ) ).toBe( 'board' );
		expect( startView( '', '', false ) ).toBe( 'calendar' );
		expect( startView( 'timeline', '', false ) ).toBe( 'calendar' );
		expect( startView( 'timeline', '', true ) ).toBe( 'timeline' );
	} );
} );

describe( 'asksForMissingTimeline', () => {
	it( 'is true only for view=timeline without the Timeline', () => {
		expect(
			asksForMissingTimeline( '?page=eorb-plan&view=timeline', false )
		).toBe( true );
		expect(
			asksForMissingTimeline( '?page=eorb-plan&view=timeline', true )
		).toBe( false );
		expect(
			asksForMissingTimeline( '?page=eorb-plan&view=calendar', false )
		).toBe( false );
		expect( asksForMissingTimeline( '?page=eorb-plan', false ) ).toBe(
			false
		);
	} );
} );

describe( 'viewShortcut', () => {
	it( 'maps 1–4 outside text fields', () => {
		expect( viewShortcut( { key: '2', target: document.body } ) ).toBe( 1 );
		const field = document.createElement( 'textarea' );
		document.body.append( field );
		expect( viewShortcut( { key: '2', target: field } ) ).toBe( -1 );
		expect(
			viewShortcut( { key: '2', target: document.body, metaKey: true } )
		).toBe( -1 );
		field.remove();
	} );
} );

describe( 'interim views', () => {
	it( 'groups the board by status in Settings order', () => {
		const columns = boardColumns( {
			statuses: [
				{ slug: 'draft', label: 'Draft' },
				{ slug: 'needs-changes', label: 'Needs changes' },
				{ slug: 'in-review', label: 'In review' },
			],
		} );
		expect( columns.map( ( column ) => column.slug ) ).toEqual( [
			'draft',
			'needs-changes',
			'in-review',
		] );
		const groups = groupByStatus(
			[
				{ id: 1, status: 'draft' },
				{ id: 2, status: 'draft', is_sent_back: true },
				{ id: 3, status: 'in-review' },
			],
			columns
		);
		expect( groups.draft.map( ( task ) => task.id ) ).toEqual( [ 1 ] );
		expect( groups[ 'needs-changes' ].map( ( task ) => task.id ) ).toEqual(
			[ 2 ]
		);
	} );

	it( 'lists the calendar stand-in by day in the site time zone, undated last', () => {
		const dates = { toLocalDate: ( value ) => value.slice( 0, 10 ) };
		const groups = groupByDay(
			[
				{ id: 1, planned_at: '2026-12-10T12:00:00Z' },
				{ id: 2, planned_at: null, due_at: null },
				{ id: 3, planned_at: null, due_at: '2026-12-02T12:00:00Z' },
			],
			dates
		);
		expect( groups.map( ( group ) => group.day ) ).toEqual( [
			'2026-12-02',
			'2026-12-10',
			'',
		] );
	} );
} );
