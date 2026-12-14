/**
 * Select (components/select.md).
 *
 * @covers TC-DS-004i Select operated with the keyboard only: arrows, Enter, type-ahead
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { FormField } from '../FormField';
import { Select } from './Select';

const options = [
	{ value: 'mine', label: 'Mine' },
	{ value: 'team', label: 'My team' },
	{ value: 'following', label: 'Following' },
];

describe( 'Select', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'opens, moves and chooses with the keyboard (TC-DS-004i)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<FormField label="Show" help="Whose tasks to list.">
				<Select
					options={ options }
					defaultValue="mine"
					onChange={ onChange }
				/>
			</FormField>
		);
		const trigger = screen.getByRole( 'combobox', { name: 'Show' } );
		expect( trigger ).toHaveAttribute( 'aria-haspopup', 'listbox' );
		expect( trigger ).toHaveAccessibleDescription( 'Whose tasks to list.' );
		expect( trigger ).toHaveTextContent( 'Mine' );
		await user.tab();
		await user.keyboard( '{ArrowDown}' );
		await flush();
		const listbox = screen.getByRole( 'listbox' );
		expect( listbox.closest( '.eo-portal' ) ).not.toBeNull();
		expect(
			screen.getByRole( 'option', { name: 'Mine' } )
		).toHaveAttribute( 'aria-selected', 'true' );
		await user.keyboard( '{ArrowDown}{Enter}' );
		expect( onChange ).toHaveBeenCalledWith( 'team' );
		await flush();
		expect( screen.queryByRole( 'listbox' ) ).not.toBeInTheDocument();
		expect( trigger ).toHaveFocus();
		expect( trigger ).toHaveTextContent( 'My team' );
		// Type-ahead.
		await user.keyboard( '{Enter}' );
		await flush();
		await user.keyboard( 'f' );
		expect(
			screen.getByRole( 'option', { name: 'Following' } )
		).toHaveAttribute( 'data-active-item' );
		await user.keyboard( '{Escape}' );
		await flush();
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		expect( trigger ).toHaveFocus();
	} );

	it( 'shows the placeholder, inline label, invalid and disabled states', () => {
		const { rerender } = renderOrbit(
			<Select
				aria-label="Step"
				options={ options }
				placeholder="Choose a step"
				inlineLabel="Show"
				variant="compact"
				invalid
			/>
		);
		const trigger = screen.getByRole( 'combobox', { name: 'Step' } );
		expect( trigger ).toHaveTextContent( 'Show:Choose a step' );
		expect( trigger ).toHaveAttribute( 'aria-invalid', 'true' );
		rerender( <Select aria-label="Step" options={ options } disabled /> );
		expect( screen.getByRole( 'combobox' ) ).toBeDisabled();
	} );

	it( 'is named by its inline label when nothing else names it', () => {
		renderOrbit(
			<Select
				options={ options }
				defaultValue={ options[ 0 ].value }
				inlineLabel="Rows per page"
				variant="compact"
			/>
		);
		expect(
			screen.getByRole( 'combobox', { name: 'Rows per page' } )
		).toBeInTheDocument();
	} );

	it( 'groups options and says when there is nothing to choose', async () => {
		const user = userEvent.setup();
		const { rerender } = renderOrbit(
			<Select
				aria-label="Step"
				options={ [
					{ value: 'w', label: 'Write', group: 'Steps' },
					{
						value: 'r',
						label: 'Review',
						group: 'Steps',
						description: 'Editors',
					},
				] }
			/>
		);
		await user.click( screen.getByRole( 'combobox' ) );
		await flush();
		expect(
			screen.getByRole( 'group', { name: 'Steps' } )
		).toBeInTheDocument();
		await user.keyboard( '{Escape}' );
		await flush();
		rerender( <Select aria-label="Step" options={ [] } /> );
		await user.click( screen.getByRole( 'combobox' ) );
		await flush();
		expect(
			screen.getByText( 'Nothing to choose yet.' )
		).toBeInTheDocument();
		await user.keyboard( '{Escape}' );
		await flush();
	} );
} );
