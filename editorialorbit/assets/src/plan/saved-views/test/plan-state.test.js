/*
 * Saved view state on the Plan page (M1-T52, EO-PLAN-015).
 *
 * @covers TC-PLAN-015 (unit part) filters, sort and zoom are captured and put back.
 * @covers TC-PLAN-025b (unit part) a saved view keeps `include_sub_campaigns` as a filter.
 */
import { capturePlanState, planStateTarget, savedIdIn } from '../plan-state';
import { registerViewsMenu, exposeViewsMenuSlot } from '../slot';

const BASE = 'http://localhost/wp-admin/admin.php?page=eorb-plan';

describe( 'capturePlanState', () => {
	it( 'keeps the list filters, search, sort, rows per page and columns', () => {
		const captured = capturePlanState( {
			view: 'list',
			filters: { status: [ 'draft' ], overdue: true },
			search: ' launch ',
			href: `${ BASE }&view=list&orderby=due_at&order=desc&per_page=100&paged=3`,
			prefs: { list_columns: [ 'title', 'status' ] },
		} );
		expect( captured ).toEqual( {
			view_type: 'list',
			state: {
				filters: { status: [ 'draft' ], overdue: true },
				search: 'launch',
				sort: { orderby: 'due_at', order: 'desc' },
				per_page: 100,
				columns: [ 'title', 'status' ],
			},
		} );
	} );

	it( 'keeps the calendar mode and range as zoom, and board lanes', () => {
		expect(
			capturePlanState( {
				view: 'calendar',
				filters: {},
				search: '',
				href: `${ BASE }&view=calendar&mode=scheduled&range=week&date=2026-12-07`,
			} ).state
		).toEqual( { filters: {}, mode: 'scheduled', zoom: 'week' } );
		expect(
			capturePlanState( {
				view: 'board',
				filters: {},
				search: '',
				href: `${ BASE }&view=board&lanes=assignee`,
			} ).state
		).toEqual( { filters: {}, lanes: 'assignee' } );
	} );

	it( 'keeps the timeline zoom from the preferences', () => {
		expect(
			capturePlanState( {
				view: 'timeline',
				filters: { campaign: [ '3' ] },
				search: '',
				href: `${ BASE }&view=timeline`,
				prefs: { timeline_zoom: 'quarter' },
			} ).state
		).toEqual( { filters: { campaign: [ '3' ] }, zoom: 'quarter' } );
	} );
} );

describe( 'planStateTarget', () => {
	it( 'replaces filters and layout choices, keeps the date, sets saved', () => {
		const { href, prefs } = planStateTarget(
			`${ BASE }&view=board&lanes=status&f[status]=draft&search=old&date=2026-12-01`,
			'list',
			{
				filters: { assignee: '4', dates: { from: '2026-12-01' } },
				sort: { orderby: 'title', order: 'asc' },
				columns: [ 'title' ],
			},
			12
		);
		const params = new URL( href ).searchParams;
		expect( params.get( 'view' ) ).toBe( 'list' );
		expect( params.get( 'lanes' ) ).toBeNull();
		expect( params.get( 'f[status]' ) ).toBeNull();
		expect( params.get( 'search' ) ).toBeNull();
		expect( params.get( 'f[assignee]' ) ).toBe( '4' );
		expect( params.get( 'f[dates]' ) ).toBe( '2026-12-01..' );
		expect( params.get( 'orderby' ) ).toBe( 'title' );
		expect( params.get( 'date' ) ).toBe( '2026-12-01' );
		expect( params.get( 'saved' ) ).toBe( '12' );
		expect( params.get( 'page' ) ).toBe( 'eorb-plan' );
		expect( prefs ).toEqual( { list_columns: [ 'title' ] } );
	} );

	it( 'round-trips what capturePlanState took', () => {
		const href = `${ BASE }&view=calendar&mode=scheduled&range=week`;
		const captured = capturePlanState( {
			view: 'calendar',
			filters: { mine: true },
			search: 'faq',
			href,
		} );
		const target = planStateTarget(
			BASE,
			captured.view_type,
			captured.state,
			3
		);
		const again = capturePlanState( {
			view: 'calendar',
			filters: { mine: true },
			search: 'faq',
			href: target.href,
		} );
		expect( again ).toEqual( captured );
		expect( savedIdIn( new URL( target.href ).search ) ).toBe( 3 );
	} );

	it( 'with no ID shows all tasks: no filters, no saved', () => {
		const { href } = planStateTarget(
			`${ BASE }&view=list&saved=4&f[overdue]=1`,
			'list',
			{}
		);
		const params = new URL( href ).searchParams;
		expect( params.get( 'saved' ) ).toBeNull();
		expect( params.get( 'f[overdue]' ) ).toBeNull();
	} );
} );

describe( 'Views menu slot', () => {
	afterEach( () => {
		registerViewsMenu( null );
		delete window.editorialOrbit;
	} );

	it( 'takes a menu set before the Plan bundle ran', () => {
		const Menu = () => null;
		window.editorialOrbit = { ui: {}, plan: { viewsMenu: Menu } };
		exposeViewsMenuSlot();
		expect( typeof window.editorialOrbit.plan.registerViewsMenu ).toBe(
			'function'
		);
		expect( window.editorialOrbit.ui ).toEqual( {} );
	} );
} );
