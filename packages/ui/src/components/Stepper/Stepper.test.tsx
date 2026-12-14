/**
 * Stepper (components/stepper.md).
 *
 * @covers TC-DS-008f Stepper marks the current step (aria-current="step"); completed steps are keyboard buttons; hidden "Completed" / "Not started"
 */
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Stepper, stepperStatuses } from './Stepper';
import { renderOrbit } from '../../../tests/utils/render';

const steps = [
	{ id: 'address', label: 'Address' },
	{ id: 'install', label: 'Install the Connector' },
	{ id: 'done', label: 'Done' },
];

describe( 'Stepper', () => {
	it( 'marks the current step and names the others (TC-DS-008f)', () => {
		renderOrbit( <Stepper steps={ steps } current="install" /> );
		const nav = screen.getByRole( 'navigation', { name: 'Progress' } );
		const items = within( nav ).getAllByRole( 'listitem' );
		expect( items[ 1 ] ).toHaveAttribute( 'aria-current', 'step' );
		expect( items[ 0 ] ).toHaveTextContent( 'Address, Completed' );
		expect( items[ 2 ] ).toHaveTextContent( 'Done, Not started' );
		expect( screen.getByText( /Step 2 of 3/ ) ).toHaveTextContent(
			'Step 2 of 3 · Install the Connector'
		);
		// Without onStepSelect nothing is a button.
		expect( screen.queryByRole( 'button' ) ).not.toBeInTheDocument();
	} );

	it( 'lets people go back to completed steps only, with the keyboard', async () => {
		const user = userEvent.setup();
		const onStepSelect = jest.fn();
		renderOrbit(
			<Stepper
				steps={ steps }
				current="install"
				onStepSelect={ onStepSelect }
			/>
		);
		const buttons = screen.getAllByRole( 'button' );
		expect( buttons ).toHaveLength( 1 );
		expect( buttons[ 0 ] ).toHaveAccessibleName( 'Go back to Address' );
		await user.tab();
		expect( buttons[ 0 ] ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		await user.keyboard( ' ' );
		expect( onStepSelect.mock.calls ).toEqual( [
			[ 'address' ],
			[ 'address' ],
		] );
	} );

	it( 'derives statuses from current unless a step sets its own', () => {
		expect(
			stepperStatuses(
				[
					...steps,
					{ id: 'sso', label: 'SSO', status: 'unavailable' },
				],
				'install'
			)
		).toEqual( [ 'done', 'current', 'upcoming', 'unavailable' ] );
	} );

	it( 'shows a note instead of "Not available" when an unavailable step gives one', () => {
		renderOrbit(
			<Stepper
				steps={ [
					...steps,
					{
						id: 'sso',
						label: 'SSO',
						status: 'unavailable',
						unavailableNote: 'Turned off',
					},
				] }
				current="install"
			/>
		);
		const step = screen.getByText( 'SSO' ).closest( 'li' ) as HTMLElement;
		expect( within( step ).getByText( 'Turned off' ) ).toBeInTheDocument();
		expect( within( step ).queryByText( /Not available/ ) ).toBeNull();
	} );
} );
