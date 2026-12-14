/**
 * Radio and RadioGroup (components/radio.md).
 *
 * @covers TC-DS-004i (Radio) Arrow keys move and select; Tab enters on the checked option; RTL follows the visual direction
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Radio, RadioGroup } from './Radio';
import { flush, renderOrbit } from '../../../tests/utils/render';

const OPTIONS = [
	{ value: 'auto', label: 'Automatic' },
	{ value: 'always', label: 'Always' },
	{ value: 'never', label: 'Never' },
];

describe( 'RadioGroup', () => {
	it( 'moves and selects with the arrow keys, wrapping (TC-DS-004i)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<RadioGroup
				label="Show the AI-use note"
				defaultValue="auto"
				options={ OPTIONS }
				onChange={ onChange }
			/>
		);
		await flush();
		expect(
			screen.getByRole( 'radiogroup', { name: 'Show the AI-use note' } )
		).toBeInTheDocument();
		await user.tab();
		const auto = screen.getByRole( 'radio', { name: 'Automatic' } );
		expect( auto ).toHaveFocus();
		expect( auto ).toBeChecked();
		await user.keyboard( '{ArrowDown}' );
		expect( screen.getByRole( 'radio', { name: 'Always' } ) ).toBeChecked();
		expect( onChange ).toHaveBeenLastCalledWith( 'always' );
		await user.keyboard( '{ArrowRight}' );
		expect( screen.getByRole( 'radio', { name: 'Never' } ) ).toHaveFocus();
		expect( onChange ).toHaveBeenLastCalledWith( 'never' );
		await user.keyboard( '{ArrowDown}' );
		expect(
			screen.getByRole( 'radio', { name: 'Automatic' } )
		).toBeChecked();
		await user.keyboard( '{ArrowUp}' );
		expect( onChange ).toHaveBeenLastCalledWith( 'never' );
	} );

	it( 'enters on the checked option and leaves with one Tab', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<>
				<RadioGroup
					label="Mode"
					defaultValue="always"
					options={ OPTIONS }
				/>
				<button type="button">After</button>
			</>
		);
		await flush();
		await user.tab();
		expect( screen.getByRole( 'radio', { name: 'Always' } ) ).toHaveFocus();
		await user.tab();
		expect( screen.getByRole( 'button', { name: 'After' } ) ).toHaveFocus();
	} );

	it( 'follows the visual direction in RTL', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<RadioGroup
				label="Mode"
				variant="inline"
				defaultValue="always"
				options={ OPTIONS }
				onChange={ onChange }
			/>,
			{ dir: 'rtl' }
		);
		await flush();
		await user.tab();
		await user.keyboard( '{ArrowLeft}' );
		expect( onChange ).toHaveBeenLastCalledWith( 'never' );
	} );

	it( 'renders Radio children with descriptions and skips disabled options', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<RadioGroup
				label="Who must approve"
				defaultValue="all"
				variant="card"
			>
				<Radio
					value="all"
					label="Everyone listed"
					description="All reviewers approve before the step is done."
				/>
				<Radio value="locked" label="A named team" disabled />
				<Radio value="any" label="Any one of them" />
			</RadioGroup>
		);
		await flush();
		expect(
			screen.getByRole( 'radio', { name: 'Everyone listed' } )
		).toHaveAccessibleDescription(
			'All reviewers approve before the step is done.'
		);
		await user.tab();
		await user.keyboard( '{ArrowDown}' );
		expect(
			screen.getByRole( 'radio', { name: 'Any one of them' } )
		).toBeChecked();
	} );

	it( 'marks the group invalid', async () => {
		renderOrbit(
			<RadioGroup label="Pick one" invalid options={ OPTIONS } />
		);
		await flush();
		expect( screen.getByRole( 'radiogroup' ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
	} );
} );
