/**
 * SegmentedControl (components/segmented-control.md).
 *
 * @covers TC-DS-004i (SegmentedControl) Arrows move and select at once; Home/End; values as documented
 * @covers TC-DS-003e (unit part) → moves to the visually next segment in RTL
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { SegmentedControl } from './SegmentedControl';
import { IconChartBar, IconChartLine } from '../../icons';
import { flush, renderOrbit } from '../../../tests/utils/render';

const RANGE = [
	{ value: 'month', label: 'Month' },
	{ value: 'week', label: 'Week' },
	{ value: 'day', label: 'Day' },
];

describe( 'SegmentedControl', () => {
	it( 'is a named radiogroup; arrows and Home/End select at once (TC-DS-004i)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<SegmentedControl
				label="Calendar range"
				options={ RANGE }
				defaultValue="month"
				onChange={ onChange }
			/>
		);
		await flush();
		expect(
			screen.getByRole( 'radiogroup', { name: 'Calendar range' } )
		).toBeInTheDocument();
		await user.tab();
		const month = screen.getByRole( 'radio', { name: 'Month' } );
		expect( month ).toHaveFocus();
		expect( month ).toHaveAttribute( 'aria-checked', 'true' );
		await user.keyboard( '{ArrowRight}' );
		expect( screen.getByRole( 'radio', { name: 'Week' } ) ).toHaveAttribute(
			'aria-checked',
			'true'
		);
		expect( onChange ).toHaveBeenLastCalledWith( 'week' );
		await user.keyboard( '{End}' );
		expect( onChange ).toHaveBeenLastCalledWith( 'day' );
		await user.keyboard( '{Home}' );
		expect( onChange ).toHaveBeenLastCalledWith( 'month' );
		await user.keyboard( '{ArrowLeft}' );
		expect( onChange ).toHaveBeenLastCalledWith( 'day' );
	} );

	it( 'keeps one tab stop', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<>
				<SegmentedControl
					label="Mode"
					options={ RANGE }
					defaultValue="week"
				/>
				<button type="button">After</button>
			</>
		);
		await flush();
		await user.tab();
		expect( screen.getByRole( 'radio', { name: 'Week' } ) ).toHaveFocus();
		await user.tab();
		expect( screen.getByRole( 'button', { name: 'After' } ) ).toHaveFocus();
	} );

	it( 'mirrors the arrow keys in RTL (TC-DS-003e)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<SegmentedControl
				label="Calendar range"
				options={ RANGE }
				defaultValue="week"
				onChange={ onChange }
			/>,
			{ dir: 'rtl' }
		);
		await flush();
		await user.tab();
		await user.keyboard( '{ArrowRight}' );
		expect( onChange ).toHaveBeenLastCalledWith( 'month' );
	} );

	it( 'names icon-only segments', async () => {
		renderOrbit(
			<SegmentedControl
				label="Chart type"
				variant="icon"
				options={ [
					{ value: 'line', label: 'Line chart', icon: IconChartLine },
					{ value: 'bar', label: 'Bar chart', icon: IconChartBar },
				] }
			/>
		);
		await flush();
		expect(
			screen.getByRole( 'radio', { name: 'Line chart' } )
		).toHaveAttribute( 'aria-checked', 'true' );
		expect(
			screen.getByRole( 'radio', { name: 'Bar chart' } )
		).toBeInTheDocument();
	} );

	it( 'skips a disabled segment', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<SegmentedControl
				label="Mode"
				options={ [
					{ value: 'a', label: 'Inline' },
					{ value: 'b', label: 'Side by side', disabled: true },
					{ value: 'c', label: 'Raw' },
				] }
				onChange={ onChange }
			/>
		);
		await flush();
		await user.tab();
		await user.keyboard( '{ArrowRight}' );
		expect( onChange ).toHaveBeenLastCalledWith( 'c' );
	} );
} );
