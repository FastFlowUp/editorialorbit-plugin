/*
 * Publish tab helpers (M1-T95, SCR-WF-10, ux-guidelines §5.1).
 *
 * @covers TC-WF-005b (unit part) Schedule/Publish are locked with "Needs approval before
 *         publishing" until the Approval check passes.
 * @covers TC-WF-006 (unit part) an approved task with a future publish time offers Schedule;
 *         a Scheduled one offers Unschedule and "Publishes …".
 * @covers TC-WF-006g (unit part) without publishing rights there is no Schedule button and the
 *         reason is "You don't have permission to publish".
 * @covers TC-WF-005h (unit part) without a run (Workflows off) Schedule and Publish are offered directly.
 */
import {
	bareUrl,
	cardState,
	checkItems,
	headerPublish,
	lockReason,
	postPermalink,
	refusalItems,
	siteHost,
	siteLabel,
	toWall,
	wallToIso,
} from '../model';

const NOW = Date.parse( '2026-12-04T12:00:00Z' );
const FUTURE = '2026-12-17T10:00:00Z';
const PAST = '2026-12-01T10:00:00Z';

const run = ( passed, extra = {} ) => ( {
	gate: { passed, reasons: passed ? [] : [ 'approval_pending' ] },
	current_step: {
		is_approval: true,
		assignees: [ { name: 'Approver' } ],
	},
	...extra,
} );

const task = ( overrides = {} ) => ( {
	id: 19,
	post_id: 30,
	status: 'in-review',
	post_status: 'eorb-in-review',
	planned_at: null,
	scheduled_at: null,
	published_at: null,
	can: { edit: true, publish: true },
	run: run( false ),
	...overrides,
} );

describe( 'site time zone', () => {
	it( 'turns an instant into the picker’s wall clock and back', () => {
		expect( toWall( '2026-12-17T10:00:00Z', 'Europe/Berlin' ) ).toBe(
			'2026-12-17T11:00'
		);
		expect( wallToIso( '2026-12-17T11:00', 'Europe/Berlin' ) ).toBe(
			'2026-12-17T10:00:00Z'
		);
		expect( wallToIso( '2026-07-01T09:30', 'America/New_York' ) ).toBe(
			'2026-07-01T13:30:00Z'
		);
		expect( wallToIso( '2026-07-01T09:30', 'UTC' ) ).toBe(
			'2026-07-01T09:30:00Z'
		);
	} );

	it( 'returns null for empty or bad values', () => {
		expect( toWall( null, 'UTC' ) ).toBeNull();
		expect( wallToIso( '2026-07-01', 'UTC' ) ).toBeNull();
	} );
} );

describe( 'cardState', () => {
	it( 'says when there is no post', () => {
		expect( cardState( task( { post_id: null } ), NOW ).state ).toBe(
			'no-post'
		);
	} );

	it( 'shows "Scheduled · after approval" for a future time before approval (R44)', () => {
		expect( cardState( task( { planned_at: FUTURE } ), NOW ) ).toEqual( {
			state: 'after-approval',
			at: FUTURE,
		} );
		expect( cardState( task( { planned_at: PAST } ), NOW ).state ).toBe(
			'not-scheduled'
		);
	} );

	it( 'follows approved, scheduled and published', () => {
		expect(
			cardState( task( { status: 'approved', planned_at: FUTURE } ), NOW )
		).toEqual( { state: 'ready', at: FUTURE } );
		expect(
			cardState(
				task( {
					status: 'scheduled',
					post_status: 'future',
					scheduled_at: FUTURE,
				} ),
				NOW
			)
		).toEqual( { state: 'scheduled', at: FUTURE } );
		expect(
			cardState(
				task( {
					status: 'published',
					post_status: 'publish',
					published_at: PAST,
				} ),
				NOW
			)
		).toEqual( { state: 'published', at: PAST } );
	} );
} );

