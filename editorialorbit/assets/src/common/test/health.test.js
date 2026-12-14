/*
 * Campaign health helpers (M1-T104, EO-PLAN-027).
 *
 * @covers TC-PLAN-027b (unit part) a health set by hand needs a note; Undo puts back what was there; automatic is `health: null`.
 * @covers TC-PLAN-027d (unit part) the panel says where the health came from.
 */
import {
	HEALTH_VALUES,
	healthLabel,
	healthRequest,
	healthSource,
	healthToast,
	healthUndoRequest,
	timeAgo,
} from '../campaigns';

const NOW = Date.parse( '2026-12-04T12:00:00Z' );

describe( 'health helpers', () => {
	it( 'names the three values', () => {
		expect( HEALTH_VALUES.map( healthLabel ) ).toEqual( [
			'On track',
			'At risk',
			'Off track',
		] );
		expect( healthLabel( 'unknown' ) ).toBe( '' );
	} );

	it( 'builds the PATCH body', () => {
		expect( healthRequest( 'at_risk', '  Legal is slow ' ) ).toEqual( {
			health: 'at_risk',
			health_note: 'Legal is slow',
		} );
		expect( healthRequest( 'auto', 'ignored' ) ).toEqual( {
			health: null,
		} );
	} );

	it( 'undoes back to automatic or to the earlier manual setting', () => {
		expect(
			healthUndoRequest( { health: 'on_track', health_manual: false } )
		).toEqual( { health: null } );
		expect(
			healthUndoRequest( {
				health: 'off_track',
				health_manual: true,
				health_note: 'Budget cut',
			} )
		).toEqual( { health: 'off_track', health_note: 'Budget cut' } );
	} );

	it( 'says where the health came from', () => {
		expect(
			healthSource(
				{
					health_manual: true,
					health_updated_at: '2026-12-04T10:00:00Z',
				},
				NOW
			)
		).toBe( 'Set by hand · 2 hours ago' );
		expect( healthSource( { health_manual: false }, NOW ) ).toBe(
			'Worked out from the tasks'
		);
		expect( timeAgo( '2026-12-04T11:59:40Z', NOW ) ).toBe( 'just now' );
		expect( timeAgo( null, NOW ) ).toBe( '' );
	} );

	it( 'words the toast', () => {
		expect(
			healthToast( { health: 'at_risk', health_manual: true } )
		).toBe( 'Health set to At risk' );
		expect(
			healthToast( { health: 'on_track', health_manual: false } )
		).toBe( 'Health is worked out from the tasks again: On track' );
	} );
} );
