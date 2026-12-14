/*
 * Reports and Backups helpers on Settings › EditorialOrbit Cloud (SCR-CLD-06, M8-T20, M8-T21).
 *
 * @covers TC-CLD-029
 * @covers TC-CLD-029b
 * @covers TC-CLD-030
 */
import {
	confirmDate,
	confirms,
	dryRunRows,
	dryRunSummary,
	formatSize,
	reportsStatus,
	returnMessage,
	tableLabel,
	triggerLabel,
} from '../data-services';
import { SERVICES, serviceName } from '../model';

const DRY_RUN = {
	date: '2026-12-05',
	tables: {
		tasks: { backup: 12, now: 11, comes_back: 1, goes_away: 0 },
		comments: { backup: 40, now: 41, comes_back: 0, goes_away: 1 },
		templates: { backup: 0, now: 0 },
	},
};

describe( 'Backups', () => {
	it( 'shows the dry run per table and leaves empty tables out', () => {
		expect( dryRunRows( DRY_RUN ) ).toEqual( [
			{
				table: 'tasks',
				label: 'Tasks',
				backup: 12,
				now: 11,
				back: 1,
				away: 0,
			},
			{
				table: 'comments',
				label: 'Comments',
				backup: 40,
				now: 41,
				back: 0,
				away: 1,
			},
		] );
		expect( dryRunRows( null ) ).toEqual( [] );
	} );

	it( 'says what comes back and what goes away', () => {
		expect( dryRunSummary( DRY_RUN ) ).toBe(
			'1 item deleted since the backup comes back. 1 item added since the backup goes away.'
		);
		expect(
			dryRunSummary( { tables: { tasks: { backup: 1, now: 1 } } } )
		).toMatch( /Nothing was added or deleted/ );
	} );

	it( 'restores only when the backup’s date is typed', () => {
		expect( confirmDate( DRY_RUN ) ).toBe( '2026-12-05' );
		expect( confirms( DRY_RUN, ' 2026-12-05 ' ) ).toBe( true );
		expect( confirms( DRY_RUN, '2026-12-04' ) ).toBe( false );
		expect( confirms( null, '' ) ).toBe( false );
	} );

	it( 'names tables, triggers and sizes for people', () => {
		expect( tableLabel( 'contents' ) ).toBe( 'Drafts' );
		expect( tableLabel( 'unknown_table' ) ).toBe( 'unknown_table' );
		expect( triggerLabel( 'before_restore' ) ).toBe( 'Before a restore' );
		expect( formatSize( 2 * 1024 * 1024 ) ).toBe( '2.0 MB' );
		expect( formatSize( 100 ) ).toBe( '1 KB' );
	} );
} );

describe( 'Reports', () => {
	it( 'puts the Google connection in one badge', () => {
		expect( reportsStatus( null ).text ).toBe( 'Google not connected' );
		expect(
			reportsStatus( { connected: true, status: 'revoked' } )
		).toEqual( { tone: 'error', text: 'Google access removed' } );
		expect(
			reportsStatus( {
				connected: true,
				status: 'failing',
				ga4_property: 'properties/1',
			} ).tone
		).toBe( 'warn' );
		expect(
			reportsStatus( { connected: true, status: 'connected' } ).text
		).toBe( 'Choose a property' );
		expect(
			reportsStatus( {
				connected: true,
				status: 'connected',
				ga4_property: 'properties/1',
			} ).tone
		).toBe( 'ok' );
	} );

	it( 'explains the return from Google’s consent', () => {
		expect( returnMessage( 'connected' ).variant ).toBe( 'success' );
		expect( returnMessage( 'cancelled' ).variant ).toBe( 'info' );
		expect( returnMessage( 'scopes' ).message ).toMatch(
			/Analytics and Search Console/
		);
		expect( returnMessage( 'failed' ).variant ).toBe( 'error' );
		expect( returnMessage( null ) ).toBeNull();
	} );
} );

describe( 'Services', () => {
	it( 'lists Reports, Backups and sign-in as switches', () => {
		expect( SERVICES ).toEqual(
			expect.arrayContaining( [ 'reports', 'backups', 'sso' ] )
		);
		expect( serviceName( 'sso' ) ).toBe(
			'Sign in with Google and Microsoft'
		);
	} );
} );
