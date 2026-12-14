/*
 * Related posts picker and Meaningful update rules (EO-CORE-023, EO-CORE-024, M9-T06).
 *
 * @covers TC-CORE-023j (unit part) picks are added once, never the post itself, at most 10;
 *         Move up/Move down stop at the ends; search results leave out picks and the post.
 * @covers TC-CORE-024f (unit part) the Plan List's Last updated column and CSV read
 *         `post_updated_at`; Last changed stays the task's own date.
 * @covers TC-CORE-023i (unit part) the Settings cards notice changes in either card and
 *         offer the threshold choices.
 */
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import {
	MAX_PICKS,
	addPick,
	isLaterThanPublish,
	movePick,
	pickIds,
	removePick,
	searchOptions,
} from '../related-posts';
import { csvCell } from '../../plan/views/list/csv';
import { listColumns } from '../../plan/views/list/columns';
import {
	articlesChanged,
	countOptions,
	thresholdOptions,
} from '../../settings/sections/articles-utils';

const a = { id: 1, title: 'One' };
const b = { id: 2, title: 'Two' };
const c = { id: 3, title: 'Three' };

describe( 'related posts picks', () => {
	it( 'adds at the end, once, never the post itself, up to the most', () => {
		expect( addPick( [ a ], b, 9 ) ).toEqual( [ a, b ] );
		const same = [ a ];
		expect( addPick( same, { id: 1, title: 'One' }, 9 ) ).toBe( same );
		expect( addPick( same, { id: 9, title: 'Me' }, 9 ) ).toBe( same );
		const full = Array.from( { length: MAX_PICKS }, ( _, i ) => ( {
			id: i + 10,
		} ) );
		expect( addPick( full, c, 9 ) ).toBe( full );
		expect( MAX_PICKS ).toBe( 10 );
	} );

	it( 'removes, moves and sends IDs in order', () => {
		expect( removePick( [ a, b, c ], 2 ) ).toEqual( [ a, c ] );
		expect( movePick( [ a, b, c ], 2, -1 ) ).toEqual( [ a, c, b ] );
		expect( movePick( [ a, b, c ], 0, 1 ) ).toEqual( [ b, a, c ] );
		const list = [ a, b ];
		expect( movePick( list, 0, -1 ) ).toBe( list );
		expect( movePick( list, 1, 1 ) ).toBe( list );
		expect( pickIds( [ b, a ] ) ).toEqual( [ 2, 1 ] );
	} );

	it( 'offers search results that are neither picked nor the post', () => {
		expect(
			searchOptions(
				[
					{ id: 1, title: 'One', date: '2026-12-01T09:00:00+00:00' },
					{ id: 4, title: 'Four', date: '2026-11-30T09:00:00+00:00' },
					{ id: 9, title: 'Me' },
				],
				[ a ],
				9
			)
		).toEqual( [ { value: '4', label: 'Four', hint: '2026-11-30' } ] );
		expect( searchOptions( null, [], 1 ) ).toEqual( [] );
	} );

	it( 'knows when a stamp is later than publishing', () => {
		expect( isLaterThanPublish( null, '2026-12-01T00:00:00Z' ) ).toBe(
			false
		);
		expect(
			isLaterThanPublish( '2026-12-02T00:00:00Z', '2026-12-01T00:00:00Z' )
		).toBe( true );
		expect(
			isLaterThanPublish( '2026-11-30T00:00:00Z', '2026-12-01T00:00:00Z' )
		).toBe( false );
	} );
} );

describe( 'Plan List › Last updated', () => {
	it( 'offers Last changed (the task) then Last updated (what readers see)', () => {
		const columns = listColumns( { meta: { label_types: [] } } );
		const byId = Object.fromEntries(
			columns.map( ( column ) => [ column.id, column ] )
		);
		expect( byId.updated.label ).toBe( 'Last changed' );
		expect( byId.updated.sort ).toBe( 'updated_at' );
		expect( byId.post_updated.label ).toBe( 'Last updated' );
		expect( byId.post_updated.sort ).toBeUndefined();
	} );

	it( 'exports the post’s meaningful update date', () => {
		const task = {
			updated_at: '2026-12-07T10:00:00+00:00',
			post_updated_at: '2026-12-05T08:00:00+00:00',
		};
		expect( csvCell( 'post_updated', task, null ) ).toContain(
			'2026-12-05'
		);
		expect( csvCell( 'post_updated', {}, null ) ).toBe( '' );
	} );
} );

describe( 'Settings › Related posts and Updated date', () => {
	it( 'notices a change in either card, lists ignoring order', () => {
		const saved = {
			related_post_types: [ 'post', 'page' ],
			related_count: 3,
			updated_auto: false,
		};
		expect(
			articlesChanged(
				{ ...saved, related_post_types: [ 'page', 'post' ] },
				saved
			)
		).toBe( false );
		expect( articlesChanged( { ...saved, related_count: 4 }, saved ) ).toBe(
			true
		);
		expect(
			articlesChanged( { ...saved, updated_auto: true }, saved )
		).toBe( true );
	} );

	it( 'offers 1 to 12 posts and the threshold choices, keeping an odd stored value', () => {
		expect( countOptions().map( ( o ) => o.value ) ).toEqual(
			Array.from( { length: 12 }, ( _, i ) => String( i + 1 ) )
		);
		expect( thresholdOptions( 24 ).map( ( o ) => o.value ) ).toEqual( [
			'0',
			'1',
			'24',
			'168',
			'720',
		] );
		expect( thresholdOptions( 5 ).pop() ).toEqual( {
			value: '5',
			label: '5 hours',
		} );
	} );
} );
