/*
 * "Where to publish" card helpers (SCR-WF-10, SCR-WF-19, M2-T39, M2-T58).
 *
 * @covers TC-HUB-010f the card label for draft, scheduled + unapproved, scheduled, live, failed,
 *         out of sync and removed.
 * @covers TC-HUB-010c (unit part) "Scheduled · after approval" uses the amber-outline pill; no
 *         "Sync", "destination" or "target" in the words.
 * @covers TC-HUB-011  (unit part) overrides are sent as changed keys; a reset sends null; the
 *         canonical's "Parameter not allowed" error lands on its field.
 * @covers TC-HUB-011c (unit part) 409 eorb_slug_in_use shows "Web address in use; it will be saved as …".
 * @covers TC-HUB-002o (unit part) field_ignored warnings name the fields the site didn't save, with why.
 * @covers TC-HUB-016c (unit part) Update on site is disabled while publishing is paused.
 */
import {
	actionError,
	bare,
	cardDate,
	driftSentence,
	drawerErrors,
	overrideChanges,
	overrideSummary,
	statusPill,
	updateBlockedReason,
	postingTo,
	relaySentence,
	failedSentence,
	ignoredFieldsSentence,
	formatSiteTime,
	otherZoneNote,
	zoneOffsetAt,
} from '../model';
import { getSettings, setSettings } from '@wordpress/date';
import { addChoices } from '../AddSitesDialog';

jest.mock(
	'@editorialorbit/ui',
	() =>
		new Proxy(
			{},
			{
				get: ( target, key ) =>
					key === '__esModule' ? false : () => null,
			}
		),
	{ virtual: true }
);
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

describe( 'status pills', () => {
	it( 'labels every display status', () => {
		const labels = {
			draft: 'Draft',
			scheduled_after_approval: 'Scheduled · after approval',
			scheduled: 'Scheduled',
			live: 'Live',
			failed: 'Couldn’t publish',
			out_of_sync: 'Changed on the site',
			removed: 'Removed',
			unscheduled: 'Unscheduled · needs approval again',
			blocked_environment: 'Not sent: this is a staging site',
		};
		Object.entries( labels ).forEach( ( [ status, label ] ) => {
			expect( statusPill( status ).label ).toBe( label );
			expect( label ).not.toMatch( /sync|destination|target/i );
		} );
		expect( statusPill( 'scheduled_after_approval' ).afterApproval ).toBe(
			true
		);
		expect( statusPill( 'out_of_sync' ).flag ).toBe( 'changed-on-site' );
	} );
} );

describe( 'card lines', () => {
	it( 'sums up what this site gets differently', () => {
		expect(
			overrideSummary( {
				overrides: { title: 'X', featured_media: 4 },
				seo_overrides: {},
			} )
		).toBe( 'Title changed for this site · Own image for this site' );
		expect( overrideSummary( { overrides: {} } ) ).toBe( '' );
	} );

	it( 'says why Update on site is off', () => {
		expect(
			updateBlockedReason( {
				paused: true,
				canPublish: true,
				target: {},
			} )
		).toBe( 'Publishing is paused' );
		expect(
			updateBlockedReason( {
				paused: false,
				canPublish: true,
				target: { display_status: 'scheduled_after_approval' },
			} )
		).toBe( 'Approve the task first' );
		expect(
			updateBlockedReason( {
				paused: false,
				canPublish: true,
				target: { display_status: 'live', sync_from_master: true },
			} )
		).toBe( '' );
	} );

	it( 'tells who changed the post on the site', () => {
		const target = {
			site: { name: 'blog.lumen.com' },
			drift: {
				state: 'edited',
				detail: {
					editor: { name: 'Ana Ruiz' },
					at: '2026-11-17T08:14:00Z',
				},
			},
		};
		expect( driftSentence( target, () => '08:14' ) ).toBe(
			'Ana Ruiz changed the post on blog.lumen.com at 08:14.'
		);
		expect(
			driftSentence(
				{ ...target, drift: { state: 'trashed', detail: {} } },
				() => ''
			)
		).toBe( 'Someone moved the post to the trash on blog.lumen.com.' );
		expect( driftSentence( { drift: null }, () => '' ) ).toBe( '' );
	} );

	it( 'picks the date to show', () => {
		expect(
			cardDate( { status: 'live', published_at: '2026-11-17T09:00:00Z' } )
		).toEqual( { iso: '2026-11-17T09:00:00Z', kind: 'published' } );
		expect(
			cardDate( {
				status: 'draft',
				effective: { scheduled_at: '2026-11-18T09:00:00Z' },
			} ).kind
		).toBe( 'planned' );
		expect( cardDate( { status: 'draft', effective: {} } ) ).toBeNull();
		expect( bare( 'https://blog.test/a/' ) ).toBe( 'blog.test/a' );
	} );
} );

