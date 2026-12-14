/**
 * ProgressBar (components/progress-bar.md, EO-DS-006).
 */
import { screen } from '@testing-library/react';
import { ProgressBar } from './ProgressBar';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'ProgressBar', () => {
	it( 'exposes min, max, now and a plain value text', () => {
		renderOrbit(
			<ProgressBar
				label="Campaign progress"
				value={ 12 }
				max={ 18 }
				valueText="12 of 18 published"
			/>
		);
		const bar = screen.getByRole( 'progressbar', {
			name: 'Campaign progress',
		} );
		expect( bar ).toHaveAttribute( 'aria-valuemin', '0' );
		expect( bar ).toHaveAttribute( 'aria-valuemax', '18' );
		expect( bar ).toHaveAttribute( 'aria-valuenow', '12' );
		expect( bar ).toHaveAttribute( 'aria-valuetext', '12 of 18 published' );
		expect( bar.querySelector( '.eo-progress__fill' ) ).toHaveStyle( {
			inlineSize: `${ ( 12 / 18 ) * 100 }%`,
		} );
	} );

	it( 'writes both numbers of a split bar and the stopped point of a failed job', () => {
		const { rerender } = renderOrbit(
			<ProgressBar
				label="Campaign"
				variant="split"
				value={ 3 }
				late={ 2 }
				max={ 8 }
			/>
		);
		expect( screen.getByRole( 'progressbar' ) ).toHaveAttribute(
			'aria-valuetext',
			'3 of 8 · 2 late'
		);
		expect(
			document.querySelector( '.eo-progress__fill--late' )
		).toBeInTheDocument();
		rerender(
			<ProgressBar
				label="Import"
				value={ 340 }
				max={ 1200 }
				tone="error"
			/>
		);
		expect( screen.getByRole( 'progressbar' ) ).toHaveAttribute(
			'aria-valuetext',
			'Stopped at 340 of 1,200'
		);
	} );

	it( 'omits aria-valuenow when indeterminate', () => {
		renderOrbit( <ProgressBar label="Importing posts" /> );
		const bar = screen.getByRole( 'progressbar' );
		expect( bar ).not.toHaveAttribute( 'aria-valuenow' );
		expect( bar ).toHaveClass( 'eo-progress--indeterminate' );
	} );

	it( 'is labelled by its visible label when shown', () => {
		renderOrbit(
			<ProgressBar
				label="Setup"
				value={ 2 }
				max={ 5 }
				valueText="2 of 5 done"
				showLabel
			/>
		);
		expect(
			screen.getByRole( 'progressbar', { name: 'Setup' } )
		).toBeInTheDocument();
		expect( screen.getByText( '2 of 5 done' ) ).toBeInTheDocument();
	} );

	it( 'announces quarters as the value grows, not every tick', () => {
		const { rerender, announce } = renderOrbit(
			<ProgressBar label="Import" value={ 10 } max={ 100 } />
		);
		rerender( <ProgressBar label="Import" value={ 20 } max={ 100 } /> );
		expect( announce ).not.toHaveBeenCalled();
		rerender( <ProgressBar label="Import" value={ 26 } max={ 100 } /> );
		rerender( <ProgressBar label="Import" value={ 30 } max={ 100 } /> );
		expect( announce ).toHaveBeenCalledTimes( 1 );
		expect( announce ).toHaveBeenCalledWith(
			'Import: 26 of 100',
			'polite'
		);
	} );
} );
