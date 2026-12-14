/**
 * The `@editorialorbit/ui/chart` entry: the lazy chart chunk (≤ 25 KB gzip, architecture
 * §5, R81), handle `editorialorbit-ui-chart`. It takes the core (Button, Delta, Skeleton,
 * the provider) from `@editorialorbit/ui` instead of bundling a second copy.
 */
export { LineChart, BarChart } from './Chart';
export type {
	LineChartProps,
	BarChartProps,
	ChartView,
	ChartHeight,
} from './Chart';
export { Sparkline } from './Sparkline';
export type { SparklineProps } from './Sparkline';
export { ChartLegend } from './ChartLegend';
export type { ChartLegendProps } from './ChartLegend';
export { ChartTable } from './ChartTable';
export type { ChartTableProps } from './ChartTable';
export type { ChartDatum, ChartSeries, ResolvedSeries } from './series';
