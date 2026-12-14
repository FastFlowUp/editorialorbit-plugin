/*
 * Check set-up on a single sign-on connection (R751).
 *
 * @covers TC-SSO-011i (unit part) warnings name the people and link to the Entra guide.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { fireEvent, render, screen } from '@testing-library/react';
import { peopleLine, SetupCheck, setupWarnings } from '../SetupCheck';

jest.mock(
	'@editorialorbit/ui',
	() => ( {
		useAnnounce: () => jest.fn(),
		Banner: ( { children, kind } ) => (
			<div role="status" data-kind={ kind }>
				{ children }
			</div>
		),
		Button: ( { children, onClick } ) => (
			<button type="button" onClick={ onClick }>
				{ children }
			</button>
		),
	} ),
	{ virtual: true }
);
jest.mock( '../../settings/api', () => ( {
	errorMessage: ( e ) => e.message,
} ) );

const warning = {
	key: 'id_format',
	ok: false,
	skipped: false,
	message:
		'Microsoft Entra is sending each person’s mail nickname as externalId.',
	people: [ 'maya@lumen.com', 'sam@lumen.com' ],
	count: 4,
	guide_url:
		'https://editorialorbit.com/docs/sso/entra#match-provisioning-to-sign-in',
};
const skipped = {
	key: 'first_sign_in_failed',
	ok: true,
	skipped: true,
	message: '',
	people: [],
	count: 0,
	guide_url: '',
};

describe( 'SetupCheck', () => {
	it( 'keeps only failed checks', () => {
		expect( setupWarnings( { checks: [ warning, skipped ] } ) ).toEqual( [
			warning,
		] );
		expect( setupWarnings( null ) ).toEqual( [] );
	} );

	it( 'names a few people and counts the rest', () => {
		expect( peopleLine( warning ) ).toBe(
			'maya@lumen.com, sam@lumen.com and 2 more'
		);
		expect( peopleLine( { people: [ 'a@b.c' ], count: 1 } ) ).toBe(
			'a@b.c'
		);
	} );

	it( 'shows the warning with the guide link', async () => {
		const api = jest.fn().mockResolvedValue( {
			checks: [ warning, skipped ],
		} );
		render( <SetupCheck api={ api } connection={ { id: 7 } } /> );
		fireEvent.click( screen.getByText( 'Check set-up' ) );

		expect(
			await screen.findByText( /mail nickname as externalId/ )
		).toBeTruthy();
		expect( api ).toHaveBeenCalledWith( '/sso/connections/7/check' );
		expect(
			screen.getByText( /maya@lumen.com, sam@lumen.com and 2 more/ )
		).toBeTruthy();
		expect(
			screen
				.getByText( /How to change the mapping/ )
				.getAttribute( 'href' )
		).toBe( warning.guide_url );
	} );
} );
