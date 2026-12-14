/*
 * More › History grouping (EO-CORE-008).
 *
 * @covers TC-CORE-008 (unit part) entries grouped by day, newest first.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );

import {
	dayHeading,
	entryDetail,
	groupByDay,
	isShownEntry,
} from '../HistoryView';

const dates = {
	toLocalDate: ( value ) => String( value ).slice( 0, 10 ),
	today: () => '2026-12-04',
	format: ( value ) => `formatted ${ String( value ).slice( 0, 10 ) }`,
};

describe( 'History', () => {
	it( 'groups entries by day in order', () => {
		const groups = groupByDay(
			[
				{ id: 3, created_at: '2026-12-04T10:00:00Z' },
				{ id: 2, created_at: '2026-12-04T09:00:00Z' },
				{ id: 1, created_at: '2026-12-02T09:00:00Z' },
			],
			dates
		);
		expect(
			groups.map( ( group ) => [
				group.day,
				group.entries.map( ( entry ) => entry.id ),
			] )
		).toEqual( [
			[ '2026-12-04', [ 3, 2 ] ],
			[ '2026-12-02', [ 1 ] ],
		] );
	} );

	it( 'names days', () => {
		expect( dayHeading( '2026-12-04', dates ) ).toBe( 'Today' );
		expect( dayHeading( '2026-12-03', dates ) ).toBe( 'Yesterday' );
		expect( dayHeading( '2026-11-30', dates ) ).toBe(
			'formatted 2026-11-30'
		);
	} );

	it( 'adds the new status or step as detail', () => {
		expect( entryDetail( { meta: { status_label: 'In review' } } ) ).toBe(
			'In review'
		);
		expect( entryDetail( { after: { step: 'Approval' } } ) ).toBe(
			'Approval'
		);
		expect( entryDetail( {} ) ).toBe( '' );
	} );

	it( 'shows the reason of an override', () => {
		expect(
			entryDetail( {
				action: 'gate.overridden',
				meta: { reason: 'Embargo lifted early.' },
			} )
		).toBe( 'Embargo lifted early.' );
		expect(
			entryDetail( { action: 'task.updated', meta: { reason: 'x' } } )
		).toBe( '' );
	} );

	it( 'leaves out the approval check entry that follows an override', () => {
		expect(
			isShownEntry( { action: 'gate.passed', meta: { override: true } } )
		).toBe( false );
		expect(
			isShownEntry( { action: 'gate.passed', meta: { path: 'rest' } } )
		).toBe( true );
		expect(
			isShownEntry( {
				action: 'gate.overridden',
				meta: { override: true },
			} )
		).toBe( true );
	} );
} );
