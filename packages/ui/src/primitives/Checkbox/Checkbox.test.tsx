/**
 * Checkbox and CheckboxGroup (components/checkbox.md).
 *
 * @covers TC-DS-004i (Checkbox) Space toggles, the label row toggles, and the mixed state is supported
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { Checkbox, CheckboxGroup } from './Checkbox';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'Checkbox', () => {
	it( 'toggles with Space and with a click on its label (TC-DS-004i)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Checkbox
				label="Email me when a task is assigned"
				description="Writers get an email when a task is assigned to them."
				onChange={ onChange }
			/>
		);
		const box = screen.getByRole( 'checkbox', {
			name: 'Email me when a task is assigned',
		} );
		expect( box ).toHaveAccessibleDescription(
			'Writers get an email when a task is assigned to them.'
		);
		await user.tab();
		expect( box ).toHaveFocus();
		await user.keyboard( ' ' );
		expect( box ).toBeChecked();
		expect( onChange ).toHaveBeenLastCalledWith( true );
		await user.click(
			screen.getByText( 'Email me when a task is assigned' )
		);
		expect( box ).not.toBeChecked();
		expect( onChange ).toHaveBeenLastCalledWith( false );
	} );

	it( 'supports the mixed state (TC-DS-004i)', async () => {
		const user = userEvent.setup();
		function SelectAll() {
			const [ checked, setChecked ] = useState< boolean | 'mixed' >(
				'mixed'
			);
			return (
				<Checkbox
					variant="row-select"
					label="Select all tasks on this page"
					checked={ checked }
					onChange={ setChecked }
				/>
			);
		}
		renderOrbit( <SelectAll /> );
		const box = screen.getByRole( 'checkbox', {
			name: 'Select all tasks on this page',
		} );
		expect( box ).toHaveAttribute( 'aria-checked', 'mixed' );
		expect( box ).toBePartiallyChecked();
		await user.click( box );
		expect( box ).toBeChecked();
		expect( box ).not.toHaveAttribute( 'aria-checked', 'mixed' );
	} );

	it( 'stays focusable but does not change when disabled', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Checkbox
				label="Steps"
				description="Required by Steps"
				disabled
				onChange={ onChange }
			/>
		);
		const box = screen.getByRole( 'checkbox', { name: 'Steps' } );
		expect( box ).toHaveAttribute( 'aria-disabled', 'true' );
		await user.tab();
		expect( box ).toHaveFocus();
		await user.keyboard( ' ' );
		await user.click( box );
		expect( box ).not.toBeChecked();
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'sets aria-invalid', () => {
		renderOrbit( <Checkbox label="I agree" invalid /> );
		expect( screen.getByRole( 'checkbox' ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
	} );
} );

describe( 'CheckboxGroup', () => {
	it( 'is a fieldset that shares a string[] value', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<CheckboxGroup
				label="Notify me about"
				defaultValue={ [ 'assigned' ] }
				onChange={ onChange }
			>
				<Checkbox value="assigned" label="Tasks assigned to me" />
				<Checkbox value="mentions" label="Mentions" />
			</CheckboxGroup>
		);
		expect(
			screen.getByRole( 'group', { name: 'Notify me about' } ).tagName
		).toBe( 'FIELDSET' );
		expect(
			screen.getByRole( 'checkbox', { name: 'Tasks assigned to me' } )
		).toBeChecked();
		await user.click(
			screen.getByRole( 'checkbox', { name: 'Mentions' } )
		);
		expect( onChange ).toHaveBeenLastCalledWith( [
			'assigned',
			'mentions',
		] );
		await user.click(
			screen.getByRole( 'checkbox', { name: 'Tasks assigned to me' } )
		);
		expect( onChange ).toHaveBeenLastCalledWith( [ 'mentions' ] );
	} );
} );
