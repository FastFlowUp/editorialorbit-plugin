/*
 * Registering Settings › Storage & CDN (SCR-SET-05).
 *
 * @covers TC-STO-001 (unit part) the `storage` section registers with the Settings shell.
 */
import { registerStorage } from '../tab';

jest.mock( '../StorageSection', () => () => null );

describe( 'registerStorage', () => {
	afterEach( () => {
		delete window.editorialOrbit;
	} );

	it( 'does nothing without the Settings shell', () => {
		expect( registerStorage() ).toBe( false );
	} );

	it( 'registers the section with its title and intro', () => {
		const registerTab = jest.fn( () => true );
		window.editorialOrbit = { settings: { registerTab } };
		expect( registerStorage() ).toBe( true );
		expect( registerTab ).toHaveBeenCalledWith(
			expect.objectContaining( {
				name: 'storage',
				title: 'Storage & CDN',
				description:
					'Keep media files in cloud storage and serve them faster.',
			} )
		);
	} );
} );
