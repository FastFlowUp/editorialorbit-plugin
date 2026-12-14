/*
 * Plan › Timeline (M1-T51, SCR-PLAN-04): rows, bars and what a drag saves.
 *
 * @covers TC-PLAN-014  (unit part) campaign bars from start to end with their tasks nested beneath; Month by default.
 * @covers TC-PLAN-014c (unit part) the saved zoom is used; `day` shows as Week (R207).
 * @covers TC-PLAN-014d (unit part) "Colour by" Campaign, then Label: task bars take campaign colours, then label colours.
 * @covers TC-PLAN-014e (unit part) folded campaigns come from and go back to `timeline_collapsed`.
 * @covers TC-PLAN-014f (unit part) a campaign bar is editable with `eorb_manage_campaigns`; a task's new bar becomes its PATCH body.
 * @covers TC-PLAN-014g (unit part) without `eorb_manage_campaigns` campaign bars have no handles.
 * @covers TC-PLAN-021  (unit part) a sub-campaign outside its parent's dates warns "Outside the dates of <parent>" on its bar.
 */
import {
	changeErrorMessage,
	collapsedFrom,
	defaultWindow,
	expandedFrom,
	findCampaign,
	parseRowId,
	patchTree,
	rowId,
	taskChanges,
	taskColour,
	taskSpan,
	taskUndo,
	timelineRows,
	zoomFrom,
} from '../timeline-rows';

const TZ = 'UTC';
const RANGE = { start: '2026-11-01', end: '2026-12-31' };

const campaign = ( id, props = {} ) => ( {
	id,
	title: `Campaign ${ id }`,
	status: 'active',
	color: 'violet',
	start_date: '2026-11-01',
	end_date: '2026-11-30',
	health: 'on_track',
	page_url: `admin.php?page=eorb-campaigns&campaign=${ id }`,
	can: { edit: true },
	children: [],
	...props,
} );

const task = ( id, props = {} ) => ( {
	id,
	title: `Task ${ id }`,
	status: 'draft',
	planned_at: '2026-11-12T09:00:00Z',
	due_at: null,
	page_url: `admin.php?page=eorb-task&task=${ id }`,
	can: { edit: true },
	...props,
} );

const options = ( props = {} ) => ( {
	hierarchy: true,
	hasFilters: false,
	range: RANGE,
	timeZone: TZ,
	colourBy: 'campaign',
	canManage: true,
	meta: null,
	...props,
} );

describe( 'zoomFrom', () => {
	it( 'opens on Month and keeps a saved zoom', () => {
		expect( zoomFrom( undefined ) ).toBe( 'month' );
		expect( zoomFrom( 'quarter' ) ).toBe( 'quarter' );
		expect( zoomFrom( 'week' ) ).toBe( 'week' );
		expect( zoomFrom( 'day' ) ).toBe( 'week' );
		expect( zoomFrom( 'year' ) ).toBe( 'month' );
	} );
} );

describe( 'defaultWindow', () => {
	it( 'covers whole periods around today', () => {
		// 4 Dec 2026 is a Friday; weeks start on Monday.
		expect( defaultWindow( '2026-12-04', 'week', 1 ) ).toEqual( {
			start: '2026-11-23',
			end: '2026-12-27',
		} );
		expect( defaultWindow( '2026-12-04', 'month', 1 ) ).toEqual( {
			start: '2026-10-26',
			end: '2027-01-31',
		} );
		expect( defaultWindow( '2026-12-04', 'quarter', 1 ) ).toEqual( {
			start: '2026-09-01',
			end: '2027-08-31',
		} );
	} );
} );

describe( 'row IDs', () => {
	it( 'round-trips campaigns and tasks', () => {
		expect( rowId( 'campaign', 4 ) ).toBe( 'c4' );
		expect( rowId( 'task', 9 ) ).toBe( 't9' );
		expect( parseRowId( 'c4' ) ).toEqual( { kind: 'campaign', id: 4 } );
		expect( parseRowId( 't9' ) ).toEqual( { kind: 'task', id: 9 } );
		expect( parseRowId( 'none' ) ).toBeNull();
	} );
} );

describe( 'taskSpan', () => {
	it( 'is a milestone on the planned day without an earlier due date', () => {
		expect( taskSpan( task( 1 ), TZ ) ).toEqual( {
			start: '2026-11-12',
			end: '2026-11-12',
			kind: 'milestone',
		} );
		expect(
			taskSpan( task( 1, { due_at: '2026-11-20T09:00:00Z' } ), TZ ).kind
		).toBe( 'milestone' );
	} );

	it( 'runs from the due date to the planned date', () => {
		expect(
			taskSpan( task( 1, { due_at: '2026-11-02T17:00:00Z' } ), TZ )
		).toEqual( { start: '2026-11-02', end: '2026-11-12', kind: 'task' } );
	} );

	it( 'is null without a planned date', () => {
		expect( taskSpan( task( 1, { planned_at: null } ), TZ ) ).toBeNull();
	} );
} );

