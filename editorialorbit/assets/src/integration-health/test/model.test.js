/*
 * Connection problems helpers (SCR-HUB-04, M2-T42).
 *
 * @covers TC-HUB-015  (unit part) each code reads as a plain problem title; filters build the query.
 * @covers TC-HUB-015c (unit part) the site filter and status are sent to GET /integration-errors.
 */
import { isInfo, problemTitle, problemsQuery } from '../model';

describe( 'connection problems', () => {
	it( 'has a plain title for every code', () => {
		const codes = [
			'site_unreachable',
			'site_unpaired',
			'site_url_changed',
			'connector_outdated',
			'push_rejected',
			'slug_conflict',
			'media_failed',
			'seo_write_failed',
			'mapping_broken',
			'webhook_invalid',
			'drift_detected',
			'preview_failed',
			'environment_blocked',
			'repair_approval_pending',
			'site_in_safe_mode',
		];
		const titles = codes.map( problemTitle );
		expect( new Set( titles ).size ).toBe( codes.length );
		expect( problemTitle( 'site_unreachable' ) ).toBe(
			'Can’t reach the site'
		);
		expect( problemTitle( 'drift_detected' ) ).toBe(
			'Changed on the site'
		);
		expect( problemTitle( 'nope' ) ).toBe( 'Connection problem' );
		titles.forEach( ( title ) => {
			expect( title ).not.toMatch( /hub|master|webhook|sync/i );
		} );
	} );

	it( 'marks informational problems', () => {
		expect( isInfo( { code: 'drift_detected' } ) ).toBe( true );
		expect( isInfo( { code: 'site_unreachable', info: false } ) ).toBe(
			false
		);
	} );

	it( 'builds the list query', () => {
		expect(
			problemsQuery( { status: 'resolved', site: '3', page: 2 } )
		).toEqual( { status: 'resolved', site_id: 3, page: 2, per_page: 50 } );
		expect( problemsQuery( { status: 'open', site: '' } ) ).toEqual( {
			status: 'open',
			site_id: undefined,
			page: 1,
			per_page: 50,
		} );
	} );
} );
