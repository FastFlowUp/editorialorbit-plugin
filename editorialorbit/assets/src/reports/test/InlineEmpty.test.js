/*
 * Inline empty states on Reports (R662): an inline EmptyState shows one sentence and no
 * heading, so the "what's missing" sentence leads it instead of being dropped.
 *
 * @covers TC-ANA-001g (unit part) "No tasks were published in this range." shows.
 * @covers TC-ANA-026e (unit part) "No visits from AI assistants yet in this period." shows.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { render, screen } from '@testing-library/react';
import { InlineEmpty, NoDataYet } from '../parts';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '../FiltersDrawer', () => ( { FiltersDrawer: () => null } ) );
jest.mock(
	'@editorialorbit/ui',
	() => {
		const None = () => null;
		return {
			Banner: None,
			Button: None,
			Card: None,
			SegmentedControl: None,
			Select: None,
			Skeleton: None,
			Stat: None,
			StatGroup: None,
			Toggle: None,
			// Like the real one: the heading only on `size="page"`.
			EmptyState: ( { size, title, message } ) => (
				<div>
					{ size === 'page' && title && <h2>{ title }</h2> }
					{ message && <p>{ message }</p> }
				</div>
			),
		};
	},
	{ virtual: true }
);

describe( 'InlineEmpty', () => {
	it( 'shows the title as the start of the sentence', () => {
		render(
			<InlineEmpty
				title="No tasks were published in this range."
				message="Pick a longer range."
			/>
		);
		expect(
			screen.getByText(
				'No tasks were published in this range. Pick a longer range.'
			)
		).toBeTruthy();
	} );

	it( 'shows the title alone without a message', () => {
		render(
			<InlineEmpty title="No visits from AI assistants yet in this period." />
		);
		expect(
			screen.getByText(
				'No visits from AI assistants yet in this period.'
			)
		).toBeTruthy();
	} );

	it( 'keeps "Your first numbers are on the way" visible', () => {
		render( <NoDataYet /> );
		expect(
			screen.getByText( /^Your first numbers are on the way\./ )
		).toBeTruthy();
	} );
} );
