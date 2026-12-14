import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';
import type { Meta, StoryObj } from '@storybook/react';
import { BarChart, LineChart } from './Chart';
import { Sparkline } from './Sparkline';
import { ChartLegend } from './ChartLegend';
import { ChartTable } from './ChartTable';
import type { ChartDatum } from './series';
import { wikiPage } from '../../../.storybook/states';

const days = [
	[ 8120, 7600 ],
	[ 8840, 7900 ],
	[ 8420, 8100 ],
	[ 10100, 8600 ],
	[ 9700, 8400 ],
	[ 11800, 9100 ],
	[ 11200, 9000 ],
	[ 13600, 9700 ],
	[ 12900, 9500 ],
	[ 14100, 10200 ],
];
const pageViews: ChartDatum[] = days.map(
	( [ current, previous ], index ) => ( {
		x: `2026-11-${ String( index + 2 ).padStart( 2, '0' ) }`,
		current,
		previous,
	} )
);
const periods = [
	{ id: 'current', label: 'This period' },
	{ id: 'previous', label: 'Previous period', kind: 'comparison' as const },
];

const meta = {
	title: 'Views/Chart',
	component: LineChart,
	parameters: wikiPage( 'chart' ),
	args: {
		title: 'Page views',
		data: pageViews,
		series: periods,
		summary:
			'Page views rose 74% to 14,100 compared with the previous 10 days',
	},
	decorators: [
		( Story ) => (
			<div style={ { maxWidth: 'calc(var(--eo-space-16) * 11)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof LineChart >;

export default meta;
type Story = StoryObj< typeof meta >;

/**
 * Drives a real interaction after mount, so Hover, Focus and Active show the chart's
 * own crosshair, tooltip and legend state (pseudo-states can't reach React state).
 */
function Driven( {
	act,
	children,
}: {
	act: ( root: HTMLElement ) => void;
	children: ReactNode;
} ) {
	const ref = useRef< HTMLDivElement >( null );
	useEffect( () => {
		if ( ref.current ) {
			act( ref.current );
		}
		// Once, on mount.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
	return <div ref={ ref }>{ children }</div>;
}

const key = ( target: Element, name: string ) =>
	target.dispatchEvent(
		new KeyboardEvent( 'keydown', { key: name, bubbles: true } )
	);

// States (chart.md "States"; Disabled doesn't apply).
export const Default: Story = {};

/** Crosshair and tooltip with every series at the hovered day. */
export const Hover: Story = {
	render: ( args ) => (
		<Driven
			act={ ( root ) => {
				const svg = root.querySelector( 'svg[role="img"]' );
				if ( ! svg ) {
					return;
				}
				const box = svg.getBoundingClientRect();
				svg.dispatchEvent(
					new PointerEvent( 'pointermove', {
						bubbles: true,
						clientX: box.left + box.width * 0.45,
						clientY: box.top + box.height / 2,
					} )
				);
			} }
		>
			<LineChart { ...args } />
		</Driven>
	),
};

/** The plot focused, moved with → to the fourth point. */
export const Focus: Story = {
	render: ( args ) => (
		<Driven
			act={ ( root ) => {
				const svg =
					root.querySelector< SVGSVGElement >( 'svg[role="img"]' );
				svg?.focus();
				if ( svg ) {
					[ 1, 2, 3 ].forEach( () => key( svg, 'ArrowRight' ) );
				}
			} }
		>
			<LineChart { ...args } />
		</Driven>
	),
};

/** "Previous period" switched off in the legend. */
export const Active: Story = {
	render: ( args ) => (
		<Driven
			act={ ( root ) =>
				root
					.querySelectorAll< HTMLButtonElement >(
						'.eo-chart-legend__button'
					)[ 1 ]
					?.click()
			}
		>
			<LineChart { ...args } />
		</Driven>
	),
};

export const Loading: Story = { args: { busy: true } };
export const Error: Story = {
	args: { error: "Couldn't load this report. Try again." },
};
export const Empty: Story = {
	args: { data: [], empty: 'No page views in this period.' },
};

// Views and variants.
export const TableView: Story = { args: { view: 'table' } };
export const SingleSeries: Story = {
	args: { series: [ { id: 'current', label: 'Page views' } ] },
};
export const SizeSm: Story = { args: { height: 'sm' } };
export const SizeLg: Story = { args: { height: 'lg' } };

const weeks: ChartDatum[] = [ 12, 18, 15, 24, 14, 27 ].map(
	( count, index ) => ( {
		x: `Week ${ index + 1 }`,
		count,
	} )
);

export const Bars: Story = {
	render: () => (
		<BarChart
			title="Tasks published per week"
			data={ weeks }
			series={ [ { id: 'count', label: 'Tasks published' } ] }
			xLabel="Week"
		/>
	),
};

export const BarsHorizontal: Story = {
	render: () => (
		<BarChart
			title="Visits by source"
			horizontal
			height="sm"
			data={ [
				{ x: 'Search', visits: 4210 },
				{ x: 'Direct', visits: 2380 },
				{ x: 'Newsletter', visits: 1460 },
				{ x: 'Social', visits: 940 },
			] }
			series={ [ { id: 'visits', label: 'Visits' } ] }
			xLabel="Source"
		/>
	),
};

export const BarsStacked: Story = {
	render: () => (
		<BarChart
			title="Tasks by status"
			stacked
			data={ [ 'Oct', 'Nov', 'Dec' ].map( ( month, index ) => ( {
				x: month,
				draft: 4 + index,
				review: 3,
				approved: 6 - index,
			} ) ) }
			series={ [
				{ id: 'draft', label: 'Draft' },
				{ id: 'review', label: 'In review' },
				{ id: 'approved', label: 'Approved' },
			] }
			xLabel="Month"
		/>
	),
};

/** Seven series: the seventh folds into "Other" (EO-DS-010). */
export const SevenSeries: Story = {
	render: () => (
		<BarChart
			title="Visits by source"
			data={ [ 'Oct', 'Nov' ].map( ( month, row ) => ( {
				x: month,
				...Object.fromEntries(
					[ 1, 2, 3, 4, 5, 6, 7 ].map( ( n ) => [
						`s${ n }`,
						( n + row ) * 3,
					] )
				),
			} ) ) }
			series={ [
				'Search',
				'Direct',
				'Newsletter',
				'Social',
				'Referral',
				'AI assistants',
				'Other sites',
			].map( ( label, index ) => ( { id: `s${ index + 1 }`, label } ) ) }
			xLabel="Month"
		/>
	),
};

export const SparklineInline: Story = {
	render: () => (
		<p style={ { display: 'flex', gap: 'var(--eo-space-2)' } }>
			<Sparkline values={ [ 8, 9, 8.5, 11, 10, 12, 11.5, 14 ] } />
			<Sparkline
				values={ [ 14, 12, null, 11, 9, 10, 8 ] }
				label="Average position, falling"
			/>
		</p>
	),
};

export const Legend: Story = {
	render: () => (
		<ChartLegend
			series={ [
				{ id: 'a', label: 'This period', color: '1' },
				{ id: 'b', label: 'Previous period', color: 'comparison' },
			] }
			hidden={ [ 'b' ] }
			onToggle={ () => {} }
		/>
	),
};

export const Table: Story = {
	render: () => (
		<ChartTable title="Page views" data={ pageViews } series={ periods } />
	),
};
