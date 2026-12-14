/*
 * The strength meter on the reset and invite pages (SCR-AUTH-03, SCR-AUTH-04).
 *
 * @covers TC-AUTH-004
 * @covers TC-AUTH-005
 */
import { strengthLevel, strengthScore } from '../login';

describe( 'strengthLevel', () => {
	it( 'names four levels and refuses below 3', () => {
		expect( strengthLevel( 0 ) ).toMatchObject( {
			word: 'Weak',
			filled: 1,
			ok: false,
		} );
		expect( strengthLevel( 1 ) ).toMatchObject( {
			word: 'Weak',
			ok: false,
		} );
		expect( strengthLevel( 2 ) ).toMatchObject( {
			word: 'Fair',
			filled: 2,
			ok: false,
		} );
		expect( strengthLevel( 3 ) ).toMatchObject( {
			word: 'Strong',
			filled: 3,
			ok: true,
		} );
		expect( strengthLevel( 4 ) ).toMatchObject( {
			word: 'Very strong',
			filled: 4,
			ok: true,
		} );
	} );

	it( 'leaves the decision to the server while zxcvbn loads', () => {
		expect( strengthLevel( -1 ) ).toMatchObject( { word: '', ok: true } );
	} );
} );

describe( 'strengthScore', () => {
	afterEach( () => {
		delete window.wp;
	} );

	it( 'is -1 without the meter or a password', () => {
		expect( strengthScore( 'abc' ) ).toBe( -1 );
		window.wp = { passwordStrength: { meter: () => 4 } };
		expect( strengthScore( '' ) ).toBe( -1 );
	} );

	it( 'asks core’s meter with the disallowed words', () => {
		const meter = jest.fn( () => 2 );
		window.wp = {
			passwordStrength: {
				meter,
				userInputDisallowedList: () => [ 'lumen' ],
			},
		};
		expect( strengthScore( 'lumen2026' ) ).toBe( 2 );
		expect( meter ).toHaveBeenCalledWith(
			'lumen2026',
			[ 'lumen' ],
			'lumen2026'
		);
	} );
} );
