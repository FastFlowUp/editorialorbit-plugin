/*
 * Settings › Branding helpers (SCR-SET-08).
 *
 * @covers TC-ADM-002, TC-ADM-004b, TC-ADM-005b, TC-ADM-006d, TC-SET-012d, TC-ADM-007e
 */
import {
	buttonContrast,
	contrastRatio,
	greetingPreview,
	gridItems,
	isHex,
	isOwnWidget,
	landingRows,
	landingValue,
	moveRow,
	readContext,
	setAllowed,
	setShown,
	shows,
} from '../branding-utils';

const ROLES = [
	{ key: 'editor', name: 'Editor' },
	{ key: 'eorb_approver', name: 'Approver' },
	{ key: 'author', name: 'Author' },
	{ key: 'contributor', name: 'Contributor' },
];

describe( 'role grids', () => {
	it( 'ticks a menu a role sees and unticks a hidden one', () => {
		const hidden = { author: [ 'tools.php' ] };
		expect( shows( hidden, 'author', 'tools.php' ) ).toBe( false );
		expect( shows( hidden, 'author', 'edit.php' ) ).toBe( true );
		expect( shows( hidden, 'editor', 'tools.php' ) ).toBe( true );
	} );

	it( 'hides and shows one cell without touching other roles', () => {
		const start = { author: [ 'tools.php' ], editor: [ 'plugins.php' ] };
		const hidden = setShown( start, 'author', 'edit-comments.php', false );
		expect( hidden.author ).toEqual( [ 'tools.php', 'edit-comments.php' ] );
		expect( hidden.editor ).toEqual( [ 'plugins.php' ] );
		expect(
			setShown( hidden, 'author', 'tools.php', true ).author
		).toEqual( [ 'edit-comments.php' ] );
		expect( start.author ).toEqual( [ 'tools.php' ] );
	} );

	it( 'allows and removes a dashboard widget', () => {
		const allowed = setAllowed( {}, 'editor', 'dashboard_activity', true );
		expect( allowed.editor ).toEqual( [ 'dashboard_activity' ] );
		expect(
			setAllowed( allowed, 'editor', 'dashboard_activity', false ).editor
		).toEqual( [] );
	} );

	it( 'never offers the locked admin bar items or EditorialOrbit widgets', () => {
		const nodes = gridItems(
			[
				{ id: 'wp-logo', title: 'WordPress' },
				{ id: 'eo-notifications', title: 'Notifications' },
				{ id: 'my-account', title: 'Account' },
				{ id: 'noisy-node', title: '' },
			],
			[ 'eo-notifications', 'my-account' ]
		);
		expect( nodes ).toEqual( [
			{ key: 'wp-logo', title: 'WordPress' },
			{ key: 'noisy-node', title: 'noisy-node' },
		] );
		expect( isOwnWidget( 'eorb_my_work' ) ).toBe( true );
		expect( isOwnWidget( 'dashboard_activity' ) ).toBe( false );
	} );

	it( 'lists menus by slug', () => {
		expect( gridItems( [ { slug: 'edit.php', title: 'Posts' } ] ) ).toEqual(
			[ { key: 'edit.php', title: 'Posts' } ]
		);
	} );
} );

describe( 'landing', () => {
	it( 'puts saved rows first in their order, then the other roles', () => {
		const rows = landingRows(
			[
				{ role: 'eorb_approver', screen: 'calendar' },
				{ role: 'author', screen: 'home' },
				{ role: 'ghost', screen: 'home' },
			],
			ROLES
		);
		expect( rows.map( ( row ) => row.role ) ).toEqual( [
			'eorb_approver',
			'author',
			'editor',
			'contributor',
		] );
		expect( rows[ 2 ].screen ).toBe( '' );
	} );

	it( 'saves only rows with a screen and reorders', () => {
		const rows = landingRows(
			[
				{ role: 'eorb_approver', screen: 'calendar' },
				{ role: 'author', screen: 'home' },
			],
			ROLES
		);
		const moved = moveRow( rows, 1, -1 );
		expect( landingValue( moved ) ).toEqual( [
			{ role: 'author', screen: 'home' },
			{ role: 'eorb_approver', screen: 'calendar' },
		] );
		expect( moveRow( rows, 0, -1 ) ).toBe( rows );
	} );
} );

describe( 'login colours', () => {
	it( 'accepts only six-digit hex colours', () => {
		expect( isHex( '#3346C9' ) ).toBe( true );
		expect( isHex( '3346C9' ) ).toBe( false );
		expect( isHex( '#33C' ) ).toBe( false );
		expect( isHex( 'red' ) ).toBe( false );
		expect( isHex( '#3346C9;}body{}' ) ).toBe( false );
	} );

	it( 'warns about low button contrast and passes readable colours', () => {
		const low = buttonContrast( {
			login_button_color: '#FFFF00',
			login_button_text_color: '#FFFFFF',
		} );
		expect( low.passes ).toBe( false );
		expect( low.ratio ).toBe( 1 );

		const good = buttonContrast( {
			login_button_color: '#3346C9',
			login_button_text_color: '#FFFFFF',
		} );
		expect( good.passes ).toBe( true );
		expect( good.ratio ).toBeGreaterThan( 4.5 );
	} );

	it( 'uses the default violet and white when nothing is chosen', () => {
		const result = buttonContrast( {} );
		expect( result.button ).toBe( '#6D3FD6' );
		expect( result.passes ).toBe( true );
		expect( contrastRatio( '#000000', '#FFFFFF' ) ).toBeCloseTo( 21, 0 );
	} );
} );

describe( 'greeting and context', () => {
	it( 'previews the greeting with the name', () => {
		expect( greetingPreview( 'Hi, %s', 'Maya Chen' ) ).toBe(
			'Hi, Maya Chen'
		);
		expect( greetingPreview( 'Welcome back', 'Maya' ) ).toBe(
			'Welcome back'
		);
		expect( greetingPreview( '', 'Maya' ) ).toBe( 'Howdy, Maya' );
	} );

	it( 'reads a missing context safely', () => {
		const context = readContext( undefined );
		expect( context.roles ).toEqual( [] );
		expect( context.planOn ).toBe( true );
		expect( context.logo ).toBeNull();
	} );
} );
