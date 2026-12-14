/**
 * Popover (components/popover.md).
 *
 * @covers TC-DS-005e A popover near the bottom flips above its anchor; arrow keys inside
 *                    don't close it; clicking outside closes it and returns focus
 */
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { Button } from '../../primitives/Button';
import { Input } from '../../primitives/Input';
import { FormField } from '../FormField';
import { Popover, PopoverFooter, PopoverTrigger } from './Popover';

const columns = (
	<>
		<Button>Status</Button>
		<Button>Due date</Button>
		<PopoverFooter>
			<Button variant="primary">Done</Button>
		</PopoverFooter>
	</>
);

describe( 'Popover', () => {
	it( 'opens from its trigger with a header and returns focus on Esc', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Popover trigger={ <Button>Columns</Button> } title="Columns">
				{ columns }
			</Popover>
		);
		const trigger = screen.getByRole( 'button', { name: 'Columns' } );
		expect( trigger ).toHaveAttribute( 'aria-haspopup', 'dialog' );
		expect( trigger ).toHaveAttribute( 'aria-expanded', 'false' );
		await user.click( trigger );
		await flush();
		const popover = screen.getByRole( 'dialog', { name: 'Columns' } );
		expect( trigger ).toHaveAttribute( 'aria-expanded', 'true' );
		expect( trigger ).toHaveAttribute( 'aria-controls', popover.id );
		expect( popover ).toHaveClass( 'eo-popover', 'eo-popover--md' );
		expect( popover.closest( '.eo-portal' ) ).not.toBeNull();
		// Non-modal: the first interactive element in the body gets focus.
		expect(
			screen.getByRole( 'button', { name: 'Status' } )
		).toHaveFocus();
		// Esc: close the button's tooltip-free popover and return focus.
		await user.keyboard( '{Escape}' );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( trigger ).toHaveFocus();
	} );

	it( 'flips above an anchor near the bottom; arrows keep it; outside click closes (TC-DS-005e)', async () => {
		const user = userEvent.setup();
		const restore = mockLayout();
		renderOrbit(
			<>
				<Popover
					trigger={ <Button className="anchor">Due date</Button> }
					title="Due date"
					size="sm"
				>
					<FormField label="Date">
						<Input />
					</FormField>
				</Popover>
				<p>Outside</p>
			</>
		);
		const trigger = screen.getByRole( 'button', { name: 'Due date' } );
		await user.click( trigger );
		await flush();
		await flush();
		const popover = screen.getByRole( 'dialog', { name: 'Due date' } );
		const wrapper = popover.parentElement as HTMLElement;
		// Floating UI placed it above the anchor (top edge of the trigger is at 700).
		const top = parseFloat(
			wrapper.style.transform.match(
				/translate3d\([^,]+,\s*([-\d.]+)px/
			)?.[ 1 ] ??
				wrapper.style.top ??
				'0'
		);
		expect( top + 200 ).toBeLessThanOrEqual( 700 );
		const input = screen.getByRole( 'textbox', { name: 'Date' } );
		expect( input ).toHaveFocus();
		await user.keyboard( '{ArrowDown}{ArrowUp}{ArrowLeft}{ArrowRight}' );
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		// Real layout again, so the click lands outside the popover's box.
		restore();
		await user.click( screen.getByText( 'Outside' ) );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( trigger ).toHaveFocus();
	} );

	it( 'closes when Tab moves past the end (non-modal)', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<>
				<Popover
					trigger={ <Button>Preview</Button> }
					aria-label="Preview"
				>
					<Button>Share preview link</Button>
				</Popover>
				<Button>Next on the page</Button>
			</>
		);
		await user.click( screen.getByRole( 'button', { name: 'Preview' } ) );
		await flush();
		expect(
			screen.getByRole( 'button', { name: 'Share preview link' } )
		).toHaveFocus();
		await user.tab();
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Next on the page' } )
		).toHaveFocus();
	} );

	it( 'is controlled with open and onOpenChange, and the header Close closes it', async () => {
		const user = userEvent.setup();
		const onOpenChange = jest.fn();
		const { rerender } = renderOrbit(
			<Popover
				open
				onOpenChange={ onOpenChange }
				trigger={ <Button>New task</Button> }
				title="New task"
				size="lg"
				modal
			>
				<FormField label="Title">
					<Input />
				</FormField>
			</Popover>
		);
		await flush();
		const popover = screen.getByRole( 'dialog', { name: 'New task' } );
		expect( popover ).toHaveClass( 'eo-popover--lg' );
		await user.click( screen.getByRole( 'button', { name: 'Close' } ) );
		expect( onOpenChange ).toHaveBeenCalledWith( false );
		rerender(
			<Popover
				open={ false }
				onOpenChange={ onOpenChange }
				trigger={ <Button>New task</Button> }
				title="New task"
			/>
		);
		await waitFor( () =>
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument()
		);
	} );

	it( 'never opens from a disabled trigger', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Popover
				trigger={ <Button disabled>Columns</Button> }
				title="Columns"
			>
				{ columns }
			</Popover>
		);
		await user.click( screen.getByRole( 'button', { name: 'Columns' } ) );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'accepts a PopoverTrigger as the trigger', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Popover
				trigger={
					<PopoverTrigger render={ <Button /> }>
						Filters
					</PopoverTrigger>
				}
				title="Filters"
			>
				<Button>Status</Button>
			</Popover>
		);
		await user.click( screen.getByRole( 'button', { name: 'Filters' } ) );
		await flush();
		expect(
			screen.getByRole( 'dialog', { name: 'Filters' } )
		).toBeInTheDocument();
	} );

	it( 'peek opens on hover after 500 ms and Esc closes it', async () => {
		jest.useFakeTimers();
		const user = userEvent.setup( {
			advanceTimers: jest.advanceTimersByTime,
		} );
		renderOrbit(
			<Popover
				hover
				trigger={ <a href="#task-1">Lumen 3.0 launch FAQ</a> }
				aria-label="Lumen 3.0 launch FAQ"
			>
				<p>In review · due 12 Nov</p>
			</Popover>
		);
		await user.hover( screen.getByRole( 'link' ) );
		act( () => {
			jest.advanceTimersByTime( 400 );
		} );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		act( () => {
			jest.advanceTimersByTime( 200 );
		} );
		await act( async () => {
			jest.advanceTimersByTime( 50 );
		} );
		const peek = screen.getByRole( 'dialog', {
			name: 'Lumen 3.0 launch FAQ',
			hidden: true,
		} );
		expect( peek ).toHaveClass( 'eo-popover--peek' );
		fireEvent.keyDown( screen.getByRole( 'link' ), { key: 'Escape' } );
		await act( async () => {
			jest.advanceTimersByTime( 50 );
		} );
		expect(
			screen.queryByRole( 'dialog', { hidden: true } )
		).not.toBeInTheDocument();
		jest.useRealTimers();
	} );
} );

