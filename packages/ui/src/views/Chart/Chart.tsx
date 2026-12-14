/**
 * LineChart and BarChart (components/chart.md, patterns/data-visualisation.md).
 *
 * Inline SVG drawn to scale with d3-scale and d3-shape. Screens pass data; the look
 * (tokens.md §2.5) and the accessibility come from here:
 * - `figure` + `figcaption` (title); the SVG is `role="img"`, named by the title and
 *   described by the summary (EO-DS-010, TC-DS-010b).
 * - "Show as table" swaps in a ChartTable with the same series and values; the choice is
 *   kept per chart (TC-DS-010).
 * - Series colours come from their order; the 7th+ fold into "Other" (TC-DS-010c).
 * - The plot is one tab stop: ←/→ move a focus marker point to point, Home/End jump,
 *   Esc hides the tooltip; the values are announced politely (TC-DS-010d).
 *
 * The tooltip is a positioned element inside the figure (not a portal Hovercard): it
 * follows the crosshair, never takes focus and is `aria-hidden` (its text is announced).
 */
import { forwardRef, useId, useLayoutEffect, useRef, useState } from 'react';
import type {
	HTMLAttributes,
	KeyboardEvent,
	PointerEvent,
	ReactNode,
} from 'react';
import { scaleBand, scaleLinear } from 'd3-scale';
import { area, line } from 'd3-shape';
import {
	Button,
	Delta,
	Skeleton,
	formatMessage,
	useOrbit,
} from '@editorialorbit/ui';
import { cx } from '../../internal/cx';
import { useControllableState } from '../../internal/useControllableState';
import { ChartLegend } from './ChartLegend';
import { ChartTable } from './ChartTable';
import {
	defaultXFormat,
	defaultYFormat,
	resolveSeries,
	tickFormat,
	valueOf,
	type ChartDatum,
	type ChartSeries,
	type ResolvedSeries,
} from './series';
import './Chart.css';

export type ChartView = 'chart' | 'table';
export type ChartHeight = 'sm' | 'md' | 'lg';

export interface LineChartProps
	extends Omit< HTMLAttributes< HTMLElement >, 'title' | 'children' > {
	/** Also the accessible name. */
	title: string;
	/** `{ x: Date | string; [seriesId]: number | null }`. */
	data: ChartDatum[];
	/** Colour comes from order, not from props. */
	series: ChartSeries[];
	xFormat?: ( value: Date | string ) => string;
	yFormat?: ( value: number ) => string;
	/** Text alternative ("Page views rose 12% vs the previous 7 days"); generated when left out. */
	summary?: string;
	view?: ChartView;
	onViewChange?: ( view: ChartView ) => void;
	/** sm 160px (widget), md 240px, lg 320px (report hero). */
	height?: ChartHeight;
	/** Flips the meaning of the tooltip's change (average position). */
	higherIsBetter?: boolean;
	/** Skeleton plot at the final height. */
	busy?: boolean;
	/** Shown in the plot area ("Couldn't load this report. Try again."). */
	error?: ReactNode;
	/** Shown with the axes when there's no data ("No page views in this period."). */
	empty?: ReactNode;
	/** Appended to `eo-chart`; the ref is forwarded to the figure. */
	className?: string;
}

export interface BarChartProps extends LineChartProps {
	/** Ranked lists (sources, labels): bars run from the start edge. */
	horizontal?: boolean;
	/** Status mixes: series stacked in one bar. */
	stacked?: boolean;
	/** First column of the table view; "Date" by default. */
	xLabel?: string;
}

const HEIGHTS: Record< ChartHeight, number > = { sm: 160, md: 240, lg: 320 };
const FALLBACK_WIDTH = 640;
const RADIUS = 4;

function useWidth< T extends HTMLElement >() {
	const ref = useRef< T >( null );
	const [ width, setWidth ] = useState( 0 );
	useLayoutEffect( () => {
		const element = ref.current;
		if ( ! element ) {
			return;
		}
		const measure = () => setWidth( element.clientWidth );
		measure();
		if ( typeof ResizeObserver === 'undefined' ) {
			return;
		}
		const observer = new ResizeObserver( measure );
		observer.observe( element );
		return () => observer.disconnect();
	}, [] );
	return [ ref, width || FALLBACK_WIDTH ] as const;
}

