/**
 * Button (components/button.md).
 *
 * @covers TC-DS-004b Loading keeps the label and width, shows a Spinner, sets aria-disabled and ignores clicks
 * @covers TC-DS-004c Two primary buttons in one strict view warn; a disabled button keeps aria-disabled and ignores clicks
 */
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Button } from './Button';
import { IconPlus } from '../../icons';
import { renderOrbit } from '../../../tests/utils/render';

afterEach( () => {
	jest.restoreAllMocks();
	document.body.innerHTML = '';
} );

describe( 'Button', () => {
	it( 'is a type="button" secondary button by default', () => {
		renderOrbit( <Button>Preview</Button> );
		const button = screen.getByRole( 'button', { name: 'Preview' } );
		expect( button ).toHaveAttribute( 'type', 'button' );
		expect( button ).toHaveClass(
			'eo-button',
			'eo-button--secondary',
			'eo-button--md'
		);
	} );

	it( 'activates with Enter and Space', async () => {
		const user = userEvent.setup();
		const onClick = jest.fn();
		renderOrbit( <Button onClick={ onClick }>Approve</Button> );
		await user.tab();
		expect( screen.getByRole( 'button' ) ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		await user.keyboard( ' ' );
		expect( onClick ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'keeps its label and width while loading, shows a Spinner and ignores clicks (TC-DS-004b)', async () => {
		const user = userEvent.setup();
		const onClick = jest.fn();
		jest.spyOn(
			HTMLElement.prototype,
			'getBoundingClientRect'
		).mockReturnValue( { width: 142 } as DOMRect );
		const { rerender, container } = renderOrbit(
			<Button variant="primary" onClick={ onClick }>
				Submit for review
			</Button>
		);
		rerender(
			<Button variant="primary" loading onClick={ onClick }>
				Submit for review
			</Button>
		);
		const button = screen.getByRole( 'button', {
			name: 'Submit for review',
		} );
		expect( button ).toHaveTextContent( 'Submit for review' );
		expect( button ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( button ).toHaveAttribute( 'aria-busy', 'true' );
		expect( button.style.width ).toBe( '142px' );
		const spinner = container.querySelector( '.eo-spinner' );
		expect( spinner ).toBeInTheDocument();
		expect( spinner ).toHaveAttribute( 'aria-hidden', 'true' );
		await user.click( button );
		await user.keyboard( '{Enter}' );
		expect( onClick ).not.toHaveBeenCalled();
	} );

	it( 'warns about a second primary button in the same view (TC-DS-004c)', () => {
		const warn = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );
		renderOrbit(
			<>
				<Button variant="primary">Publish</Button>
				<Button variant="primary">Preview</Button>
			</>
		);
		expect( warn ).toHaveBeenCalledWith(
			expect.stringContaining(
				'More than one primary button in this view'
			)
		);
	} );

	it( 'does not warn for one primary per view, or outside strict mode', () => {
		const warn = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );
		renderOrbit(
			<>
				<Button variant="primary">Publish</Button>
				<Button>Preview</Button>
			</>
		);
		renderOrbit(
			<>
				<Button variant="primary">A</Button>
				<Button variant="primary">B</Button>
			</>,
			{ strict: false }
		);
		expect( warn ).not.toHaveBeenCalled();
	} );

	it( 'renders disabled as aria-disabled, stays focusable and ignores clicks (TC-DS-004c)', async () => {
		const user = userEvent.setup();
		const onClick = jest.fn();
		renderOrbit(
			<Button
				disabled
				disabledReason="Turn on Workflows first"
				onClick={ onClick }
			>
				Approve
			</Button>
		);
		const button = screen.getByRole( 'button', { name: 'Approve' } );
		expect( button ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( button ).not.toHaveAttribute( 'disabled' );
		expect( button ).toHaveAccessibleDescription(
			'Turn on Workflows first'
		);
		await user.click( button );
		expect( onClick ).not.toHaveBeenCalled();
		await user.tab();
		expect( button ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		expect( onClick ).not.toHaveBeenCalled();
		await user.unhover( button );
		await user.tab();
	} );

	it( 'renders a leading icon hidden from screen readers', () => {
		const { container } = renderOrbit(
			<Button icon={ IconPlus }>New task</Button>
		);
		expect( container.querySelector( 'svg' ) ).toHaveAttribute(
			'aria-hidden',
			'true'
		);
		expect(
			screen.getByRole( 'button', { name: 'New task' } )
		).toBeInTheDocument();
	} );

	it( 'renders as a link through render', () => {
		renderOrbit(
			// eslint-disable-next-line jsx-a11y/anchor-has-content
			<Button variant="link" render={ <a href="#view" /> }>
				View on site
			</Button>
		);
		const link = screen.getByRole( 'link', { name: 'View on site' } );
		expect( link ).toHaveAttribute( 'href', '#view' );
		expect( link ).not.toHaveAttribute( 'type' );
	} );

	it( 'forwards the ref and appends className', () => {
		const ref = { current: null as HTMLButtonElement | null };
		renderOrbit(
			<Button ref={ ref } className="extra">
				Save
			</Button>
		);
		expect( ref.current ).toBeInstanceOf( HTMLButtonElement );
		expect( ref.current ).toHaveClass( 'eo-button', 'extra' );
	} );

	it( 'unlocks the width when loading ends', () => {
		jest.spyOn(
			HTMLElement.prototype,
			'getBoundingClientRect'
		).mockReturnValue( { width: 90 } as DOMRect );
		const { rerender } = renderOrbit( <Button>Save</Button> );
		rerender( <Button loading>Save</Button> );
		expect( screen.getByRole( 'button' ).style.width ).toBe( '90px' );
		act( () => {
			rerender( <Button>Save</Button> );
		} );
		expect( screen.getByRole( 'button' ).style.width ).toBe( '' );
	} );
} );