/**
 * A 1024 × 768 viewport with the trigger at the bottom (top 700) and a 200px popover,
 * so Floating UI has to flip it above.
 */
function mockLayout() {
	const html = document.documentElement;
	const width = Object.getOwnPropertyDescriptor(
		Element.prototype,
		'clientWidth'
	);
	const height = Object.getOwnPropertyDescriptor(
		Element.prototype,
		'clientHeight'
	);
	const rect = Element.prototype.getBoundingClientRect;
	const isPopoverEl = ( element: Element ) =>
		element.classList.contains( 'eo-popover' ) ||
		!! element.firstElementChild?.classList.contains( 'eo-popover' );
	Object.defineProperty( html, 'clientWidth', {
		configurable: true,
		value: 1024,
	} );
	Object.defineProperty( html, 'clientHeight', {
		configurable: true,
		value: 768,
	} );
	Element.prototype.getBoundingClientRect = function ( this: Element ) {
		const box = ( x: number, y: number, w: number, h: number ) =>
			( {
				x,
				y,
				left: x,
				top: y,
				width: w,
				height: h,
				right: x + w,
				bottom: y + h,
				toJSON() {},
			} ) as DOMRect;
		if ( this.classList.contains( 'anchor' ) ) {
			return box( 100, 700, 120, 36 );
		}
		if ( isPopoverEl( this ) ) {
			return box( 0, 0, 280, 200 );
		}
		if ( this === html ) {
			return box( 0, 0, 1024, 768 );
		}
		return rect.call( this );
	};
	const isPopover = ( element: Element ) =>
		element.classList.contains( 'eo-popover' ) ||
		!! element.firstElementChild?.classList.contains( 'eo-popover' );
	const offsetWidth = Object.getOwnPropertyDescriptor(
		HTMLElement.prototype,
		'offsetWidth'
	) as PropertyDescriptor;
	const offsetHeight = Object.getOwnPropertyDescriptor(
		HTMLElement.prototype,
		'offsetHeight'
	) as PropertyDescriptor;
	Object.defineProperty( HTMLElement.prototype, 'offsetWidth', {
		configurable: true,
		get( this: HTMLElement ) {
			return isPopover( this ) ? 280 : offsetWidth.get?.call( this );
		},
	} );
	Object.defineProperty( HTMLElement.prototype, 'offsetHeight', {
		configurable: true,
		get( this: HTMLElement ) {
			return isPopover( this ) ? 200 : offsetHeight.get?.call( this );
		},
	} );
	return () => {
		Object.defineProperty(
			HTMLElement.prototype,
			'offsetWidth',
			offsetWidth
		);
		Object.defineProperty(
			HTMLElement.prototype,
			'offsetHeight',
			offsetHeight
		);
		delete ( html as unknown as Record< string, unknown > ).clientWidth;
		delete ( html as unknown as Record< string, unknown > ).clientHeight;
		Element.prototype.getBoundingClientRect = rect;
		void width;
		void height;
	};
}
