/**
 * Skeleton (components/skeleton.md). TC-DS-006f (List story, layout shift 0) is an
 * integration case that lands with List in M1-T126; this checks the row height it needs.
 */
import { screen } from '@testing-library/react';
import { Skeleton, SkeletonRows, SkeletonText } from './Skeleton';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'Skeleton', () => {
	it( 'renders rows at the real row height inside a busy region with one hidden label', () => {
		const { container } = renderOrbit(
			<SkeletonRows rows={ 3 } rowHeight={ 56 } label="Loading tasks" />
		);
		const region = container.querySelector( '.eo-skeleton-region' )!;
		expect( region ).toHaveAttribute( 'aria-busy', 'true' );
		expect( screen.getByText( 'Loading tasks' ) ).toHaveClass(
			'eo-visually-hidden'
		);
		const rows = container.querySelectorAll< HTMLElement >(
			'.eo-skeleton-rows__row'
		);
		expect( rows ).toHaveLength( 3 );
		rows.forEach( ( row ) => expect( row.style.blockSize ).toBe( '56px' ) );
		expect( rows[ 0 ].parentElement ).toHaveAttribute(
			'aria-hidden',
			'true'
		);
	} );

	it( 'defaults the rows label to "Loading…"', () => {
		renderOrbit( <SkeletonRows /> );
		expect( screen.getByText( 'Loading…' ) ).toBeInTheDocument();
	} );

	it( 'draws text lines with a shorter last line', () => {
		const { container } = renderOrbit( <SkeletonText lines={ 3 } /> );
		const lines =
			container.querySelectorAll< HTMLElement >( '.eo-skeleton--text' );
		expect( lines ).toHaveLength( 3 );
		expect( lines[ 2 ].style.inlineSize ).toBe( '60%' );
		expect(
			container.firstElementChild?.firstElementChild
		).toHaveAttribute( 'aria-hidden', 'true' );
	} );

	it( 'sizes a circle from its width and is never focusable', () => {
		const { container } = renderOrbit(
			<Skeleton variant="circle" width={ 32 } />
		);
		const circle = container.querySelector< HTMLElement >(
			'.eo-skeleton--circle'
		)!;
		expect( circle.style.inlineSize ).toBe( '32px' );
		expect( circle.style.blockSize ).toBe( '32px' );
		expect( circle ).toHaveAttribute( 'aria-hidden', 'true' );
		expect( circle ).not.toHaveAttribute( 'tabindex' );
	} );
} );
