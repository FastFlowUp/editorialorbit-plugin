/**
 * ChartLegend (components/chart.md): one button per series with a line (or square)
 * swatch; a click hides or shows the series (`aria-pressed`).
 */
import { forwardRef } from 'react';
import type { HTMLAttributes } from 'react';
import { cx } from '../../internal/cx';
import type { ResolvedSeries } from './series';

export interface ChartLegendProps
	extends Omit< HTMLAttributes< HTMLUListElement >, 'children' | 'hidden' > {
	/** Series with their colours, as the chart resolved them. */
	series: ResolvedSeries[];
	/** Ids of the series switched off. */
	hidden?: string[];
	/** Without it the legend is a plain list (Sparkline tiles, print). */
	onToggle?: ( id: string ) => void;
	/** Line swatch for lines, square for bars. */
	swatch?: 'line' | 'square';
	className?: string;
}

export const ChartLegend = forwardRef< HTMLUListElement, ChartLegendProps >(
	function ChartLegend(
		{ series, hidden = [], onToggle, swatch = 'line', className, ...rest },
		ref
	) {
		return (
			<ul
				ref={ ref }
				className={ cx( 'eo-chart-legend', className ) }
				{ ...rest }
			>
				{ series.map( ( item ) => {
					const shown = ! hidden.includes( item.id );
					const content = (
						<>
							<span
								className={ cx(
									'eo-chart-legend__swatch',
									`eo-chart-legend__swatch--${ swatch }`,
									`eo-chart-c-${ item.color }`
								) }
								aria-hidden="true"
							/>
							<span className="eo-chart-legend__label">
								{ item.label }
							</span>
						</>
					);
					return (
						<li key={ item.id } className="eo-chart-legend__item">
							{ onToggle ? (
								<button
									type="button"
									className={ cx(
										'eo-chart-legend__button',
										! shown && 'is-off'
									) }
									aria-pressed={ shown }
									onClick={ () => onToggle( item.id ) }
								>
									{ content }
								</button>
							) : (
								content
							) }
						</li>
					);
				} ) }
			</ul>
		);
	}
);
