/**
 * Reports model helpers (EO-ANA-019, EO-ANA-022).
 */
import {
	changeText,
	deltaProps,
	filterCount,
	formatDuration,
	formatMetric,
	kpiRows,
	stateQuery,
	toCsv,
	trendData,
	teamRange,
} from '../model';

describe( 'reports model', () => {
	it( 'sends a relative range, or the custom dates, and set filters only', () => {
		expect(
			stateQuery( {
				range: 'last_28_days',
				compare: 'previous',
				filters: { category: [ 3 ], tag: [], word_count_min: 1000 },
			} )
		).toEqual( {
			range: 'last_28_days',
			compare: 'previous',
			category: [ 3 ],
			word_count_min: 1000,
		} );
		expect(
			stateQuery( {
				range: 'custom',
				from: '2026-10-01',
				to: '2026-10-28',
				compare: 'none',
			} )
		).toEqual( { from: '2026-10-01', to: '2026-10-28', compare: 'none' } );
	} );

	it( 'counts set filters', () => {
		expect(
			filterCount( {
				category: [ 1 ],
				tag: [],
				include_sub_campaigns: false,
				word_count_max: 2000,
			} )
		).toBe( 2 );
	} );

	it( 'shows change as value or percent, and New for a 0 baseline', () => {
		const kpi = {
			value: 150,
			previous: 200,
			delta: { value: -50, pct: -25, new: false },
		};
		expect( deltaProps( 'pageviews', kpi, 'pct' ) ).toEqual( {
			delta: -0.25,
			deltaMode: 'percent',
			lowerIsBetter: false,
		} );
		expect( deltaProps( 'pageviews', kpi, 'value' ) ).toEqual( {
			delta: -50,
			deltaMode: 'value',
			lowerIsBetter: false,
		} );
		expect(
			deltaProps( 'clicks', {
				delta: { value: 120, pct: null, new: true },
			} ).isNew
		).toBe( true );
		expect( changeText( { value: -50, pct: -25, new: false } ).tone ).toBe(
			'down'
		);
		expect(
			changeText( { value: -0.4, pct: -10, new: false }, 'pct', true )
				.tone
		).toBe( 'up' );
		expect( changeText( { value: 3, pct: null, new: true } ).text ).toBe(
			'New'
		);
	} );

	it( 'formats durations, rates and positions', () => {
		expect( formatDuration( 98 ) ).toBe( '1m 38s' );
		expect( formatDuration( 42 ) ).toBe( '42s' );
		expect( formatMetric( 'engagement_rate', 0.614 ) ).toMatch( /61\.4/ );
		expect( formatMetric( 'position', null ) ).toBe( '—' );
	} );

	it( 'aligns the comparison series', () => {
		expect(
			trendData(
				[
					{
						date: '2026-10-01',
						pageviews: 10,
						previous_pageviews: 7,
					},
				],
				'pageviews'
			)
		).toEqual( [ { x: '2026-10-01', current: 10, previous: 7 } ] );
	} );

	it( 'guards spreadsheet formulas in CSV cells', () => {
		const csv = toCsv( [
			[ 'a', '=SUM(1)' ],
			[ 'b,c', 2 ],
		] );
		expect( csv ).toContain( "'=SUM(1)" );
		expect( csv ).toContain( '"b,c"' );
	} );
} );

describe( 'KPI rows', () => {
	it( 'keeps strips at five or fewer, balanced', () => {
		expect( kpiRows( [ 1, 2, 3, 4, 5 ] ) ).toEqual( [ [ 1, 2, 3, 4, 5 ] ] );
		expect( kpiRows( [ 1, 2, 3, 4, 5, 6 ] ) ).toEqual( [
			[ 1, 2, 3 ],
			[ 4, 5, 6 ],
		] );
		expect( kpiRows( [ 1, 2, 3, 4, 5, 6, 7 ] ) ).toEqual( [
			[ 1, 2, 3, 4 ],
			[ 5, 6, 7 ],
		] );
	} );
} );

describe( 'Team range', () => {
	it( 'starts Team on the last 90 days and keeps a range someone picked', () => {
		// The shared default becomes Team's own default…
		expect( teamRange( { range: 'last_28_days' } ) ).toBe( 'last_90_days' );
		// …but 28 days picked in the range control (or in the address) stays.
		expect(
			teamRange( { range: 'last_28_days', rangeChosen: true } )
		).toBe( 'last_28_days' );
		expect( teamRange( { range: 'last_7_days' } ) ).toBe( 'last_7_days' );
		// Inside a campaign the shared range is kept.
		expect( teamRange( { range: 'last_28_days' }, true ) ).toBe(
			'last_28_days'
		);
	} );
} );