/** A bar with rounded top (or end) corners. */
function barPath(
	x: number,
	y: number,
	width: number,
	height: number,
	horizontal: boolean,
	rounded: boolean
) {
	if ( width <= 0 || height <= 0 ) {
		return '';
	}
	const r = rounded
		? Math.min(
				RADIUS,
				horizontal ? height / 2 : width / 2,
				horizontal ? width : height
		  )
		: 0;
	if ( horizontal ) {
		return `M${ x },${ y }H${ x + width - r }Q${ x + width },${ y } ${
			x + width
		},${ y + r }V${ y + height - r }Q${ x + width },${ y + height } ${
			x + width - r
		},${ y + height }H${ x }Z`;
	}
	return `M${ x },${ y + height }V${ y + r }Q${ x },${ y } ${
		x + r
	},${ y }H${ x + width - r }Q${ x + width },${ y } ${ x + width },${
		y + r
	}V${ y + height }Z`;
}

/** Evenly spaced label indices, about one per 72px. */
function labelIndices( count: number, space: number ) {
	const step = Math.max(
		1,
		Math.ceil( count / Math.max( 2, Math.floor( space / 72 ) ) )
	);
	return new Set(
		Array.from( { length: count }, ( _, index ) => index ).filter(
			( index ) => index % step === 0
		)
	);
}

interface ChartViewProps extends BarChartProps {
	kind: 'line' | 'bar';
}

