/*
 * A settings tab whose screen isn't loaded on this site (QA round, R926).
 *
 * @covers TC-SET-001l a side-nav item whose module is off says so and where to turn it on.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import { sectionOffMessage } from '../form-utils';

describe( 'sectionOffMessage', () => {
	it( 'says the section is off and points to Modules', () => {
		expect( sectionOffMessage( 'Sites & feeds' ) ).toBe(
			'Sites & feeds is turned off on this site. Turn it on in Modules to use these settings.'
		);
	} );
} );
