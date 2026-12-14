/*
 * Sub-campaign helpers: move choices, delete counts, the dates warning and the save toast
 * (M1-T100, M1-T101).
 *
 * @covers TC-PLAN-012b (unit part) "Move to…" lists sub-campaigns so the server can refuse them.
 * @covers TC-PLAN-021 (unit part) dates outside the parent's warn ("Outside the dates of …").
 * @covers TC-PLAN-021b (unit part) a parent save reports sub-campaigns now outside its dates.
 * @covers TC-PLAN-022 (unit part) moving lists every other campaign and the top level.
 * @covers TC-PLAN-023 (unit part) delete shows "3 campaigns · 6 tasks affected".
 */
import {
	affectedText,
	deleteCounts,
	descendantIds,
	moveOptions,
	outsideParent,
	outsideText,
	savedToast,
} from '../campaigns';

const flat = [
	{ id: 3, parent_id: null, depth: 0, title: 'Q4 Launch' },
	{ id: 4, parent_id: 3, depth: 1, title: 'EMEA push' },
	{ id: 5, parent_id: 4, depth: 2, title: 'Webinars' },
	{ id: 6, parent_id: 3, depth: 1, title: 'APAC push' },
	{ id: 7, parent_id: null, depth: 0, title: 'Brand 2026' },
];

describe( 'descendantIds', () => {
	it( 'walks the whole subtree, shallowest first', () => {
		expect( descendantIds( flat, 3 ) ).toEqual( [ 4, 6, 5 ] );
		expect( descendantIds( flat, 5 ) ).toEqual( [] );
	} );
} );

describe( 'moveOptions', () => {
	it( 'offers the top level and every other campaign in tree order', () => {
		const options = moveOptions( flat, flat[ 1 ] );
		expect( options.map( ( option ) => option.value ) ).toEqual( [
			'0',
			'7',
			'3',
			'6',
			'5',
		] );
		expect( options[ 4 ].label ).toContain( 'Webinars' );
	} );
} );

describe( 'outsideParent', () => {
	const parent = { start_date: '2026-10-01', end_date: '2026-12-31' };

	it( 'warns when the start is earlier or the end later', () => {
		expect( outsideParent( '2026-10-01', '2027-01-15', parent ) ).toBe(
			true
		);
		expect( outsideParent( '2026-09-30', '', parent ) ).toBe( true );
		expect( outsideParent( '2026-10-01', '2026-12-31', parent ) ).toBe(
			false
		);
		expect( outsideParent( '', '', parent ) ).toBe( false );
		expect( outsideParent( '2020-01-01', '', null ) ).toBe( false );
		expect( outsideText( 'Q4 Launch' ) ).toBe(
			'Outside the dates of Q4 Launch'
		);
	} );
} );

describe( 'deleteCounts and affectedText', () => {
	it( 'counts the campaign, every sub-campaign and the rolled-up tasks', () => {
		const counts = deleteCounts(
			{ id: 3, child_count: 2, rollup: { tasks_total: 6 } },
			flat
		);
		expect( counts ).toEqual( { campaigns: 4, subs: 3, tasks: 6 } );
		expect( affectedText( { campaigns: 3, tasks: 6 } ) ).toBe(
			'3 campaigns · 6 tasks affected'
		);
		expect(
			deleteCounts( { id: 5, rollup: { tasks_total: 1 } }, flat )
		).toEqual( { campaigns: 1, subs: 0, tasks: 1 } );
	} );
} );

describe( 'savedToast', () => {
	it( 'says when sub-campaigns now fall outside the dates', () => {
		expect( savedToast( { id: 1 }, true ).message ).toBe(
			'Campaign created'
		);
		expect( savedToast( { children_outside_dates: [] }, false ) ).toEqual( {
			variant: 'success',
			message: 'Saved',
		} );
		expect(
			savedToast(
				{ children_outside_dates: [ { id: 4 }, { id: 6 } ] },
				false
			).message
		).toBe( 'Saved. 2 sub-campaigns are now outside these dates.' );
	} );
} );