describe( 'Approval check', () => {
	it( 'locks Schedule and Publish until approved (TC-WF-005b)', () => {
		expect( lockReason( task() ) ).toBe(
			'Needs approval before publishing'
		);
		expect( checkItems( task() )[ 0 ] ).toMatchObject( {
			id: 'approval',
			status: 'blocking',
			description: 'Waiting for Approver',
		} );
	} );

	it( 'names the missing permission (TC-WF-006g)', () => {
		const maya = task( {
			status: 'approved',
			run: run( true ),
			can: { edit: true, publish: false },
		} );
		expect( lockReason( maya ) ).toBe(
			'You don’t have permission to publish'
		);
		expect( checkItems( maya ).map( ( item ) => item.status ) ).toEqual( [
			'blocking',
			'done',
		] );
		expect( headerPublish( maya, NOW ).primary ).toBeNull();
	} );

	it( 'is open without a run (no steps for this type)', () => {
		expect( lockReason( task( { run: null } ) ) ).toBe( '' );
	} );

	it( 'publishes directly without a run (Workflows off, TC-WF-005h)', () => {
		const draft = task( {
			status: 'draft',
			post_status: 'draft',
			run: null,
		} );
		expect( cardState( draft, NOW ) ).toEqual( {
			state: 'ready',
			at: null,
		} );
		expect( headerPublish( draft, NOW ).primary ).toBe( 'publish' );
		expect( checkItems( draft ).map( ( item ) => item.id ) ).toEqual( [
			'permission',
		] );

		const later = { ...draft, planned_at: FUTURE };
		expect( cardState( later, NOW ) ).toEqual( {
			state: 'ready',
			at: FUTURE,
		} );
		expect( headerPublish( later, NOW ).primary ).toBe( 'schedule' );
		expect(
			headerPublish( { ...draft, can: { publish: false } }, NOW ).primary
		).toBeNull();
	} );

	it( 'turns a refusal into rows', () => {
		expect(
			refusalItems(
				{
					code: 'eorb_publish_gate',
					data: { reasons: [ 'approval_pending' ] },
				},
				task()
			)
		).toEqual( [
			expect.objectContaining( { id: 'approval', status: 'blocking' } ),
		] );
		expect(
			refusalItems(
				{
					code: 'eorb_transition_invalid',
					data: {
						missing: [
							{ key: 'planned_at', label: 'Publish date' },
						],
					},
				},
				task( { run: run( true ) } )
			)
		).toEqual( [
			expect.objectContaining( {
				label: 'Publish date',
				status: 'missing',
			} ),
			expect.objectContaining( { id: 'approved', status: 'done' } ),
		] );
		expect( refusalItems( { code: 'rest_forbidden' }, task() ) ).toBeNull();
	} );
} );

describe( 'headerPublish (ux-guidelines §5.1)', () => {
	const approved = ( extra ) =>
		task( { status: 'approved', run: run( true ), ...extra } );

	it( 'offers Schedule with a future time, else Publish', () => {
		expect(
			headerPublish( approved( { planned_at: FUTURE } ), NOW ).primary
		).toBe( 'schedule' );
		expect( headerPublish( approved(), NOW ).primary ).toBe( 'publish' );
		expect(
			headerPublish( approved( { planned_at: PAST } ), NOW ).primary
		).toBe( 'publish' );
	} );

	it( 'gives no primary while in review', () => {
		expect( headerPublish( task( { planned_at: FUTURE } ), NOW ) ).toEqual(
			{
				primary: null,
				scheduledAt: null,
				unschedule: false,
				view: false,
			}
		);
	} );

	it( 'shows "Publishes …" and Unschedule while Scheduled; View once live', () => {
		expect(
			headerPublish(
				approved( {
					status: 'scheduled',
					post_status: 'future',
					scheduled_at: FUTURE,
				} ),
				NOW
			)
		).toMatchObject( { scheduledAt: FUTURE, unschedule: true } );
		expect(
			headerPublish(
				approved( { status: 'published', post_status: 'publish' } ),
				NOW
			).view
		).toBe( true );
	} );
} );

describe( 'addresses', () => {
	it( 'builds the pretty permalink of a draft', () => {
		expect(
			postPermalink( {
				status: 'draft',
				link: 'http://site/?p=30',
				slug: '',
				generated_slug: 'year-in-review',
				permalink_template: 'http://site/2026/12/%postname%/',
			} )
		).toBe( 'http://site/2026/12/year-in-review/' );
		expect(
			postPermalink( { status: 'publish', link: 'http://site/a/' } )
		).toBe( 'http://site/a/' );
		expect( postPermalink( null ) ).toBe( '' );
	} );

	it( 'names this site by its host', () => {
		expect( siteHost( { adminUrl: 'https://lumen.com/wp-admin/' } ) ).toBe(
			'lumen.com'
		);
		expect( siteHost( {} ) ).toBe( '' );
	} );

	it( 'names this site by its title, else its host (R953)', () => {
		expect(
			siteLabel( {
				siteName: ' Lumen Daily ',
				adminUrl: 'http://localhost:8888/wp-admin/',
			} )
		).toBe( 'Lumen Daily' );
		expect(
			siteLabel( {
				siteName: '',
				adminUrl: 'http://localhost:8888/wp-admin/',
			} )
		).toBe( 'localhost:8888' );
	} );
} );

describe( 'bareUrl', () => {
	it( 'drops the scheme and shows a non-Latin slug in its own script', () => {
		expect(
			bareUrl(
				'https://lumen.com/qa-%e2%9c%a8-%d9%85%d8%b1%d8%ad%d8%a8%d8%a7/'
			)
		).toBe( 'lumen.com/qa-✨-مرحبا/' );
	} );

	it( 'keeps a malformed address as it is', () => {
		expect( bareUrl( 'http://lumen.com/100%-sure/' ) ).toBe(
			'lumen.com/100%-sure/'
		);
	} );
} );
