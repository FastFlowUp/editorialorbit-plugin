/**
 * Badge (components/badge.md).
 *
 * @covers TC-DS-008f Badge: ref and removable badges are the only tab stops and work with Enter and Space
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Badge } from './Badge';
import { flush, renderOrbit } from '../../../tests/utils/render';

afterEach( () => {
	document.body.innerHTML = '';
} );

describe( 'Badge', () => {
	it( 'renders a static tag as text, not a tab stop', async () => {
		const user = userEvent.setup();
		renderOrbit( <Badge>Product</Badge> );
		expect( screen.getByText( 'Product' ) ).toBeInTheDocument();
		await user.tab();
		expect( document.body ).toHaveFocus();
	} );

	it( 'hides a zero count and gives counts their spoken context', () => {
		const { container, rerender } = renderOrbit(
			<Badge variant="count" count={ 0 } aria-label="0 tasks" />
		);
		expect( container.querySelector( '.eo-badge' ) ).toBeNull();
		rerender(
			<Badge variant="count" count={ 1204 } aria-label="1,204 tasks" />
		);
		const badge = container.querySelector( '.eo-badge' )!;
		expect( badge ).toHaveTextContent( '1,204' );
		expect( screen.getByText( '1,204 tasks' ) ).toHaveClass(
			'eo-visually-hidden'
		);
	} );

	it( 'reads the Cloud tag as "Needs EditorialOrbit Cloud"', () => {
		renderOrbit( <Badge variant="cloud" /> );
		expect( screen.getByText( 'Cloud' ) ).toHaveAttribute(
			'aria-hidden',
			'true'
		);
		expect(
			screen.getByText( 'Needs EditorialOrbit Cloud' )
		).toBeInTheDocument();
	} );

	it( 'copies a ref ID with Enter and announces it', async () => {
		const user = userEvent.setup();
		const writeText = jest.fn().mockResolvedValue( undefined );
		Object.defineProperty( navigator, 'clipboard', {
			configurable: true,
			value: { writeText },
		} );
		const { announce } = renderOrbit(
			<Badge variant="ref">TSK-123</Badge>
		);
		await user.tab();
		const button = screen.getByRole( 'button', { name: 'Copy TSK-123' } );
		expect( button ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		expect( writeText ).toHaveBeenCalledWith( 'TSK-123' );
		expect( announce ).toHaveBeenCalledWith( 'Copied', 'polite' );
		await user.keyboard( '{Escape}' );
		await flush();
	} );

	it( 'removes a label with its own button', async () => {
		const user = userEvent.setup();
		const onRemove = jest.fn();
		renderOrbit( <Badge onRemove={ onRemove }>Q4</Badge> );
		await user.tab();
		const remove = screen.getByRole( 'button', {
			name: 'Remove label Q4',
		} );
		expect( remove ).toHaveFocus();
		await user.keyboard( ' ' );
		expect( onRemove ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'shows a round glyph on results and the Bot icon on agent tags', () => {
		const { container } = renderOrbit(
			<>
				<Badge variant="result" tone="ok">
					Pass
				</Badge>
				<Badge variant="agent">by agent</Badge>
			</>
		);
		expect(
			container.querySelectorAll( 'svg[aria-hidden="true"]' )
		).toHaveLength( 2 );
	} );
} );
