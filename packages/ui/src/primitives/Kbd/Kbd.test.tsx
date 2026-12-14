/**
 * Kbd and Shortcut (components/kbd.md).
 *
 * @covers TC-DS-008f Kbd: native kbd caps, Mod shown as Ctrl or ⌘, glyph keys named in words, single-key caps hidden when shortcuts are off
 */
import { screen } from '@testing-library/react';
import { Kbd, Shortcut, toAriaKeyShortcuts } from './Kbd';
import { OrbitProvider } from '../../provider/OrbitProvider';
import { renderOrbit } from '../../../tests/utils/render';

const setPlatform = ( platform: string ) =>
	Object.defineProperty( navigator, 'platform', {
		configurable: true,
		get: () => platform,
	} );

afterEach( () => setPlatform( '' ) );

describe( 'Kbd', () => {
	it( 'renders a native kbd', () => {
		const { container } = renderOrbit( <Kbd>N</Kbd> );
		const cap = container.querySelector( 'kbd.eo-kbd' );
		expect( cap ).toHaveTextContent( 'N' );
	} );

	it( 'shows Mod as Ctrl outside Apple platforms, as nested kbd caps', () => {
		setPlatform( 'Linux x86_64' );
		const { container } = renderOrbit(
			<Shortcut keys={ [ 'Mod', 'Shift', 'p' ] } />
		);
		const outer = container.querySelector( 'kbd.eo-shortcut' )!;
		expect(
			[ ...outer.querySelectorAll( 'kbd.eo-kbd' ) ].map(
				( cap ) => cap.textContent
			)
		).toEqual( [ 'Ctrl', 'Shift', 'P' ] );
	} );

	it( 'shows ⌘ on macOS and names glyph keys in words', () => {
		setPlatform( 'MacIntel' );
		const { container } = renderOrbit(
			<Shortcut keys={ [ 'Mod', 'Shift', 'ArrowLeft' ] } />
		);
		const caps = container.querySelectorAll( 'kbd.eo-kbd' );
		expect( caps[ 0 ] ).toHaveTextContent( '⌘Command' );
		expect( caps[ 0 ].querySelector( '[aria-hidden]' ) ).toHaveTextContent(
			'⌘'
		);
		expect( screen.getByText( 'Shift' ) ).toHaveClass(
			'eo-visually-hidden'
		);
		expect( screen.getByText( 'Left arrow' ) ).toBeInTheDocument();
	} );

	it( 'hides single-key shortcuts when shortcuts are off, but keeps combinations', () => {
		const { container } = renderOrbit(
			<OrbitProvider shortcutsEnabled={ false }>
				<Kbd>N</Kbd>
				<Shortcut keys={ [ 'C' ] } />
				<Shortcut keys={ [ 'Mod', 'K' ] } />
				<Kbd>Esc</Kbd>
			</OrbitProvider>
		);
		const caps = [ ...container.querySelectorAll( 'kbd.eo-kbd' ) ].map(
			( cap ) => cap.textContent
		);
		expect( caps ).toEqual( [ 'Ctrl', 'K', 'Esc' ] );
	} );

	it( 'builds aria-keyshortcuts for both modifier keys', () => {
		expect( toAriaKeyShortcuts( [ 'Mod', 'K' ] ) ).toBe(
			'Control+K Meta+K'
		);
		expect( toAriaKeyShortcuts( [ 'Alt', 'Shift', 'n' ] ) ).toBe(
			'Alt+Shift+N'
		);
	} );
} );
