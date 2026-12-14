/**
 * Sparkline (components/chart.md): an 80 × 24 trend for KPI tiles and table cells. No
 * axes, an endpoint dot only. Decorative unless it has a `label`.
 */
import { forwardRef } from 'react';
import type { SVGAttributes } from 'react';
import { scaleLinear } from 'd3-scale';
import { line } from 'd3-shape';
import { cx } from '../../internal/cx';

export interface SparklineProps
	extends Omit< SVGAttributes< SVGSVGElement >, 'values' | 'children' > {
	/** The values, oldest first; `null` leaves a gap. */
	values: Array< number | null >;
	/** Accessible name ("Page views, last 28 days, rising"); without it the line is hidden from screen readers. */
	label?: string;
	width?: number;
	height?: number;
	className?: string;
}

const PAD = 3;

export const Sparkline = forwardRef< SVGSVGElement, SparklineProps >(
	function Sparkline(
		{ values, label, width = 80, height = 24, className, ...rest },
		ref
	) {
		const numbers = values.filter(
			( value ): value is number => value !== null
		);
		const min = Math.min( ...numbers );
		const max = Math.max( ...numbers );
		const x = scaleLinear()
			.domain( [ 0, Math.max( 1, values.length - 1 ) ] )
			.range( [ PAD, width - PAD ] );
		const y = scaleLinear()
			.domain( min === max ? [ min - 1, max + 1 ] : [ min, max ] )
			.range( [ height - PAD, PAD ] );
		const path =
			line< number | null >()
				.defined( ( value ) => value !== null )
				.x( ( _value, index ) => x( index ) )
				.y( ( value ) => y( value as number ) )( values ) ?? '';
		let last = values.length - 1;
		while ( last >= 0 && values[ last ] === null ) {
			last -= 1;
		}
		const a11y = label
			? { role: 'img', 'aria-label': label }
			: { 'aria-hidden': true };

		return (
			<svg
				ref={ ref }
				className={ cx( 'eo-sparkline', className ) }
				width={ width }
				height={ height }
				viewBox={ `0 0 ${ width } ${ height }` }
				focusable="false"
				{ ...a11y }
				{ ...rest }
			>
				{ numbers.length > 0 && (
					<>
						<path className="eo-sparkline__line" d={ path } />
						{ last >= 0 && (
							<circle
								className="eo-sparkline__dot"
								cx={ x( last ) }
								cy={ y( values[ last ] as number ) }
								r={ 2.5 }
							/>
						) }
					</>
				) }
			</svg>
		);
	}
);
