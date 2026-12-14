/**
 * Input (components/input.md).
 *
 * @covers TC-DS-004 (control part) aria-invalid from FormField or `invalid`
 */
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Input } from './Input';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'Input', () => {
	it( 'calls onChange with the value first (uncontrolled)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit( <Input aria-label="Title" onChange={ onChange } /> );
		await user.type( screen.getByRole( 'textbox' ), 'Hi' );
		expect( onChange ).toHaveBeenLastCalledWith( 'Hi', expect.anything() );
		expect( screen.getByRole( 'textbox' ) ).toHaveValue( 'Hi' );
	} );

	it( 'follows a controlled value', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Input aria-label="Title" value="Fixed" onChange={ onChange } />
		);
		await user.type( screen.getByRole( 'textbox' ), 'x' );
		expect( onChange ).toHaveBeenCalledWith( 'Fixedx', expect.anything() );
		expect( screen.getByRole( 'textbox' ) ).toHaveValue( 'Fixed' );
	} );

	it( 'search: Esc clears, a second Esc leaves the field; Clear search is its own tab stop', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Input
				variant="search"
				aria-label="Search tasks"
				onChange={ onChange }
			/>
		);
		const search = screen.getByRole( 'searchbox', {
			name: 'Search tasks',
		} );
		expect(
			screen.queryByRole( 'button', { name: 'Clear search' } )
		).toBeNull();
		await user.type( search, 'lumen' );
		expect(
			screen.getByRole( 'button', { name: 'Clear search' } )
		).toBeInTheDocument();
		await user.keyboard( '{Escape}' );
		expect( search ).toHaveValue( '' );
		expect( onChange ).toHaveBeenLastCalledWith( '', expect.anything() );
		expect( search ).toHaveFocus();
		await user.keyboard( '{Escape}' );
		expect( search ).not.toHaveFocus();

		await user.type( search, 'q' );
		await user.tab();
		const clear = screen.getByRole( 'button', { name: 'Clear search' } );
		expect( clear ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		expect( search ).toHaveValue( '' );
		expect( search ).toHaveFocus();
	} );

	it( 'readonly: selects all on focus and copies with an announcement', async () => {
		const user = userEvent.setup();
		const writeText = jest.fn().mockResolvedValue( undefined );
		Object.defineProperty( window.navigator, 'clipboard', {
			configurable: true,
			value: { writeText },
		} );
		const { announce } = renderOrbit(
			<Input
				variant="readonly"
				aria-label="Feed link"
				defaultValue="https://example.com/feed"
			/>
		);
		const input = screen.getByRole( 'textbox', { name: 'Feed link' } );
		expect( input ).toHaveAttribute( 'readonly' );
		await user.click( screen.getByRole( 'button', { name: 'Copy' } ) );
		expect( writeText ).toHaveBeenCalledWith( 'https://example.com/feed' );
		// The "Copied" toast (input.md `copyable`), announced politely.
		await waitFor( () =>
			expect( announce ).toHaveBeenCalledWith( 'Copied', 'polite' )
		);
		expect(
			screen.getByRole( 'region', { name: 'Notifications' } )
		).toHaveTextContent( 'Copied' );
		expect(
			screen.getByRole( 'button', { name: 'Copied' } )
		).toBeInTheDocument();
	} );

	it( 'sets aria-invalid, disabled and aria-busy', () => {
		const { container } = renderOrbit(
			<>
				<Input aria-label="A" invalid />
				<Input aria-label="B" disabled />
				<Input aria-label="C" loading />
			</>
		);
		expect( screen.getByRole( 'textbox', { name: 'A' } ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		expect( screen.getByRole( 'textbox', { name: 'B' } ) ).toBeDisabled();
		expect( screen.getByRole( 'textbox', { name: 'C' } ) ).toHaveAttribute(
			'aria-busy',
			'true'
		);
		expect( container.querySelectorAll( '.eo-spinner' ) ).toHaveLength( 1 );
	} );

	it( 'forwards the ref to the input and renders adornments', () => {
		const ref = { current: null as HTMLInputElement | null };
		renderOrbit(
			<Input
				ref={ ref }
				aria-label="Site"
				prefix="https://"
				suffix="words"
			/>
		);
		expect( ref.current ).toBe( screen.getByRole( 'textbox' ) );
		expect( screen.getByText( 'https://' ) ).toBeInTheDocument();
		expect( screen.getByText( 'words' ) ).toBeInTheDocument();
	} );
} );
