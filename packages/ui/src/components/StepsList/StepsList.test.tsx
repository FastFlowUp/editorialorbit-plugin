/**
 * StepsList (components/steps-list.md).
 *
 * @covers TC-DS-008d Current step aria-current="step"; done reads "Done"; the asked-for-changes step reads "Needs changes"; markers carry glyph and text
 */
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { StepsList } from './StepsList';
import type { Step } from './StepsList';
import { renderOrbit } from '../../../tests/utils/render';

const steps: Step[] = [
	{
		id: 'write',
		name: 'Write',
		state: 'done',
		assignee: { name: 'Daniel Okafor', id: 12 },
	},
	{
		id: 'review',
		name: 'Review',
		state: 'current',
		assignee: { name: 'Priya Raman', id: 42 },
	},
	{ id: 'legal', name: 'Legal check', state: 'sent-back' },
	{
		id: 'publish',
		name: 'Publish',
		state: 'upcoming',
		assignee: { name: 'Maya Chen', id: 7 },
	},
];

describe( 'StepsList', () => {
	it( 'marks the current step and reads each state in words (TC-DS-008d)', () => {
		renderOrbit( <StepsList steps={ steps } /> );
		const list = screen.getByRole( 'list', { name: 'Steps' } );
		const items = within( list ).getAllByRole( 'listitem' );
		expect( items ).toHaveLength( 4 );
		expect( items[ 1 ] ).toHaveAttribute( 'aria-current', 'step' );
		expect( items[ 0 ] ).not.toHaveAttribute( 'aria-current' );
		expect( items[ 0 ] ).toHaveTextContent( 'Write, Done' );
		expect( items[ 1 ] ).toHaveTextContent( 'Review, Current step' );
		expect( items[ 2 ] ).toHaveTextContent( 'Legal check, Needs changes' );
		expect( items[ 3 ] ).toHaveTextContent( 'Publish, Not started' );
		// Glyph and number, never colour alone.
		expect(
			items[ 0 ].querySelector( '.eo-steps-list__marker svg' )
		).not.toBeNull();
		expect(
			items[ 2 ].querySelector( '.eo-steps-list__marker' )
		).toHaveTextContent( '3' );
	} );

	it( 'expands the current step and toggles others with Enter and Space', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<StepsList
				steps={ steps }
				renderDetail={ ( step ) => <p>Detail of { step.name }</p> }
			/>
		);
		const review = screen.getByRole( 'button', { name: /Review/ } );
		expect( review ).toHaveAttribute( 'aria-expanded', 'true' );
		expect( screen.getByText( 'Detail of Review' ) ).toBeVisible();
		const write = screen.getByRole( 'button', { name: /Write/ } );
		await user.tab();
		expect( write ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		expect( write ).toHaveAttribute( 'aria-expanded', 'true' );
		expect( review ).toHaveAttribute( 'aria-expanded', 'false' );
		await user.keyboard( ' ' );
		expect( write ).toHaveAttribute( 'aria-expanded', 'false' );
	} );

	it( 'announces the next step when the current one moves on', () => {
		const { rerender, announce } = renderOrbit(
			<StepsList steps={ steps } />
		);
		const moved: Step[] = steps.map( ( step ) => {
			if ( step.id === 'publish' ) {
				return { ...step, state: 'current' };
			}
			return step.state === 'current' ? { ...step, state: 'done' } : step;
		} );
		rerender( <StepsList steps={ moved } /> );
		expect( announce ).toHaveBeenCalledWith(
			'Next: Publish, Maya Chen',
			'polite'
		);
	} );

	it( 'shows the template without state, and the empty and loading states', () => {
		const { rerender } = renderOrbit(
			<StepsList steps={ steps } variant="template" />
		);
		expect( screen.queryByRole( 'button' ) ).not.toBeInTheDocument();
		expect( screen.getAllByRole( 'listitem' )[ 1 ] ).not.toHaveAttribute(
			'aria-current'
		);
		rerender( <StepsList steps={ [] } /> );
		expect(
			screen.getByText(
				'No steps. This task publishes without approval.'
			)
		).toBeInTheDocument();
		rerender( <StepsList steps={ [] } busy /> );
		expect( screen.getByText( 'Loading…' ) ).toBeInTheDocument();
	} );
} );
