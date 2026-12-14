/**
 * Network Admin's path mapping (EO-SSO-017).
 */
import { createNetworkApi, networkPath } from '../network-api';

describe( 'network paths', () => {
	it( 'sends connection calls to the network routes', () => {
		expect( networkPath( '/sso/connections' ) ).toBe(
			'/network/sso/connections'
		);
		expect( networkPath( '/sso/connections/4' ) ).toBe(
			'/network/sso/connections/4'
		);
		expect( networkPath( '/sso/connections/4?confirm=true' ) ).toBe(
			'/network/sso/connections/4?confirm=true'
		);
	} );

	it( 'scopes the per-connection tools', () => {
		expect( networkPath( '/sso/connections/4/test' ) ).toBe(
			'/sso/connections/4/test?scope=network'
		);
		expect( networkPath( '/sso/connections/4/metadata' ) ).toBe(
			'/sso/connections/4/metadata?scope=network'
		);
		expect(
			networkPath( '/sso/connections/4/certificates?scope=network' )
		).toBe( '/sso/connections/4/certificates?scope=network' );
	} );

	it( 'keeps presets and test results; drops per-site calls', async () => {
		expect( networkPath( '/sso/presets' ) ).toBe( '/sso/presets' );
		expect( networkPath( '/sso/tests/abc' ) ).toBe( '/sso/tests/abc' );
		expect( networkPath( '/sso/scim-groups?connection_id=4' ) ).toBeNull();

		const api = jest.fn( () => Promise.resolve( 'ok' ) );
		const network = createNetworkApi( api );
		await expect( network( '/sso/scim-groups' ) ).resolves.toEqual( [] );
		expect( api ).not.toHaveBeenCalled();
		await network( '/sso/connections', { method: 'POST' } );
		expect( api ).toHaveBeenCalledWith( '/network/sso/connections', {
			method: 'POST',
		} );
	} );
} );
