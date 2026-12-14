/*
 * Views menu helpers (M1-T52, SCR-PLAN-09, EO-PLAN-015).
 *
 * @covers TC-PLAN-015f (unit part) filters that are gone are left out with a notice.
 * @covers TC-PLAN-015h (unit part) saved views are grouped inside the Plan page's menu.
 */
import {
	audienceLabel,
	droppedNotice,
	groupViews,
	matchesScreen,
	nameError,
	triggerLabel,
	usableState,
} from '../saved-views';

const view = ( props ) => ( {
	id: 1,
	name: 'View',
	view_type: 'list',
	state: { filters: {} },
	is_owner: true,
	is_shared: false,
	pinned: false,
	shared_roles: [],
	shared_users: [],
	dropped_filters: [],
	...props,
} );

describe( 'groupViews', () => {
	it( 'puts pinned first, then team views, then mine, each once and by name', () => {
		const groups = groupViews( [
			view( { id: 1, name: 'Zeta' } ),
			view( { id: 2, name: 'alpha', is_shared: true } ),
			view( {
				id: 3,
				name: 'Pinned team',
				is_shared: true,
				pinned: true,
			} ),
			view( { id: 4, name: 'Beta' } ),
			view( {
				id: 5,
				name: 'From Maya',
				is_owner: false,
				is_shared: true,
			} ),
		] );
		expect( groups.pinned.map( ( item ) => item.id ) ).toEqual( [ 3 ] );
		expect( groups.team.map( ( item ) => item.id ) ).toEqual( [ 2, 5 ] );
		expect( groups.mine.map( ( item ) => item.id ) ).toEqual( [ 4, 1 ] );
	} );
} );

describe( 'labels', () => {
	it( 'says who sees a view', () => {
		const roles = [ { slug: 'author', name: 'Author' } ];
		expect( audienceLabel( view(), roles ) ).toBe( 'Only me' );
		expect(
			audienceLabel(
				view( {
					is_shared: true,
					shared_roles: [ 'author' ],
					shared_users: [ 4, 5 ],
				} ),
				roles
			)
		).toBe( 'Author, 2 people' );
		expect(
			audienceLabel(
				view( { is_owner: false, owner: { name: 'Maya Chen' } } ),
				roles
			)
		).toBe( 'Shared by Maya Chen' );
	} );

	it( 'names the selected view on the button', () => {
		expect( triggerLabel( null ) ).toBe( 'View: All tasks' );
		expect( triggerLabel( view( { name: 'Q4 launch' } ) ) ).toBe(
			'View: Q4 launch'
		);
	} );

	it( 'needs a name of up to 80 characters', () => {
		expect( nameError( '  ' ) ).not.toBe( '' );
		expect( nameError( 'a'.repeat( 81 ) ) ).not.toBe( '' );
		expect( nameError( 'a'.repeat( 80 ) ) ).toBe( '' );
	} );
} );

describe( 'usableState', () => {
	it( 'leaves out filters the site no longer offers and counts the dropped values', () => {
		const result = usableState(
			view( {
				state: {
					filters: { status: [ 'draft' ], 'label:gone': [ 'x' ] },
					zoom: 'week',
				},
				dropped_filters: [ { filter: 'campaign', value: '9' } ],
			} ),
			[ { id: 'status' }, { id: 'campaign' } ]
		);
		expect( result.state ).toEqual( {
			filters: { status: [ 'draft' ] },
			zoom: 'week',
		} );
		expect( result.unknownIds ).toEqual( [ 'label:gone' ] );
		expect( result.count ).toBe( 2 );
		expect( droppedNotice( result.count ) ).toBe(
			'2 filters in this view no longer exist, so they were left out.'
		);
		expect( droppedNotice( 0 ) ).toBe( '' );
	} );

	it( 'keeps every filter while the filter list is still loading', () => {
		expect(
			usableState( view( { state: { filters: { mine: true } } } ), [] )
				.state.filters
		).toEqual( { mine: true } );
	} );
} );

describe( 'matchesScreen', () => {
	it( 'ignores key order and notices a changed filter', () => {
		const saved = view( {
			state: { filters: { a: [ '1' ], b: true } },
		} );
		expect(
			matchesScreen( saved, {
				view_type: 'list',
				state: { filters: { b: true, a: [ '1' ] } },
			} )
		).toBe( true );
		expect(
			matchesScreen( saved, {
				view_type: 'list',
				state: { filters: { a: [ '2' ], b: true } },
			} )
		).toBe( false );
		expect(
			matchesScreen( saved, {
				view_type: 'board',
				state: { filters: { a: [ '1' ], b: true } },
			} )
		).toBe( false );
	} );
} );
