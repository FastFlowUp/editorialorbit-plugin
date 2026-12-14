/*
 * Helpers inside the Sites screens (SCR-HUB-02, 03, 05; M2-T37, M2-T46).
 *
 * @covers TC-HUB-009b (unit part) a match whose category was deleted on the site is flagged.
 * @covers TC-HUB-005c (unit part) Check connection says "Update EditorialOrbit on {site}" for an old one.
 * @covers TC-HUB-001b (unit part) the connect link's code is read from `eorb_pair`.
 */
import { checksFor } from '../ConnectionCheck';
import { isBroken, remoteTermOptions } from '../SiteSettings';
import { structureOptions, wizardSteps } from '../AddSiteWizard';
import { codeFromLink } from '../DestinationCard';

jest.mock(
	'@editorialorbit/ui',
	() =>
		new Proxy(
			{},
			{
				get: ( target, key ) =>
					key === '__esModule' ? false : () => null,
			}
		),
	{ virtual: true }
);
jest.mock( '@editorialorbit/ui/table', () => ( { DataTable: () => null } ), {
	virtual: true,
} );
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

describe( 'site screen helpers', () => {
	it( 'flags broken matches', () => {
		const broken = [ { type: 'term', id: 12, remote_id: 4 } ];
		expect( isBroken( broken, 'term', 12 ) ).toBe( true );
		expect( isBroken( broken, 'author', 12 ) ).toBe( false );
	} );

	it( 'lists the site’s categories and tags', () => {
		expect(
			remoteTermOptions( {
				categories: [ { id: 4, name: 'News' } ],
				tags: [ { id: 9, name: 'tiers' } ],
			} ).map( ( o ) => o.value )
		).toEqual( [ 'category:4', 'post_tag:9' ] );
		expect(
			structureOptions( [ { id: 2, name: 'Ana' } ], 'None' )
		).toEqual( [
			{ value: '0', label: 'None' },
			{ value: '2', label: 'Ana' },
		] );
	} );

	it( 'marks wizard steps', () => {
		expect( wizardSteps( 'defaults' ).map( ( s ) => s.status ) ).toEqual( [
			'done',
			'done',
			'current',
			'upcoming',
		] );
	} );

	it( 'lists connection checks in words', () => {
		const ok = checksFor(
			{
				elapsed_ms: 184,
				name: 'Lumen blog',
				flags: [ 'outdated' ],
				seo_plugin: 'rank_math',
				connector_version: '1.0.0',
				health: { wp_version: '6.8', php_version: '8.3' },
				timezone: 'Europe/Berlin',
			},
			null
		);
		expect( ok.map( ( c ) => c.title ) ).toEqual( [
			'Site can be reached',
			'Secure connection works',
			'Update EditorialOrbit on Lumen blog',
			'Search titles go to Rank Math',
			'WordPress 6.8 · PHP 8.3',
		] );
		const down = checksFor( null, {
			code: 'eorb_site_unreachable',
			message: 'Timeout',
			data: { kind: 'unreachable' },
		} );
		expect( down.map( ( c ) => c.state ) ).toEqual( [ 'error', 'error' ] );
	} );

	it( 'reads the connect link code', () => {
		expect( codeFromLink( '?page=eorb-settings&eorb_pair=abc.def' ) ).toBe(
			'abc.def'
		);
		expect( codeFromLink( '' ) ).toBe( '' );
	} );
} );
