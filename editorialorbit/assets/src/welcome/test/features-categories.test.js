/*
 * Setup › Features offers "Show WordPress categories on tasks" (R954).
 *
 * @covers TC-SET-006h (unit part) setup offers the site's Categories while no field uses them.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, render, screen, waitFor } from '@testing-library/react';
import { FeaturesStep } from '../steps/FeaturesStep';

const mockToast = { show: jest.fn() };

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock(
	'@editorialorbit/ui',
	() => ( {
		Banner: ( { children } ) => <div>{ children }</div>,
		Checkbox: ( { label, checked, onChange } ) => (
			// eslint-disable-next-line jsx-a11y/label-has-associated-control -- the input is inside.
			<label>
				<input
					type="checkbox"
					checked={ checked }
					onChange={ ( event ) => onChange( event.target.checked ) }
				/>
				{ label }
			</label>
		),
		IconModules: () => null,
		SkeletonRows: () => null,
		Toggle: () => null,
		useToast: () => mockToast,
	} ),
	{ virtual: true }
);
jest.mock( '../../common/ruled-cells', () => ( { CellTop: () => null } ) );
jest.mock( '../steps/StepHeading', () => ( { StepHeading: () => null } ) );

/**
 * A REST stub with label types.
 *
 * @param {Array} types Label types.
 * @return {Function} Stub.
 */
function stub( types ) {
	return jest.fn( async ( path ) =>
		path === '/label-types' ? types : []
	);
}

describe( 'Features step and WordPress categories', () => {
	it( 'adds the Categories field when ticked', async () => {
		const api = stub( [
			{ slug: 'audience', taxonomy: 'eorb_lbl_audience' },
		] );
		const saveRef = { current: null };
		render(
			<FeaturesStep
				api={ api }
				headingRef={ { current: null } }
				saveRef={ saveRef }
			/>
		);
		await waitFor( () =>
			expect(
				screen.getByText( 'Show WordPress categories on tasks' )
			).toBeTruthy()
		);
		await act( () => saveRef.current() );
		expect( api ).toHaveBeenCalledWith( '/label-types', {
			method: 'POST',
			data: expect.objectContaining( {
				slug: 'categories',
				map_taxonomy: 'category',
			} ),
		} );
	} );

	it( 'offers nothing once a field uses Categories', async () => {
		const api = stub( [ { slug: 'topic', taxonomy: 'category' } ] );
		const saveRef = { current: null };
		render(
			<FeaturesStep
				api={ api }
				headingRef={ { current: null } }
				saveRef={ saveRef }
			/>
		);
		await waitFor( () =>
			expect( api ).toHaveBeenCalledWith( '/label-types' )
		);
		expect(
			screen.queryByText( 'Show WordPress categories on tasks' )
		).toBeNull();
		await act( () => saveRef.current() );
		expect( api ).not.toHaveBeenCalledWith(
			'/label-types',
			expect.objectContaining( { method: 'POST' } )
		);
	} );
} );
