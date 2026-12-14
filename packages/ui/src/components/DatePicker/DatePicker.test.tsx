/**
 * DatePicker (components/date-picker.md).
 *
 * @covers TC-DS-004g Open on 9 Nov 2026: →, ↓, Page Down, Home, End move to 10 Nov,
 *                    17 Nov, 17 Dec, the week's first day and last day; Enter sets the
 *                    value and the field shows "20 Dec 2026" from the dateAdapter
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { mockVisibleLayout } from '../../../tests/utils/visible';
import { OrbitProvider } from '../../provider/OrbitProvider';
import { createIntlDateAdapter } from '../../provider/dateAdapter';
import { FormField } from '../FormField';
import { DatePicker } from './DatePicker';
import type { DatePickerProps } from './DatePicker';
import { addMonths, parseTime, wallToInstant } from './dates';

const adapter = createIntlDateAdapter( {
	timeZone: 'Europe/London',
	locale: 'en-GB',
	weekStartsOn: 1,
} );

function Picker( props: DatePickerProps ) {
	return (
		<OrbitProvider dateAdapter={ adapter }>
			<FormField label="Due date">
				<DatePicker { ...props } />
			</FormField>
		</OrbitProvider>
	);
}

const focused = () =>
	screen.getByRole( 'grid' ).ownerDocument
		.activeElement as HTMLElement | null;
const focusedLabel = () => focused()?.getAttribute( 'aria-label' );

describe( 'DatePicker', () => {
	let restore: () => void;
	beforeAll( () => {
		restore = mockVisibleLayout();
	} );
	afterAll( () => restore() );

	it( 'moves through the grid with the keyboard and sets the value (TC-DS-004g)', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Picker defaultValue="2026-11-09" onChange={ onChange } />
		);
		const trigger = screen.getByRole( 'button', { name: /^Due date/ } );
		expect( trigger ).toHaveTextContent( '9 Nov 2026' );
		await user.tab();
		await user.keyboard( '{Enter}' );
		await flush();
		const dialog = screen.getByRole( 'dialog', { name: 'November 2026' } );
		expect( screen.getByRole( 'grid' ) ).toBeInTheDocument();
		expect( dialog ).toBeInTheDocument();
		expect( focusedLabel() ).toBe( 'Monday, 9 November 2026' );
		await user.keyboard( '{ArrowRight}' );
		expect( focusedLabel() ).toBe( 'Tuesday, 10 November 2026' );
		await user.keyboard( '{ArrowDown}' );
		expect( focusedLabel() ).toBe( 'Tuesday, 17 November 2026' );
		await user.keyboard( '{PageDown}' );
		expect( focusedLabel() ).toBe( 'Thursday, 17 December 2026' );
		expect(
			screen.getByRole( 'dialog', { name: 'December 2026' } )
		).toBeInTheDocument();
		await user.keyboard( '{Home}' );
		expect( focusedLabel() ).toBe( 'Monday, 14 December 2026' );
		await user.keyboard( '{End}' );
		expect( focusedLabel() ).toBe( 'Sunday, 20 December 2026' );
		await user.keyboard( '{Enter}' );
		expect( onChange ).toHaveBeenCalledWith( '2026-12-20' );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( trigger ).toHaveTextContent( '20 Dec 2026' );
		expect( trigger ).toHaveFocus();
	} );

	it( 'keeps days outside min and max focusable but unavailable', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Picker
				defaultValue="2026-11-09"
				min="2026-11-09"
				onChange={ onChange }
			/>
		);
		await user.click( screen.getByRole( 'button', { name: /^Due date/ } ) );
		await flush();
		await user.keyboard( '{ArrowLeft}' );
		expect( focusedLabel() ).toBe( 'Sunday, 8 November 2026, unavailable' );
		expect( focused() ).toHaveAttribute( 'aria-disabled', 'true' );
		await user.keyboard( '{Enter}' );
		expect( onChange ).not.toHaveBeenCalled();
		await user.keyboard( '{Escape}' );
		await flush();
		expect(
			screen.getByRole( 'button', { name: /^Due date/ } )
		).toHaveFocus();
	} );

	it( 'chooses a range with two presses and offers presets', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Picker
				mode="range"
				defaultValue={ { start: '2026-11-02', end: '2026-11-08' } }
				onChange={ onChange }
			/>
		);
		const trigger = screen.getByRole( 'button', { name: /^Due date/ } );
		expect( trigger ).toHaveTextContent( '2 Nov 2026 – 8 Nov 2026' );
		await user.click( trigger );
		await flush();
		await user.keyboard( '{Enter}{ArrowRight}{ArrowRight}{Enter}' );
		expect( onChange ).toHaveBeenCalledWith( {
			start: '2026-11-02',
			end: '2026-11-04',
		} );
		await flush();
		await user.click( trigger );
		await flush();
		await user.click(
			screen.getByRole( 'button', { name: 'Last 7 days' } )
		);
		expect( onChange ).toHaveBeenLastCalledWith(
			expect.objectContaining( { end: adapter.today() } )
		);
		await flush();
	} );

	it( 'sets the date and time in the site time zone', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Picker
				mode="datetime"
				defaultValue="2026-11-10T09:00"
				onChange={ onChange }
			/>
		);
		const trigger = screen.getByRole( 'button', { name: /^Due date/ } );
		expect( trigger ).toHaveTextContent( '10 Nov 2026, 9:00' );
		await user.click( trigger );
		await flush();
		expect(
			screen.getByText( 'Site time zone: London' )
		).toBeInTheDocument();
		const time = screen.getByRole( 'textbox', { name: 'Time' } );
		await user.clear( time );
		await user.type( time, '9.30pm{Enter}' );
		expect( onChange ).toHaveBeenLastCalledWith( '2026-11-10T21:30' );
		await user.clear( time );
		await user.type( time, 'soon{Enter}' );
		expect(
			screen.getByText( 'Use a time like 09:30.' )
		).toBeInTheDocument();
		await user.keyboard( '{Escape}' );
		await flush();
	} );

	it( 'names the trigger by its label and the value it shows (WCAG 2.5.3)', () => {
		renderOrbit( <Picker /> );
		expect(
			screen.getByRole( 'button', { name: 'Due date No date' } )
		).toBeInTheDocument();
	} );

	it( 'clears the value', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		renderOrbit(
			<Picker defaultValue="2026-11-09" onChange={ onChange } />
		);
		await user.click( screen.getByRole( 'button', { name: /^Due date/ } ) );
		await flush();
		await user.click( screen.getByRole( 'button', { name: 'Clear' } ) );
		expect( onChange ).toHaveBeenCalledWith( null );
		await flush();
		expect(
			screen.getByRole( 'button', { name: /^Due date/ } )
		).toHaveTextContent( 'No date' );
	} );

	it( 'does date maths without shifting days', () => {
		expect( addMonths( '2027-01-31', 1 ) ).toBe( '2027-02-28' );
		expect( parseTime( '9' ) ).toBe( '09:00' );
		expect( parseTime( '12am' ) ).toBe( '00:00' );
		expect( parseTime( '25:00' ) ).toBeUndefined();
		// 09:00 in London during summer time is 08:00 UTC.
		expect(
			wallToInstant( '2026-07-01T09:00', 'Europe/London' ).toISOString()
		).toBe( '2026-07-01T08:00:00.000Z' );
	} );
} );
