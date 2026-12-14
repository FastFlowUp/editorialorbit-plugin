/**
 * Tooltip (components/tooltip.md).
 *
 * @covers TC-DS-005d Shows at once on keyboard focus, after 500 ms on hover, stays while the pointer is over it, and Esc hides it without moving focus
 */
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Tooltip } from './Tooltip';
import { Button } from '../../primitives/Button';
import { IconButton } from '../../primitives/IconButton';
import { IconMore } from '../../icons';
import { flush, renderOrbit } from '../../../tests/utils/render';

afterEach( () => {
	jest.useRealTimers();
	document.body.innerHTML = '';
} );

const bubble = () =>
	document.querySelector< HTMLElement >( '.eo-portal .eo-tooltip' );

const more = <IconButton icon={ IconMore } label="More" tooltip={ false } />;

describe( 'Tooltip', () => {
	it( 'shows at once on keyboard focus and hides on Esc without moving focus (TC-DS-005d)', async () => {
		const user = userEvent.setup();
		renderOrbit( <Tooltip content="More">{ more }</Tooltip> );
		await user.tab();
		const button = screen.getByRole( 'button', { name: 'More' } );
		expect( button ).toHaveFocus();
		await waitFor( () => expect( bubble() ).toBeVisible(), {
			timeout: 100,
		} );
		expect( bubble() ).toHaveAttribute( 'role', 'tooltip' );
		await user.keyboard( '{Escape}' );
		await waitFor( () => expect( bubble() ).toBeNull() );
		expect( button ).toHaveFocus();
		await flush();
	} );

	it( 'shows on hover only after the delay, stays while the pointer is on the bubble, in the portal root (TC-DS-005d)', async () => {
		jest.useFakeTimers();
		const user = userEvent.setup( {
			advanceTimers: jest.advanceTimersByTime,
		} );
		renderOrbit( <Tooltip content="More">{ more }</Tooltip> );
		const button = screen.getByRole( 'button', { name: 'More' } );
		await user.hover( button );
		act( () => {
			jest.advanceTimersByTime( 450 );
		} );
		expect( bubble() ).toBeNull();
		act( () => {
			jest.advanceTimersByTime( 100 );
		} );
		expect( bubble() ).toBeVisible();
		expect(
			bubble()?.closest( 'body > div.eo-root.eo-portal' )
		).not.toBeNull();
		await user.hover( bubble()! );
		act( () => {
			jest.advanceTimersByTime( 1000 );
		} );
		expect( bubble() ).toBeVisible();
		await user.unhover( bubble()! );
		act( () => {
			jest.runOnlyPendingTimers();
		} );
		jest.useRealTimers();
		await flush();
	} );

	it( 'hides on pointer down', async () => {
		const user = userEvent.setup();
		renderOrbit( <Tooltip content="More">{ more }</Tooltip> );
		await user.tab();
		await waitFor( () => expect( bubble() ).toBeVisible() );
		await user.pointer( {
			keys: '[MouseLeft>]',
			target: screen.getByRole( 'button', { name: 'More' } ),
		} );
		await waitFor( () => expect( bubble() ).toBeNull() );
		await user.pointer( { keys: '[/MouseLeft]' } );
		await flush();
	} );

	it( 'names an unnamed anchor (label) and describes a named one (description)', () => {
		renderOrbit(
			<>
				<Tooltip content="Close panel">
					<button type="button">×</button>
				</Tooltip>
				<Tooltip kind="description" content="Mon 9 Nov 2026, 10:12">
					<Button variant="tertiary" aria-describedby="extra">
						3 hours ago
					</Button>
				</Tooltip>
				<span id="extra" hidden>
					Edited
				</span>
			</>
		);
		expect(
			screen.getByRole( 'button', { name: 'Close panel' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: '3 hours ago' } )
		).toHaveAccessibleDescription( 'Edited Mon 9 Nov 2026, 10:12' );
	} );

	it( 'keeps an existing name (IconButton) instead of doubling it', () => {
		renderOrbit( <Tooltip content="More">{ more }</Tooltip> );
		const button = screen.getByRole( 'button', { name: 'More' } );
		expect( button ).not.toHaveAttribute( 'aria-labelledby' );
		expect( button ).not.toHaveAttribute( 'aria-describedby' );
	} );

	it( 'renders the anchor alone without content', async () => {
		const user = userEvent.setup();
		renderOrbit( <Tooltip content="">{ more }</Tooltip> );
		await user.tab();
		expect( screen.getByRole( 'button', { name: 'More' } ) ).toHaveFocus();
		await flush();
		expect( bubble() ).toBeNull();
	} );

	it( 'shows a shortcut and sets aria-keyshortcuts', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Tooltip content="Preview" shortcut={ [ 'Mod', 'Shift', 'P' ] }>
				<IconButton
					icon={ IconMore }
					label="Preview"
					tooltip={ false }
				/>
			</Tooltip>
		);
		const button = screen.getByRole( 'button', { name: 'Preview' } );
		expect( button ).toHaveAttribute(
			'aria-keyshortcuts',
			'Control+Shift+P Meta+Shift+P'
		);
		await user.tab();
		await waitFor( () => expect( bubble() ).toBeVisible() );
		expect(
			bubble()?.querySelectorAll( 'kbd.eo-kbd--onDark' )
		).toHaveLength( 3 );
		await user.keyboard( '{Escape}' );
		await flush();
	} );

	it( 'still shows on a disabled control, which stays focusable', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Button disabled disabledReason="Only editors can publish">
				Publish
			</Button>
		);
		await user.tab();
		const button = screen.getByRole( 'button', { name: 'Publish' } );
		expect( button ).toHaveFocus();
		expect( button ).toHaveAccessibleDescription(
			'Only editors can publish'
		);
		await waitFor( () =>
			expect( bubble() ).toHaveTextContent( 'Only editors can publish' )
		);
		await user.keyboard( '{Escape}' );
		await flush();
	} );
} );
