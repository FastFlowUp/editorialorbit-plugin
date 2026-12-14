/**
 * IconButton (components/icon-button.md).
 *
 * @covers TC-DS-004d A missing label logs a console error naming IconButton; TypeScript requires `label`
 * @covers TC-DS-005d The tooltip shows at once on keyboard focus, after 500 ms on hover, and Esc hides it without moving focus
 */
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { IconButton } from './IconButton';
import { IconMore } from '../../icons';
import { flush, renderOrbit } from '../../../tests/utils/render';

afterEach( () => {
	jest.restoreAllMocks();
	jest.useRealTimers();
	document.body.innerHTML = '';
} );

const tooltip = () =>
	document.querySelector< HTMLElement >( '.eo-portal .eo-tooltip' );

describe( 'IconButton', () => {
	it( 'is named by its label, with the icon hidden', () => {
		const { container } = renderOrbit(
			<IconButton icon={ IconMore } label="More actions" />
		);
		const button = screen.getByRole( 'button', { name: 'More actions' } );
		expect( button ).toHaveAttribute( 'type', 'button' );
		expect( button ).toHaveClass( 'eo-icon-button--ghost' );
		expect( container.querySelector( 'svg' ) ).toHaveAttribute(
			'aria-hidden',
			'true'
		);
	} );

	it( 'logs a console error naming IconButton when the label is missing (TC-DS-004d)', () => {
		const error = jest
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );
		renderOrbit(
			// @ts-expect-error `label` is required: the type check fails without it (TC-DS-004d).
			<IconButton icon={ IconMore } />
		);
		expect( error ).toHaveBeenCalledWith(
			expect.stringMatching( /IconButton.*`label`/ )
		);
	} );

	it( 'adds the badge count to its name', () => {
		renderOrbit(
			<IconButton icon={ IconMore } label="Notifications" badge={ 3 } />
		);
		expect(
			screen.getByRole( 'button', { name: 'Notifications, 3 unread' } )
		).toBeInTheDocument();
	} );

	it( 'sets aria-pressed for toggle use', async () => {
		const user = userEvent.setup();
		const onClick = jest.fn();
		renderOrbit(
			<IconButton
				icon={ IconMore }
				label="Bold"
				pressed
				onClick={ onClick }
			/>
		);
		const button = screen.getByRole( 'button', { name: 'Bold' } );
		expect( button ).toHaveAttribute( 'aria-pressed', 'true' );
		await user.click( button );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
		await user.unhover( button );
		await flush();
	} );

	it( 'ignores clicks while loading or disabled', async () => {
		const user = userEvent.setup();
		const onClick = jest.fn();
		const { rerender } = renderOrbit(
			<IconButton
				icon={ IconMore }
				label="Save"
				loading
				onClick={ onClick }
			/>
		);
		const button = screen.getByRole( 'button', { name: 'Save' } );
		expect( button ).toHaveAttribute( 'aria-busy', 'true' );
		await user.click( button );
		rerender(
			<IconButton
				icon={ IconMore }
				label="Save"
				disabled
				disabledReason="Nothing changed yet"
				onClick={ onClick }
			/>
		);
		expect( button ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( button ).toHaveAccessibleDescription( 'Nothing changed yet' );
		await user.click( button );
		expect( onClick ).not.toHaveBeenCalled();
		// Leave before the hover delay so no tooltip opens after the test.
		await user.unhover( button );
		await flush();
	} );

	it( 'shows the tooltip at once on keyboard focus and hides it with Esc without moving focus (TC-DS-005d)', async () => {
		const user = userEvent.setup();
		renderOrbit( <IconButton icon={ IconMore } label="More" /> );
		await user.tab();
		const button = screen.getByRole( 'button', { name: 'More' } );
		expect( button ).toHaveFocus();
		// "At once": well inside the 500 ms hover delay.
		await waitFor( () => expect( tooltip() ).toBeVisible(), {
			timeout: 100,
		} );
		expect( tooltip() ).toHaveTextContent( 'More' );
		await user.keyboard( '{Escape}' );
		await waitFor( () => expect( tooltip() ).toBeNull() );
		expect( button ).toHaveFocus();
		await flush();
	} );

	it( 'shows the tooltip on hover only after 500 ms (TC-DS-005d)', async () => {
		jest.useFakeTimers();
		const user = userEvent.setup( {
			advanceTimers: jest.advanceTimersByTime,
		} );
		renderOrbit( <IconButton icon={ IconMore } label="More" /> );
		await user.hover( screen.getByRole( 'button', { name: 'More' } ) );
		act( () => {
			jest.advanceTimersByTime( 450 );
		} );
		expect( tooltip() ).toBeNull();
		act( () => {
			jest.advanceTimersByTime( 100 );
		} );
		expect( tooltip() ).toBeVisible();
		// It renders in the shared portal root, not directly in <body>.
		expect(
			tooltip()?.closest( 'body > div.eo-root.eo-portal' )
		).not.toBeNull();
		await user.unhover( screen.getByRole( 'button', { name: 'More' } ) );
		act( () => {
			jest.runOnlyPendingTimers();
		} );
		jest.useRealTimers();
		await flush();
	} );

	it( 'has no tooltip when tooltip is false', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<IconButton icon={ IconMore } label="Close" tooltip={ false } />
		);
		await user.tab();
		expect( tooltip() ).toBeNull();
	} );
} );
