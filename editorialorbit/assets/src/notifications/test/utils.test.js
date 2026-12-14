/*
 * Bell drawer helpers (M1-T14, SCR-CORE-02).
 *
 * @covers TC-CORE-009 (unit part) items sit under Today, Yesterday and Earlier with the task
 *         line on each row (R883), and the drawer opens on Unread unless Mentions or All was
 *         chosen before (R139).
 * @covers TC-CORE-009k (unit part) the no-JS link `notifications=open` opens the drawer and
 *         is removed from the URL afterwards (no Notifications page, R40c).
 */
import {
	ACTION_APPROVE,
	ACTION_OPEN_TASK,
	bubbleText,
	groupByDay,
	initialTab,
	splitActor,
	taskLine,
	tabQuery,
	inlineAction,
	timeLabel,
	urlAsksOpen,
	urlWithoutOpen,
} from '../utils';

const note = ( id, taskId, extra = {} ) => ( {
	id,
	task_id: taskId,
	task_title: taskId ? `Task ${ taskId }` : '',
	event_type: 'mentioned',
	read_at: null,
	...extra,
} );

// Formats like dateI18n in UTC: enough for the day keys.
const utcDate = ( format, iso ) => {
	expect( format ).toBe( 'Y-m-d' );
	return new Date( iso ).toISOString().slice( 0, 10 );
};

describe( 'groupByDay', () => {
	const now = new Date( '2026-12-08T12:00:00Z' );
	const at = ( id, iso ) => note( id, id, { created_at: iso } );

	it( 'groups by Today, Yesterday and Earlier and keeps the order (R883)', () => {
		const groups = groupByDay(
			[
				at( 5, '2026-12-08T11:58:00Z' ),
				at( 4, '2026-12-08T00:10:00Z' ),
				at( 3, '2026-12-07T23:50:00Z' ),
				at( 2, '2026-12-03T09:00:00Z' ),
				at( 1, '2026-11-20T09:00:00Z' ),
			],
			utcDate,
			now
		);

		expect( groups.map( ( group ) => group.key ) ).toEqual( [
			'today',
			'yesterday',
			'earlier',
		] );
		expect(
			groups.map( ( group ) => group.items.map( ( item ) => item.id ) )
		).toEqual( [ [ 5, 4 ], [ 3 ], [ 2, 1 ] ] );
	} );

	it( 'leaves empty groups out', () => {
		const groups = groupByDay(
			[ at( 1, '2026-12-01T09:00:00Z' ) ],
			utcDate,
			now
		);
		expect( groups.map( ( group ) => group.key ) ).toEqual( [ 'earlier' ] );
	} );
} );

// @covers TC-CORE-009o (unit part) each row's task line carries the TSK- or CPN- reference (R172, R883).
describe( 'taskLine', () => {
	it( 'reads the reference and title, falling back to the title or reference', () => {
		expect(
			taskLine(
				note( 1, 41, {
					ref: 'TSK-41',
					heading: 'TSK-41 · Pricing explainer',
				} )
			)
		).toBe( 'TSK-41 · Pricing explainer' );
		expect(
			taskLine(
				note( 2, null, {
					ref: 'CPN-3',
					heading: 'CPN-3 · Launch week',
				} )
			)
		).toBe( 'CPN-3 · Launch week' );
		expect( taskLine( note( 3, 7, { task_title: 'Launch FAQ' } ) ) ).toBe(
			'Launch FAQ'
		);
		expect( taskLine( note( 4, null ) ) ).toBe( '' );
	} );
} );

