/*
 * Keyboard shortcuts (ux-guidelines §11, R286): `?` opens the list on EditorialOrbit
 * screens, never while typing, and never when shortcuts are off in the profile.
 */
jest.mock(
	'@editorialorbit/ui',
	() => ( {
		Dialog: ( { open, title, children } ) =>
			open ? (
				<div role="dialog" aria-label={ title }>
					{ children }
				</div>
			) : null,
		Shortcut: ( { keys } ) => <kbd>{ keys.join( '+' ) }</kbd>,
	} ),
	{ virtual: true }
);

// A dev dependency of the workspace root, shared by every package's tests.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import {
	ShortcutsDialog,
	isShortcutsKey,
	shortcutGroups,
} from '../ShortcutsDialog';

describe( 'ShortcutsDialog', () => {
	it( 'opens on ? and lists every group', () => {
		render( <ShortcutsDialog /> );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();

		act( () => {
			fireEvent.keyDown( document.body, { key: '?' } );
		} );

		const dialog = screen.getByRole( 'dialog', {
			name: 'Keyboard shortcuts',
		} );
		shortcutGroups().forEach( ( group ) =>
			expect( dialog.textContent ).toContain( group.title )
		);
		expect( dialog.textContent ).toContain( 'Mod+K' );
	} );

	it( 'does nothing while shortcuts are off', () => {
		render( <ShortcutsDialog enabled={ false } /> );
		act( () => {
			fireEvent.keyDown( document.body, { key: '?' } );
		} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'ignores ? typed in a field or with a modifier', () => {
		const input = document.createElement( 'input' );
		document.body.appendChild( input );
		expect( isShortcutsKey( { key: '?', target: input } ) ).toBe( false );
		expect(
			isShortcutsKey( { key: '?', ctrlKey: true, target: document.body } )
		).toBe( false );
		expect( isShortcutsKey( { key: '?', target: document.body } ) ).toBe(
			true
		);
		input.remove();
	} );
} );
