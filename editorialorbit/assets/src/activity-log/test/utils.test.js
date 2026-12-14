/**
 * Activity log helpers (SCR-CORE-03, EO-WF-017). Covers TC-WF-017b (the filters' query).
 */
import {
	addDays,
	eventParts,
	groupByDay,
	isFiltered,
	queryFromState,
	rangeDates,
	stateFromSearch,
	urlWithState,
	valueText,
} from '../utils';

describe( 'dates', () => {
	it( 'moves across months and years', () => {
		expect( addDays( '2026-12-04', -6 ) ).toBe( '2026-11-28' );
		expect( addDays( '2026-01-01', -1 ) ).toBe( '2025-12-31' );
	} );

	it( 'turns presets into whole days ending today', () => {
		expect( rangeDates( '7d', '2026-12-04' ) ).toEqual( {
			from: '2026-11-28',
			to: '2026-12-04',
		} );
		expect( rangeDates( 'today', '2026-12-04' ) ).toEqual( {
			from: '2026-12-04',
			to: '2026-12-04',
		} );
		expect( rangeDates( '', '2026-12-04' ) ).toEqual( {} );
	} );
} );

describe( 'URL state', () => {
	it( 'defaults to the last 7 days', () => {
		expect( stateFromSearch( '?page=eorb-settings&tab=activity' ) ).toEqual(
			{ filters: { when: '7d' }, search: '' }
		);
	} );

	it( 'reads lists, dates and the search', () => {
		expect(
			stateFromSearch(
				'?range=30d&user=3,0&type=task,steps&campaign=9&q=launch&from=2026-11-01'
			)
		).toEqual( {
			filters: {
				when: '30d',
				dates: { from: '2026-11-01' },
				people: [ '3', '0' ],
				type: [ 'task', 'steps' ],
				campaign: [ '9' ],
			},
			search: 'launch',
		} );
	} );

	it( 'keeps "all time" when the range is cleared', () => {
		expect( stateFromSearch( '?range=' ).filters ).toEqual( {} );
	} );

	it( 'round-trips through the URL and keeps page and tab', () => {
		const filters = {
			when: '90d',
			people: [ '5' ],
			type: [ 'publishing' ],
		};
		const url = urlWithState(
			'http://example.test/wp-admin/admin.php?page=eorb-settings&tab=activity&user=1',
			filters,
			'faq'
		);
		const parsed = new URL( url );
		expect( parsed.searchParams.get( 'page' ) ).toBe( 'eorb-settings' );
		expect( parsed.searchParams.get( 'tab' ) ).toBe( 'activity' );
		expect( stateFromSearch( parsed.search ) ).toEqual( {
			filters,
			search: 'faq',
		} );
	} );
} );

describe( 'queryFromState', () => {
	it( 'builds the REST query', () => {
		expect(
			queryFromState(
				{
					when: '7d',
					people: [ '0', '4', 'x' ],
					type: [ 'task' ],
					workflow: [ '2' ],
					campaign: [ '0', '7' ],
				},
				'  launch  ',
				'2026-12-04'
			)
		).toEqual( {
			from: '2026-11-28',
			to: '2026-12-04',
			user: [ 0, 4 ],
			type: [ 'task' ],
			workflow: [ 2 ],
			campaign: [ 7 ],
			q: 'launch',
		} );
	} );

	it( 'lets chosen dates win over the preset', () => {
		expect(
			queryFromState(
				{ when: '7d', dates: { from: '2026-01-01', to: '2026-01-31' } },
				'',
				'2026-12-04'
			)
		).toEqual( { from: '2026-01-01', to: '2026-01-31' } );
	} );

	it( 'asks for everything with no filters', () => {
		expect( queryFromState( {}, '', '2026-12-04' ) ).toEqual( {} );
	} );
} );

describe( 'isFiltered', () => {
	it( 'ignores the default range', () => {
		expect( isFiltered( { when: '7d' }, '' ) ).toBe( false );
		expect( isFiltered( { when: '30d' }, '' ) ).toBe( true );
		expect( isFiltered( { when: '7d' }, 'faq' ) ).toBe( true );
	} );
} );

describe( 'groupByDay', () => {
	it( 'groups consecutive entries of a day, newest first', () => {
		const entries = [
			{ id: 3, created_at: '2026-12-04T10:00:00+00:00' },
			{ id: 2, created_at: '2026-12-04T09:00:00+00:00' },
			{ id: 1, created_at: '2026-12-02T09:00:00+00:00' },
		];
		const groups = groupByDay( entries, ( iso ) => iso.slice( 0, 10 ) );
		expect( groups.map( ( group ) => group.day ) ).toEqual( [
			'2026-12-04',
			'2026-12-02',
		] );
		expect( groups[ 0 ].entries.map( ( entry ) => entry.id ) ).toEqual( [
			3, 2,
		] );
	} );
} );

describe( 'eventParts', () => {
	it( 'links the task and keeps the reason for publishing without approval', () => {
		expect(
			eventParts( {
				label: 'Published without approval',
				task: {
					id: 7,
					ref: 'TSK-7',
					title: 'Outage',
					url: '/t/7',
				},
				campaign: { id: 2, ref: 'CPN-2', title: 'Launch' },
				meta: { reason: 'Outage notice' },
			} )
		).toEqual( {
			label: 'Published without approval',
			object: { title: 'Outage', ref: 'TSK-7', url: '/t/7' },
			reason: 'Outage notice',
		} );
	} );

	it( 'falls back to the campaign, then to nothing', () => {
		expect(
			eventParts( {
				label: 'Created the campaign',
				campaign: { id: 2, ref: 'CPN-2', title: 'Launch' },
			} ).object
		).toEqual( { title: 'Launch', ref: 'CPN-2' } );
		expect( eventParts( { label: 'Saved settings' } ).object ).toBeNull();
	} );
} );

describe( 'valueText', () => {
	it( 'shows plain values and objects as JSON', () => {
		expect( valueText( null ) ).toBe( '' );
		expect( valueText( 'draft' ) ).toBe( 'draft' );
		expect( valueText( 3 ) ).toBe( '3' );
		expect( valueText( { status: 'draft' } ) ).toBe( '{"status":"draft"}' );
	} );
} );

describe( 'By agent (EO-AGT-009)', () => {
	// @covers TC-AGT-009b (unit part) the By agent filter asks for source=agent and survives the URL.
	it( 'asks for agent changes only and keeps the filter in the URL', () => {
		expect(
			queryFromState( { agent: true }, '', '2026-12-06' ).source
		).toEqual( [ 'agent' ] );
		expect( queryFromState( {}, '', '2026-12-06' ).source ).toBeUndefined();
		const url = urlWithState(
			'https://lumen.test/wp-admin/admin.php?page=eorb-settings&tab=activity-log',
			{ agent: true },
			''
		);
		expect( url ).toContain( 'agent=1' );
		expect( stateFromSearch( new URL( url ).search ).filters.agent ).toBe(
			true
		);
	} );
} );
