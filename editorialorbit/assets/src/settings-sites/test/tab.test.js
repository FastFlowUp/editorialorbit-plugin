/*
 * Registering Settings › Sites & feeds (M2-T35).
 *
 * @covers TC-HUB-006 (unit part) the `sites` section registers with the Settings shell.
 */
import { registerSites } from '../tab';

jest.mock( '../../sites/SitesSection', () => () => null );

describe( 'registerSites', () => {
	afterEach( () => {
		delete window.editorialOrbit;
	} );

	it( 'does nothing without the Settings shell', () => {
		expect( registerSites() ).toBe( false );
	} );

	it( 'registers the section with its title and intro', () => {
		const registerTab = jest.fn( () => true );
		window.editorialOrbit = { settings: { registerTab } };
		expect( registerSites() ).toBe( true );
		expect( registerTab ).toHaveBeenCalledWith(
			expect.objectContaining( {
				name: 'sites',
				title: 'Sites & feeds',
				description:
					'The WordPress sites and feeds your team publishes to.',
			} )
		);
	} );
} );
