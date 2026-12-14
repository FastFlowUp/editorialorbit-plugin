/**
 * Toggle (components/toggle.md).
 *
 * @covers TC-DS-004h Space flips aria-checked on the switch, onChange(true) once; a label click toggles too
 */
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Toggle } from './Toggle';
import { flush, renderOrbit } from '../../../tests/utils/render';

describe( 'Toggle', () => {
	it( 'switches with Space and calls onChange once (TC-DS-004h)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Toggle
				label="Email me when a task is assigned"
				onChange={ onChange }
			/>
		);
		const toggle = screen.getByRole( 'switch', {
			name: 'Email me when a task is assigned',
		} );
		expect( toggle ).toHaveAttribute( 'aria-checked', 'false' );
		await user.tab();
		expect( toggle ).toHaveFocus();
		await user.keyboard( ' ' );
		expect( toggle ).toHaveAttribute( 'aria-checked', 'true' );
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		expect( onChange ).toHaveBeenCalledWith( true );
	} );

	it( 'toggles with Enter and with a click on the label (TC-DS-004h)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Toggle
				label="Include sub-campaigns"
				description="Show tasks from every sub-campaign in this view."
				onChange={ onChange }
			/>
		);
		const toggle = screen.getByRole( 'switch', {
			name: 'Include sub-campaigns',
		} );
		expect( toggle ).toHaveAccessibleDescription(
			'Show tasks from every sub-campaign in this view.'
		);
		await user.click( screen.getByText( 'Include sub-campaigns' ) );
		expect( toggle ).toHaveAttribute( 'aria-checked', 'true' );
		await user.keyboard( '{Enter}' );
		expect( toggle ).toHaveAttribute( 'aria-checked', 'false' );
		expect( onChange.mock.calls ).toEqual( [ [ true ], [ false ] ] );
	} );

	it( 'shows Loading while a returned promise runs, and keeps the new value', async () => {
		const user = userEvent.setup();
		let resolve = () => {};
		const onChange = jest.fn(
			() => new Promise< void >( ( r ) => ( resolve = r ) )
		);
		renderOrbit( <Toggle label="Briefs" onChange={ onChange } /> );
		const toggle = screen.getByRole( 'switch', { name: 'Briefs' } );
		await user.click( toggle );
		expect( toggle ).toHaveAttribute( 'aria-busy', 'true' );
		expect( toggle ).toHaveAttribute( 'aria-checked', 'true' );
		await user.click( toggle );
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		await act( async () => resolve() );
		expect( toggle ).not.toHaveAttribute( 'aria-busy' );
		expect( toggle ).toHaveAttribute( 'aria-checked', 'true' );
	} );

	it( 'rolls back and explains when the promise rejects', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn( () =>
			Promise.reject(
				new Error( "Couldn't turn on AI. Check your key." )
			)
		);
		const { announce } = renderOrbit(
			<Toggle
				label="AI"
				description="Writers can ask AI for help."
				onChange={ onChange }
			/>
		);
		const toggle = screen.getByRole( 'switch', { name: 'AI' } );
		await user.click( toggle );
		expect( toggle ).toHaveAttribute( 'aria-checked', 'false' );
		expect( toggle ).toHaveAccessibleDescription(
			"Couldn't turn on AI. Check your key."
		);
		expect( announce ).toHaveBeenCalledWith(
			"Couldn't turn on AI. Check your key.",
			'assertive'
		);
	} );

	it( 'stays focusable but does not switch when disabled', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Toggle
				label="Pause all publishing"
				description="Turn on Workflows first"
				disabled
				onChange={ onChange }
			/>
		);
		const toggle = screen.getByRole( 'switch' );
		expect( toggle ).toHaveAttribute( 'aria-disabled', 'true' );
		await user.tab();
		expect( toggle ).toHaveFocus();
		await user.keyboard( ' ' );
		await user.click( screen.getByText( 'Pause all publishing' ) );
		expect( onChange ).not.toHaveBeenCalled();
		expect( toggle ).toHaveAttribute( 'aria-checked', 'false' );
	} );

	it( 'follows a controlled value', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit( <Toggle label="On" checked onChange={ onChange } /> );
		await user.click( screen.getByRole( 'switch' ) );
		expect( onChange ).toHaveBeenCalledWith( false );
		expect( screen.getByRole( 'switch' ) ).toHaveAttribute(
			'aria-checked',
			'true'
		);
	} );

	it( 'asks with a confirm Dialog first when `confirm` is set', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Toggle
				label="Pause all publishing"
				onChange={ onChange }
				confirm={ {
					title: 'Pause publishing for all sites?',
					description:
						'Nothing is published until you turn it back on.',
					confirmLabel: 'Pause publishing',
					tone: 'danger',
				} }
			/>
		);
		const toggle = screen.getByRole( 'switch', {
			name: 'Pause all publishing',
		} );
		await user.click( toggle );
		await flush();
		expect(
			screen.getByRole( 'alertdialog', {
				name: 'Pause publishing for all sites?',
			} )
		).toBeInTheDocument();
		expect( onChange ).not.toHaveBeenCalled();
		expect( toggle ).toHaveAttribute( 'aria-checked', 'false' );
		// Cancel leaves it off and returns focus to the switch.
		await user.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		await flush();
		expect( onChange ).not.toHaveBeenCalled();
		expect( toggle ).toHaveAttribute( 'aria-checked', 'false' );
		expect( toggle ).toHaveFocus();
		// Confirming switches it.
		await user.click( toggle );
		await flush();
		await user.click(
			screen.getByRole( 'button', { name: 'Pause publishing' } )
		);
		await flush();
		expect( onChange ).toHaveBeenCalledWith( true );
		expect( toggle ).toHaveAttribute( 'aria-checked', 'true' );
	} );

	it( 'asks only when the confirm function returns options', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Toggle
				label="Briefs"
				defaultChecked
				onChange={ onChange }
				confirm={ ( next ) =>
					next
						? null
						: {
								title: 'Turn off Briefs?',
								confirmLabel: 'Turn off Briefs',
						  }
				}
			/>
		);
		const toggle = screen.getByRole( 'switch', { name: 'Briefs' } );
		await user.click( toggle );
		await flush();
		expect(
			screen.getByRole( 'dialog', { name: 'Turn off Briefs?' } )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Turn off Briefs' } )
		);
		await flush();
		expect( onChange ).toHaveBeenLastCalledWith( false );
		await user.click( toggle );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( onChange ).toHaveBeenLastCalledWith( true );
	} );
} );
