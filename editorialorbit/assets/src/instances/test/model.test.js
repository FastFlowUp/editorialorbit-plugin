/*
 * Instances menu rules and redraw (M5-T42, EO-CORE-020, SCR-CORE-08).
 *
 * @covers TC-CORE-020b (unit part) https addresses, http only on local hosts, no
 *         `javascript:`, a 1-character name refused with its inline message.
 * @covers TC-CORE-020g (unit part) Move up / Move down reorder; the body sends positions.
 * @covers TC-CORE-020j (unit part) an empty list shows the help line, no Edit list….
 * @covers TC-CORE-020i (unit part) names are written as text, never as HTML.
 */
import { move, parseAddress, rowErrors, shortAddress, toBody } from '../model';
import { redrawMenu } from '../menu';

describe( 'instance addresses', () => {
	it( 'accepts https and http on local hosts only', () => {
		expect( parseAddress( 'https://northwind.co' ) ).not.toBeNull();
		expect( parseAddress( 'http://northwind.co' ) ).toBeNull();
		expect( parseAddress( 'javascript:alert(1)' ) ).toBeNull();
		expect( parseAddress( 'https://user:pw@northwind.co' ) ).toBeNull();
		expect( parseAddress( 'http://shop.lumen.local' ) ).not.toBeNull();
		expect( parseAddress( 'http://localhost:8890' ) ).not.toBeNull();
		expect( parseAddress( 'http://blog.lumen.test' ) ).not.toBeNull();
	} );

	it( 'shortens an address for display', () => {
		expect( shortAddress( 'https://Lumen.com/news/' ) ).toBe(
			'lumen.com/news'
		);
		expect( shortAddress( 'http://blog.lumen.test:8890' ) ).toBe(
			'blog.lumen.test:8890'
		);
	} );

	it( 'gives inline errors', () => {
		expect(
			rowErrors( { name: 'N', url: 'http://northwind.co' } )
		).toEqual( {
			name: 'Enter a name of 2 to 60 characters.',
			url: 'Enter a full address starting with https://',
		} );
		expect(
			rowErrors( { name: 'Northwind', url: 'https://northwind.co' } )
		).toEqual( {} );
	} );
} );

describe( 'reordering', () => {
	const rows = [ { name: 'A' }, { name: 'B' }, { name: 'C' } ];

	it( 'moves up and down within bounds', () => {
		expect( move( rows, 1, -1 ).map( ( r ) => r.name ) ).toEqual( [
			'B',
			'A',
			'C',
		] );
		expect( move( rows, 2, 1 ) ).toBe( rows );
		expect( move( rows, 0, -1 ) ).toBe( rows );
	} );

	it( 'sends positions in order', () => {
		expect(
			toBody( [
				{ name: ' B ', url: 'https://b.co', environment: 'odd' },
				{ name: 'A', url: 'https://a.co', environment: 'staging' },
			] )
		).toEqual( {
			saved: [
				{
					name: 'B',
					url: 'https://b.co',
					environment: 'production',
					position: 0,
				},
				{
					name: 'A',
					url: 'https://a.co',
					environment: 'staging',
					position: 1,
				},
			],
		} );
	} );
} );

describe( 'redrawMenu', () => {
	beforeEach( () => {
		document.body.innerHTML = `
			<ul id="wp-admin-bar-eorb-instances">
				<li id="wp-admin-bar-eorb-instance-current"></li>
				<li id="wp-admin-bar-eorb-instances-help"></li>
				<li id="wp-admin-bar-eorb-instances-add"><a class="ab-item" href="#eorb-instances-add">Add</a></li>
			</ul>`;
	} );

	it( 'lists the starting list first, then the saved list, and adds Edit list…', () => {
		redrawMenu( {
			network: [],
			starting: [
				{
					name: 'Lumen EMEA',
					url: 'https://emea.lumen.com',
					host: 'emea.lumen.com',
					environment: 'production',
					href: 'https://emea.lumen.com/wp-admin/admin.php?page=eorb-home',
				},
			],
			saved: [
				{
					name: '<img src=x onerror=alert(1)>',
					url: 'https://staging.lumen.com',
					host: 'staging.lumen.com',
					environment: 'staging',
					href: 'https://staging.lumen.com/wp-admin/admin.php?page=eorb-home',
				},
			],
		} );

		const rows = [
			...document.querySelectorAll(
				'.eo-instances__row--starting, .eo-instances__row--saved'
			),
		];
		expect( rows ).toHaveLength( 2 );
		expect( rows[ 0 ].textContent ).toContain( 'Lumen EMEA' );
		expect(
			rows[ 0 ].querySelector( '.screen-reader-text' ).textContent
		).toBe( ' (added by your admin)' );
		expect( rows[ 1 ].querySelector( 'img' ) ).toBeNull();
		expect(
			rows[ 1 ].querySelector( '.eo-instances__name' ).textContent
		).toBe( '<img src=x onerror=alert(1)>' );
		expect(
			rows[ 1 ].querySelector( '.eo-instances__pill' ).textContent
		).toBe( 'Staging' );
		expect( rows[ 1 ].querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'https://staging.lumen.com/wp-admin/admin.php?page=eorb-home'
		);
		expect(
			document.getElementById( 'wp-admin-bar-eorb-instances-help' )
		).toBeNull();
		expect(
			document.getElementById( 'wp-admin-bar-eorb-instances-edit' )
		).not.toBeNull();
		expect(
			document.getElementById( 'wp-admin-bar-eorb-instances-saved' )
				.textContent
		).toBe( 'Your list' );
	} );

	it( 'shows the help line and no Edit list… when the list is empty', () => {
		redrawMenu( { network: [], starting: [], saved: [] } );
		expect(
			document.getElementById( 'wp-admin-bar-eorb-instances-help' )
				.textContent
		).toBe( 'Add other EditorialOrbit sites you work on.' );
		expect(
			document.getElementById( 'wp-admin-bar-eorb-instances-edit' )
		).toBeNull();
	} );
} );