const ChartBase = forwardRef< HTMLElement, ChartViewProps >( function ChartBase(
	{
		kind,
		title,
		data: rawData,
		series: rawSeries,
		xFormat,
		yFormat,
		summary,
		view: viewProp,
		onViewChange,
		height = 'md',
		higherIsBetter = true,
		busy = false,
		error,
		empty,
		horizontal = false,
		stacked = false,
		xLabel,
		className,
		...rest
	},
	ref
) {
	const { messages, dateAdapter, announce } = useOrbit();
	const id = useId();
	const [ view, setView ] = useControllableState< ChartView >(
		viewProp,
		'chart'
	);
	const [ hidden, setHidden ] = useState< string[] >( [] );
	const [ active, setActive ] = useState< number | null >( null );
	// Mirrors `active` so several keys in one frame each move one point.
	const activeRef = useRef< number | null >( null );
	const [ tipHidden, setTipHidden ] = useState( false );
	const [ plotRef, width ] = useWidth< HTMLDivElement >();

	const formatX = xFormat ?? defaultXFormat( dateAdapter );
	const formatY = yFormat ?? defaultYFormat( dateAdapter );
	const formatTick = yFormat ?? tickFormat( dateAdapter );
	const { series, data } = resolveSeries(
		rawSeries,
		rawData,
		messages.chartOther
	);
	const visible = series.filter( ( item ) => ! hidden.includes( item.id ) );
	const isBar = kind === 'bar';
	const isEmpty = ! data.length;
	const emptyText = empty ?? messages.chartEmpty;
	const errorText = error === true ? messages.loadFailed : error;
	const plotHeight = HEIGHTS[ height ];

	const changeView = ( next: ChartView ) => {
		setView( next );
		onViewChange?.( next );
	};

	// Generated text alternative: the first series from its first to its last value.
	const lead = series.find( ( item ) => item.color !== 'comparison' );
	let description = summary;
	if ( ! description && lead && ! isEmpty ) {
		const points = data
			.map( ( datum ) => ( {
				x: datum.x,
				v: valueOf( datum, lead.id ),
			} ) )
			.filter( ( point ) => point.v !== null );
		if ( points.length ) {
			const first = points[ 0 ];
			const last = points[ points.length - 1 ];
			description = formatMessage( messages.chartSummary, {
				title,
				from: formatY( first.v as number ),
				to: formatY( last.v as number ),
				start: formatX( first.x ),
				end: formatX( last.x ),
			} );
		}
	}

	// Geometry.
	const margin = {
		top: 12,
		right: ! isBar ? 56 : 8,
		bottom: 24,
		left: isBar && horizontal ? 120 : 44,
	};
	const plot = {
		left: margin.left,
		right: Math.max( margin.left + 1, width - margin.right ),
		top: margin.top,
		bottom: plotHeight - margin.bottom,
	};
	let maxValue = 0;
	let minValue = 0;
	for ( const datum of data ) {
		let stack = 0;
		for ( const item of visible ) {
			const value = valueOf( datum, item.id ) ?? 0;
			stack += value;
			maxValue = Math.max( maxValue, stacked ? stack : value );
			minValue = Math.min( minValue, value );
		}
	}
	const valueScale = scaleLinear()
		.domain( [ isBar ? 0 : minValue, maxValue || 1 ] )
		.nice( 4 )
		.range(
			isBar && horizontal
				? [ plot.left, plot.right ]
				: [ plot.bottom, plot.top ]
		);
	const ticks = valueScale.ticks( 4 );
	const categoryRange: [ number, number ] =
		isBar && horizontal
			? [ plot.top, plot.bottom ]
			: [ plot.left, plot.right ];
	const indices = data.map( ( _, index ) => index );
	const band = scaleBand< number >()
		.domain( indices )
		.range( categoryRange )
		.paddingInner( 0.3 )
		.paddingOuter( 0.15 );
	const linear = scaleLinear()
		.domain( [ 0, Math.max( 1, data.length - 1 ) ] )
		.range( categoryRange );
	const position = ( index: number ) => {
		if ( isBar ) {
			return ( band( index ) ?? 0 ) + band.bandwidth() / 2;
		}
		return data.length === 1
			? ( categoryRange[ 0 ] + categoryRange[ 1 ] ) / 2
			: linear( index );
	};
	const base = valueScale( Math.max( 0, valueScale.domain()[ 0 ] ) );

	const describePoint = ( index: number ) => {
		const datum = data[ index ];
		const values = visible
			.map( ( item ) => {
				const value = valueOf( datum, item.id );
				return value === null
					? null
					: formatMessage( messages.chartValue, {
							label: item.label,
							value: formatY( value ),
					  } );
			} )
			.filter( Boolean )
			.join( ', ' );
		return formatMessage( messages.chartPoint, {
			x: formatX( datum.x ),
			values,
		} );
	};

	const moveTo = ( index: number | null, speak: boolean ) => {
		setTipHidden( false );
		if ( index === activeRef.current ) {
			return;
		}
		activeRef.current = index;
		setActive( index );
		if ( index !== null && speak ) {
			announce( describePoint( index ), 'polite' );
		}
	};

	const onPointerMove = ( event: PointerEvent< SVGSVGElement > ) => {
		if ( isEmpty ) {
			return;
		}
		const box = event.currentTarget.getBoundingClientRect();
		const at =
			isBar && horizontal
				? event.clientY - box.top
				: event.clientX - box.left;
		let nearest = 0;
		indices.forEach( ( index ) => {
			if (
				Math.abs( position( index ) - at ) <
				Math.abs( position( nearest ) - at )
			) {
				nearest = index;
			}
		} );
		moveTo( nearest, false );
	};

	const onKeyDown = ( event: KeyboardEvent< SVGSVGElement > ) => {
		if ( isEmpty ) {
			return;
		}
		const lastIndex = data.length - 1;
		const current = activeRef.current ?? 0;
		let next: number | null = null;
		switch ( event.key ) {
			case 'ArrowRight':
			case 'ArrowDown':
				next = Math.min( lastIndex, current + 1 );
				break;
			case 'ArrowLeft':
			case 'ArrowUp':
				next = Math.max( 0, current - 1 );
				break;
			case 'Home':
				next = 0;
				break;
			case 'End':
				next = lastIndex;
				break;
			case 'Escape':
				if ( active !== null && ! tipHidden ) {
					event.preventDefault();
					setTipHidden( true );
				}
				return;
			default:
				return;
		}
		event.preventDefault();
		moveTo( next, true );
	};

	const colorClass = ( item: ResolvedSeries ) => `eo-chart-c-${ item.color }`;

	// Marks.
	const marks: ReactNode[] = [];
	if ( ! isEmpty && ! isBar ) {
		const primaries = visible.filter(
			( item ) => item.color !== 'comparison'
		);
		const ordered = [
			...visible.filter( ( item ) => item.color === 'comparison' ),
			...[ ...primaries ].reverse(),
		];
		for ( const item of ordered ) {
			const defined = ( datum: ChartDatum ) =>
				valueOf( datum, item.id ) !== null;
			const x = ( _datum: ChartDatum, index: number ) =>
				position( index );
			const y = ( datum: ChartDatum ) =>
				valueScale( valueOf( datum, item.id ) as number );
			if ( primaries.length === 1 && item === primaries[ 0 ] ) {
				marks.push(
					<path
						key={ `${ item.id }-area` }
						className={ cx( 'eo-chart__area', colorClass( item ) ) }
						d={
							area< ChartDatum >()
								.defined( defined )
								.x( x )
								.y0( base )
								.y1( y )( data ) ?? ''
						}
					/>
				);
			}
			marks.push(
				<path
					key={ item.id }
					className={ cx(
						'eo-chart__line',
						item.color === 'comparison' &&
							'eo-chart__line--comparison',
						colorClass( item )
					) }
					d={
						line< ChartDatum >().defined( defined ).x( x ).y( y )(
							data
						) ?? ''
					}
				/>
			);
		}
		// Endpoint of the first series: dot and value label.
		const leadShown = primaries[ 0 ];
		if ( leadShown ) {
			let last = data.length - 1;
			while (
				last >= 0 &&
				valueOf( data[ last ], leadShown.id ) === null
			) {
				last -= 1;
			}
			if ( last >= 0 ) {
				const value = valueOf( data[ last ], leadShown.id ) as number;
				marks.push(
					<g key="endpoint" className={ colorClass( leadShown ) }>
						<circle
							className="eo-chart__endpoint"
							cx={ position( last ) }
							cy={ valueScale( value ) }
							r={ 4.5 }
						/>
						<text
							className="eo-chart__endpoint-label"
							x={ position( last ) + 8 }
							y={ valueScale( value ) }
							dy="0.32em"
						>
							{ formatY( value ) }
						</text>
					</g>
				);
			}
		}
	}

	if ( ! isEmpty && isBar ) {
		const single = visible.length === 1 && ! stacked;
		const groups = stacked ? 1 : Math.max( 1, visible.length );
		const thickness = band.bandwidth() / groups;
		data.forEach( ( datum, index ) => {
			const start = band( index ) ?? 0;
			let stack = 0;
			const parts = visible.map( ( item, order ) => {
				const value = Math.max( 0, valueOf( datum, item.id ) ?? 0 );
				const from = stacked ? stack : 0;
				stack += value;
				const to = from + value;
				const a = valueScale( from );
				const b = valueScale( to );
				const offset = stacked ? 0 : order * thickness;
				let color = colorClass( item );
				if ( single && ! horizontal ) {
					color =
						index === data.length - 1
							? 'eo-chart-c-1'
							: 'eo-chart-c-column';
				}
				const isTop =
					! stacked ||
					! visible
						.slice( order + 1 )
						.some(
							( later ) => ( valueOf( datum, later.id ) ?? 0 ) > 0
						);
				const d = horizontal
					? barPath(
							a,
							start + offset,
							b - a,
							thickness,
							true,
							isTop
					  )
					: barPath(
							start + offset,
							b,
							thickness,
							a - b,
							false,
							isTop
					  );
				return (
					<path
						key={ item.id }
						className={ cx( 'eo-chart__bar', color ) }
						d={ d }
					/>
				);
			} );
			marks.push(
				<g
					key={ index }
					className={ cx(
						'eo-chart__bar-group',
						active === index && 'is-active'
					) }
				>
					{ parts }
				</g>
			);
		} );
	}

	// Grid, baseline and axis labels.
	const labels = labelIndices(
		data.length,
		isBar && horizontal ? Infinity : plot.right - plot.left
	);
	const grid = (
		<g aria-hidden="true">
			{ ticks.map( ( tick ) => {
				const at = valueScale( tick );
				return (
					<g key={ tick }>
						{ tick !== 0 &&
							( isBar && horizontal ? (
								<line
									className="eo-chart__grid"
									x1={ at }
									x2={ at }
									y1={ plot.top }
									y2={ plot.bottom }
								/>
							) : (
								<line
									className="eo-chart__grid"
									x1={ plot.left }
									x2={ plot.right }
									y1={ at }
									y2={ at }
								/>
							) ) }
						{ isBar && horizontal ? (
							<text
								className="eo-chart__axis"
								x={ at }
								y={ plotHeight - 6 }
								textAnchor="middle"
							>
								{ formatTick( tick ) }
							</text>
						) : (
							<text
								className="eo-chart__axis"
								x={ plot.left - 8 }
								y={ at }
								dy="0.32em"
								textAnchor="end"
							>
								{ formatTick( tick ) }
							</text>
						) }
					</g>
				);
			} ) }
			{ isBar && horizontal ? (
				<line
					className="eo-chart__baseline"
					x1={ base }
					x2={ base }
					y1={ plot.top }
					y2={ plot.bottom }
				/>
			) : (
				<line
					className="eo-chart__baseline"
					x1={ plot.left }
					x2={ plot.right }
					y1={ base }
					y2={ base }
				/>
			) }
			{ data.map( ( datum, index ) => {
				if ( ! labels.has( index ) ) {
					return null;
				}
				const text = formatX( datum.x );
				if ( isBar && horizontal ) {
					return (
						<text
							key={ index }
							className="eo-chart__axis eo-chart__axis--category"
							x={ plot.left - 8 }
							y={ position( index ) }
							dy="0.32em"
							textAnchor="end"
						>
							{ text.length > 18
								? `${ text.slice( 0, 17 ) }…`
								: text }
						</text>
					);
				}
				let anchor: 'start' | 'middle' = 'middle';
				if ( ! isBar && index === 0 && data.length > 1 ) {
					anchor = 'start';
				}
				return (
					<text
						key={ index }
						className="eo-chart__axis"
						x={ position( index ) }
						y={ plotHeight - 6 }
						textAnchor={ anchor }
					>
						{ text }
					</text>
				);
			} ) }
		</g>
	);

	// Focus marker: crosshair and dots on lines.
	let marker: ReactNode = null;
	if ( active !== null && ! isEmpty && ! isBar ) {
		const at = position( active );
		marker = (
			<g className="eo-chart__marker" aria-hidden="true">
				<line
					className="eo-chart__crosshair"
					x1={ at }
					x2={ at }
					y1={ plot.top }
					y2={ plot.bottom }
				/>
				{ visible.map( ( item ) => {
					const value = valueOf( data[ active ], item.id );
					return value === null ? null : (
						<circle
							key={ item.id }
							className={ cx(
								'eo-chart__marker-dot',
								colorClass( item )
							) }
							cx={ at }
							cy={ valueScale( value ) }
							r={ 4 }
						/>
					);
				} ) }
			</g>
		);
	}

	// Tooltip.
	let tooltip: ReactNode = null;
	if ( active !== null && ! tipHidden && ! isEmpty ) {
		const datum = data[ active ];
		const primary = visible.filter(
			( item ) => item.color !== 'comparison'
		);
		const comparison = visible.find(
			( item ) => item.color === 'comparison'
		);
		const now =
			primary.length === 1 ? valueOf( datum, primary[ 0 ].id ) : null;
		const before = comparison ? valueOf( datum, comparison.id ) : null;
		const at = position( active );
		const style =
			isBar && horizontal
				? { left: plot.left, top: at + band.bandwidth() / 2 + 4 }
				: { left: at, top: plot.top };
		const end = ! ( isBar && horizontal ) && at > width * 0.6;
		tooltip = (
			<div
				className={ cx(
					'eo-chart__tooltip',
					end && 'eo-chart__tooltip--end'
				) }
				style={ style }
				aria-hidden="true"
			>
				<div className="eo-chart__tooltip-x">
					{ formatX( datum.x ) }
				</div>
				{ visible.map( ( item ) => {
					const value = valueOf( datum, item.id );
					return (
						<div key={ item.id } className="eo-chart__tooltip-row">
							<span
								className={ cx(
									'eo-chart__tooltip-swatch',
									colorClass( item )
								) }
							/>
							<span className="eo-chart__tooltip-label">
								{ item.label }
							</span>
							<span className="eo-chart__tooltip-value">
								{ value === null ? '—' : formatY( value ) }
							</span>
						</div>
					);
				} ) }
				{ now !== null && before !== null && before !== 0 && (
					<Delta
						className="eo-chart__tooltip-delta"
						value={ ( now - before ) / Math.abs( before ) }
						lowerIsBetter={ ! higherIsBetter }
					/>
				) }
			</div>
		);
	}

	const showLegend = series.length > 1;
	const summaryId = `${ id }-summary`;
	const titleId = `${ id }-title`;

	let body: ReactNode;
	if ( busy ) {
		body = (
			<div
				className="eo-chart__plot eo-chart__plot--busy"
				style={ { height: plotHeight } }
				aria-busy="true"
			>
				<Skeleton
					variant="block"
					height={ plotHeight }
					label={ messages.chartLoading }
				/>
			</div>
		);
	} else if ( errorText ) {
		body = (
			<div
				className="eo-chart__plot eo-chart__plot--message"
				style={ { height: plotHeight } }
			>
				<p className="eo-chart__message eo-chart__message--error">
					{ errorText }
				</p>
			</div>
		);
	} else if ( view === 'table' ) {
		body = (
			<ChartTable
				title={ title }
				data={ data }
				series={ series }
				xFormat={ formatX }
				yFormat={ formatY }
				xLabel={ xLabel }
				empty={ emptyText }
			/>
		);
	} else {
		body = (
			<div
				ref={ plotRef }
				className="eo-chart__plot"
				style={ { height: plotHeight } }
			>
				<svg
					className="eo-chart__svg"
					width={ width }
					height={ plotHeight }
					role="img"
					aria-labelledby={ titleId }
					aria-describedby={ description ? summaryId : undefined }
					tabIndex={ isEmpty ? undefined : 0 }
					focusable={ isEmpty ? 'false' : 'true' }
					onPointerMove={ onPointerMove }
					onPointerLeave={ () => moveTo( null, false ) }
					onFocus={ () => moveTo( activeRef.current ?? 0, true ) }
					onBlur={ () => moveTo( null, false ) }
					onKeyDown={ onKeyDown }
				>
					{ grid }
					{ marks }
					{ marker }
				</svg>
				{ isEmpty && (
					<p className="eo-chart__message eo-chart__message--empty">
						{ emptyText }
					</p>
				) }
				{ tooltip }
			</div>
		);
	}

	return (
		<figure
			ref={ ref }
			aria-labelledby={ titleId }
			className={ cx(
				'eo-chart',
				`eo-chart--${ kind }`,
				`eo-chart--${ height }`,
				className
			) }
			{ ...rest }
		>
			<figcaption className="eo-chart__header">
				<span id={ titleId } className="eo-chart__title">
					{ title }
				</span>
				{ ! busy && ! errorText && (
					<Button
						variant="tertiary"
						size="sm"
						className="eo-chart__toggle"
						onClick={ () =>
							changeView( view === 'table' ? 'chart' : 'table' )
						}
					>
						{ view === 'table'
							? messages.showAsChart
							: messages.showAsTable }
					</Button>
				) }
			</figcaption>
			{ description && (
				<p id={ summaryId } className="eo-visually-hidden">
					{ description }
				</p>
			) }
			{ showLegend && view === 'chart' && ! busy && ! errorText && (
				<ChartLegend
					className="eo-chart__legend"
					series={ series }
					hidden={ hidden }
					swatch={ isBar ? 'square' : 'line' }
					onToggle={ ( seriesId ) =>
						setHidden( ( current ) =>
							current.includes( seriesId )
								? current.filter(
										( item ) => item !== seriesId
								  )
								: [ ...current, seriesId ]
						)
					}
				/>
			) }
			{ body }
		</figure>
	);
} );

/** Trends over time, with an optional comparison period; one series gets an area. */
export const LineChart = forwardRef< HTMLElement, LineChartProps >(
	function LineChart( props, ref ) {
		return <ChartBase ref={ ref } kind="line" { ...props } />;
	}
);

/** Counts per week or month (latest in accent), ranked lists, status mixes. */
export const BarChart = forwardRef< HTMLElement, BarChartProps >(
	function BarChart( props, ref ) {
		return <ChartBase ref={ ref } kind="bar" { ...props } />;
	}
);
