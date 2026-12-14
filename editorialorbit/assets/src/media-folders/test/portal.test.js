/*
 * The Orbit UI portal stays readable while a wp.media modal is open.
 *
 * @covers TC-LIB-005
 */
import { keepPortalVisible } from '../portal';

function FakeModal() {}
FakeModal.prototype.elementShouldBeHidden = function ( element ) {
	return element.tagName !== 'SCRIPT';
};

describe( 'keepPortalVisible', () => {
	it( 'never hides the Orbit UI portal and keeps the rest of the rule', () => {
		expect( keepPortalVisible( FakeModal ) ).toBe( true );
		const modal = new FakeModal();

		const portal = document.createElement( 'div' );
		portal.setAttribute( 'data-eo-portal', '' );
		const wrap = document.createElement( 'div' );
		const script = document.createElement( 'script' );

		expect( modal.elementShouldBeHidden( portal ) ).toBe( false );
		expect( modal.elementShouldBeHidden( wrap ) ).toBe( true );
		expect( modal.elementShouldBeHidden( script ) ).toBe( false );
	} );

	it( 'patches once and skips a missing modal', () => {
		expect( keepPortalVisible( FakeModal ) ).toBe( false );
		expect( keepPortalVisible( undefined ) ).toBe( false );
	} );
} );