describe( 'splitActor', () => {
	it( 'splits off the actor’s name when the sentence starts with it', () => {
		expect(
			splitActor( {
				title: 'Priya Shah mentioned you on "Launch FAQ"',
				actor: { name: 'Priya Shah' },
			} )
		).toEqual( [ 'Priya Shah', ' mentioned you on "Launch FAQ"' ] );
		expect(
			splitActor( {
				title: '"Launch FAQ" is ready for your approval',
				actor: { name: 'Daniel Okafor' },
			} )
		).toEqual( [ '', '"Launch FAQ" is ready for your approval' ] );
		expect( splitActor( { title: 'Due soon', actor: null } ) ).toEqual( [
			'',
			'Due soon',
		] );
	} );
} );

describe( 'inlineAction', () => {
	it( 'offers Approve on "ready for your approval" and Open task on publishing problems', () => {
		expect(
			inlineAction( note( 1, 3, { event_type: 'submitted_for_review' } ) )
		).toBe( ACTION_APPROVE );
		expect(
			inlineAction(
				note( 1, 3, { event_type: 'publish_target_failed' } )
			)
		).toBe( ACTION_OPEN_TASK );
		expect( inlineAction( note( 1, 3 ) ) ).toBeNull();
		expect(
			inlineAction(
				note( 1, null, { event_type: 'submitted_for_review' } )
			)
		).toBeNull();
	} );
} );

describe( 'bell helpers', () => {
	it( 'caps the bubble at 99+ and hides it at 0', () => {
		expect( bubbleText( 0 ) ).toBe( '' );
		expect( bubbleText( 7 ) ).toBe( '7' );
		expect( bubbleText( 120 ) ).toBe( '99+' );
	} );

	it( 'opens on Unread unless Mentions or All was remembered', () => {
		expect( initialTab( null ) ).toBe( 'unread' );
		expect( initialTab( 'junk' ) ).toBe( 'unread' );
		expect( initialTab( 'all' ) ).toBe( 'all' );
		expect( initialTab( 'mentions' ) ).toBe( 'mentions' );
	} );

	it( 'maps each tab to its list query (R139)', () => {
		expect( tabQuery( 'unread' ) ).toEqual( {
			status: 'unread',
			type: 'all',
		} );
		expect( tabQuery( 'mentions' ) ).toEqual( {
			status: 'all',
			type: 'mentions',
		} );
		expect( tabQuery( 'all' ) ).toEqual( { status: 'all', type: 'all' } );
	} );

	it( 'reads and removes notifications=open', () => {
		expect( urlAsksOpen( '?page=eorb-home&notifications=open' ) ).toBe(
			true
		);
		expect( urlAsksOpen( '?page=eorb-home' ) ).toBe( false );
		expect(
			urlWithoutOpen(
				'https://example.test/wp-admin/admin.php?page=eorb-home&notifications=open'
			)
		).toBe( 'https://example.test/wp-admin/admin.php?page=eorb-home' );
		expect(
			urlWithoutOpen( 'https://example.test/wp-admin/index.php' )
		).toBeNull();
	} );
} );

describe( 'timeLabel', () => {
	// A stand-in for the site's date(): only the formats the helper uses, in UTC.
	const date = ( format, iso ) => {
		const value = new Date( iso );
		if ( format === 'Y-m-d' ) {
			return value.toISOString().slice( 0, 10 );
		}
		return `${ format }@${ value.toISOString().slice( 0, 16 ) }`;
	};
	const now = new Date( '2026-12-04T15:00:00Z' );

	it( 'shows the time today, the weekday this week and the date before that', () => {
		expect(
			timeLabel( '2026-12-04T10:52:00Z', { date, time: 'H:i' }, now )
		).toBe( 'H:i@2026-12-04T10:52' );
		expect(
			timeLabel( '2026-12-02T10:52:00Z', { date, time: 'H:i' }, now )
		).toBe( 'D@2026-12-02T10:52' );
		expect(
			timeLabel( '2026-11-20T10:52:00Z', { date, time: 'H:i' }, now )
		).toBe( 'j M@2026-11-20T10:52' );
		expect( timeLabel( null, { date, time: 'H:i' }, now ) ).toBe( '' );
	} );
} );
