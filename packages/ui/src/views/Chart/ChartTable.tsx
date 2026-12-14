/**
 * ChartTable (components/chart.md): the table view of any chart, its screen-reader and
 * print view. One row per x value, one column per series, numbers right-aligned, a
 * totals row.
 *
 * A plain accessible `<table>` with Orbit UI's table look: DataTable lives in the lazy
 * `table` chunk (R81), and a chart screen shouldn't load two chunks for a few rows.
 */
import { forwardRef } from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { useOrbit } from '@editorialorbit/ui';
import { cx } from '../../internal/cx';
import {
	defaultXFormat,
	defaultYFormat,
	valueOf,
	type ChartDatum,
	type ChartSeries,
} from './series';

export interface ChartTableProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' | 'title' > {
	/** The table caption; the chart's title. */
	title: string;
	data: ChartDatum[];
	series: ChartSeries[];
	xFormat?: ( value: Date | string ) => string;
	yFormat?: ( value: number ) => string;
	/** Header of the first column; "Date" by default. */
	xLabel?: string;
	/** Adds a "Total" row. */
	totals?: boolean;
	/** Shown instead of the table when there's no data. */
	empty?: ReactNode;
	className?: string;
}

export const ChartTable = forwardRef< HTMLDivElement, ChartTableProps >(
	function ChartTable(
		{
			title,
			data,
			series,
			xFormat,
			yFormat,
			xLabel,
			totals = true,
			empty,
			className,
			...rest
		},
		ref
	) {
		const { messages, dateAdapter } = useOrbit();
		const formatX = xFormat ?? defaultXFormat( dateAdapter );
		const formatY = yFormat ?? defaultYFormat( dateAdapter );

		if ( ! data.length ) {
			return (
				<div
					ref={ ref }
					className={ cx( 'eo-chart-table', className ) }
					{ ...rest }
				>
					<p className="eo-chart__message">
						{ empty ?? messages.chartEmpty }
					</p>
				</div>
			);
		}

		const sum = ( id: string ) => {
			const values = data
				.map( ( datum ) => valueOf( datum, id ) )
				.filter( ( value ): value is number => value !== null );
			return values.length
				? formatY( values.reduce( ( a, b ) => a + b, 0 ) )
				: '—';
		};

		return (
			<div
				ref={ ref }
				className={ cx( 'eo-chart-table', className ) }
				{ ...rest }
			>
				<table className="eo-chart-table__table">
					<caption className="eo-visually-hidden">{ title }</caption>
					<thead>
						<tr>
							<th scope="col">
								{ xLabel ?? messages.chartDate }
							</th>
							{ series.map( ( item ) => (
								<th
									key={ item.id }
									scope="col"
									className="eo-chart-table__num"
								>
									{ item.label }
								</th>
							) ) }
						</tr>
					</thead>
					<tbody>
						{ data.map( ( datum, index ) => (
							<tr key={ index }>
								<th scope="row">{ formatX( datum.x ) }</th>
								{ series.map( ( item ) => {
									const value = valueOf( datum, item.id );
									return (
										<td
											key={ item.id }
											className="eo-chart-table__num"
										>
											{ value === null
												? '—'
												: formatY( value ) }
										</td>
									);
								} ) }
							</tr>
						) ) }
					</tbody>
					{ totals && (
						<tfoot>
							<tr>
								<th scope="row">{ messages.chartTotal }</th>
								{ series.map( ( item ) => (
									<td
										key={ item.id }
										className="eo-chart-table__num"
									>
										{ sum( item.id ) }
									</td>
								) ) }
							</tr>
						</tfoot>
					) }
				</table>
			</div>
		);
	}
);