describe( 'Options for one site', () => {
	it( 'sends changed keys and null for a reset', () => {
		const before = {
			overrides: { title: 'Old', slug: 'x' },
			seo_overrides: { title: 'S' },
		};
		const draft = {
			overrides: { slug: 'y', featured_media: 9, featured_alt: 'Chart' },
			seo_overrides: { title: 'S' },
		};
		expect( overrideChanges( before, draft ) ).toEqual( {
			overrides: {
				title: null,
				slug: 'y',
				featured_media: 9,
				featured_alt: 'Chart',
			},
			seo_overrides: {},
		} );
	} );

	it( 'puts field errors on their fields', () => {
		expect(
			drawerErrors( {
				code: 'rest_invalid_param',
				data: {
					params: {
						'targets[0].overrides.canonical':
							'Parameter not allowed: utm_source',
						'targets[0].seo_overrides.canonical': 'Nope',
					},
				},
			} )
		).toEqual( {
			canonical: 'Parameter not allowed: utm_source',
			'seo.canonical': 'Nope',
		} );
		expect(
			drawerErrors( {
				code: 'eorb_slug_in_use',
				message: '',
				data: { suggested: 'q4-2' },
			} ).slug
		).toBe( 'Web address in use; it will be saved as q4-2' );
	} );

	it( 'names the site it couldn’t reach', () => {
		expect(
			actionError( { code: 'eorb_site_unreachable' }, 'Lumen Blog' )
		).toBe( 'Couldn’t reach Lumen Blog' );
	} );
} );

describe( 'Add a site', () => {
	it( 'ticks production sites and leaves staging ones unticked', () => {
		const result = addChoices(
			[
				{ id: 1, name: 'Main', is_local: true },
				{ id: 2, name: 'Blog', environment: 'production' },
				{ id: 3, name: 'Staging', environment: 'staging' },
				{ id: 4, name: 'EMEA', environment: 'production' },
			],
			[ { site: { id: 4 } } ]
		);
		expect( result.choices.map( ( s ) => s.id ) ).toEqual( [ 2, 3, 4 ] );
		expect( result.ticked ).toEqual( [ 2 ] );
		expect( result.choices.find( ( s ) => s.id === 4 ).added ).toBe( true );
	} );
} );

// @covers TC-CLD-010 (unit part): the card waits for the relay with the attempt number.
describe( 'publishing relay (R612)', () => {
	it( 'says the card waits for the relay, with the attempt', () => {
		expect( statusPill( 'relaying' ).label ).toBe( 'Waiting to deliver' );
		const site = { host: 'blog.lumen.com', name: 'Lumen Blog' };
		expect( relaySentence( { relay: { attempts: 3 } }, site ) ).toBe(
			'Waiting to deliver to Lumen Blog (attempt 3)'
		);
		expect(
			relaySentence(
				{ relay: { attempts: 0 } },
				{ host: 'blog.lumen.com' }
			)
		).toBe( 'Waiting to deliver to blog.lumen.com' );
		expect( relaySentence( { relay: null }, site ) ).toBe( '' );
	} );
} );

describe( 'the Failed card note (R740)', () => {
	const site = { host: 'blog.lumen.com', name: 'Lumen Blog' };

	it( 'says a site that never answered can’t be reached, not that it refused', () => {
		const text = failedSentence(
			{
				failure: 'unreachable',
				last_error:
					'It didn’t answer. Try again when it’s back online.',
			},
			site
		);
		expect( text ).toBe(
			'Can’t reach Lumen Blog. It didn’t answer, so try again when it’s back online.'
		);
		expect( text ).not.toMatch( /accept/ );
	} );

	it( 'says a site that answered didn’t accept the post, with its reason', () => {
		expect(
			failedSentence(
				{
					failure: 'rejected',
					last_error: 'It has no “Case studies” post type.',
				},
				site
			)
		).toBe(
			'Lumen Blog didn’t accept the post. It has no “Case studies” post type.'
		);
		expect( failedSentence( { last_error: null }, site ) ).toBe(
			'Lumen Blog didn’t accept the post.'
		);
	} );
} );

describe( 'ignoredFieldsSentence', () => {
	const site = { name: 'Lumen Blog', host: 'blog.lumen.test' };

	it( 'is empty when the site saved every field', () => {
		expect( ignoredFieldsSentence( { warnings: [] }, site ) ).toBe( '' );
		expect(
			ignoredFieldsSentence(
				{ warnings: [ { code: 'media_failed', field: '' } ] },
				site
			)
		).toBe( '' );
	} );

	it( 'names the fields by label, once each, and says why', () => {
		const text = ignoredFieldsSentence(
			{
				warnings: [
					{
						code: 'field_ignored',
						field: 'meta.region',
						label: 'Region',
					},
					{ code: 'field_ignored', field: 'meta.score' },
					{
						code: 'field_ignored',
						field: 'meta.region',
						label: 'Region',
					},
					{ code: 'media_failed', field: '' },
				],
			},
			site
		);
		expect( text ).toMatch(
			/^Lumen Blog didn’t save these fields: Region, score\. /
		);
		expect( text ).toMatch( /keeps its own value/ );
		expect( text ).not.toMatch( /field_ignored|meta\.|target|sync/i );
	} );

	it( 'uses the singular for one field', () => {
		expect(
			ignoredFieldsSentence(
				{
					warnings: [
						{
							code: 'field_ignored',
							field: 'meta.region',
							label: 'Region',
						},
					],
				},
				site
			)
		).toMatch( /^Lumen Blog didn’t save this field: Region\./ );
	} );
} );

