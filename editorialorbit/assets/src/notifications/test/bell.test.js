/*
 * The admin bar bell (SCR-CORE-04 "Bell"): count bubble, accessible name, pressed state.
 *
 * @covers TC-CORE-009 (unit part) the bell reads "Notifications, 1 unread".
 * @covers TC-CORE-009d (unit part) after Mark all as read the count bubble goes away.
 */
import { bellLabel, setBellCount, setBellExpanded } from '../bell';

function renderBell( count ) {
	document.body.innerHTML = `
		<div id="wpadminbar"><ul><li id="wp-admin-bar-eo-notifications" class="eo-notifications">
			<a class="ab-item" href="/wp-admin/admin.php?page=eorb-home&notifications=open" title="Notifications">
				<span class="ab-icon dashicons dashicons-bell" aria-hidden="true"></span>
				<span class="screen-reader-text">Notifications</span>
				${
					count
						? `<span class="ab-label eo-notifications-count" aria-hidden="true">${ count }</span>`
						: ''
				}
			</a>
			<div id="eo-notifications-drawer" data-unread="${ count }"></div>
		</li></ul></div>`;
	return document.querySelector( '#wp-admin-bar-eo-notifications > a' );
}

describe( 'bell', () => {
	it( 'names the bell with the unread count', () => {
		expect( bellLabel( 0 ) ).toBe( 'Notifications' );
		expect( bellLabel( 1 ) ).toBe( 'Notifications, 1 unread' );
	} );

	it( 'adds, updates and removes the count bubble', () => {
		const link = renderBell( 0 );

		setBellCount( 3 );
		expect(
			link.querySelector( '.eo-notifications-count' ).textContent
		).toBe( '3' );
		expect( link.querySelector( '.screen-reader-text' ).textContent ).toBe(
			'Notifications, 3 unread'
		);
		expect( link.getAttribute( 'title' ) ).toBe(
			'Notifications, 3 unread'
		);
		expect( link.parentElement.classList.contains( 'eo-has-unread' ) ).toBe(
			true
		);

		setBellCount( 150 );
		expect(
			link.querySelector( '.eo-notifications-count' ).textContent
		).toBe( '99+' );

		setBellCount( 0 );
		expect( link.querySelector( '.eo-notifications-count' ) ).toBeNull();
		expect( link.parentElement.classList.contains( 'eo-has-unread' ) ).toBe(
			false
		);
	} );

	it( 'marks the bell as the drawer opener', () => {
		const link = renderBell( 2 );
		setBellExpanded( true );
		expect( link.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( link.getAttribute( 'aria-haspopup' ) ).toBe( 'dialog' );
		setBellExpanded( false );
		expect( link.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	it( 'does nothing without a bell', () => {
		document.body.innerHTML = '';
		expect( () => setBellCount( 2 ) ).not.toThrow();
		expect( () => setBellExpanded( true ) ).not.toThrow();
	} );
} );
