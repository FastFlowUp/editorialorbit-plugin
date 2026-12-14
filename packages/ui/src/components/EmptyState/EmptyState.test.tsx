/**
 * EmptyState (components/empty-state.md, patterns/empty-states.md).
 *
 * @covers TC-DS-006g One sentence and one button render; a second action is a type error
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Button } from '../../primitives/Button';
import { EmptyState } from './EmptyState';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'EmptyState', () => {
	it( 'renders one sentence and one action (TC-DS-006g)', () => {
		const { container } = renderOrbit(
			<EmptyState
				message="No tasks this week."
				action={ <Button>New task</Button> }
			/>
		);
		expect( container.querySelectorAll( 'p' ) ).toHaveLength( 1 );
		expect( screen.getByText( 'No tasks this week.' ) ).toBeInTheDocument();
		expect( screen.getAllByRole( 'button' ) ).toHaveLength( 1 );
		expect( container.querySelector( 'svg.eo-illo' ) ).toBeNull();

		// A second action is a TypeScript error (checked by `npm run typecheck`).
		const twoActions = (
			<EmptyState
				message="No tasks this week."
				// @ts-expect-error -- `action` takes exactly one element.
				action={ [
					<Button key="a">New task</Button>,
					<Button key="b">Import</Button>,
				] }
			/>
		);
		const secondProp = (
			<EmptyState
				message="No tasks this week."
				action={ <Button>New task</Button> }
				// @ts-expect-error -- there is no second action prop.
				secondaryAction={ <Button>Import</Button> }
			/>
		);
		expect( twoActions && secondProp ).toBeTruthy();
	} );

	it( 'warns in development when a Fragment smuggles in two actions', () => {
		const warn = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );
		renderOrbit(
			<EmptyState
				message="No tasks this week."
				action={
					<>
						<Button>New task</Button>
						<Button>Import</Button>
					</>
				}
			/>
		);
		expect( warn ).toHaveBeenCalledWith(
			expect.stringContaining( 'exactly one action' )
		);
		warn.mockRestore();
	} );

	it( 'defaults a filtered empty state to Clear filters, the small no-results drawing and an announcement', async () => {
		const user = userEvent.setup();
		const onClearFilters = jest.fn();
		const { container, announce } = renderOrbit(
			<EmptyState
				kind="filtered"
				message="No tasks match these filters."
				onClearFilters={ onClearFilters }
			/>
		);
		const drawing = container.querySelector( 'svg.eo-illo' )!;
		expect( drawing ).toHaveClass( 'eo-illo--sm' );
		expect( drawing ).toHaveAttribute( 'aria-hidden', 'true' );
		expect( drawing ).toHaveAttribute( 'focusable', 'false' );
		expect( announce ).toHaveBeenCalledWith(
			'No tasks match these filters.',
			'polite'
		);
		await user.click(
			screen.getByRole( 'button', { name: 'Clear filters' } )
		);
		expect( onClearFilters ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'shows no button for kind="done"', () => {
		renderOrbit(
			<EmptyState
				kind="done"
				message="Nothing waiting for your approval."
				action={ <Button>Never shown</Button> }
			/>
		);
		expect( screen.queryByRole( 'button' ) ).not.toBeInTheDocument();
	} );

	it( 'centres a page empty state with its title, drawing and docs link', () => {
		const { container } = renderOrbit(
			<EmptyState
				size="page"
				title="No campaigns yet"
				message="Group related tasks into a campaign."
				illustration="no-campaigns"
				action={ <Button variant="primary">New campaign</Button> }
				docsHref="#docs"
			/>
		);
		expect(
			screen.getByRole( 'heading', {
				level: 3,
				name: 'No campaigns yet',
			} )
		).toBeInTheDocument();
		expect( container.querySelector( 'svg.eo-illo--md' ) ).not.toBeNull();
		expect(
			screen.getByRole( 'link', { name: 'Learn more' } )
		).toHaveAttribute( 'href', '#docs' );
	} );
} );
