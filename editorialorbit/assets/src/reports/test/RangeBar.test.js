/*
 * The range bar's comparison select has a name (axe `button-name`, R666).
 *
 * @covers TC-ANA-001n (unit part) every control on the range bar is named.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { render, screen } from '@testing-library/react';
import { RangeBar } from '../parts';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '../FiltersDrawer', () => ( { FiltersDrawer: () => null } ) );
jest.mock(
	'@editorialorbit/ui',
	() => {
		const None = () => null;
		return {
			Banner: None,
			Button: ( { children } ) => (
				<button type="button">{ children }</button>
			),
			Card: None,
			EmptyState: None,
			SegmentedControl: None,
			Skeleton: None,
			Stat: None,
			StatGroup: None,
			Toggle: None,
			// Like the real one: the inline label names it unless `aria-label` is given.
			Select: ( { inlineLabel, ...rest } ) => (
				<button
					type="button"
					role="combobox"
					aria-label={ rest[ 'aria-label' ] || inlineLabel }
				/>
			),
		};
	},
	{ virtual: true }
);

describe( 'RangeBar', () => {
	it( 'names the range and the comparison selects', () => {
		render(
			<RangeBar
				state={ { range: 'last_28_days', compare: 'previous' } }
				onChange={ () => {} }
			/>
		);
		expect(
			screen.getByRole( 'combobox', { name: 'Range' } )
		).toBeTruthy();
		expect(
			screen.getByRole( 'combobox', { name: 'Compare with' } )
		).toBeTruthy();
	} );
} );