// R953: a site card names the site; its address shows only when it has no name.
describe( 'postingTo', () => {
	it( 'says what a named site is and where an unnamed one is', () => {
		expect(
			postingTo( { name: 'Northwind News', host: 'localhost:8980' } )
		).toBe( 'Connected site' );
		expect( postingTo( { name: ' ', host: 'localhost:8980' } ) ).toBe(
			'Posting to localhost:8980'
		);
	} );
} );

/*
 * @covers TC-HUB-010g (unit part) card times use this site's time zone and date format; a
 *         connected site on another clock adds "… in {site}’s time ({zone})".
 */
describe( 'card times (R980)', () => {
	const defaults = getSettings();
	const use = ( timezone, formats = {} ) =>
		setSettings( {
			...defaults,
			formats: { ...defaults.formats, ...formats },
			timezone: { ...defaults.timezone, ...timezone },
		} );
	afterEach( () => setSettings( defaults ) );

	it( 'formats in this site’s zone and Settings › General formats', () => {
		use( { string: '', offset: 0 } );
		expect( formatSiteTime( '2026-12-17T09:00:00Z' ) ).toBe(
			'December 17, 2026 9:00 am'
		);
		expect( formatSiteTime( '2026-12-17T09:00:00Z', 'time' ) ).toBe(
			'9:00 am'
		);
		use( { string: '', offset: 2 }, { datetime: 'D j M, H:i' } );
		expect( formatSiteTime( '2026-12-17T09:00:00Z' ) ).toBe(
			'Thu 17 Dec, 11:00'
		);
		expect( formatSiteTime( 'nonsense' ) ).toBe( '' );
		expect( formatSiteTime( null ) ).toBe( '' );
	} );

	it( 'notes the connected site’s own time when its clock differs', () => {
		use( { string: '', offset: 0 } );
		const site = { name: 'Lumen Europe', timezone: 'Europe/Paris' };
		expect( otherZoneNote( '2026-12-17T09:00:00Z', site ) ).toBe(
			'10:00 am in Lumen Europe’s time (CET)'
		);
		// Summer: Paris is two hours ahead.
		expect( otherZoneNote( '2026-07-17T09:00:00Z', site ) ).toBe(
			'11:00 am in Lumen Europe’s time (CEST)'
		);
	} );

	it( 'adds the day when it is another day there', () => {
		use( { string: '', offset: 0 } );
		expect(
			otherZoneNote( '2026-12-17T20:00:00Z', {
				name: 'Lumen Tokyo',
				timezone: 'Asia/Tokyo',
			} )
		).toBe( 'December 18, 2026 5:00 am in Lumen Tokyo’s time (UTC+09:00)' );
	} );

	it( 'takes UTC offsets and names the site by its address when unnamed', () => {
		use( { string: '', offset: 0 } );
		expect(
			otherZoneNote( '2026-12-17T09:00:00Z', {
				host: 'help.lumen.example',
				timezone: '-05:00',
			} )
		).toBe( '4:00 am in help.lumen.example’s time (UTC-05:00)' );
	} );

	it( 'says nothing when the clocks agree, or the zone is unknown', () => {
		use( { string: 'Europe/Berlin', offset: 1 } );
		const at = '2026-12-17T09:00:00Z';
		expect(
			otherZoneNote( at, { name: 'Paris', timezone: 'Europe/Paris' } )
		).toBe( '' );
		use( { string: '', offset: 0 } );
		expect( otherZoneNote( at, { name: 'UTC', timezone: 'UTC' } ) ).toBe(
			''
		);
		expect( otherZoneNote( at, { name: 'X', timezone: '' } ) ).toBe( '' );
		expect(
			otherZoneNote( at, { name: 'X', timezone: 'Mars/Olympus' } )
		).toBe( '' );
		expect( otherZoneNote( 'bad', { timezone: 'Europe/Paris' } ) ).toBe(
			''
		);
	} );

	it( 'reads offsets', () => {
		const at = Date.parse( '2026-12-17T09:00:00Z' );
		expect( zoneOffsetAt( at, '+05:30' ) ).toBe( 330 );
		expect( zoneOffsetAt( at, 'America/New_York' ) ).toBe( -300 );
		expect( zoneOffsetAt( at, '' ) ).toBeNull();
	} );
} );
