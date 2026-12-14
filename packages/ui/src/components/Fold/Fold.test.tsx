/**
 * Fold and FoldGroup (components/fold.md).
 */
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Fold, FoldGroup } from './Fold';
import { createMemoryStorage } from '../../provider/storage';
import { OrbitRoot } from '../../provider/OrbitRoot';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'Fold', () => {
	it( 'toggles with Enter and Space, with a labelled region', async () => {
		const user = userEvent.setup();
		const onOpenChange = jest.fn();
		renderOrbit(
			<Fold
				title="Advanced"
				summary="2 of 3 filled"
				onOpenChange={ onOpenChange }
			>
				<button type="button">Inside</button>
			</Fold>
		);
		const header = screen.getByRole( 'button', { name: /Advanced/ } );
		expect( header.closest( 'h3' ) ).not.toBeNull();
		expect( header ).toHaveAttribute( 'aria-expanded', 'false' );
		expect( screen.getByText( 'Inside' ) ).not.toBeVisible();
		await user.tab();
		await user.keyboard( '{Enter}' );
		expect( header ).toHaveAttribute( 'aria-expanded', 'true' );
		expect(
			screen.getByRole( 'region', { name: /Advanced/ } )
		).toBeVisible();
		await user.keyboard( ' ' );
		expect( header ).toHaveAttribute( 'aria-expanded', 'false' );
		expect( onOpenChange.mock.calls ).toEqual( [ [ true ], [ false ] ] );
	} );

	it( 'remembers the open state through the provider storage (persistKey)', async () => {
		const user = userEvent.setup();
		const storage = createMemoryStorage();
		const ui = (
			<OrbitRoot storage={ storage }>
				<Fold title="Advanced" persistKey="settings-general-advanced">
					Body
				</Fold>
			</OrbitRoot>
		);
		const first = render( ui );
		await user.click( screen.getByRole( 'button', { name: /Advanced/ } ) );
		expect( storage.get( 'fold:settings-general-advanced' ) ).toBe( '1' );
		first.unmount();
		render( ui );
		expect(
			screen.getByRole( 'button', { name: /Advanced/ } )
		).toHaveAttribute( 'aria-expanded', 'true' );
	} );

	it( 'stays focusable but closed when disabled, reading the reason', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Fold
				title="Brand rules"
				summary="Needs EditorialOrbit Cloud"
				disabled
			>
				Body
			</Fold>
		);
		const header = screen.getByRole( 'button', {
			name: /Brand rules.*Needs EditorialOrbit Cloud/,
		} );
		await user.tab();
		expect( header ).toHaveFocus();
		expect( header ).toHaveAttribute( 'aria-disabled', 'true' );
		await user.keyboard( '{Enter}' );
		expect( header ).toHaveAttribute( 'aria-expanded', 'false' );
	} );

	it( 'mounts lazy content on first open only', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Fold title="Details" lazy>
				<span>Lazy body</span>
			</Fold>
		);
		expect( screen.queryByText( 'Lazy body' ) ).not.toBeInTheDocument();
		await user.click( screen.getByRole( 'button', { name: /Details/ } ) );
		expect( screen.getByText( 'Lazy body' ) ).toBeVisible();
	} );

	it( 'opens itself when a field inside is invalid', () => {
		renderOrbit(
			<Fold title="Custom fields">
				<input aria-label="Product line" aria-invalid="true" />
			</Fold>
		);
		expect(
			screen.getByRole( 'button', { name: /Custom fields/ } )
		).toHaveAttribute( 'aria-expanded', 'true' );
	} );

	it( 'keeps one fold open in a single FoldGroup', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<FoldGroup single>
				<Fold title="Basics">A</Fold>
				<Fold title="More options">B</Fold>
			</FoldGroup>
		);
		const [ basics, more ] = screen.getAllByRole( 'button' );
		await user.click( basics );
		await user.click( more );
		expect( basics ).toHaveAttribute( 'aria-expanded', 'false' );
		expect( more ).toHaveAttribute( 'aria-expanded', 'true' );
	} );
} );
