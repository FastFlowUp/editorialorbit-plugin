/*
 * What's new helpers (SCR-CLD-07).
 *
 * @covers TC-CLD-008b
 */
import { buttonLabel, levelLabel, parseItems, without } from '../model';

describe( 'What’s new', () => {
	it( 'puts the count in the button’s accessible name', () => {
		expect( buttonLabel( 0 ) ).toBe( 'What’s new' );
		expect( buttonLabel( 2 ) ).toBe( 'What’s new, 2 unread' );
	} );

	it( 'labels the levels', () => {
		expect( levelLabel( 'update' ) ).toBe( 'Update' );
		expect( levelLabel( 'important' ) ).toBe( 'Important' );
		expect( levelLabel( 'info' ) ).toBe( 'News' );
	} );

	it( 'reads the items printed with the page and drops dismissed ones', () => {
		const items = parseItems(
			'[{"id":"cloud:a","title":"A"},{"title":"no id"},{"id":"cloud:b"}]'
		);
		expect( items.map( ( item ) => item.id ) ).toEqual( [
			'cloud:a',
			'cloud:b',
		] );
		expect(
			without( items, 'cloud:a' ).map( ( item ) => item.id )
		).toEqual( [ 'cloud:b' ] );
		expect( parseItems( 'not json' ) ).toEqual( [] );
	} );
} );
