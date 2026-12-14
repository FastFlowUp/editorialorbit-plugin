/**
 * Textarea (components/textarea.md).
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Textarea } from './Textarea';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'Textarea', () => {
	it( 'adds new lines with Enter and reports the value first', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Textarea
				aria-label="What needs to change?"
				onChange={ onChange }
			/>
		);
		const field = screen.getByRole( 'textbox' );
		expect( field ).toHaveAttribute( 'rows', '3' );
		await user.type( field, 'a{Enter}b' );
		expect( onChange ).toHaveBeenLastCalledWith(
			'a\nb',
			expect.anything()
		);
	} );

	it( 'submits the form with Ctrl/⌘ + Enter when asked', async () => {
		const user = userEvent.setup();
		const onSubmit = jest.fn( ( event ) => event.preventDefault() );
		renderOrbit(
			<form onSubmit={ onSubmit }>
				<Textarea
					aria-label="Comment"
					variant="comment"
					submitOnModEnter
				/>
			</form>
		);
		const field = screen.getByRole( 'textbox' );
		expect( field ).toHaveAttribute( 'rows', '2' );
		await user.type( field, 'Looks good' );
		await user.keyboard( '{Enter}' );
		expect( onSubmit ).not.toHaveBeenCalled();
		await user.keyboard( '{Control>}{Enter}{/Control}' );
		expect( onSubmit ).toHaveBeenCalledTimes( 1 );
		await user.keyboard( '{Meta>}{Enter}{/Meta}' );
		expect( onSubmit ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'sets aria-invalid and disabled', () => {
		renderOrbit(
			<>
				<Textarea aria-label="Reason" invalid />
				<Textarea aria-label="Notes" disabled />
			</>
		);
		expect(
			screen.getByRole( 'textbox', { name: 'Reason' } )
		).toHaveAttribute( 'aria-invalid', 'true' );
		expect(
			screen.getByRole( 'textbox', { name: 'Notes' } )
		).toBeDisabled();
	} );
} );