describe( 'taskChanges', () => {
	it( 'moves a milestone’s planned date, keeping its time', () => {
		expect(
			taskChanges(
				task( 1 ),
				{ start: '2026-11-19', end: '2026-11-19' },
				TZ
			)
		).toEqual( {
			planned_at: '2026-11-19T09:00:00Z',
			planned_all_day: false,
		} );
	} );

	it( 'moves both dates of a range, or one when an edge moves', () => {
		const ranged = task( 1, { due_at: '2026-11-02T17:00:00Z' } );
		expect(
			taskChanges(
				ranged,
				{ start: '2026-11-09', end: '2026-11-19' },
				TZ
			)
		).toEqual( {
			planned_at: '2026-11-19T09:00:00Z',
			planned_all_day: false,
			due_at: '2026-11-09T17:00:00Z',
		} );
		expect(
			taskChanges(
				ranged,
				{ start: '2026-11-02', end: '2026-11-15' },
				TZ
			)
		).toEqual( {
			planned_at: '2026-11-15T09:00:00Z',
			planned_all_day: false,
		} );
		expect(
			taskChanges(
				ranged,
				{ start: '2026-11-04', end: '2026-11-12' },
				TZ
			)
		).toEqual( { due_at: '2026-11-04T17:00:00Z' } );
		expect(
			taskChanges(
				ranged,
				{ start: '2026-11-02', end: '2026-11-12' },
				TZ
			)
		).toBeNull();
	} );

	it( 'undoes only what changed', () => {
		const ranged = task( 1, { due_at: '2026-11-02T17:00:00Z' } );
		expect( taskUndo( ranged, { due_at: 'x' } ) ).toEqual( {
			confirm_past_date: true,
			due_at: '2026-11-02T17:00:00Z',
		} );
		expect( taskUndo( ranged, { planned_at: 'x' } ) ).toEqual( {
			confirm_past_date: true,
			planned_at: '2026-11-12T09:00:00Z',
			planned_all_day: false,
		} );
	} );
} );

describe( 'timelineRows', () => {
	const tree = [
		campaign( 1, {
			title: 'Q4 Launch',
			children: [
				campaign( 2, {
					title: 'Launch week',
					color: 'sky',
					start_date: '2026-11-09',
					end_date: '2026-12-15',
					health: 'at_risk',
				} ),
			],
		} ),
		campaign( 3, {
			start_date: '2027-03-01',
			end_date: '2027-03-31',
		} ),
	];

	it( 'nests sub-campaigns and tasks under campaigns', () => {
		const rows = timelineRows(
			[
				task( 10, { campaign: { id: 1, color: 'violet' } } ),
				task( 11, { campaign: { id: 2, color: 'sky' } } ),
				task( 12 ),
			],
			tree,
			options()
		);
		expect( rows.map( ( row ) => row.id ) ).toEqual( [ 'c1', 'none' ] );
		const [ q4 ] = rows;
		expect( q4 ).toMatchObject( {
			kind: 'campaign',
			label: 'Q4 Launch',
			start: '2026-11-01',
			end: '2026-11-30',
			color: 'violet',
			health: 'on-track',
			editable: true,
		} );
		expect( q4.children.map( ( row ) => row.id ) ).toEqual( [
			't10',
			'c2',
		] );
		expect( q4.children[ 1 ].children[ 0 ] ).toMatchObject( {
			id: 't11',
			kind: 'milestone',
			start: '2026-11-12',
			color: 'sky',
			status: 'draft',
			editable: true,
		} );
		expect( rows[ 1 ] ).toMatchObject( {
			label: 'No campaign',
			editable: false,
		} );
	} );

	it( 'warns on a sub-campaign outside its parent’s dates', () => {
		const rows = timelineRows( [], tree, options() );
		const launch = rows[ 0 ].children[ 0 ];
		expect( launch.id ).toBe( 'c2' );
		expect( launch.warning ).toBe( 'Outside the dates of Q4 Launch' );
		expect( rows[ 0 ].warning ).toBeUndefined();
	} );

	it( 'leaves out empty campaigns outside the window, and all empty ones with filters', () => {
		expect(
			timelineRows( [], tree, options() ).map( ( row ) => row.id )
		).toEqual( [ 'c1' ] );
		expect(
			timelineRows( [], tree, options( { hasFilters: true } ) )
		).toEqual( [] );
	} );

	it( 'lists the same rows flat with hierarchy off', () => {
		const rows = timelineRows(
			[ task( 11, { campaign: { id: 2 } } ), task( 12 ) ],
			tree,
			options( { hierarchy: false } )
		);
		expect( rows.map( ( row ) => row.id ) ).toEqual( [
			'c1',
			'c2',
			't11',
			't12',
		] );
		expect( rows.every( ( row ) => ! row.children ) ).toBe( true );
	} );

	it( 'gives campaign bars no handles without eorb_manage_campaigns', () => {
		const rows = timelineRows( [], tree, options( { canManage: false } ) );
		expect( rows[ 0 ].editable ).toBe( false );
		expect( rows[ 0 ].children[ 0 ].editable ).toBe( false );
	} );

	it( 'keeps published tasks and tasks people can’t edit in place', () => {
		const rows = timelineRows(
			[
				task( 20, { status: 'published' } ),
				task( 21, { can: { edit: false } } ),
			],
			[],
			options()
		);
		expect( rows[ 0 ].children.map( ( row ) => row.editable ) ).toEqual( [
			false,
			false,
		] );
	} );
} );

