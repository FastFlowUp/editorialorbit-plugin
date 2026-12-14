/**
 * FormField and FormField.ErrorSummary (components/form-field.md,
 * patterns/forms-validation.md).
 *
 * @covers TC-DS-004 Label gives the name; aria-describedby lists help and error; aria-invalid only while an error is set
 */
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { FormField } from './FormField';
import { Input } from '../../primitives/Input';
import { RadioGroup } from '../../primitives/Radio';
import { Toggle } from '../../primitives/Toggle';
import { flush, renderOrbit } from '../../../tests/utils/render';

const ids = ( element: HTMLElement ) =>
	( element.getAttribute( 'aria-describedby' ) ?? '' )
		.split( ' ' )
		.filter( Boolean );

describe( 'FormField', () => {
	it( 'wires the label, help and error to the control (TC-DS-004)', () => {
		const { rerender } = renderOrbit(
			<FormField
				label="Due date"
				help="Default: 09:00"
				error="Pick a date after today"
			>
				<Input />
			</FormField>
		);
		const input = screen.getByRole( 'textbox', { name: 'Due date' } );
		expect( input ).toHaveAttribute( 'aria-invalid', 'true' );
		const described = ids( input );
		expect( described ).toHaveLength( 2 );
		const help = screen.getByText( 'Default: 09:00' );
		const error = screen
			.getByText( 'Pick a date after today' )
			.closest( 'p' );
		expect( described ).toEqual( [ help.id, error?.id ] );
		expect( input ).toHaveAccessibleDescription(
			'Default: 09:00 Pick a date after today'
		);

		rerender(
			<FormField label="Due date" help="Default: 09:00">
				<Input />
			</FormField>
		);
		expect( input ).not.toHaveAttribute( 'aria-invalid' );
		expect( ids( input ) ).toEqual( [ help.id ] );
		expect( screen.queryByText( 'Pick a date after today' ) ).toBeNull();
	} );

	it( 'keeps the help visible while an error shows', () => {
		renderOrbit(
			<FormField
				label="Search description"
				help="Shown under the title."
				error="Add a search description before you submit."
			>
				<Input />
			</FormField>
		);
		expect( screen.getByText( 'Shown under the title.' ) ).toBeVisible();
	} );

	it( 'marks required fields in words and sets aria-required', () => {
		renderOrbit(
			<>
				<FormField label="Title" required>
					<Input />
				</FormField>
				<FormField label="Subtitle" optional>
					<Input />
				</FormField>
			</>
		);
		const title = screen.getByRole( 'textbox', {
			name: 'Title (required)',
		} );
		expect( title ).toHaveAttribute( 'aria-required', 'true' );
		expect(
			screen.getByRole( 'textbox', { name: 'Subtitle (optional)' } )
		).not.toHaveAttribute( 'aria-required' );
	} );

	it( 'focuses the control when the label is clicked', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<FormField label="Campaign name">
				<Input />
			</FormField>
		);
		await user.click( screen.getByText( 'Campaign name' ) );
		expect( screen.getByRole( 'textbox' ) ).toHaveFocus();
	} );

	it( 'passes its id to the control', () => {
		renderOrbit(
			<FormField label="Slug" id="slug">
				<Input />
			</FormField>
		);
		expect(
			screen.getByRole( 'textbox', { name: 'Slug' } )
		).toHaveAttribute( 'id', 'slug' );
	} );

	it( 'hides the label visually but keeps the name', () => {
		renderOrbit(
			<FormField label="Search tasks" hideLabel>
				<Input variant="search" />
			</FormField>
		);
		expect(
			screen.getByRole( 'searchbox', { name: 'Search tasks' } )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Search tasks' ).closest( '.eo-visually-hidden' )
		).not.toBeNull();
	} );

	it( 'renders a group as a fieldset with a legend', async () => {
		renderOrbit(
			<FormField
				layout="group"
				label="Who must approve"
				error="Choose who must approve."
			>
				<RadioGroup
					options={ [
						{ value: 'all', label: 'Everyone listed' },
						{ value: 'any', label: 'Any one of them' },
					] }
				/>
			</FormField>
		);
		await flush();
		const group = screen.getByRole( 'group', { name: 'Who must approve' } );
		expect( group.tagName ).toBe( 'FIELDSET' );
		const radios = screen.getByRole( 'radiogroup', {
			name: 'Who must approve',
		} );
		expect( radios ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( radios ).toHaveAccessibleDescription(
			'Choose who must approve.'
		);
	} );

	it( 'shows only its own label beside an inline Toggle', () => {
		renderOrbit(
			<FormField
				layout="inline"
				label="Include sub-campaigns"
				help="Show tasks from every sub-campaign in this view."
			>
				<Toggle label="Include sub-campaigns" />
			</FormField>
		);
		const toggle = screen.getByRole( 'switch', {
			name: 'Include sub-campaigns',
		} );
		expect( toggle ).toHaveAccessibleDescription(
			'Show tasks from every sub-campaign in this view.'
		);
	} );

	it( 'announces the counter politely at 90% and 100% only', () => {
		const { rerender, announce } = renderOrbit(
			<FormField label="Title" counter={ { value: 10, max: 20 } }>
				<Input />
			</FormField>
		);
		const input = screen.getByRole( 'textbox' );
		expect( ids( input ) ).toEqual( [] );
		rerender(
			<FormField label="Title" counter={ { value: 18, max: 20 } }>
				<Input />
			</FormField>
		);
		expect( announce ).toHaveBeenLastCalledWith( '18 / 20', 'polite' );
		expect( ids( input ) ).toHaveLength( 1 );
		rerender(
			<FormField label="Title" counter={ { value: 19, max: 20 } }>
				<Input />
			</FormField>
		);
		expect( announce ).toHaveBeenCalledTimes( 1 );
		rerender(
			<FormField label="Title" counter={ { value: 20, max: 20 } }>
				<Input />
			</FormField>
		);
		expect( announce ).toHaveBeenLastCalledWith( '20 / 20', 'polite' );
		expect( announce ).toHaveBeenCalledTimes( 2 );
	} );
} );

it( 'warns in strict mode when the label is missing', () => {
	const warn = jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
	renderOrbit(
		<FormField label="">
			<Input />
		</FormField>
	);
	expect( warn ).toHaveBeenCalledWith(
		expect.stringContaining( 'FormField needs a `label`' )
	);
	warn.mockRestore();
} );

describe( 'FormField.ErrorSummary', () => {
	it( 'is an alert that takes focus and links each problem to its field', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<form>
				<FormField.ErrorSummary
					errors={ [
						{
							fieldId: 'description',
							message:
								'Add a search description before you submit.',
						},
						{ fieldId: 'due', message: 'Pick a due date.' },
					] }
				/>
				<FormField
					label="Search description"
					id="description"
					error="Add a search description before you submit."
				>
					<Input />
				</FormField>
				<FormField label="Due date" id="due" error="Pick a due date.">
					<Input />
				</FormField>
			</form>
		);
		const summary = screen.getByRole( 'alert' );
		expect( summary ).toHaveFocus();
		expect( summary ).toHaveAccessibleName(
			'Fix these before you continue:'
		);
		await user.click(
			within( summary ).getByRole( 'link', { name: 'Pick a due date.' } )
		);
		expect(
			screen.getByRole( 'textbox', { name: 'Due date' } )
		).toHaveFocus();
	} );

	it( 'renders nothing without errors', () => {
		const { container } = renderOrbit(
			<FormField.ErrorSummary errors={ [] } />
		);
		expect( container.querySelector( '.eo-error-summary' ) ).toBeNull();
	} );
} );
