/**
 * Banner (components/banner.md).
 *
 * @covers TC-DS-006e Every kind shows its round glyph (i, ✓, !, !) plus text, takes its
 *                    colours from the notice tokens, and the error banner's action is the
 *                    only primary button in it (prop `kind` per banner.md; the TC says `status`)
 */
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit } from '../../../tests/utils/render';
import { Button } from '../../primitives/Button';
import { Banner } from './Banner';
import type { BannerKind } from './Banner';

const glyphs: Array< [ BannerKind, string, string ] > = [
	[ 'info', 'i', 'status' ],
	[ 'success', '', 'status' ],
	[ 'warning', '!', 'status' ],
	[ 'error', '!', 'alert' ],
];

describe( 'Banner', () => {
	it.each( glyphs )(
		'renders %s with its glyph, text and role (TC-DS-006e)',
		( kind, mark, role ) => {
			renderOrbit(
				<Banner kind={ kind } title="Reports stopped updating">
					Reconnect Google to start again.
				</Banner>
			);
			const banner = screen.getByRole( role );
			expect( banner ).toHaveClass( 'eo-banner', `eo-banner--${ kind }` );
			expect( banner ).toHaveTextContent(
				'Reports stopped updatingReconnect Google to start again.'
			);
			const glyph = banner.querySelector( '.eo-glyph' ) as HTMLElement;
			expect( glyph ).toHaveAttribute( 'aria-hidden', 'true' );
			expect( glyph ).toHaveClass( `eo-glyph--${ kind }` );
			// Success draws a check; the others a letter.
			expect( glyph.textContent ).toBe( mark );
			expect( glyph.querySelector( 'svg' ) !== null ).toBe(
				kind === 'success'
			);
		}
	);

	it( 'keeps the error banner action the only primary button (TC-DS-006e)', () => {
		renderOrbit(
			<Banner
				kind="error"
				dismissible
				actions={ <Button variant="primary">Try again</Button> }
			>
				{ "Couldn't load tasks." }
			</Banner>
		);
		const banner = screen.getByRole( 'alert' );
		expect( banner.querySelectorAll( '.eo-button--primary' ) ).toHaveLength(
			1
		);
		expect(
			within( banner ).getByRole( 'button', { name: 'Try again' } )
		).toHaveClass( 'eo-button--primary' );
		// Dismiss is a ghost IconButton, never a second primary.
		expect(
			within( banner ).getByRole( 'button', { name: 'Dismiss' } )
		).toHaveClass( 'eo-icon-button--ghost' );
	} );

	it( 'calls onDismiss', async () => {
		const user = userEvent.setup();
		const onDismiss = jest.fn();
		renderOrbit(
			<Banner dismissible onDismiss={ onDismiss }>
				Managed by EditorialOrbit.
			</Banner>
		);
		await user.click( screen.getByRole( 'button', { name: 'Dismiss' } ) );
		expect( onDismiss ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'wraps page banners in a labelled region', () => {
		renderOrbit(
			<Banner kind="warning" placement="page">
				Publishing is paused for all sites.
			</Banner>
		);
		expect(
			screen.getByRole( 'region', {
				name: 'Publishing is paused for all sites.',
			} )
		).toContainElement( screen.getByRole( 'status' ) );
	} );

	it( 'folds support details and copies them with a "Copied" toast', async () => {
		const user = userEvent.setup();
		const writeText = jest.fn().mockResolvedValue( undefined );
		Object.defineProperty( window.navigator, 'clipboard', {
			configurable: true,
			value: { writeText },
		} );
		const { announce } = renderOrbit(
			<Banner kind="error" details="EOC-409 · request 7f3a">
				{ "Couldn't publish." }
			</Banner>
		);
		await user.click( screen.getByText( 'Details for support' ) );
		await user.click( screen.getByRole( 'button', { name: 'Copy' } ) );
		expect( writeText ).toHaveBeenCalledWith( 'EOC-409 · request 7f3a' );
		await waitFor( () =>
			expect( announce ).toHaveBeenCalledWith( 'Copied', 'polite' )
		);
	} );

	it( 'forwards the ref and className', () => {
		const ref = { current: null as HTMLDivElement | null };
		renderOrbit(
			<Banner ref={ ref } className="extra">
				Text
			</Banner>
		);
		expect( ref.current ).toHaveClass( 'eo-banner', 'extra' );
	} );
} );