describe( 'taskColour', () => {
	const meta = {
		statuses: [ { slug: 'legal', color: '#123456' } ],
		label_types: [ { slug: 'topic' }, { slug: 'channel' } ],
	};

	it( 'uses the campaign colour by default', () => {
		expect(
			taskColour( { campaign: { id: 1, color: 'rose' } }, 'campaign' )
		).toBe( 'rose' );
		expect(
			taskColour( { campaign: { id: 1 } }, 'campaign', {
				campaigns: new Map( [ [ 1, { color: 'green' } ] ] ),
			} )
		).toBe( 'green' );
		expect( taskColour( {}, 'campaign' ) ).toBeUndefined();
	} );

	it( 'uses the status colour', () => {
		expect( taskColour( { status: 'scheduled' }, 'status', meta ) ).toBe(
			'var(--eo-color-status-scheduled-dot)'
		);
		expect(
			taskColour( { status: 'draft', is_sent_back: true }, 'status' )
		).toBe( 'var(--eo-color-status-needs-changes-dot)' );
		expect(
			taskColour( { status: 'legal' }, 'status', {
				statuses: meta.statuses,
			} )
		).toBe( '#123456' );
	} );

	it( 'gives each label one stable colour, first label type first', () => {
		const context = { labelTypes: meta.label_types };
		const a = taskColour(
			{ labels: { channel: [ 'web' ], topic: [ 'ai' ] } },
			'label',
			context
		);
		const b = taskColour(
			{ labels: { topic: [ 'ai' ] } },
			'label',
			context
		);
		expect( a ).toBe( b );
		expect( typeof a ).toBe( 'string' );
		expect(
			taskColour( { labels: {} }, 'label', context )
		).toBeUndefined();
	} );

	it( 'gives each assignee one stable colour', () => {
		expect( taskColour( { assignee: { id: 7 } }, 'assignee' ) ).toBe(
			taskColour( { assignee: { id: 7 } }, 'assignee' )
		);
		expect( taskColour( {}, 'assignee' ) ).toBeUndefined();
	} );
} );

describe( 'folded campaigns', () => {
	const rows = [
		{
			id: 'c1',
			children: [
				{ id: 't5' },
				{ id: 'c2', children: [ { id: 't6' } ] },
			],
		},
		{ id: 'none', children: [ { id: 't7' } ] },
	];

	it( 'opens every campaign that isn’t kept folded', () => {
		expect( expandedFrom( rows, [] ) ).toEqual( [ 'c1', 'c2', 'none' ] );
		expect( expandedFrom( rows, [ 2 ] ) ).toEqual( [ 'c1', 'none' ] );
	} );

	it( 'keeps folded campaigns, shown or not', () => {
		expect( collapsedFrom( rows, [ 'c1', 'none' ], [ 9 ] ) ).toEqual( [
			2, 9,
		] );
		expect( collapsedFrom( rows, [ 'c1', 'c2' ], [ 2 ] ) ).toEqual( [] );
	} );
} );

describe( 'tree helpers', () => {
	it( 'finds and changes a campaign anywhere in the tree', () => {
		const tree = [ campaign( 1, { children: [ campaign( 2 ) ] } ) ];
		const next = patchTree( tree, 2, { end_date: '2026-12-31' } );
		expect( findCampaign( next, 2 ).end_date ).toBe( '2026-12-31' );
		expect( findCampaign( tree, 2 ).end_date ).toBe( '2026-11-30' );
		expect( findCampaign( next, 5 ) ).toBeNull();
	} );
} );

describe( 'changeErrorMessage', () => {
	it( 'says the server’s reason or asks to try again', () => {
		expect( changeErrorMessage( null ) ).toBe(
			'Couldn’t change the dates. Try again.'
		);
		expect(
			changeErrorMessage( {
				code: 'rest_invalid_param',
				data: { params: { end_date: 'End must be after start.' } },
			} )
		).toBe( 'End must be after start.' );
		expect( changeErrorMessage( { code: 'eorb_publish_gate' } ) ).toBe(
			'Needs approval before publishing'
		);
	} );
} );
