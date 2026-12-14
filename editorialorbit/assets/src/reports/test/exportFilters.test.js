/*
 * New exports keep the Filters set on Reports (R664).
 *
 * @covers TC-ANA-021 (unit part) the campaign filter goes with the export.
 * @covers TC-ANA-022c (unit part) category, tag and word count go with the export.
 */
import { exportFilters } from '../model';

describe( 'exportFilters', () => {
	it( 'keeps the filters and drops the range and comparison', () => {
		expect(
			exportFilters( {
				range: 'custom',
				from: '2026-01-01',
				to: '2026-01-31',
				compare: 'last_year',
				filters: {
					campaign: [ 4 ],
					include_sub_campaigns: false,
					category: [ 7 ],
					tag: [ 9 ],
					word_count_min: 1000,
					word_count_max: 2000,
					author: [],
				},
			} )
		).toEqual( {
			campaign: [ 4 ],
			include_sub_campaigns: 0,
			category: [ 7 ],
			tag: [ 9 ],
			word_count_min: 1000,
			word_count_max: 2000,
		} );
	} );

	it( 'is empty without filters', () => {
		expect(
			exportFilters( { range: 'last_7_days', filters: {} } )
		).toEqual( {} );
	} );
} );
